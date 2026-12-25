<?php

class Player extends Ork3
{
    // ork_recommendations.resolution: how a closed (soft-deleted) rec was closed.
    // NULL = live. Written by soft_dismiss_recommendation, cleared by Restore.
    public const REC_RESOLUTION_GRANTED   = 'granted';
    public const REC_RESOLUTION_DISMISSED = 'dismissed';

    public function __construct()
    {
        parent::__construct();
        $this->mundane = new yapo($this->db, DB_PREFIX . 'mundane');
        $this->notes = new yapo($this->db, DB_PREFIX . 'mundane_note');
        $this->dues = new yapo($this->db, DB_PREFIX . 'dues');
        $this->pronoun = new yapo($this->db, DB_PREFIX . 'pronoun');
        $this->selfreg_link = new yapo($this->db, DB_PREFIX . 'selfreg_link');
        $this->load_model('Kingdom');
        $this->load_model('Park');
        $this->load_model('Pronoun');
    }

    private $_customTitleAwardId = null;
    public function getCustomTitleAwardId()
    {
        if ($this->_customTitleAwardId !== null) {
            return $this->_customTitleAwardId;
        }
        $r = $this->db->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE name = 'Custom Title' AND officer_role='none' LIMIT 1");
        $this->_customTitleAwardId = 0;
        if ($r && $r->size() > 0) {
            $r->next();
            $this->_customTitleAwardId = (int)$r->award_id;
        }
        return $this->_customTitleAwardId;
    }

    /**
     * @return bool True when the player has at least one note (T-PLR-02).
     */
    public function GetNotesCount($mundaneId)
    {
        if (!valid_id($mundaneId)) {
            return false;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'mundane_note WHERE mundane_id = ' . (int) $mundaneId
        );

        return ($rs && $rs->Next()) ? ((int) $rs->n > 0) : false;
    }

    /**
     * Token required; self, player.edit on the subject's park/kingdom (legacy
     * park/kingdom EDIT), or global admin.
     *
     * @return array|null error response, or null when authorized
     */
    private function _authorizePlayerProfileViewer(array $request, int $subjectMundaneId): ?array
    {
        if (!valid_id($subjectMundaneId)) {
            return InvalidParameter('MundaneId is required.');
        }
        $actorId = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if (!valid_id($actorId)) {
            return BadToken();
        }
        $subject = $this->player_info($subjectMundaneId);
        if ($subject === false) {
            return InvalidParameter('Player not found.');
        }
        if ((int) $actorId === (int) $subjectMundaneId) {
            return null;
        }
        $parkId = (int) ($subject['ParkId'] ?? 0);
        $kingdomId = (int) ($subject['KingdomId'] ?? 0);
        $gate = Ork3::$Lib->authorizationgate;
        if ($gate->checkPermissionOrAuthority($actorId, 'player.edit', 'park', $parkId, AUTH_EDIT)) {
            return null;
        }
        if ($kingdomId > 0 && $gate->checkPermissionOrAuthority($actorId, 'player.edit', 'kingdom', $kingdomId, AUTH_EDIT)) {
            return null;
        }
        if (Ork3::$Lib->authorization->HasAuthority($actorId, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            return null;
        }

        return NoAuthorization();
    }

    /**
     * @return list<array{role: mixed, canonical_key: mixed, DisplayTitle: mixed, entity_type: mixed, entity_name: mixed}>|array{Status: mixed, Error?: mixed, Detail?: mixed}
     */
    public function GetOfficerRoles($request)
    {
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $auth = $this->_authorizePlayerProfileViewer($request, $mundaneId);
        if ($auth !== null) {
            return $auth;
        }
        if (!valid_id($mundaneId)) {
            return [];
        }
        $this->db->Clear();
        $officerSql = "SELECT o.role, o.park_id, o.position_id,
            op.canonical_key AS canonical_key,
            " . OfficerPosition::display_title_sql('op', 'al') . " AS display_title,
            CASE WHEN o.park_id > 0 THEN IFNULL(pt.title, 'Park')
                 WHEN k.parent_kingdom_id > 0 THEN 'Principality'
                 ELSE 'Kingdom' END AS entity_type,
            CASE WHEN o.park_id > 0 THEN p.name ELSE k.name END AS entity_name
            FROM " . DB_PREFIX . 'officer o
            LEFT JOIN ' . DB_PREFIX . 'officer_position op ON op.position_id = o.position_id
            LEFT JOIN ' . DB_PREFIX . 'officer_position_alias al ON al.kingdom_id = o.kingdom_id AND al.canonical_key = op.canonical_key
            LEFT JOIN ' . DB_PREFIX . 'kingdom k ON o.kingdom_id = k.kingdom_id
            LEFT JOIN ' . DB_PREFIX . 'park p ON o.park_id = p.park_id AND o.park_id > 0
            LEFT JOIN ' . DB_PREFIX . 'parktitle pt ON p.parktitle_id = pt.parktitle_id
            WHERE o.mundane_id = ' . (int) $mundaneId . "
              AND k.active = 'Active'
              AND (o.park_id = 0 OR p.active = 'Active')
              AND (op.retired_at IS NULL OR op.position_id IS NULL)
            ORDER BY o.park_id DESC, op.classification, " . OfficerPosition::sort_order_sql('op', 'al') . "";
        $officerResult = $this->db->DataSet($officerSql);
        $officerRoles = [];
        if ($officerResult && $officerResult->Size() > 0) {
            while ($officerResult->Next()) {
                $officerRoles[] = [
                    'role' => $officerResult->role,
                    'canonical_key' => $officerResult->canonical_key !== null ? $officerResult->canonical_key : $officerResult->role,
                    'DisplayTitle' => $officerResult->display_title !== null ? $officerResult->display_title : $officerResult->role,
                    'entity_type' => $officerResult->entity_type,
                    'entity_name' => $officerResult->entity_name,
                ];
            }
        }

        return $officerRoles;
    }

    /**
     * Beltline peers, associates, owner-only associates, and title list (T-PLR-06).
     *
     * @return array{Peers: list<array>, Associates: list<array>, MyAssociates: list<array>, Titles: list<array>}|array{Status: mixed, Error?: mixed, Detail?: mixed}
     */
    public function GetBeltlineForPlayer($request)
    {
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $auth = $this->_authorizePlayerProfileViewer($request, $mundaneId);
        if ($auth !== null) {
            return $auth;
        }
        $viewerMundaneId = (int) ($request['ViewerMundaneId'] ?? 0);
        if (!valid_id($viewerMundaneId)) {
            $viewerMundaneId = (int) Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        }
        $peerOrder = "ORDER BY CASE COALESCE(alias.peerage, a.peerage)
            WHEN 'Squire' THEN 1 WHEN 'Man-At-Arms' THEN 2
            WHEN 'Lords-Page' THEN 3 WHEN 'Page' THEN 4 ELSE 5 END, m.persona ASC";
        $peerFilter = "(COALESCE(alias.peerage, a.peerage) IN ('Squire','Man-At-Arms','Page','Lords-Page')
            OR LOWER(COALESCE(NULLIF(ma.custom_name,''), ka.name, a.name)) LIKE '%woman%at%arms%')";

        $this->db->Clear();
        $peerSql = "SELECT m.mundane_id AS PeerId, m.persona AS Persona,
            COALESCE(NULLIF(ma.custom_name,''), ka.name, a.name) AS TitleName,
            COALESCE(alias.peerage, a.peerage) AS Peerage, ma.date AS Date
            FROM " . DB_PREFIX . 'awards ma
            JOIN ' . DB_PREFIX . 'award a ON a.award_id = ma.award_id
            LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id
            LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
            JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = ma.given_by_id
            WHERE ma.mundane_id = ' . $mundaneId . "
                AND {$peerFilter}
                AND (ma.revoked = 0 OR ma.revoked IS NULL)
                AND ma.given_by_id > 0
            {$peerOrder}";
        $peerResult = $this->db->DataSet($peerSql);
        $peers = [];
        if ($peerResult) {
            while ($peerResult->Next()) {
                $peers[] = [
                    'PeerId' => (int) $peerResult->PeerId,
                    'Persona' => $peerResult->Persona,
                    'TitleName' => $peerResult->TitleName,
                    'Peerage' => $peerResult->Peerage,
                    'Date' => $peerResult->Date,
                ];
            }
        }

        $this->db->Clear();
        $assocSql = "SELECT ma.mundane_id AS RecipientId, m.persona AS Persona,
            COALESCE(NULLIF(ma.custom_name,''), ka.name, a.name) AS TitleName,
            COALESCE(alias.peerage, a.peerage) AS Peerage, ma.date AS Date
            FROM " . DB_PREFIX . 'awards ma
            JOIN ' . DB_PREFIX . 'award a ON a.award_id = ma.award_id
            LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id
            LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
            JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = ma.mundane_id
            WHERE ma.given_by_id = ' . $mundaneId . "
                AND {$peerFilter}
                AND (ma.revoked = 0 OR ma.revoked IS NULL)
            {$peerOrder}";
        $assocResult = $this->db->DataSet($assocSql);
        $associates = [];
        if ($assocResult) {
            while ($assocResult->Next()) {
                $associates[] = [
                    'RecipientId' => (int) $assocResult->RecipientId,
                    'Persona' => $assocResult->Persona,
                    'TitleName' => $assocResult->TitleName,
                    'Peerage' => $assocResult->Peerage,
                    'Date' => $assocResult->Date,
                ];
            }
        }

        $myAssociates = [];
        if ($viewerMundaneId > 0 && $viewerMundaneId === $mundaneId) {
            $myAssociates = $associates;
            $seen = [];
            $myAssociates = array_values(array_filter($myAssociates, function ($row) use (&$seen) {
                if (isset($seen[$row['RecipientId']])) {
                    return false;
                }
                $seen[$row['RecipientId']] = true;

                return true;
            }));
        }

        $this->db->Clear();
        $titleSql = "SELECT DISTINCT
            COALESCE(NULLIF(ma.custom_name,''), NULLIF(ka.name,''), a.name) AS title_name,
            COALESCE(alias.officer_role, a.officer_role) AS officer_role,
            COALESCE(alias.peerage, a.peerage) AS peerage,
            GREATEST(IFNULL(ka.is_title, 0), IFNULL(alias.is_title, 0), a.is_title) AS is_title
            FROM " . DB_PREFIX . 'awards ma
            JOIN ' . DB_PREFIX . 'award a ON a.award_id = ma.award_id
            LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id
            LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
            WHERE ma.mundane_id = ' . $mundaneId . "
              AND (ma.revoked = 0 OR ma.revoked IS NULL)
              AND (COALESCE(alias.officer_role, a.officer_role) != 'none'
                   OR IFNULL(ka.is_title, 0) = 1 OR IFNULL(alias.is_title, 0) = 1 OR a.is_title = 1
                   OR COALESCE(alias.peerage, a.peerage) NOT IN ('None',''))
            ORDER BY COALESCE(alias.peerage, a.peerage) ASC, title_name ASC";
        $titleResult = $this->db->DataSet($titleSql);
        $titles = [];
        if ($titleResult) {
            while ($titleResult->Next()) {
                $titles[] = [
                    'TitleName' => $titleResult->title_name,
                    'OfficerRole' => $titleResult->officer_role,
                    'Peerage' => $titleResult->peerage,
                    'IsTitle' => (int) $titleResult->is_title,
                ];
            }
        }
        $hasMaster = false;
        $hasParagon = false;
        foreach ($titles as $titleRow) {
            if ($titleRow['Peerage'] === 'Master') {
                $hasMaster = true;
            }
            if ($titleRow['Peerage'] === 'Paragon') {
                $hasParagon = true;
            }
        }
        if ($hasMaster) {
            array_unshift($titles, ['TitleName' => 'Master', 'OfficerRole' => 'none', 'Peerage' => 'Master', 'IsTitle' => 0]);
        }
        if ($hasParagon) {
            array_unshift($titles, ['TitleName' => 'Paragon', 'OfficerRole' => 'none', 'Peerage' => 'Paragon', 'IsTitle' => 0]);
        }

        return [
            'Peers' => $peers,
            'Associates' => $associates,
            'MyAssociates' => $myAssociates,
            'Titles' => $titles,
        ];
    }

    /**
     * @return array<int, int> award_id => kingdomaward_id
     */
    public function GetReconcileAwardMap($kingdomId)
    {
        if (!valid_id($kingdomId)) {
            return [];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT kingdomaward_id, award_id FROM ' . DB_PREFIX . 'kingdomaward
             WHERE kingdom_id = ' . (int) $kingdomId . ' AND is_title = 0'
        );
        $awardIdMap = [];
        if ($rs) {
            while ($rs->Next()) {
                $awardIdMap[(int) $rs->award_id] = (int) $rs->kingdomaward_id;
            }
        }

        return $awardIdMap;
    }

    /**
     * Pure historical partition + smart-rank suggestions over an awards list.
     * Prefer existing Rank if unused by real+suggested; else smallest free
     * positive integer per AwardId group. Matches former Playernew_reconcile.tpl.
     *
     * @param list<array<string, mixed>> $awards
     * @return array{
     *   HistoricalAwards: list<array<string, mixed>>,
     *   RankSuggestions: array<int, int>,
     *   RealRanksByAwardId: array<int, list<int>>,
     *   Summary: array{AwardTypeCount: int, TotalCount: int},
     *   HasHistoricalLadder: bool
     * }
     */
    public function GetReconcileSuggestions(array $awards): array
    {
        $historicalAwards = [];
        $realRanksByAwardId = [];

        foreach ($awards as $a) {
            if (!is_array($a)) {
                continue;
            }
            $isAward = in_array($a['OfficerRole'] ?? null, ['none', null]) && ($a['IsTitle'] ?? 0) != 1;
            if (!$isAward) {
                continue;
            }

            $isHistorical = (int)($a['GivenById'] ?? 0) === 0 && (int)($a['EnteredById'] ?? 0) === 0;

            if ($isHistorical) {
                $historicalAwards[] = $a;
            } else {
                $aid = (int)($a['AwardId'] ?? 0);
                $rank = (int)($a['Rank'] ?? 0);
                if ($aid > 0) {
                    if (!isset($realRanksByAwardId[$aid])) {
                        $realRanksByAwardId[$aid] = [];
                    }
                    if ($rank > 0) {
                        $realRanksByAwardId[$aid][] = $rank;
                    }
                }
            }
        }

        // Full per-award grant history (both already-reconciled rows and the
        // still-historical ones being partitioned above) so the max-reached-date
        // window below sees every ranked grant, not just the unreconciled subset --
        // otherwise "first reached max" cannot be computed. Mirrors the grouping
        // GetLadderProgress() builds from the same AwardsForPlayer() shape.
        $grantsByAwardId = [];
        $kaMaxLevelByAwardId = [];
        foreach ($awards as $a) {
            if (!is_array($a) || (int)($a['IsLadder'] ?? 0) !== 1) {
                continue;
            }
            $aid = (int)($a['AwardId'] ?? 0);
            $grantsByAwardId[$aid][] = [
                'Rank' => (int)($a['Rank'] ?? 0),
                'Date' => (string)($a['Date'] ?? ''),
            ];
            if (!isset($kaMaxLevelByAwardId[$aid])) {
                $kaMaxLevelByAwardId[$aid] = (int)($a['KaMaxLevel'] ?? 0);
            }
        }
        $maxRankByAwardId = [];
        $maxReachedByAwardId = [];
        foreach ($grantsByAwardId as $aid => $grantsForAward) {
            $maxRankByAwardId[$aid] = Award::MaxRankFor($aid, $kaMaxLevelByAwardId[$aid] ?? 0);
            $maxReachedByAwardId[$aid] = $this->LadderMaxReachedDate($maxRankByAwardId[$aid], $grantsForAward);
        }

        // Keep only ladder awards — non-ladder (Custom Award etc.) are not reconcilable.
        // AwardId > 0 is required too: reconciliation groups and suggests ranks by
        // AwardId, and a kingdom ladder with no linked ork_award row has AwardId 0, so
        // those would all collapse into one bogus group. IsLadder is the effective
        // (kingdom OR official) flag and reads 1 for them, so say so explicitly.
        // Order of the Zodiac (award_id 30, Award::IsMonthlyLadder()) is granted once
        // per calendar month, so its reconcilability is decided by ZodiacMonth, not by
        // rank: a grant that already carries a month is not reconcilable, whatever
        // legacy rank it carries; a monthless one is, whatever its legacy rank.
        $historicalAwards = array_values(array_filter($historicalAwards, function ($a) {
            if ((int)($a['IsLadder'] ?? 0) !== 1 || (int)($a['AwardId'] ?? 0) <= 0) {
                return false;
            }
            if (Award::IsMonthlyLadder((int)($a['AwardId'] ?? 0))) {
                return (int)($a['ZodiacMonth'] ?? 0) === 0;
            }
            return true;
        }));

        // Sort: AwardId ASC, date ASC (missing last)
        usort($historicalAwards, function ($a, $b) {
            if ((int)$a['AwardId'] !== (int)$b['AwardId']) {
                return (int)$a['AwardId'] - (int)$b['AwardId'];
            }
            $da = ($ts = strtotime($a['Date'] ?? '')) > 0 ? $ts : PHP_INT_MAX;
            $db = ($ts = strtotime($b['Date'] ?? '')) > 0 ? $ts : PHP_INT_MAX;

            return $da - $db;
        });

        $rankSuggestions = [];
        $groupState = [];
        foreach ($historicalAwards as &$a) {
            $aid = (int)$a['AwardId'];
            $awardsId = (int)$a['AwardsId'];
            $isLadder = (int)($a['IsLadder'] ?? 0);
            if (!$isLadder) {
                $rankSuggestions[$awardsId] = 0;
                // Dead in practice today ($historicalAwards is already filtered to
                // IsLadder===1 above), but set defensively so every row carries
                // these keys regardless of that filter.
                $a['MaxRank'] = 0;
                $a['IsBonus'] = false;
                continue;
            }

            // Resolved in the domain layer so the template never re-derives a
            // ladder's max rank (the ($aid === 30) ? 12 : 10 duplicate this
            // replaces). KaMaxLevel is already on the row -- no new query.
            $a['MaxRank'] = $maxRankByAwardId[$aid] ?? Award::MaxRankFor($aid, (int)($a['KaMaxLevel'] ?? 0));

            if (Award::IsMonthlyLadder($aid)) {
                // There is no "past max" for a monthly award, so the bonus exclusion
                // below does not apply to Zodiac -- every monthless grant is reconcilable
                // regardless of its date.
                $a['IsBonus'] = false;
                // Pre-fill suggestion from the grant date -- grant dates are a near-uniform
                // 254-364 per month (the fingerprint of a genuinely monthly award), while
                // the legacy rank distribution (1193/339/131/...) is a ladder-decay curve
                // and worthless as a month signal. Award::ZodiacMonthFromDate() guards the
                // '0000-00-00' sentinel, returning 0 (no suggestion) rather than a
                // spurious January. This is a suggestion only -- never written here.
                $a['SuggestedMonth'] = Award::ZodiacMonthFromDate((string)($a['Date'] ?? ''));
                $rankSuggestions[$awardsId] = 0;
                continue;
            }

            // A bonus grant (unranked, dated after the player first reached max)
            // is deliberate recognition, not an unmatched record -- it must not
            // be offered for reconciliation.
            $a['IsBonus'] = (int)($a['Rank'] ?? 0) === 0
                && $this->IsBonusLadderGrantDate($maxReachedByAwardId[$aid] ?? null, (string)($a['Date'] ?? ''));

            if (!isset($groupState[$aid])) {
                $real = [];
                foreach ($realRanksByAwardId[$aid] ?? [] as $r) {
                    if ($r > 0) {
                        $real[$r] = true;
                    }
                }
                $groupState[$aid] = ['realRanks' => $real, 'usedRanks' => []];
            }
            $existing = (int)($a['Rank'] ?? 0);
            if ($existing > 0
                && !isset($groupState[$aid]['realRanks'][$existing])
                && !isset($groupState[$aid]['usedRanks'][$existing])
            ) {
                $rankSuggestions[$awardsId] = $existing;
                $groupState[$aid]['usedRanks'][$existing] = true;
            } else {
                $c = 1;
                while (isset($groupState[$aid]['realRanks'][$c]) || isset($groupState[$aid]['usedRanks'][$c])) {
                    $c++;
                }
                $rankSuggestions[$awardsId] = $c;
                $groupState[$aid]['usedRanks'][$c] = true;
            }
        }
        unset($a);

        $awardTypeCount = count(array_unique(array_column($historicalAwards, 'AwardId')));
        $totalCount = count($historicalAwards);

        return [
            'HistoricalAwards' => $historicalAwards,
            'RankSuggestions' => $rankSuggestions,
            'RealRanksByAwardId' => $realRanksByAwardId,
            'Summary' => [
                'AwardTypeCount' => $awardTypeCount,
                'TotalCount' => $totalCount,
            ],
            'HasHistoricalLadder' => $totalCount > 0,
        ];
    }

    /**
     * Reconcile page DTO: suggestions + kingdom award map.
     *
     * @param array{
     *   MundaneId?: int,
     *   KingdomId?: int,
     *   Awards?: ?list
     * } $request
     * @return array{Status: int, Error?: string, Detail: array<string, mixed>}
     */
    public function GetReconcilePageData(array $request)
    {
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        $kingdomId = (int)($request['KingdomId'] ?? 0);
        $awards = $request['Awards'] ?? null;
        if (!is_array($awards)) {
            if (!valid_id($mundaneId)) {
                return InvalidParameter();
            }
            $awardsResponse = $this->AwardsForPlayer(['MundaneId' => $mundaneId]);
            $awards = is_array($awardsResponse['Awards'] ?? null) ? $awardsResponse['Awards'] : [];
        }

        $suggestions = $this->GetReconcileSuggestions($awards);
        $suggestions['AwardIdToKingdomAwardId'] = $this->GetReconcileAwardMap($kingdomId);

        return Success($suggestions);
    }

    public function CheckUsernameAvailable($username, $excludeMundaneId = 0)
    {
        $username = trim((string) $username);
        if (strlen($username) < 4) {
            return false;
        }
        $this->mundane->clear();
        $this->mundane->username = $username;
        if (!$this->mundane->find()) {
            return true;
        }

        return valid_id($excludeMundaneId) && (int) $this->mundane->mundane_id === (int) $excludeMundaneId;
    }

    /**
     * The highest rank this player holds on each ladder, for the rank pickers'
     * "already awarded" pills and their at-or-above guard.
     *
     * Two key spaces in one map, exactly the shape Report::GetLadderAwardGrid
     * already uses for its columns:
     *
     *   int  award_id       -- OFFICIAL ladders. Aggregated across every
     *                          kingdomaward sharing that award_id, so a player
     *                          who transferred kingdoms still reads as holding
     *                          the rank they earned. Only emitted for award_id > 0.
     *   'k' . kingdomaward_id -- ONE specific kingdomaward, emitted for every row.
     *                          This is the only usable key for a KINGDOM ladder:
     *                          17 of 26 kingdom-ladder rows carry award_id = 0 and
     *                          9 more share the generic 94 "Custom Award"
     *                          placeholder, so grouping them by award_id put every
     *                          kingdom ladder a player holds into one bucket. A
     *                          player at Owl rank 4 opening the Fox picker saw
     *                          ranks 1-4 green and was hard-blocked with "already
     *                          has this award at or above the rank selected" for an
     *                          award they had never held.
     *
     * A revoked grant is not a held rank, and never was -- the missing filter is
     * fixed here rather than left as a second, separate bug.
     *
     * @return array<int|string, int> award_id|'k'.kingdomaward_id => max_rank
     */
    public function GetAwardMaxRanks($mundaneId)
    {
        if (!valid_id($mundaneId)) {
            return [];
        }
        $this->db->Clear();
        // Grouped by BOTH ids: kingdom-original ladders (Order of the Hunter and
        // friends) all carry award_id 0, so keying the map by award_id alone
        // collapses every one of them into a single bucket. Those are keyed
        // "k<kingdomaward_id>" instead; real awards keep their numeric award_id
        // key, so existing callers are unaffected.
        $rs = $this->db->DataSet(
            'SELECT ka.kingdomaward_id, ka.award_id, MAX(aw.rank) AS max_rank
             FROM ' . DB_PREFIX . 'awards aw
             INNER JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = aw.kingdomaward_id
             WHERE aw.mundane_id = ' . (int) $mundaneId . ' AND aw.rank > 0 AND aw.revoked = 0
             GROUP BY ka.kingdomaward_id, ka.award_id'
        );
        $ranks = [];
        while ($rs && $rs->Next()) {
            $kingdomAwardId = (int) $rs->kingdomaward_id;
            $awardId = (int) $rs->award_id;
            $maxRank = (int) $rs->max_rank;
            if ($awardId > 0) {
                // MAX() across kingdomawards, reproducing the GROUP BY ka.award_id
                // this replaces -- but only for a real award_id. award_id = 0 no
                // longer produces a bogus shared bucket.
                $ranks[$awardId] = max($ranks[$awardId] ?? 0, $maxRank);
            }
            if ($kingdomAwardId > 0) {
                $ranks['k' . $kingdomAwardId] = $maxRank;
            }
        }

        return $ranks;
    }

    /**
     * The distinct calendar months (1-12) this player already holds an Order of
     * the Zodiac grant for. Reads ork_awards.zodiac_month only -- `rank` is never
     * consulted, because 1,193 legacy Zodiac grants carry rank 1 and none of them
     * means January. A grant with zodiac_month = 0 is unmonthed and contributes
     * nothing.
     *
     * The monthly-ladder discriminator is Award::IsMonthlyLadder(), the sole
     * spelling of that rule, rather than a second copy of the award id here.
     * A revoked grant is not a held month, and never was -- matching the same
     * filter GetAwardMaxRanks() applies.
     *
     * @return list<int> distinct months held, ascending
     */
    public function GetZodiacHeldMonths($mundaneId)
    {
        if (!valid_id($mundaneId)) {
            return [];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT DISTINCT ka.award_id, aw.zodiac_month
             FROM ' . DB_PREFIX . 'awards aw
             INNER JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = aw.kingdomaward_id
             WHERE aw.mundane_id = ' . (int) $mundaneId . ' AND aw.revoked = 0 AND aw.zodiac_month > 0'
        );
        $months = [];
        while ($rs && $rs->Next()) {
            if (!Award::IsMonthlyLadder((int) $rs->award_id)) {
                continue;
            }
            $month = (int) $rs->zodiac_month;
            if (!in_array($month, $months, true)) {
                $months[] = $month;
            }
        }
        sort($months);

        return $months;
    }

    public function SaveOwnEmail($request)
    {
        $mundaneId = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if (!$mundaneId) {
            return NoAuthorization();
        }
        $email = trim($request['Email'] ?? '');
        if (!strlen($email)) {
            return InvalidParameter('Email address is required.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return InvalidParameter('Please enter a valid email address.');
        }
        $this->mundane->clear();
        $this->mundane->mundane_id = $mundaneId;
        if (!$this->mundane->find()) {
            return InvalidParameter('Player not found.');
        }
        $this->mundane->email = $email;
        $this->mundane->modified = date('Y-m-d H:i:s');
        $this->mundane->save();

        return Success();
    }

    public function bustRosterCachesForPlayer($mundaneId)
    {
        if (!valid_id($mundaneId)) {
            return;
        }
        $info = $this->player_info($mundaneId);
        if (!$info) {
            return;
        }
        $kid = (int) ($info['KingdomId'] ?? 0);
        $pid = (int) ($info['ParkId'] ?? 0);
        if ($kid > 0) {
            $kKey = Ork3::$Lib->ghettocache->key(['KingdomId' => $kid]);
            Ork3::$Lib->ghettocache->bust('KingdomProfile.GetKingdomPlayersRoster', $kKey);
        }
        if ($pid > 0) {
            $pKey = Ork3::$Lib->ghettocache->key(['ParkId' => $pid]);
            Ork3::$Lib->ghettocache->bust('ParkProfile.GetParkPlayersRoster', $pKey);
        }
    }

    public function bustPlayerProfileCaches(int $mundaneId): void
    {
        if ($mundaneId <= 0) {
            return;
        }
        $cache = Ork3::$Lib->ghettocache;
        $assocKey = $cache->key(['MundaneId' => $mundaneId]);
        $cache->bust('Player.GetPlayerProfileDetails', $assocKey);
        $cache->bust('Player.GetPlayerAttendanceList', $assocKey);
    }

    public function GetPlayerProfileDetails(int $mundaneId)
    {
        $key = Ork3::$Lib->ghettocache->key(['MundaneId' => $mundaneId]);
        if (($cache = Ork3::$Lib->ghettocache->get('Player.GetPlayerProfileDetails', $key, 60)) !== false) {
            return $cache;
        }
        $awards = $this->AwardsForPlayer(['MundaneId' => $mundaneId]);
        if (($awards['Status']['Status'] ?? 1) != 0) {
            return $awards;
        }
        $classes = $this->GetPlayerClasses(['MundaneId' => $mundaneId]);
        if (($classes['Status']['Status'] ?? 1) != 0) {
            return $classes;
        }
        $details = [
            'Awards' => $awards['Awards'],
            'Attendance' => [],
            'Classes' => $classes['Classes'],
        ];

        return Ork3::$Lib->ghettocache->cache('Player.GetPlayerProfileDetails', $key, $details);
    }

    public function GetPlayerAttendanceList(int $mundaneId): array
    {
        $key = Ork3::$Lib->ghettocache->key(['MundaneId' => $mundaneId]);
        if (($cache = Ork3::$Lib->ghettocache->get('Player.GetPlayerAttendanceList', $key, 60)) !== false) {
            return $cache;
        }
        $attendance = $this->AttendanceForPlayer(['MundaneId' => $mundaneId]);
        if (($attendance['Status']['Status'] ?? 1) != 0) {
            return [];
        }

        return Ork3::$Lib->ghettocache->cache('Player.GetPlayerAttendanceList', $key, $attendance['Attendance'] ?? []);
    }

    /**
     * Profile admin badge data (T-PLR-05).
     *
     * @return array{IsOrkAdmin: bool, AdminGrants: list<array{scope: string, id: int, name: mixed}>}|array{Status: mixed, Error?: mixed, Detail?: mixed}
     */
    public function GetDisplayGrants($request)
    {
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $auth = $this->_authorizePlayerProfileViewer($request, $mundaneId);
        if ($auth !== null) {
            return $auth;
        }
        if (!valid_id($mundaneId)) {
            return ['IsOrkAdmin' => false, 'AdminGrants' => []];
        }
        $this->db->Clear();
        $adminCheck = $this->db->DataSet(
            'SELECT 1 FROM ' . DB_PREFIX . 'authorization
             WHERE mundane_id = ' . (int) $mundaneId . "
               AND role = 'admin'
               AND park_id = 0 AND kingdom_id = 0 AND event_id = 0 AND unit_id = 0
             LIMIT 1"
        );
        $isOrkAdmin = (bool) ($adminCheck && $adminCheck->Size() > 0);
        $this->db->Clear();
        $adminGrants = $this->db->DataSet(
            'SELECT a.park_id, MAX(p.name) AS park_name,
                    a.kingdom_id, MAX(k.name) AS kingdom_name
             FROM ' . DB_PREFIX . 'authorization a
             LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = a.park_id
             LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = a.kingdom_id
             LEFT JOIN ' . DB_PREFIX . 'officer o ON o.authorization_id = a.authorization_id
             WHERE a.mundane_id = ' . (int) $mundaneId . "
               AND a.role IN ('admin', 'create')
               AND (a.park_id > 0 OR a.kingdom_id > 0)
               AND o.authorization_id IS NULL
             GROUP BY a.park_id, a.kingdom_id"
        );
        $badges = [];
        if ($adminGrants && $adminGrants->Size() > 0) {
            do {
                if ($adminGrants->park_id > 0) {
                    $badges[] = [
                        'scope' => 'Park',
                        'id' => (int) $adminGrants->park_id,
                        'name' => $adminGrants->park_name,
                    ];
                } elseif ($adminGrants->kingdom_id > 0) {
                    $badges[] = [
                        'scope' => 'Kingdom',
                        'id' => (int) $adminGrants->kingdom_id,
                        'name' => $adminGrants->kingdom_name,
                    ];
                }
            } while ($adminGrants->Next());
        }

        return ['IsOrkAdmin' => $isOrkAdmin, 'AdminGrants' => $badges];
    }

    public function AddOneShotFaceImage($request)
    {
        // Never post a Legend's face to the third-party matcher.
        if (Legend::isLegend((int)$request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        $mundane = $this->player_info($request['MundaneId']);
        $requester_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if (valid_id($requester_id) && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($requester_id, 'player.heraldry.manage', 'park', $mundane['ParkId'], AUTH_CREATE) || $requester_id == $request['MundaneId']) {
            //try {
            $json_call = array(
                "jsonrpc" => "2.0",
                "method" => "store",
                "params" => array(
                    BEHOLD_KEY,
                    $request['MundaneId'],
                    $request['Base64FaceImage']
                  ),
                "id" => 1
              );
            $ch = curl_init('https://behold.amtgard.com/');
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json_call));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-type: application/json']);
            $response = curl_exec($ch);
            curl_close($ch);
            $result = json_decode($response);
            return $result->result;
        } else {
            return NoAuthorization();
        }

    }

    public function LookupByFaces($request)
    {
        $json_call = array(
            "jsonrpc" => "2.0",
            "method" => "lookup",
            "params" => array(
                $request['Base64Selfie']
              ),
            "id" => 1
          );
        $ch = curl_init('https://behold.amtgard.com/');
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json_call));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-type: application/json']);
        $response = curl_exec($ch);
        curl_close($ch);
        $result = json_decode($response);

        $facedetails = array();

        $found = array();

        foreach ($result->result->hits as $k => $face) {
            if (!is_null($face)) {
                $found[] =  $face[0];
            }
        }

        // A Legend never matches: attendance can't be added for them.
        $found = $this->without_legends($found);
        $playersfound = $this->hydrated_players($found);

        foreach ($result->result->hits as $k => $face) {
            $player = (is_null($face) || !isset($playersfound[$face[0]])) ? array('id' => 0) : $playersfound[$face[0]];
            $facedetails[] = [ $player, $result->result->locations[$k] ];
        }

        return $facedetails;
    }

    public function GetNotes($request)
    {
        if (valid_id($request['MundaneId'])) {
            $this->notes->clear();
            $this->notes->mundane_id = $request['MundaneId'];
            $notes = array();
            if ($this->notes->find()) {
                do {
                    $notes[] = array(
                            'NoteId' => $this->notes->mundane_note_id,
                            'Note' => $this->notes->note,
                            'Description' => $this->notes->description,
                            'GivenBy' => $this->notes->given_by,
                            'Date' => $this->notes->date,
                            'DateComplete' => $this->notes->date_complete,
                        );
                } while ($this->notes->next());
            }
        }
        return $notes;
    }

    public function AddNote($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        $thePlayer = $this->player_info($request['MundaneId']);

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.note.manage', 'park', $thePlayer['ParkId'], AUTH_EDIT)) {
            // Notes are an officer-facing record: they are how a park's monarchy
            // documents a player. The guard used to also accept
            // "|| $mundane_id == $request['MundaneId']", which let any
            // non-officer author, edit and delete notes on their own profile
            // through the endpoint even though the UI never offers the
            // controls ($canEditNotes is officer-only). Self-service is
            // limited to ClearNotes, which is a deliberate, advertised feature
            // for closing out historically imported notes.
            $this->notes->clear();
            $this->notes->mundane_id = $request['MundaneId'];
            $this->notes->note = $request['Note'];
            $this->notes->description = $request['Description'];
            $this->notes->given_by = $request['GivenBy'];
            // strtotime('') is false, and date('Y-m-d', false) is 1969-12-31 -- a
            // blank completion date was being stored as the epoch and shown to
            // users in the notes table (16,550 rows already carry it). EditNote
            // already guarded this correctly; the two paths now agree.
            $this->notes->date = $request['Date'] ? date('Y-m-d', strtotime($request['Date'])) : '';
            $this->notes->date_complete = $request['DateComplete'] ? date('Y-m-d', strtotime($request['DateComplete'])) : '';
            $this->notes->save();
            return Success($this->notes->mundane_note_id);
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveNote($request)
    {
        $note = new stdClass();

        logtrace("RemoveNote", $request);
        if (valid_id($request['NotesId'])) {
            $this->notes->clear();
            $this->notes->mundane_note_id = $request['NotesId'];
            $this->notes->mundane_id = $request['MundaneId'];
            if ($this->notes->find()) {
                $thePlayer = $this->player_info($this->notes->mundane_id);
                if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $this->notes->mundane_id)) {
                    return NoAuthorization(Legend::REFUSED);
                }

                // Officer-only: see AddNote.
                if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                        && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.note.manage', 'park', $thePlayer['ParkId'], AUTH_EDIT)) {

                    $note->mundane_note_id = $this->notes->mundane_note_id;
                    $note->mundane_id = $this->notes->mundane_id;
                    $note->note = $this->notes->note;
                    $note->description = $this->notes->description;
                    $note->given_by = $this->notes->given_by;
                    $note->date = $this->notes->date;
                    $note->date_complete = $this->notes->date_complete;

                    Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $note->mundane_id, $note);

                    $this->notes->delete();
                    return Success();
                }
                return NoAuthorization();
            }
            return InvalidParameter('Cannot find Note.');
        }
        return InvalidParameter('A note must be selected.');
    }

    public function EditNote($request)
    {
        if (!valid_id($request['NotesId'])) {
            return InvalidParameter('A note must be selected.');
        }
        $this->notes->clear();
        $this->notes->mundane_note_id = $request['NotesId'];
        $this->notes->mundane_id      = $request['MundaneId'];
        if (!$this->notes->find()) {
            return InvalidParameter('Cannot find Note.');
        }
        $thePlayer = $this->player_info($this->notes->mundane_id);
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $this->notes->mundane_id)) {
            return NoAuthorization(Legend::REFUSED);
        }
        // Officer-only: see AddNote.
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
            && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.note.manage', 'park', $thePlayer['ParkId'], AUTH_EDIT)) {
            $this->notes->note         = $request['Note'];
            $this->notes->description  = $request['Description'];
            // Same epoch trap AddNote guards against: strtotime('') is false and
            // date('Y-m-d', false) is 1969-12-31. date_complete was already
            // guarded here, but `date` was not, so clearing a note's date in the
            // edit form still stamped the epoch. The two fields -- and the two
            // methods -- now agree.
            $this->notes->date         = ($request['Date'] ? date('Y-m-d', strtotime($request['Date'])) : '');
            $this->notes->date_complete = ($request['DateComplete'] ? date('Y-m-d', strtotime($request['DateComplete'])) : '');
            $this->notes->save();
            return Success($this->notes->mundane_note_id);
        }
        return NoAuthorization();
    }

    public function ClearNotes($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        if (!valid_id($request['MundaneId'])) {
            return InvalidParameter('Invalid player ID.');
        }
        $uid = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if ($uid <= 0) {
            return NoAuthorization();
        }
        $thePlayer = $this->player_info($request['MundaneId']);
        $isOwn  = $uid === (int)$request['MundaneId'];
        // Same permission as AddNote/EditNote/RemoveNote. This is the bulk wipe of the
        // same records, so gating it lower than the single-note delete made no sense.
        $isAdmin = Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($uid, 'player.note.manage', 'park', $thePlayer['ParkId'], AUTH_EDIT);
        if (!$isOwn && !$isAdmin) {
            return NoAuthorization();
        }

        // Capture what is about to be wiped. RemoveNote audits a single-note
        // deletion; ClearNotes -- a bulk wipe of officer-visible history -- wrote
        // nothing at all, which was the sharpest asymmetry in the audit trail.
        $_mid = (int)$request['MundaneId'];
        $prior_notes = array();
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT * FROM ' . DB_PREFIX . 'mundane_note WHERE mundane_id = ' . $_mid);
        if ($rs) {
            while ($rs->Next()) {
                $prior_notes[] = $rs->CurrentFieldSet();
            }
        }
        // Without this Clear() the leftover bind params from the SELECT above are
        // handed to the placeholder-free DELETE, which then fails silently under
        // PDO's ERRMODE_WARNING and the notes are never removed.
        $this->db->Clear();
        $this->db->query('DELETE FROM ' . DB_PREFIX . 'mundane_note WHERE mundane_id = ' . $_mid);

        Ork3::$Lib->dangeraudit->audit(
            __CLASS__ . '::' . __FUNCTION__,
            $request,
            'Player',
            $_mid,
            ['notes' => $prior_notes, 'count' => count($prior_notes)],
            null
        );
        return Success();
    }

    public function SetPlayerReconciledCredits($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }

        $thePlayer = $this->player_info($request['MundaneId']);

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'park.reconcile_credits', 'park', $thePlayer['ParkId'], AUTH_EDIT)) {
            $reconciled = new yapo($this->db, DB_PREFIX . 'class_reconciliation');
            foreach ($request['Reconcile'] as $k => $values) {
                $reconciled->clear();
                $reconciled->class_id = $values['ClassId'];
                $reconciled->mundane_id = $request['MundaneId'];
                if (!$reconciled->find()) {
                    $reconciled->clear();
                    $reconciled->class_id = $values['ClassId'];
                    $reconciled->mundane_id = $request['MundaneId'];
                };
                if ($reconciled->mundane_id == $request['MundaneId'] && $reconciled->class_id == $values['ClassId']) {
                    $reconciled->reconciled = $values['Quantity'];
                    $reconciled->save();
                } else {
                    return InvalidParameter('Problem with request.');
                }
            }
            $ck = Ork3::$Lib->ghettocache->key(['MundaneId' => (int)$request['MundaneId']]);
            Ork3::$Lib->ghettocache->bust('Player.GetPlayerClasses', $ck);
            return Success();
        } else {
            return NoAuthorization();
        }
    }

    /**
     * The three facts a certificate needs about its recipient: persona, and enough
     * pronoun state for Scroll::PossessiveForRecipient() to resolve a
     * possessive.
     *
     * Scrollery used to reach for GetPlayer() here, which for a persona and a
     * pronoun also runs TWO GetDues() passes and sorts both, a heraldry URL build,
     * an authorization check, a pronoun-table find, a mundane_design find and (for
     * recent joiners) an attendance aggregate — none of which a scroll reads. On a
     * bulk run that cost is paid once per certificate, up to Scroll::MAX_PRINT_RUN
     * times.
     *
     * Deliberately NOT a narrowing of GetPlayer(): that response is a public SOAP
     * contract with per-field privacy gating (given_name / surname / email honour
     * the design-modal opt-ins). This returns only fields GetPlayer() exposes
     * unconditionally to every viewer, so it can skip the gate rather than restate
     * it — persona is public on every profile in the ORK.
     *
     * @return array{MundaneId:int, Persona:string, PronounId:int, PronounCustom:string, PronounFreetext:string, HasHeraldry:int}
     */
    public function GetScrollRecipient(int $mundaneId): array
    {
        $empty = [
            'MundaneId' => 0,
            'Persona' => '',
            'PronounId' => 0,
            'PronounCustom' => '',
            'PronounFreetext' => '',
            'HasHeraldry' => 0,
            'ParkId' => 0,
        ];
        if (!valid_id($mundaneId)) {
            return $empty;
        }

        $this->mundane->clear();
        $this->mundane->mundane_id = $mundaneId;
        if (!$this->mundane->find()) {
            return $empty;
        }

        // pronoun_freetext ships on another branch and is absent from the rendered
        // test schema, so read it defensively — the same "either side of that merge"
        // treatment Scroll::PossessiveForRecipient() already gives the key.
        $freetext = '';
        try {
            $freetext = trim((string) $this->mundane->pronoun_freetext);
        } catch (Throwable $e) {
            $freetext = '';
        }

        return [
            'MundaneId' => (int) $this->mundane->mundane_id,
            'Persona' => (string) $this->mundane->persona,
            'PronounId' => (int) $this->mundane->pronoun_id,
            'PronounCustom' => (string) $this->mundane->pronoun_custom,
            'PronounFreetext' => $freetext,
            // Public on every profile (the arms image is); lets the composer offer the
            // Persona heraldry source without the full GetPlayer() profile build.
            'HasHeraldry' => (int) $this->mundane->has_heraldry,
            // Home park, so a kingdom scroll can offer the Park heraldry source.
            'ParkId' => (int) $this->mundane->park_id,
        ];
    }

    public function GetPlayer($request)
    {
        $fetchprivate = true;
        $this->mundane->clear();
        $this->mundane->mundane_id = $request['MundaneId'];
        $response = array();
        if (valid_id($request['MundaneId']) && $this->mundane->find()) {
            if ((($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                    && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.edit', 'park', $this->mundane->park_id, AUTH_EDIT)) ||
                    $mundane_id == $request['MundaneId']) {
                $fetchprivate = false;
            }
            $heraldry = Ork3::$Lib->heraldry->GetHeraldryUrl(array('Type' => 'Player', 'Id' => $this->mundane->mundane_id));
            $response['Status'] = Success();
            // Moving Dues response here to stuff the old DuesThrough response until mORK updates go out
            $dues = $this->GetDues(['MundaneId' => $this->mundane->mundane_id, 'ExcludeRevoked' => 1, 'Active' => 1]);
            // Sort the dues by date and use the furthest out DuesUntil
            usort($dues, function ($a, $b) {
                return strtotime($a['DuesUntil']) - strtotime($b['DuesUntil']);
            });
            $old_dues_through = (!empty($dues)) ? $dues[sizeof($dues) - 1]['DuesUntil'] : '';
            // Also fetch all non-revoked dues (including expired) to find the most recent expiry date
            $all_dues = $this->GetDues(['MundaneId' => $this->mundane->mundane_id, 'ExcludeRevoked' => 1]);
            usort($all_dues, function ($a, $b) {
                return strtotime($a['DuesUntil']) - strtotime($b['DuesUntil']);
            });
            $last_dues_through = (!empty($all_dues)) ? $all_dues[sizeof($all_dues) - 1]['DuesUntil'] : '';
            // Determine if player is new: fewer than 4 total credits AND at least one credit within the last 14 days.
            // Skip the attendance query for the 99.9%+ of players who joined more than 14 days ago.
            $mid = (int)$this->mundane->mundane_id;
            $park_member_since = $this->mundane->park_member_since;
            $is_new_player = false;
            if (!empty($park_member_since) && $park_member_since !== '0000-00-00' && strtotime($park_member_since) >= strtotime('-14 days')) {
                $att_row = $this->db->query(
                    "SELECT SUM(credits) AS total_credits, SUM(CASE WHEN date >= DATE_SUB(CURDATE(), INTERVAL 14 DAY) THEN credits ELSE 0 END) AS recent_credits" .
                    " FROM " . DB_PREFIX . "attendance WHERE mundane_id = $mid AND credits > 0"
                );
                $att_row->next();
                $total_credits  = (float)($att_row->total_credits  ?? 0);
                $recent_credits = (float)($att_row->recent_credits ?? 0);
                $is_new_player  = $total_credits < 4 && ($total_credits === 0.0 || $recent_credits > 0);
            }
            $this->pronoun->clear();
            $this->pronoun->pronoun_id = $this->mundane->pronoun_id;
            $this->pronoun->find();
            // Paired design-preferences row (always present after the 2026-04-23 migration).
            $design = new yapo($this->db, DB_PREFIX . 'mundane_design');
            $design->clear();
            $design->mundane_id = $this->mundane->mundane_id;
            $design->find();
            // Per-field public exposure: when fetchprivate is true (viewer is a
            // non-admin, non-self logged-in user), honor the player's design-
            // modal opt-ins — but only if they aren't Restricted.
            $_isLoggedIn   = $mundane_id > 0;
            $_isRestricted = (int)$this->mundane->restricted === 1;
            $_exposeFirst  = !$fetchprivate || ($_isLoggedIn && !$_isRestricted && (int)$design->show_mundane_first === 1);
            $_exposeLast   = !$fetchprivate || ($_isLoggedIn && !$_isRestricted && (int)$design->show_mundane_last  === 1);
            $_exposeEmail  = !$fetchprivate || ($_isLoggedIn && !$_isRestricted && (int)$design->show_email         === 1);
            $subject = $this->pronoun->subject;
            $pronoun_custom = $this->mundane->pronoun_custom;
            $pronountext = isset($subject) ? $this->pronoun->subject . '[' . $this->pronoun->object . ']' : '';
            $pronouncustomArr = (isset($pronoun_custom) && json_decode($this->mundane->pronoun_custom)) ? $this->Pronoun->fetch_custom_pronoun_display($this->mundane->pronoun_custom) : false;
            //$pronouncustomtext = json_encode($pronouncustomArr);
            $pronouncustomtext = (isset($pronouncustomArr) && $pronouncustomArr) ? implode('/', $pronouncustomArr['subjective']) . ' [' . implode('/', $pronouncustomArr['objective']) . ' ' . implode('/', $pronouncustomArr['possessive']) . ' ' . implode('/', $pronouncustomArr['possessivepronoun']) . ' ' . implode('/', $pronouncustomArr['reflexive']) . ']' : '';

            $response['Player'] = array(
                    'MundaneId' => $this->mundane->mundane_id,
                    'GivenName' => $_exposeFirst ? $this->mundane->given_name : "",
                    'Surname'   => $_exposeLast ? $this->mundane->surname : "",
                    'OtherName' => $fetchprivate ? "" : $this->mundane->other_name,
                    'UserName' => $this->mundane->username,
                    'PronounId' => $this->mundane->pronoun_id,
                    'PronounCustom' => $this->mundane->pronoun_custom,
                    'PronounText' => $pronountext,
                    'PronounCustomText' => $pronouncustomtext,
                    'Persona' => $this->mundane->persona,
                    'Suspended' => $this->mundane->suspended,
                    'SuspendedAt' => $this->mundane->suspended_at,
                    'SuspendedUntil' => $this->mundane->suspended_until,
                    'Suspension' => $this->mundane->suspension,
                    'Email' => $_exposeEmail ? $this->mundane->email : "",
                    'ParkId' => $this->mundane->park_id,
                    'KingdomId' => $this->mundane->kingdom_id,
                    'Restricted' => $this->mundane->restricted,
                    'Waivered' => $this->mundane->waivered,
                    'Waiver' => $fetchprivate ? "" : (HTTP_WAIVERS . sprintf('%06d.' . $this->mundane->waiver_ext, $this->mundane->mundane_id)),
                    'WaiverExt' => $this->mundane->waiver_ext,
                    'ReeveQualified' => $this->mundane->reeve_qualified,
                    'ReeveQualifiedUntil' => $this->mundane->reeve_qualified_until,
                    'CorporaQualified' => $this->mundane->corpora_qualified,
                    'CorporaQualifiedUntil' => $this->mundane->corpora_qualified_until,
                    'DuesThrough' => $old_dues_through, //Ork3::$Lib->treasury->dues_through($this->mundane->mundane_id, $this->mundane->kingdom_id, $this->mundane->park_id, 0),
                'LastDuesThrough' => $last_dues_through,
                    'HasHeraldry' => $this->mundane->has_heraldry,
                    'Heraldry' => $heraldry['Url'] . '?' . strtotime($this->mundane->modified),
                    'HasImage' => $this->mundane->has_image,
                    'Image' => $this->resolve_player_image_url($this->mundane->mundane_id, $this->mundane->modified),
                    'PenaltyBox' => $this->mundane->penalty_box,
                    'Active' => $this->mundane->active,
                    'IsLegend' => (int)$this->mundane->is_legend,
                    'LegendYear' => (int)$this->mundane->legend_year,
                    'PasswordExpires' => $this->mundane->password_expires,
                    //'ParkMemberSince' => date('d/m/Y', strtotime($this->mundane->park_member_since))
                    'ParkMemberSince' => $this->mundane->park_member_since,
                    'IsNewPlayer' => $is_new_player,
                    'DuesPaidList' => $dues,
                    'AboutPersona' => $design->about_persona,
                    'AboutStory' => $design->about_story,
                    'ColorPrimary' => $design->color_primary,
                    'ColorAccent' => $design->color_accent,
                        'ColorSecondary' => $design->color_secondary,
                        'HeroGradient' => $design->hero_gradient,
                        'HeroOverlay' => $design->hero_overlay,
                    'NamePrefix' => $design->name_prefix,
                    'NameSuffix' => $design->name_suffix,
                        'SuffixComma' => (int)$design->suffix_comma,
                    'PhotoFocusX' => $design->photo_focus_x,
                    'PhotoFocusY' => $design->photo_focus_y,
                    'PhotoFocusSize' => $design->photo_focus_size,
                        'ShowBeltline' => (int)$design->show_beltline,
                        'ShowFeastPrefs' => (int)$design->show_feast_prefs,
                        'PronunciationGuide' => $design->pronunciation_guide,
                        'ShowMundaneFirst' => (int)$design->show_mundane_first,
                        'ShowMundaneLast' => (int)$design->show_mundane_last,
                        'ShowEmail' => (int)$design->show_email,
                        'MilestoneConfig' => $design->milestone_config,
                        'NameFont'   => $design->name_font,
                        'NameShadow' => (int)$design->name_shadow,
                            'BeltDisplay' => $design->belt_display,
                        'BasicFonts' => (int)$this->mundane->basic_fonts,
                        'DyslexiaFonts' => (int)$this->mundane->dyslexia_fonts,
                );
            $unit = Ork3::$Lib->report->UnitSummary(array( 'MundaneId' => $this->mundane->mundane_id, 'IncludeCompanies' => 1, 'ActiveOnly' => 1 ));
            if ($unit['Status']['Status'] != 0) {
                $response['Player']['Company'] = "";
            } else {
                $response['Player']['Company'] = $unit['Units'];
            }
            // Hydrate banner fields via raw DataSet (avoids Yapo schema-cache misses)
            global $DB;
            $DB->Clear();
            $_bn = $DB->DataSet('SELECT has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y FROM ork_mundane WHERE mundane_id = ' . (int)$this->mundane->mundane_id);
            if ($_bn && $_bn->Next()) {
                $response['Player']['HasBanner']      = (int)$_bn->has_banner;
                $response['Player']['BannerShowLogo'] = (int)$_bn->banner_show_logo;
                $response['Player']['BannerVignette'] = (int)$_bn->banner_vignette;
                $response['Player']['BannerOffsetX']  = (int)$_bn->banner_offset_x;
                $response['Player']['BannerOffsetY']  = (int)$_bn->banner_offset_y;
            }
        } else {
            $response['Status'] = InvalidParameter();
        }
        return $response;
    }

    public function AttendanceForPlayer($request)
    {
        $sql = "select 
              a.*, c.name as class_name,
                ifnull(p.name, ep.name) as park_name,
                ifnull(k.name, ek.name) as kingdom_name,
                e.name as event_name, e.park_id as event_park_id, e.kingdom_id as event_kingdom_id,
                ep.name as event_park_name, ek.name as event_kingdom_name,
                bwm.persona as by_whom_persona
					from " . DB_PREFIX . "attendance a
						left join " . DB_PREFIX . "park p on a.park_id = p.park_id
						left join " . DB_PREFIX . "kingdom k on a.kingdom_id = k.kingdom_id
						left join " . DB_PREFIX . "class c on a.class_id = c.class_id
						left join " . DB_PREFIX . "event e on a.event_id = e.event_id
							left join " . DB_PREFIX . "park ep on e.park_id = ep.park_id
							left join " . DB_PREFIX . "kingdom ek on e.kingdom_id = ek.kingdom_id
						left join " . DB_PREFIX . "mundane bwm on bwm.mundane_id = a.by_whom_id
          where a.mundane_id = '" . mysql_real_escape_string($request['MundaneId']) . "'";
        $date_start = $request['date_start'];
        if (!is_null($date_start) && strtotime($date_start)) {
            $when = date("Y-m-d", strtotime($date_start));
            $sql .= " and a.date >= '$when' ";
        }
        if ($request['order'] && ($request['order'] == 'asc' || $request['order'] == 'desc')) {
            $order = $request['order'];
        } else {
            $order = 'desc';
        }
        $sql .= " order by a.date " . $order;
        $limit = $request['limit'];
        $r = $this->db->query($sql);
        $response = array();
        $response['Attendance'] = array();
        if ($r === false) {
            $response['Status'] = InvalidParameter(null, 'Problem processing request.');
        } elseif ($r->size() > 0) {
            while ($r->next()) {
                $response['Attendance'][] = array(
                        'AttendanceId' => $r->attendance_id,
                        'EnteredById' => $r->by_whom_id,
                        'EnteredBy'   => $r->by_whom_persona,
                        'EnteredAt'   => $r->entered_at,
                        'EntryMethod' => $r->entry_method,
                        'MundaneId' => $r->mundane_id,
                        'ClassId' => $r->class_id,
                        'Date' => $r->date,
                        'ParkId' => $r->park_id,
                        'KingdomId' => $r->kingdom_id,
                        'EventId' => $r->event_id,
                        'EventCalendarDetailId' => $r->event_calendardetail_id,
                        'EventParkId' => $r->event_park_id,
                        'EventKingdomId' => $r->event_kingdom_id,
                        'EventParkName' => $r->event_park_name,
                        'EventKingdomName' => $r->event_kingdom_name,
                        'Credits' => $r->credits,
                        'Flavor' => $r->flavor,
                        'ClassName' => $r->class_name,
                        'ParkName' => $r->park_name,
                        'KingdomName' => $r->kingdom_name,
                        'EventName' => $r->event_name,
                        'Online' => (int) $r->online,
                    );
                if (is_numeric($limit)) {
                    $limit--;
                    if ($limit == 0) {
                        break;
                    }
                }
            }
            $response['Status'] = Success();
        } else {
            $response['Status'] = Success();
        }
        return $response;
    }

    /**
     * The WHERE predicate for AwardsForPlayer(), split out so
     * PlayerAwardsForPlayerWhereTest can pin it without a database.
     *
     * The single-row branch is the point of this function. This method used to build
     * an UNPARENTHESISED `awards.mundane_id = '0' or awards.awards_id = 'N'` whenever
     * a caller asked for one award row by id (Model_Scrollery::award_row(),
     * SearchService, and — since the Scrollery print link landed — every award grant
     * in the ORK). 3,075 rows carry mundane_id = 0, so that OR made a 9-table
     * SELECT DISTINCT return 3,076 rows, sort them on a 6-term ORDER BY and hydrate
     * 3,076 PHP arrays to keep exactly one. Measured on the dev mirror: 124.4 ms for
     * the OR form against 0.25 ms for `awards.awards_id = N` alone.
     *
     * No caller passes a real MundaneId AND an AwardsId together — the SOAP contract
     * (orkservice/Player/PlayerService.definitions.php) does not even declare
     * AwardsId — so the OR is only ever the "0 or this id" shape. The combined branch
     * is kept anyway, now parenthesised, so a future caller that does pass both is
     * not silently broken by operator precedence once anything is ANDed on.
     *
     * mysql_real_escape_string() is a no-op shim in this codebase; the (int) casts are
     * what actually protect the interpolation.
     */
    public static function awardsForPlayerWhereForTest($mundaneId, $awardsId): string
    {
        $hasMundane = valid_id($mundaneId);
        $hasAward   = valid_id($awardsId);

        if ($hasAward && !$hasMundane) {
            return 'awards.awards_id = ' . (int) $awardsId;
        }
        if ($hasAward) {
            return '(awards.mundane_id = ' . (int) $mundaneId . ' or awards.awards_id = ' . (int) $awardsId . ')';
        }
        if ($hasMundane) {
            return 'awards.mundane_id = ' . (int) $mundaneId;
        }

        // Neither id is usable. The predicate is kept — a MundaneId of 0 used to
        // match the 3,075 rows that carry mundane_id = 0, and this branch preserves
        // that — but the value is now CAST rather than interpolated raw. It used to
        // go through mysql_real_escape_string(), which is a no-op shim in this
        // codebase, so a non-numeric MundaneId (valid_id() is is_numeric && > 0, so
        // "42 UNION SELECT ..." fails it) reached the statement verbatim. No caller
        // in the tree passes a non-numeric id, but nothing stopped one.
        return 'awards.mundane_id = ' . (int) $mundaneId;
    }

    /**
     * The award-row WHERE for a BATCH of awards_id values.
     *
     * Split out beside awardsForPlayerWhereForTest() and named the same way so
     * PlayerAwardsForPlayerWhereTest can pin it without a database.
     *
     * Fails CLOSED on an empty or entirely invalid list: `awards.awards_id in ()`
     * is a syntax error and `1=1` would return the whole 391k-row table, so the
     * unsatisfiable `awards.awards_id = 0` is the safe floor (awards_id is an
     * auto-increment primary key, so no row carries 0).
     *
     * mysql_real_escape_string() is a no-op shim in this codebase; the (int) casts
     * through valid_id() are what actually protect the interpolation.
     *
     * Capped at Scroll::MAX_PRINT_RUN distinct ids (first seen wins): no caller
     * legitimately asks for more than one print run, and the cap keeps a hostile
     * list from turning into an unbounded IN ().
     *
     * @param array<int, mixed> $awardsIds
     */
    public static function awardsForIdsWhereForTest(array $awardsIds): string
    {
        $ids = [];
        foreach ($awardsIds as $id) {
            if (valid_id($id)) {
                $ids[(int) $id] = true;
                if (count($ids) >= Scroll::MAX_PRINT_RUN) {
                    break;
                }
            }
        }

        if ($ids === []) {
            return 'awards.awards_id = 0';
        }

        return 'awards.awards_id in (' . implode(',', array_keys($ids)) . ')';
    }

    /**
     * Every award row in one batch, for a list of awards_id values.
     *
     * WHY. Scrollery's render route looped one AwardsForPlayer() per id — at
     * Scroll::MAX_PRINT_RUN that is 200 round trips through a 9-table SELECT
     * DISTINCT with a 6-term ORDER BY, before a byte of certificate is composed.
     * The rows are identical in shape; only the predicate differs, so one IN ()
     * does the same work once.
     *
     * Returns the SAME row shape AwardsForPlayer() does — same keys, same
     * hydration — because it runs the same statement builder and the same
     * hydrator. A consumer must be able to move between the two without a second
     * row shape to reason about.
     *
     * This is a READ of award rows and decides nothing about authority. Every
     * caller still runs its own per-(viewer, award) permission gate; see
     * Scroll::PrintPermission(), which is never cached beyond a single call for a
     * single viewer.
     *
     * NAMED WITH AN UNDERSCORE ON PURPOSE. Player is whitelisted on the JSON
     * service, which dispatches any public method of a whitelisted class — but
     * JsonServer::validate_method() refuses a name containing `_` (or starting
     * lowercase). This returns award notes and grantor details with no token and
     * no gate, so it must never be reachable there. Do not rename it to PascalCase.
     *
     * @param array<int, mixed> $awardsIds
     * @return array{Awards: array<int, array<string, mixed>>, Status: mixed}
     */
    public function awards_for_ids(array $awardsIds)
    {
        return $this->awardRowsWhere(self::awardsForIdsWhereForTest($awardsIds));
    }

    public function AwardsForPlayer($request)
    {
        $player_where = self::awardsForPlayerWhereForTest(
            $request['MundaneId'] ?? 0,
            $request['AwardsId'] ?? 0
        );

        return $this->awardRowsWhere($player_where);
    }

    /**
     * The award-row statement and its hydration, shared by AwardsForPlayer() and
     * awards_for_ids() so the two can never drift into different row shapes.
     *
     * $player_where is built by awardsForPlayerWhereForTest() or
     * awardsForIdsWhereForTest() — both of which cast every id — and is the only
     * part of this statement that varies.
     *
     * @return array{Awards: array<int, array<string, mixed>>, Status: mixed}
     */
    private function awardRowsWhere(string $player_where)
    {
        $sql = "select distinct awards.*, a.*,
						GREATEST(IFNULL(a.is_title,0), IFNULL(ka.is_title,0), IFNULL(alias.is_title,0)) as is_title,
						COALESCE(alias.title_class, a.title_class, ka.title_class) as title_class,
						COALESCE(alias.peerage, a.peerage) as peerage,
						COALESCE(alias.officer_role, a.officer_role) as officer_role,
						" . Award::LadderSql('ka', 'a', 'alias') . " as is_ladder,
						IFNULL(ka.is_ladder, 0) as ka_is_ladder,
						" . Award::OfficialLadderSql('a', 'alias') . " as official_is_ladder,
						IFNULL(ka.max_level, 0) as ka_max_level,
						alias.award_id as alias_award_id_resolved,
						alias.name as alias_award_name,
						alias.peerage as alias_peerage,
						ka.name as kingdom_awardname, p.name as park_name, k.name as kingdom_name, e.name as event_name, m.persona, bwm.persona as entered_by_persona, bwm.mundane_id as entered_by_id
					from " . DB_PREFIX . "awards awards
						left join " . DB_PREFIX . "kingdomaward ka on awards.kingdomaward_id = ka.kingdomaward_id
							left join " . DB_PREFIX . "award a on a.award_id = ka.award_id
						left join " . DB_PREFIX . "award alias on alias.award_id = awards.alias_award_id
						left join " . DB_PREFIX . "park p on p.park_id = awards.at_park_id
						left join " . DB_PREFIX . "kingdom k on k.kingdom_id = awards.at_kingdom_id
						left join " . DB_PREFIX . "event e on e.event_id = awards.at_event_id
						left join " . DB_PREFIX . "mundane m on m.mundane_id = awards.given_by_id
						left join " . DB_PREFIX . "mundane bwm on bwm.mundane_id = awards.by_whom_id
					where $player_where
					order by
						" . Award::LadderSql('ka', 'a', 'alias') . ", GREATEST(IFNULL(a.is_title,0), IFNULL(ka.is_title,0), IFNULL(alias.is_title,0)), COALESCE(alias.title_class, a.title_class, ka.title_class, 0), a.name, awards.rank, awards.date";

        $r = $this->db->query($sql);
        $response = array();
        $response['Awards'] = array();
        if ($r === false) {
            $response['Status'] = InvalidParameter(null, 'Problem processing request.');
        } elseif ($r->size() > 0) {
            // Kingdom-original ladders have no ork_award row, so a.is_ladder is
            // NULL for them and IsLadder would read 0 -- which hides the rank
            // row in the edit modal AND makes a save post an empty Rank, wiping
            // the rank the grant was given with. Same list the award dropdown
            // uses to decide whether to offer ranks in the first place.
            $_pseudoLadderIds = Award::pseudoLadderKingdomAwardIds();
            while ($r->next()) {
                $_isPseudoLadder = in_array((int) $r->kingdomaward_id, $_pseudoLadderIds, true);
                $response['Awards'][] = array(
                        'AwardsId' => $r->awards_id,
                        'AwardId' => $r->award_id,
                        'KingdomAwardId' => $r->kingdomaward_id,
                        'MundaneId' => $r->mundane_id,
                        // ork_awards.revoked is NOT NULL DEFAULT 0. Surfaced here so a
                        // consumer never has to re-query to answer "is this award still
                        // held?" — Model_Player's CanPrintScroll and
                        // Model_Scrollery::viewer_may_print() both read it. Revocation
                        // nulls mundane_id on most rows (2,797 of 2,856), but 59 revoked
                        // rows still carry a live mundane_id and DO come back on the
                        // recipient's own Awards tab.
                        'Revoked' => (int) $r->revoked,
                        'Rank' => $r->rank,
                        'Date' => $r->date,
                        // Additive. Rank above is the raw column and keeps its exact
                        // meaning: a legacy Zodiac level, or 0. It is never the month.
                        // Consumers that want the month read ZodiacMonth/ZodiacMonthName.
                        'ZodiacMonth' => (int) $r->zodiac_month,
                        'ZodiacMonthName' => Award::MonthName((int) $r->zodiac_month),
                        'GivenById' => $r->given_by_id,
                        'Note' => $r->note,
                        // "Where given" comes from at_park_id / at_kingdom_id / at_event_id.
                        // The bare park_id/kingdom_id columns store the recipient's home park
                        // at grant time and should NOT round-trip back through the edit modal.
                        'ParkId' => $r->at_park_id,
                        'KingdomId' => $r->at_kingdom_id,
                        'EventId' => $r->at_event_id,
                        'Name' => $r->name,
                        'KingdomAwardName' => $r->kingdom_awardname,
                        'CustomAwardName' => $r->custom_name,
                        'IsLadder' => $_isPseudoLadder ? 1 : $r->is_ladder,
                        'IsPseudoLadder' => $_isPseudoLadder ? 1 : 0,
                        'KaIsLadder' => (int) $r->ka_is_ladder,
                        'OfficialIsLadder' => (int) $r->official_is_ladder,
                        'KaMaxLevel' => (int) $r->ka_max_level,
                        // Real ladder height for the Edit Award modal's rank pills -- never
                        // let the client re-derive this by matching the award's NAME.
                        'MaxRank' => Award::MaxRankFor((int) $r->award_id, (int) $r->ka_max_level),
                        'IsTitle' => $r->is_title,
                        'TitleClass' => $r->title_class,
                        'OfficerRole' => $r->officer_role,
                        'Peerage' => $r->peerage,
                        'AliasAwardId' => (int)($r->alias_award_id_resolved ?? 0),
                        'AliasAwardName' => $r->alias_award_name,
                        'AliasPeerage' => $r->alias_peerage,
                        'ParkName' => $r->park_name,
                        'KingdomName' => $r->kingdom_name,
                        'EventName' => $r->event_name,
                        'GivenBy' => $r->persona,
                        'EnteredById' => $r->entered_by_id,
                        'EnteredBy' => $r->entered_by_persona,
                    );
            }
            $response['Status'] = Success();
        } else {
            $response['Status'] = Success();
        }
        return $response;
    }

    // Peerage voting "circles" the given player belongs to, expressed as a set of
    // award_ids. Knighthoods vote as ONE group: holding any knighthood (award_id in
    // 17,18,19,20,245) puts all five in the circle. Paragons vote in SEPARATE
    // per-type circles: each Paragon held adds only that exact award_id. Masters are
    // intentionally excluded. Returns [] when the player holds no knighthood/paragon.
    public function GetCircleAwardIds($mundane_id)
    {
        $mundane_id = (int)$mundane_id;
        if ($mundane_id <= 0) {
            return array();
        }
        $knightSet = array(17, 18, 19, 20, 245);
        $sql = "select distinct a.award_id, a.peerage
				from " . DB_PREFIX . "awards aw
				join " . DB_PREFIX . "kingdomaward ka on ka.kingdomaward_id = aw.kingdomaward_id
				join " . DB_PREFIX . "award a on a.award_id = ka.award_id
				where aw.mundane_id = " . $mundane_id . "
				  and (a.peerage = 'Paragon' or a.award_id in (" . implode(',', $knightSet) . "))";
        $r = $this->db->query($sql);
        $set = array();
        $hasKnight = false;
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $aid = (int)$r->award_id;
                if (in_array($aid, $knightSet, true)) {
                    $hasKnight = true;
                } elseif ($r->peerage === 'Paragon') {
                    $set[$aid] = true;
                }
            }
        }
        if ($hasKnight) {
            foreach ($knightSet as $k) {
                $set[$k] = true;
            }
        }
        return array_values(array_map('intval', array_keys($set)));
    }

    /**
     * Per-class credits, level, and credits-to-next using GetPlayerClasses semantics (T-SIN-03, T-SIN-04).
     */
    public function ComputeClassProgress($request)
    {
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        if (!valid_id($mundaneId)) {
            return InvalidParameter();
        }

        $classesResponse = $this->GetPlayerClasses(['MundaneId' => $mundaneId]);
        if (($classesResponse['Status']['Status'] ?? 1) != 0) {
            return $classesResponse['Status'];
        }

        $progress = [];
        foreach ($classesResponse['Classes'] ?? [] as $row) {
            $classId = (int)($row['ClassId'] ?? 0);
            if ($classId <= 0) {
                continue;
            }
            $credits = (float)($row['Credits'] ?? 0) + (float)($row['Reconciled'] ?? 0);
            $levelInfo = ClassLevel::computeClassLevel($credits);
            $progress[] = [
                'ClassId'   => $classId,
                'ClassName' => (string)($row['ClassName'] ?? ''),
                'Credits'   => $credits,
                'Level'     => $levelInfo['Level'],
                'ToNext'    => $levelInfo['ToNext'],
            ];
        }

        return Success($progress);
    }

    /**
     * Profile chrome highest class level via ComputeClassProgress (P3-R1 Option A).
     * Details['Classes'] from GetPlayerProfileDetails use the same GetPlayerClasses source.
     */
    public function GetHighestClassLevel(int $mundaneId): int
    {
        $progress = $this->ComputeClassProgress(['MundaneId' => $mundaneId]);
        if (($progress['Status'] ?? 1) != 0) {
            return 0;
        }

        $highest = 0;
        foreach ($progress['Detail'] ?? [] as $row) {
            $lvl = (int)($row['Level'] ?? 0);
            if ($lvl > $highest) {
                $highest = $lvl;
            }
        }

        return $highest;
    }

    /**
     * Pure max level over class rows (Credits + Reconciled) via ClassLevel::computeClassLevel.
     * Characterization / Option B byte-identical path over already-fetched Details['Classes'].
     *
     * @param array<int|string, array<string, mixed>> $classes
     */
    public static function HighestClassLevelFromClasses(array $classes): int
    {
        $highest = 0;
        foreach ($classes as $c) {
            if (!is_array($c)) {
                continue;
            }
            $credits = (float)($c['Credits'] ?? 0) + (float)($c['Reconciled'] ?? 0);
            $lvl = ClassLevel::computeClassLevel($credits)['Level'];
            if ($lvl > $highest) {
                $highest = $lvl;
            }
        }

        return $highest;
    }

    /**
     * Profile milestone timeline (P3-R2). Prefer preloaded Awards / beltline to avoid N+1.
     * Icons stay Font Awesome class strings in the DTO (template renders as-is).
     *
     * @param array{
     *   MundaneId?: int,
     *   PlayerSinceDate?: ?string,
     *   Awards?: ?list,
     *   BeltlinePeers?: ?list,
     *   BeltlineAssociates?: ?list,
     *   IncludeCustom?: bool
     * } $request
     * @return array{Status: int, Error?: string, Detail: list<array<string, mixed>>}
     */
    public function GetPlayerMilestones(array $request)
    {
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        $awards = $request['Awards'] ?? null;
        if (!is_array($awards)) {
            if (!valid_id($mundaneId)) {
                return InvalidParameter();
            }
            $awardsResponse = $this->AwardsForPlayer(['MundaneId' => $mundaneId]);
            $awards = is_array($awardsResponse['Awards'] ?? null) ? $awardsResponse['Awards'] : [];
        }

        $playerSince = $request['PlayerSinceDate'] ?? null;
        if (($playerSince === null || $playerSince === '') && valid_id($mundaneId)) {
            $playerSince = $this->get_earliest_attendance_date($mundaneId);
        }

        $peers = is_array($request['BeltlinePeers'] ?? null) ? $request['BeltlinePeers'] : [];
        $associates = is_array($request['BeltlineAssociates'] ?? null) ? $request['BeltlineAssociates'] : [];
        $includeCustom = array_key_exists('IncludeCustom', $request)
            ? (bool)$request['IncludeCustom']
            : true;

        $milestones = [];

        if ($playerSince && $playerSince !== '0000-00-00' && $playerSince !== '1970-01-01') {
            $milestones[] = [
                'type' => 'first_signin',
                'date' => $playerSince,
                'icon' => 'fa-door-open',
                'description' => 'First sign-in at Amtgard',
            ];
        }

        $knightMap = Award::GetKnightAwardMap();
        $knightIds = array_map('intval', array_keys($knightMap));
        $masterIds = Award::GetMasterAwardIds();
        $paragonIds = Award::GetParagonAwardIds();

        foreach ($awards as $aw) {
            if (!is_array($aw)) {
                continue;
            }
            $aid = (int)($aw['AwardId'] ?? 0);
            $awDate = $aw['Date'] ?? '';
            $awName = !empty($aw['CustomAwardName'])
                ? $aw['CustomAwardName']
                : (!empty($aw['KingdomAwardName']) ? $aw['KingdomAwardName'] : ($aw['Name'] ?? ''));
            $officerRole = $aw['OfficerRole'] ?? 'none';
            $isTitle = (int)($aw['IsTitle'] ?? 0);
            $aliasPeerage = $aw['AliasPeerage'] ?? '';

            if (empty($awDate) || $awDate === '0000-00-00') {
                continue;
            }

            if (in_array($aid, $knightIds, true)) {
                $knLabel = isset($knightMap[$aid]) ? 'Knight of the ' . $knightMap[$aid] : 'Knighted';
                $milestones[] = [
                    'type' => 'knight',
                    'date' => $awDate,
                    'icon' => 'fa-shield-alt',
                    'description' => 'Earned ' . $knLabel,
                ];
            }

            if (in_array($aid, $masterIds, true)) {
                $milestones[] = [
                    'type' => 'master',
                    'date' => $awDate,
                    'icon' => 'fa-star',
                    'description' => 'Earned ' . $awName,
                ];
            }

            if (in_array($aid, $paragonIds, true)) {
                $milestones[] = [
                    'type' => 'paragon',
                    'date' => $awDate,
                    'icon' => 'fa-gem',
                    'description' => 'Earned ' . $awName,
                ];
            }

            if ($isTitle === 1 && in_array($officerRole, ['none', null], true)
                && !in_array($aid, $paragonIds, true)
                && !in_array($aid, $knightIds, true)
                && !in_array($aliasPeerage, ['Page', 'Lords-Page', 'Squire', 'Man-At-Arms'], true)
            ) {
                $milestones[] = [
                    'type' => 'title',
                    'date' => $awDate,
                    'icon' => 'fa-crown',
                    'description' => 'Earned the title ' . $awName,
                ];
            }

            if (!in_array($officerRole, ['none', null, ''], true)) {
                $milestones[] = [
                    'type' => 'officer',
                    'date' => $awDate,
                    'icon' => 'fa-landmark',
                    'description' => 'Served as ' . $awName,
                ];
            }
        }

        $peerLabels = [
            'Squire' => 'Squire',
            'Man-At-Arms' => 'Person-at-Arms',
            'Lords-Page' => "Lord's Page",
            'Page' => 'Page',
        ];
        foreach ($peers as $bp) {
            if (!is_array($bp)) {
                continue;
            }
            $peerDate = $bp['Date'] ?? '';
            if (empty($peerDate) || $peerDate === '0000-00-00') {
                continue;
            }
            $peerLabel = $peerLabels[$bp['Peerage'] ?? ''] ?? ($bp['Peerage'] ?? '');
            $milestones[] = [
                'type' => 'became_associate',
                'date' => $peerDate,
                'icon' => 'fa-handshake',
                'description' => 'Became ' . $peerLabel . ' to ' . ($bp['Persona'] ?? ''),
            ];
        }
        foreach ($associates as $ba) {
            if (!is_array($ba)) {
                continue;
            }
            $assocDate = $ba['Date'] ?? '';
            if (empty($assocDate) || $assocDate === '0000-00-00') {
                continue;
            }
            $assocLabel = $peerLabels[$ba['Peerage'] ?? ''] ?? ($ba['Peerage'] ?? '');
            $milestones[] = [
                'type' => 'took_associate',
                'date' => $assocDate,
                'icon' => 'fa-hand-holding-heart',
                'description' => 'Took ' . ($ba['Persona'] ?? '') . ' as ' . $assocLabel,
            ];
        }

        if ($includeCustom && valid_id($mundaneId)) {
            $customMs = $this->GetCustomMilestones($mundaneId);
            if (is_array($customMs)) {
                foreach ($customMs as $cm) {
                    $milestones[] = [
                        'type' => 'custom',
                        'date' => $cm['MilestoneDate'],
                        'icon' => $cm['Icon'],
                        'description' => $cm['Description'],
                        'milestoneId' => (int)$cm['MilestoneId'],
                    ];
                }
            }
        }

        $masterMsNames = [];
        foreach ($milestones as $m) {
            if (($m['type'] ?? '') === 'master') {
                $masterMsNames[] = strtolower(preg_replace('/^Earned (?:Master )?/', '', $m['description']));
            }
        }
        $peerageTerms = ['squire', 'man-at-arms', 'person-at-arms', "lord's page", 'page'];
        $milestones = array_values(array_filter($milestones, function ($m) use ($masterMsNames, $peerageTerms) {
            if (($m['type'] ?? '') !== 'title') {
                return true;
            }
            $tn = strtolower(preg_replace('/^Earned the title /', '', $m['description']));
            if (in_array($tn, $peerageTerms, true)) {
                return false;
            }
            if (substr($tn, 0, 7) === 'master ') {
                $kw = substr($tn, 7);
                foreach ($masterMsNames as $mn) {
                    if (strpos($mn, $kw) !== false) {
                        return false;
                    }
                }
            }
            return true;
        }));

        $seen = [];
        $milestones = array_values(array_filter($milestones, function ($m) use (&$seen) {
            $key = ($m['date'] ?? '') . '|' . ($m['description'] ?? '');
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
            return true;
        }));

        usort($milestones, function ($a, $b) {
            return strtotime($a['date'] ?? '') - strtotime($b['date'] ?? '');
        });

        return Success($milestones);
    }

    /**
     * Classify one award's grants for a player into rank, bonus grants and the ~ marker.
     *
     * A bonus grant is an unranked grant dated later than the date the player first
     * reached max rank — deliberate recognition past the top of the ladder, not a
     * record whose rank was never captured. Ties on that date count as unreconciled:
     * a false "needs reconciling" is a dismissible prompt, whereas a false "bonus"
     * silently hides a genuinely broken record.
     *
     * Monthly ladders (Order of the Zodiac, award_id 30) branch out at the top and
     * return early: their twelve positions are calendar months, not ranks, duplicates
     * are legitimate, and there is no cap on the total. 'Count' replaces the meaning
     * of 'Rank' for these; 'BonusCount' is always 0 — there is no "past max" for a
     * monthly award.
     *
     * @param list<array{Rank: int|string, Date: string, ZodiacMonth?: int}> $grants
     * @return array{Rank: int, MaxRank: int, Approx: bool, BonusCount: int, Count?: int, MonthsHeld?: list<int>, MonthDates?: array<int, list<string>>, Unmonthed?: int}
     */
    public function ClassifyLadderGrants(
        int $awardId,
        int $kaMaxLevel,
        array $grants,
        bool $hasMaster
    ): array {
        if (Award::IsMonthlyLadder($awardId)) {
            $monthsHeld = [];
            $monthDates = [];
            $unmonthed  = 0;

            foreach ($grants as $grant) {
                $month = (int) ($grant['ZodiacMonth'] ?? 0);
                if (Award::IsValidZodiacMonth($month)) {
                    $monthsHeld[$month] = true;
                    // Repeats are kept here even though the strip fills one circle:
                    // the tooltip lists every grant date for that month.
                    $monthDates[$month][] = (string) $grant['Date'];
                } else {
                    // Never fall back to rank: 1,193 grants carry rank 1 and none of
                    // them means January.
                    $unmonthed++;
                }
            }
            ksort($monthsHeld);
            ksort($monthDates);

            return [
                // Total granted, uncapped. Not distinct months, not highest rank --
                // 35 players already hold duplicates and a total can exceed 12.
                'Count'      => count($grants),
                'MonthsHeld' => array_keys($monthsHeld),
                'MonthDates' => $monthDates,
                'Unmonthed'  => $unmonthed,
                // ~ keeps its shape but changes its words: for Zodiac it means
                // "month not recorded", not "rank not recorded".
                'Approx'     => $unmonthed > 0 && !$hasMaster,
                'Rank'       => count($grants),
                'MaxRank'    => 12,
                'BonusCount' => 0,
            ];
        }

        $maxRank = Award::MaxRankFor($awardId, $kaMaxLevel);

        $rankSet = [];
        $topRank = 0;

        foreach ($grants as $grant) {
            $rank = (int) $grant['Rank'];
            if ($rank <= 0) {
                continue;
            }
            $rankSet[$rank] = true;
            if ($rank > $topRank) {
                $topRank = $rank;
            }
        }

        $maxReached = $this->LadderMaxReachedDate($maxRank, $grants);

        $unrankedCount = 0;
        $bonusCount    = 0;
        foreach ($grants as $grant) {
            if ((int) $grant['Rank'] > 0) {
                continue;
            }
            if ($this->IsBonusLadderGrantDate($maxReached, (string) $grant['Date'])) {
                $bonusCount++;
            } else {
                $unrankedCount++;
            }
        }

        $effectiveCount = count($rankSet) + $unrankedCount;

        return [
            // Identical to the clamp this replaces (was class.Player.php:1623).
            // Bonus grants are simply absent from $unrankedCount, so they no longer
            // inflate $effectiveCount. Nothing else about the arithmetic changes.
            'Rank'       => min($maxRank, max($topRank, $effectiveCount)),
            'MaxRank'    => $maxRank,
            'Approx'     => ($effectiveCount > $topRank) && !$hasMaster,
            'BonusCount' => $bonusCount,
        ];
    }

    /**
     * The earliest date on which a ladder's $maxRank was reached, scanning a
     * list of ['Rank' => int, 'Date' => string] grants. A grant whose date is
     * '' or the endemic '0000-00-00' sentinel (3,975 ladder grants carry it;
     * 28 of those sit at rank >= 10) can never anchor the window -- letting
     * one through would make every later unranked grant read as bonus,
     * hiding the very broken records reconciliation exists to surface.
     *
     * Sole spelling of the bonus-window anchor. ClassifyLadderGrants() and
     * GetReconcileSuggestions() both call this rather than re-deriving it.
     */
    private function LadderMaxReachedDate(int $maxRank, array $grants): ?string
    {
        $maxReached = null;
        foreach ($grants as $grant) {
            $rank = (int) ($grant['Rank'] ?? 0);
            if ($rank < $maxRank) {
                continue;
            }
            $date = (string) ($grant['Date'] ?? '');
            if ($date === '' || strpos($date, '0000-00-00') === 0) {
                continue;
            }
            if ($maxReached === null || $date < $maxReached) {
                $maxReached = $date;
            }
        }

        return $maxReached;
    }

    /**
     * Whether an unranked grant dated $grantDate counts as bonus recognition
     * relative to $maxReachedDate (from LadderMaxReachedDate()) -- strictly
     * later than the date the player first reached max rank; a tie is still
     * unreconciled. A grant with no usable date of its own can never be
     * bonus either -- "later than" is unanswerable for it.
     */
    private function IsBonusLadderGrantDate(?string $maxReachedDate, string $grantDate): bool
    {
        if ($grantDate === '' || strpos($grantDate, '0000-00-00') === 0) {
            return false;
        }

        return $maxReachedDate !== null && $grantDate > $maxReachedDate;
    }

    /**
     * Ladder progress tiles for the Awards tab (P3-R2). Uses Award::GetLadderMasterMap only.
     * Skips Walker of the Middle (31). Approx when effective count > Rank and no Master.
     *
     * Tiles are bucketed by SCOPE, not by award_id: official ladders on their
     * award_id (so a transfer between kingdoms still reads as one ladder), kingdom
     * ladders on 'k' . kingdomaward_id -- the same two key spaces
     * Report::GetLadderAwardGrid uses for its columns. Bucketing kingdom ladders on
     * award_id dropped the 17 that carry award_id = 0 (no tile at all) and MERGED
     * the 9 that share the generic 94 placeholder: Nine Blades' Hardcore and
     * Sharpshooter rendered as one tile, Sharpshooter vanishing and its grants
     * inflating Hardcore's count.
     *
     * Every tile carries AwardId, KingdomAwardId and Scope ('official'|'kingdom')
     * so the template can tell two same-award_id ladders apart.
     *
     * @param array{MundaneId?: int, Awards?: ?list} $request
     * @return array{Status: int, Error?: string, Detail: list<array<string, mixed>>}
     */
    public function GetLadderProgress(array $request)
    {
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        $awards = $request['Awards'] ?? null;
        if (!is_array($awards)) {
            if (!valid_id($mundaneId)) {
                return InvalidParameter();
            }
            $awardsResponse = $this->AwardsForPlayer(['MundaneId' => $mundaneId]);
            $awards = is_array($awardsResponse['Awards'] ?? null) ? $awardsResponse['Awards'] : [];
        }

        $ladderMap = Award::GetLadderMasterMap();
        $heldAwardIds = [];
        $heldAwardsIds = []; // AwardId => list of award row ids (AwardsId)
        foreach ($awards as $a) {
            if (!is_array($a)) {
                continue;
            }
            $aid = (int)($a['AwardId'] ?? 0);
            if ($aid > 0) {
                $heldAwardIds[$aid] = true;
                $rowId = (int)($a['AwardsId'] ?? 0);
                if ($rowId > 0) {
                    $heldAwardsIds[$aid][] = $rowId;
                }
            }
        }

        $progress = [];
        foreach ($awards as $a) {
            if (!is_array($a)) {
                continue;
            }
            if ((int)($a['IsLadder'] ?? 0) !== 1) {
                continue;
            }
            $aid = (int)($a['AwardId'] ?? 0);
            $kingdomAwardId = (int)($a['KingdomAwardId'] ?? 0);
            $rank = (int)($a['Rank'] ?? 0);

            // OfficialIsLadder is the official ork_award.is_ladder column, which
            // AwardsForPlayer() always emits. A caller that hand-builds the Awards
            // list and omits the key predates kingdom ladders entirely -- for it,
            // award_id was the only scope there was, so treat a real award_id as
            // official rather than silently dropping the row into a kingdom bucket
            // it has no kingdomaward_id to fill.
            $isOfficial = array_key_exists('OfficialIsLadder', $a)
                ? ((int) $a['OfficialIsLadder'] === 1)
                : ($aid > 0);

            if ($isOfficial) {
                if ($aid <= 0 || $aid === 31) {
                    continue; // 31 = Walker of the Middle
                }
                $key = $aid;
            } else {
                if ($kingdomAwardId <= 0) {
                    continue;
                }
                $key = 'k' . $kingdomAwardId;
            }

            $custom = (string)($a['CustomAwardName'] ?? '');
            $kingdomName = (string)($a['KingdomAwardName'] ?? '');
            $name = (string)($a['Name'] ?? '');
            if (function_exists('trimlen')) {
                $displayName = trimlen($custom) > 0 ? $custom
                    : (trimlen($kingdomName) > 0 ? $kingdomName : $name);
            } else {
                $displayName = $custom !== '' ? $custom : ($kingdomName !== '' ? $kingdomName : $name);
            }
            $shortName = preg_replace('/^Order of (the )?/i', '', $displayName);

            // The Master-companion map is keyed on official award ids only; a
            // kingdom ladder has no companion peerage, so the lookup is skipped
            // rather than allowed to match on a shared placeholder award_id.
            $hasMaster = false;
            if ($isOfficial && isset($ladderMap[$aid])) {
                foreach ((array)$ladderMap[$aid]['MasterAwardIds'] as $masterId) {
                    if (isset($heldAwardIds[(int)$masterId])) {
                        $hasMaster = true;
                        break;
                    }
                }
            }

            if (!isset($progress[$key])) {
                $progress[$key] = [
                    'AwardId' => $aid,
                    'KingdomAwardId' => $isOfficial ? 0 : $kingdomAwardId,
                    'Scope' => $isOfficial ? 'official' : 'kingdom',
                    'Name' => $displayName,
                    'Short' => $shortName,
                    'HasMaster' => $hasMaster,
                    'KaMaxLevel' => (int)($a['KaMaxLevel'] ?? 0),
                    'Grants' => [],
                    'AwardsIds' => [],
                ];
            }
            $rowId = (int)($a['AwardsId'] ?? 0);
            if ($rowId > 0) {
                $progress[$key]['AwardsIds'][] = $rowId;
            }
            $progress[$key]['Grants'][] = [
                'Rank' => $rank,
                'Date' => (string)($a['Date'] ?? ''),
                'ZodiacMonth' => (int)($a['ZodiacMonth'] ?? 0),
            ];
        }

        foreach ($progress as &$lp) {
            $classified = $this->ClassifyLadderGrants(
                // 0 for a kingdom ladder, so Award::MaxRankFor() falls through to
                // ka.max_level instead of reading a placeholder award_id's height.
                $lp['Scope'] === 'official' ? (int) $lp['AwardId'] : 0,
                $lp['KaMaxLevel'],
                $lp['Grants'],
                (bool)$lp['HasMaster']
            );
            // Monthly ladders (Zodiac) return extra keys (Count/MonthsHeld/MonthDates/
            // Unmonthed) alongside the ranked-path ones -- merge everything so both
            // shapes flow through untouched rather than hand-picking a fixed subset.
            foreach ($classified as $k => $v) {
                $lp[$k] = $v;
            }
            unset($lp['Grants'], $lp['KaMaxLevel']);
        }
        unset($lp);

        foreach ($ladderMap as $orderId => $info) {
            if (isset($progress[$orderId])) {
                continue;
            }
            $hasMaster = false;
            foreach ((array)$info['MasterAwardIds'] as $masterId) {
                if (isset($heldAwardIds[(int)$masterId])) {
                    $hasMaster = true;
                    break;
                }
            }
            if (!$hasMaster) {
                continue;
            }
            $maxRank = (int)($info['MaxRank'] ?? 10);
            $name = (string)($info['LadderName'] ?? 'Unknown Order');
            $short = preg_replace('/^Order of (the )?/i', '', $name);
            $progress[$orderId] = [
                // Synthetic tiles are official by construction -- $ladderMap is
                // keyed on official award ids.
                'AwardId' => (int) $orderId,
                'KingdomAwardId' => 0,
                'Scope' => 'official',
                'Name' => $name,
                'Short' => $short,
                'Rank' => $maxRank,
                'MaxRank' => $maxRank,
                'HasMaster' => true,
                'Approx' => false,
                // No classified grants back this synthetic tile (held via Master
                // companion award only), so there is nothing to count as bonus.
                // Set explicitly rather than relying on the ?? below, so a reader
                // can see the key is always present on every tile.
                'BonusCount' => 0,
            ];
        }

        $tiles = [];
        foreach ($progress as $key => $lp) {
            $tileAwardId = (int)($lp['AwardId'] ?? 0);
            // The award rows a tile click filters the awards table to: the rows the
            // tile counted plus any Master rows (shown when a kingdom lists the
            // Master as an award rather than a title).
            $awardsIds = $lp['AwardsIds'] ?? [];
            foreach ((array)($ladderMap[$key]['MasterAwardIds'] ?? []) as $masterId) {
                foreach ($heldAwardsIds[(int)$masterId] ?? [] as $masterAwardsId) {
                    $awardsIds[] = $masterAwardsId;
                }
            }
            $tile = [
                'AwardId' => $tileAwardId,
                'AwardsIds' => $awardsIds,
                // Scope + KingdomAwardId are what let the client tell two kingdom
                // ladders sharing an award_id (or both carrying 0) apart.
                'KingdomAwardId' => (int)($lp['KingdomAwardId'] ?? 0),
                'Scope' => (string)($lp['Scope'] ?? 'official'),
                'Name' => $lp['Name'],
                'Short' => $lp['Short'],
                'Rank' => (int)$lp['Rank'],
                'MaxRank' => (int)($lp['MaxRank'] ?? Award::MaxRankFor($tileAwardId)),
                'HasMaster' => !empty($lp['HasMaster']),
                'Approx' => !empty($lp['Approx']),
                'BonusCount' => (int) ($lp['BonusCount'] ?? 0),
            ];
            // Monthly ladders (Zodiac) carry these on top of the ranked-path keys
            // above -- present only when ClassifyLadderGrants took the monthly branch.
            if (array_key_exists('MonthsHeld', $lp)) {
                $tile['Count'] = (int) ($lp['Count'] ?? 0);
                $tile['MonthsHeld'] = $lp['MonthsHeld'];
                $tile['MonthDates'] = $lp['MonthDates'];
                $tile['Unmonthed'] = (int) ($lp['Unmonthed'] ?? 0);
            }
            $tiles[] = $tile;
        }
        usort($tiles, function ($a, $b) {
            return strcmp($a['Name'], $b['Name']);
        });

        return Success($tiles);
    }

    public function GetPlayerClasses($request)
    {
        // Cold-cache the dedupe-by-date subquery costs ~185ms for the busiest player
        // in the DB (1500+ attendance rows). Memcache to convert most loads to ~1ms.
        // Bust in Attendance::Add/Set/RemoveAttendance, SetPlayerReconciledCredits,
        // and BonusCredit::grant/revoke.
        $ck = Ork3::$Lib->ghettocache->key(['MundaneId' => (int)($request['MundaneId'] ?? 0)]);
        if (($cached = Ork3::$Lib->ghettocache->get('Player.GetPlayerClasses', $ck, 300)) !== false) {
            return $cached;
        }
        /*
            This does not prevent double-counting for someone who signs as different classes in the same week

            -- It does now, which is going to piss some people off
            -- Class double-counting can be added back in by changing
                    "group by ssa.date_year, ssa.date_week6) a on a.class_id = c.class_id"
                    to
                    group by ssa.class_id, ssa.date_year, ssa.date_week6) a on a.class_id = c.class_id


            -- 2015-06-22
                Now it really does prevent double-counting, by using a subquery to gather the "first" entry on each date rather
                than relying on the innodb code to randomly group by date into whatever class (over-counting some classes, under-counting others)
        ONE PER WEEK

        $sql = "select c.class_id, c.name as class_name, count(a.week) as weeks, sum(a.attendances) as attendances, sum(a.credits) as credits, cr.class_reconciliation_id, cr.reconciled
                    from " . DB_PREFIX . "class c
                        left join
                            (select ssa.class_id, count(ssa.attendance_id) as attendances, max(ssa.credits) as credits, ssa.date_week6 as week
                                from " . DB_PREFIX . "attendance ssa
                                where
                                    ssa.mundane_id = $request[MundaneId]
                                group by ssa.date_year, ssa.date_week6) a on a.class_id = c.class_id
                        left join " . DB_PREFIX . "class_reconciliation cr on cr.class_id = c.class_id and cr.mundane_id = $request[MundaneId]
                    group by c.class_id
                ";
        */
        // Bonus credits (ork_bonus_credit, class.BonusCredit.php) are class credits
        // that are NOT attendance -- "here's a credit for filling in the survey".
        // They count toward levels and nowhere else, so this is the ONE query that
        // reads them: folded into `credits` (every level computation and the
        // player page read that figure) and also returned apart as BonusCredits.
        // `attendances` and `weeks` stay attendance-only. coalesce() keeps a class
        // with bonus credits but no sign-ins from summing to NULL.
        $sql = "select c.class_id, c.active, c.name as class_name, count(a.week) as weeks, sum(a.attendances) as attendances,
                        coalesce(sum(a.credits), 0) + coalesce(max(bc.bonus_credits), 0) as credits,
                        coalesce(max(bc.bonus_credits), 0) as bonus_credits,
                        cr.class_reconciliation_id, cr.reconciled
					from " . DB_PREFIX . "class c
						left join
							(select ssa.class_id, count(ssa.attendance_id) as attendances, sum(ssa.credits) as credits, ssa.date_week6 as week
								from
								(select min(killdupe.attendance_id) as attendance_id from " . DB_PREFIX . "attendance killdupe where killdupe.mundane_id = '" . mysql_real_escape_string($request['MundaneId']) . "' group by killdupe.date) kd
								left join " . DB_PREFIX . "attendance ssa on ssa.attendance_id = kd.attendance_id
								where
									ssa.mundane_id = '" . mysql_real_escape_string($request['MundaneId']) . "'
								group by ssa.class_id, ssa.date) a on a.class_id = c.class_id
						left join
							(select class_id, sum(credits) as bonus_credits
								from " . DB_PREFIX . "bonus_credit
								where mundane_id = '" . mysql_real_escape_string($request['MundaneId']) . "' and revoked_at is null
								group by class_id) bc on bc.class_id = c.class_id
						left join " . DB_PREFIX . "class_reconciliation cr on cr.class_id = c.class_id and cr.mundane_id = '" . mysql_real_escape_string($request['MundaneId']) . "'
                    where c.active = 1
					group by c.class_id
				";
        //echo $sql;
        $r = $this->db->query($sql);
        $response = array();
        $response['Classes'] = array();
        if ($r === false) {
            $response['Status'] = InvalidParameter();
        } elseif ($r->size() > 0) {
            while ($r->next()) {
                $response['Classes'][$r->class_id] = array(
                        'ClassReconciliationId' => $r->class_reconciliation_id,
                        'Reconciled' => $r->reconciled,
                        'ClassId' => $r->class_id,
                        'ClassName' => $r->class_name,
                        'Weeks' => $r->weeks,
                        'Attendances' => $r->attendances,
                        'Credits' => $r->credits,
                        // A DECIMAL column comes back as a string; Credits is a double. Keep the pair the same type for API clients.
                        'BonusCredits' => (float) $r->bonus_credits
                    );
            }
            $response['Status'] = Success();
        } else {
            $response['Status'] = Success();
        }
        return Ork3::$Lib->ghettocache->cache('Player.GetPlayerClasses', $ck, $response);
    }

    public function unique_username($username, $calls = 0)
    {
        if ($calls == 0) {
            return false;
        }
        $srcname = $username;
        $found = false;
        while (!$found && $calls > 0) {
            $this->mundane->clear();
            $this->mundane->username = $username;
            if ($this->mundane->find()) {
                $username = $srcname . '-' . substr(md5(microtime()), 0, 5);
            } else {
                $found = true;
            }
            $calls--;
        }
        return $username;
    }

    public function CreatePlayer($request)
    {
        if (strlen($request['UserName']) < 4) {
            return InvalidParameter('UserNames must be at least 4 characters long.');
        }

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.create', 'park', $request['ParkId'], AUTH_CREATE)) {
            $park = new yapo($this->db, DB_PREFIX . 'park');
            $park->clear();
            $park->park_id = $request['ParkId'];
            if ($park->find()) {
                $username = $this->unique_username(trim($request['UserName']), 4);
                if ($username === false) {
                    return InvalidParameter('No UserName could be generated for this player.  Please try again.');
                }
                $request['UserName'] = $username;
                $this->mundane->clear();
                $this->mundane->given_name = $request['GivenName'];
                $this->mundane->surname = $request['Surname'];
                $this->mundane->other_name = $request['OtherName'];
                $this->mundane->username = trim($request['UserName']);
                $this->mundane->persona = trim($request['Persona']);
                $this->mundane->email = $request['Email'];
                $this->mundane->park_id = $request['ParkId'];
                $this->mundane->kingdom_id = $park->kingdom_id;
                $this->mundane->modified = date('Y-m-d H:i:s', time());
                $this->mundane->restricted = $request['Restricted'] ? 1 : 0;
                $this->mundane->waivered = $request['Waivered'] ? 1 : 0;
                $this->mundane->has_image = $request['HasImage'] ? 1 : 0;
                if (!empty($request['PronounId'])) {
                    $this->mundane->pronoun_id     = (int)$request['PronounId'];
                }
                if (!empty($request['PronounCustom'])) {
                    $this->mundane->pronoun_custom = $request['PronounCustom'];
                }
                $this->mundane->penalty_box = 0;
                $this->mundane->active = $request['IsActive'];
                $this->mundane->password_expires = date("Y-m-d H:i:s", time() + 60 * 60 * 24 * 365);
                $this->mundane->password_salt = md5(rand().microtime());
                $this->mundane->park_member_since = date('Y-m-d');
                $this->mundane->token                = md5(uniqid(rand(), true));
                $this->mundane->xtoken               = md5(uniqid(rand(), true));
                $this->mundane->waiver_ext           = '';
                $this->mundane->reeve_qualified_until = '0000-00-00';
                $this->mundane->save();
                $new_mundane_id = (int)$this->mundane->mundane_id;

                // Paired design-preferences row (one per mundane, all schema defaults at creation).
                $design = new yapo($this->db, DB_PREFIX . 'mundane_design');
                $design->clear();
                $design->mundane_id = $new_mundane_id;
                $design->save();

                // Only create a credential when the officer actually supplied a password.
                // Login hashes salt + USERNAME + password with this same expression, so an
                // empty password would store the hash of salt + USERNAME and the account
                // would authenticate with a blank password box. Self-registration refuses
                // anything under 8 characters; officer-created accounts hold that same line
                // by storing no credential at all. An account with no key row is intentional
                // and simply cannot log in — the officer is expected to send the player a
                // self-registration link so the player sets their own password.
                if (strlen(trim((string)($request['Password'] ?? '')))) {
                    Authorization::SaltPassword($this->mundane->password_salt, strtoupper(trim($this->mundane->username)) . trim($request['Password']), $this->mundane->password_expires);
                }

                if ($request['Waivered'] && strlen($request['Waiver']) > 0 && strlen($request['Waiver']) < 465000 && Common::supported_mime_types($request['WaiverMimeType']) && !Common::is_pdf_mime_type($request['WaiverMimeType'])) {
                    $waiver = @imagecreatefromstring(base64_decode($request['Waiver']));
                    if ($waiver !== false) {
                        $base = DIR_WAIVERS . sprintf("%06d", $this->mundane->mundane_id);
                        $use_png = Common::gd_has_transparency($waiver);

                        if (file_exists($base . '.jpg')) {
                            unlink($base . '.jpg');
                        }
                        if (file_exists($base . '.png')) {
                            unlink($base . '.png');
                        }

                        if ($use_png) {
                            imagealphablending($waiver, false);
                            imagesavealpha($waiver, true);
                            imagepng($waiver, $base . '.png');
                            $this->mundane->waiver_ext = 'png';
                        } else {
                            imagejpeg($waiver, $base . '.jpg');
                            $this->mundane->waiver_ext = 'jpg';
                        }
                        $this->mundane->waivered = 1;
                    } else {
                        $this->mundane->waivered = 0;
                    }
                } elseif ($request['Waivered'] && strlen($request['Waiver']) > 0 && strlen($request['Waiver']) < 465000 && Common::is_pdf_mime_type($request['WaiverMimeType'])) {
                    $waiver = @base64_decode($request['Waiver']);
                    if ($waiver !== false) {
                        file_put_contents(DIR_WAIVERS.(sprintf("%06d", $this->mundane->mundane_id)).'.pdf', $waiver, LOCK_EX);
                        $this->mundane->waivered = 1;
                        $this->mundane->waiver_ext = 'pdf';
                    }
                }
                if ($request['HasImage'] && strlen($request['Image']) > 0 && strlen($request['Image']) < 1365334 && Common::supported_mime_types($request['ImageMimeType']) && !Common::is_pdf_mime_type($request['ImageMimeType'])) {
                    $playerimage = @imagecreatefromstring(base64_decode($request['Image']));
                    if ($playerimage !== false) {
                        $base = DIR_PLAYER_IMAGE . sprintf("%06d", $this->mundane->mundane_id);
                        $use_png = Common::gd_has_transparency($playerimage);

                        if (file_exists($base . '.jpg')) {
                            unlink($base . '.jpg');
                        }
                        if (file_exists($base . '.png')) {
                            unlink($base . '.png');
                        }

                        if ($use_png) {
                            imagealphablending($playerimage, false);
                            imagesavealpha($playerimage, true);
                            imagepng($playerimage, $base . '.png');
                        } else {
                            imagejpeg($playerimage, $base . '.jpg');
                        }
                        $this->mundane->has_image = 1;
                    } else {
                        $this->mundane->has_image = 0;
                    }
                } else {
                    $this->mundane->has_image = 0;
                }
                $this->mundane->save();
                if (strlen($request['Heraldry'])) {
                    $request['MundaneId'] = $new_mundane_id;
                    Ork3::$Lib->heraldry->SetPlayerHeraldry($request);
                }

                // Audit: record who created which player. Captures officer/admin
                // signup-fuzz attempts that previously had no audit trail.
                $post_player = $this->GetPlayer(['MundaneId' => $new_mundane_id]);
                $_audit_req = $request;
                $_audit_req['PasswordChanged'] = trimlen($request['Password'] ?? '') > 0 ? 1 : 0;
                unset($_audit_req['Password']);
                list($_audit_req, , $_audit_post) =
                    $this->audit_redact_profile($_audit_req, [], $post_player['Player'] ?? []);
                $_audit_req['AdminEdit']   = Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_EDIT) ? 1 : 0;
                // Same key as the create gate above, so a role-only creator is recorded truthfully.
                $_audit_req['OfficerEdit'] = (!$_audit_req['AdminEdit'] && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.create', 'park', $request['ParkId'], AUTH_CREATE)) ? 1 : 0;
                Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $_audit_req, 'Player', $new_mundane_id, null, $_audit_post);

                return Success($new_mundane_id);
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function CreateSelfRegLink($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if (!valid_id($mundane_id)) {
            return NoAuthorization();
        }
        // A self-registration link is a delegated CreatePlayer: whoever redeems it lands
        // in this park's roster. Gate it on the same permission rather than on a bare
        // park authority row.
        if (!Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.create', 'park', $request['ParkId'], AUTH_CREATE)) {
            return NoAuthorization();
        }

        // A13: Reuse unexpired unused token for same park
        global $DB;
        $DB->Clear();
        $park_id = (int)$request['ParkId'];
        $existing = $DB->DataSet("SELECT token, expires_at FROM " . DB_PREFIX . "selfreg_link WHERE park_id = {$park_id} AND used_by IS NULL AND expires_at > NOW() ORDER BY created_at DESC LIMIT 1");
        if ($existing && $existing->Next()) {
            $seconds_remaining = max(0, strtotime($existing->expires_at) - time());
            return Success([
                'token'             => $existing->token,
                'expires_at'        => $existing->expires_at,
                'seconds_remaining' => $seconds_remaining,
            ]);
        }

        $token      = bin2hex(random_bytes(24));
        $expires_at = date('Y-m-d H:i:s', time() + 15 * 60);

        $this->selfreg_link->clear();
        $this->selfreg_link->token      = $token;
        $this->selfreg_link->park_id    = $park_id;
        $this->selfreg_link->created_by = $mundane_id;
        $this->selfreg_link->created_at = date('Y-m-d H:i:s');
        $this->selfreg_link->expires_at = $expires_at;
        $this->selfreg_link->save();

        // A12: Verify selfreg_id after save
        if (!$this->selfreg_link->selfreg_id) {
            return InvalidParameter('Could not create self-registration link.');
        }

        return Success([
            'token'             => $token,
            'expires_at'        => $expires_at,
            'seconds_remaining' => 15 * 60,
        ]);
    }

    public function ValidateSelfRegLink($request)
    {
        $token = preg_replace('/[^a-f0-9]/', '', (string)($request['SelfRegToken'] ?? ''));
        if (strlen($token) !== 48) {
            return InvalidParameter('Invalid registration link.');
        }

        $this->selfreg_link->clear();
        $this->selfreg_link->token = $token;
        if (!$this->selfreg_link->find()) {
            return InvalidParameter('Link not found.');
        }

        // Compare the value directly. The previous form led with
        // !empty($this->selfreg_link->used_by), and empty() on a yapo field goes
        // through __isset() -- which yapo did not implement -- so it was always
        // true and the guard never fired once. A consumed link kept serving the
        // live registration form with a running countdown; SelfRegister() re-reads
        // FOR UPDATE and rejects the reuse, so there was no data impact, but a
        // player could fill in the whole form before being told the code was dead.
        if ((int)$this->selfreg_link->used_by > 0) {
            return InvalidParameter('This registration link has already been used.');
        }

        if (strtotime($this->selfreg_link->expires_at) <= time()) {
            return InvalidParameter('This registration link has expired.');
        }

        return Success([
            'selfreg_id' => (int)$this->selfreg_link->selfreg_id,
            'park_id'    => (int)$this->selfreg_link->park_id,
            'expires_at' => $this->selfreg_link->expires_at,
        ]);
    }

    public function SelfRegister($request)
    {
        // A8: Transactional locking — do NOT delegate to ValidateSelfRegLink
        $token = preg_replace('/[^a-f0-9]/', '', (string)($request['SelfRegToken'] ?? ''));

        // B10: Build a sanitized audit payload (no password, capture IP and
        // the token + email actually attempted) used by both success and
        // failure paths below. selfreg is a public, unauthenticated surface
        // so every attempt — good or bad — should leave a trail.
        $_selfreg_audit = [
            'SelfRegToken' => $token,
            'Email'        => trim($request['Email'] ?? ''),
            'Persona'      => trim($request['Persona'] ?? ''),
            'UserName'     => trim($request['UserName'] ?? ''),
            'RemoteAddr'   => $_SERVER['REMOTE_ADDR'] ?? '',
        ];
        $_selfreg_fail = function ($reason) use ($_selfreg_audit) {
            $payload = $_selfreg_audit;
            $payload['Result'] = 'failure';
            $payload['Reason'] = $reason;
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::SelfRegister", $payload, 'Player', 0, null);
            return InvalidParameter($reason);
        };

        if (strlen($token) !== 48) {
            return $_selfreg_fail('Invalid registration link.');
        }

        if (strlen(trim($request['Persona'] ?? '')) < 1) {
            return $_selfreg_fail('Persona is required.');
        }
        if (strlen(trim($request['Email'] ?? '')) < 1) {
            return $_selfreg_fail('Email is required.');
        }
        if (!filter_var(trim($request['Email']), FILTER_VALIDATE_EMAIL)) {
            return $_selfreg_fail('Please enter a valid email address.');
        }
        if (strlen(trim($request['UserName'] ?? '')) < 4) {
            return $_selfreg_fail('Username must be at least 4 characters.');
        }
        // Defense in depth: controller.SelfReg.php also enforces this; service layer
        // enforces it again so direct orkservice POSTs cannot bypass the minimum.
        if (strlen($request['Password'] ?? '') < 8) {
            return $_selfreg_fail('Password must be at least 8 characters.');
        }

        global $DB;

        // A8: START TRANSACTION with FOR UPDATE locking
        $DB->Clear();
        $DB->Execute('START TRANSACTION');

        $DB->Clear();
        $DB->token = $token;
        $row = $DB->DataSet("SELECT selfreg_id, park_id, used_by, expires_at FROM " . DB_PREFIX . "selfreg_link WHERE token = :token FOR UPDATE");
        if (!$row || !$row->Next()) {
            $DB->Clear();
            $DB->Execute('ROLLBACK');
            return $_selfreg_fail('Link not found.');
        }

        $selfreg_id = (int)$row->selfreg_id;
        $park_id    = (int)$row->park_id;

        // A11: Loose NULL check
        if (!empty($row->used_by) && (int)$row->used_by > 0) {
            $DB->Clear();
            $DB->Execute('ROLLBACK');
            return $_selfreg_fail('This registration link has already been used.');
        }
        if (strtotime($row->expires_at) <= time()) {
            $DB->Clear();
            $DB->Execute('ROLLBACK');
            return $_selfreg_fail('This registration link has expired.');
        }

        // A14: Duplicate email check
        $email = trim($request['Email']);
        $DB->Clear();
        $DB->email = $email;
        $emailCheck = $DB->DataSet("SELECT mundane_id, persona FROM " . DB_PREFIX . "mundane WHERE email = :email LIMIT 1");
        if ($emailCheck && $emailCheck->Next()) {
            $DB->Clear();
            $DB->Execute('ROLLBACK');
            return $_selfreg_fail('An account with this email already exists. Please sign in instead, or use a different email address.');
        }

        // Look up park for kingdom_id
        $park = new yapo($this->db, DB_PREFIX . 'park');
        $park->clear();
        $park->park_id = $park_id;
        if (!$park->find()) {
            $DB->Clear();
            $DB->Execute('ROLLBACK');
            return $_selfreg_fail('Park not found.');
        }
        $kingdom_id = (int)$park->kingdom_id;
        $park_name  = $park->name;

        // Username uniqueness
        $username = $this->unique_username(trim($request['UserName']), 4);
        if ($username === false) {
            $DB->Clear();
            $DB->Execute('ROLLBACK');
            return $_selfreg_fail('No username could be generated. Please try again.');
        }

        // Create mundane record (mirrors CreatePlayer lines 536-560)
        $this->mundane->clear();
        $this->mundane->given_name        = trim($request['GivenName'] ?? '');
        $this->mundane->surname           = trim($request['Surname'] ?? '');
        $this->mundane->other_name        = '';
        $this->mundane->username          = $username;
        $this->mundane->persona           = trim($request['Persona']);
        $this->mundane->email             = $email;
        $this->mundane->park_id           = $park_id;
        $this->mundane->kingdom_id        = $kingdom_id;
        $this->mundane->modified          = date('Y-m-d H:i:s', time());
        $this->mundane->restricted        = 0;
        $this->mundane->waivered          = 0;
        $this->mundane->has_image         = 0;
        $this->mundane->penalty_box       = 0;
        $this->mundane->active            = 1;
        $this->mundane->password_expires  = date('Y-m-d H:i:s', time() + 60 * 60 * 24 * 365);
        $this->mundane->password_salt     = md5(rand() . microtime());
        $this->mundane->park_member_since = date('Y-m-d');
        $this->mundane->token             = md5(uniqid(rand(), true));
        $this->mundane->xtoken            = md5(uniqid(rand(), true));
        $this->mundane->waiver_ext        = '';
        $this->mundane->reeve_qualified_until = '0000-00-00';
        $this->mundane->save();

        $new_mundane_id = (int)$this->mundane->mundane_id;
        if (!$new_mundane_id) {
            $DB->Clear();
            $DB->Execute('ROLLBACK');
            return $_selfreg_fail('Could not create account. Please try again.');
        }

        // Hash password
        Authorization::SaltPassword($this->mundane->password_salt, strtoupper($username) . trim($request['Password']), $this->mundane->password_expires);

        // Mark token as used (A8: with AND used_by IS NULL for safety)
        $now = date('Y-m-d H:i:s');
        $DB->Clear();
        $DB->Execute("UPDATE " . DB_PREFIX . "selfreg_link SET used_by = {$new_mundane_id}, used_at = '{$now}' WHERE selfreg_id = {$selfreg_id} AND used_by IS NULL");

        // Add Color attendance credit for date of registration
        $today = date('Y-m-d');
        $DB->Clear();
        // Self-registration on first-ever signup: the new player gets one
        // attendance credit (Peasant class) as a welcome. entry_method tags
        // the row so reports don't confusingly render "Augustus entered
        // Augustus's first credit" — instead they show "Self-registration".
        $DB->Execute("INSERT INTO " . DB_PREFIX . "attendance (mundane_id, class_id, date, date_year, date_month, date_week3, date_week6, park_id, kingdom_id, event_id, event_calendardetail_id, credits, persona, flavor, note, by_whom_id, entered_at, entry_method) VALUES (" . $new_mundane_id . ", 6, '" . $today . "', YEAR('" . $today . "'), MONTH('" . $today . "'), WEEK('" . $today . "', 3), WEEK('" . $today . "', 6), " . $park_id . ", " . $kingdom_id . ", 0, 0, 1.00, '" . addslashes(trim($request['Persona'])) . "', '', 'Self-registration', " . $new_mundane_id . ", '" . $now . "', 'self_reg')");

        // COMMIT transaction
        $DB->Clear();
        $DB->Execute('COMMIT');

        // Auto-login: create a device session (ork_session; capped at Authorization::MAX_SESSIONS_PER_USER)
        $this->mundane->token = Ork3::$Lib->authorization->CreateSession($new_mundane_id); // vestigial pointer + session row
        $this->mundane->token_expires = date('Y-m-d H:i:s', time() + LOGIN_TIMEOUT);
        $this->mundane->save();

        // A9: Look up kingdom name for session context
        $kingdom_name = '';
        $DB->Clear();
        $knRow = $DB->DataSet("SELECT name FROM " . DB_PREFIX . "kingdom WHERE kingdom_id = {$kingdom_id} LIMIT 1");
        if ($knRow && $knRow->Next()) {
            $kingdom_name = $knRow->name;
        }

        // B10: success audit — capture token, IP, and resulting mundane_id.
        $_selfreg_success = $_selfreg_audit;
        $_selfreg_success['Result']    = 'success';
        $_selfreg_success['ParkId']    = $park_id;
        $_selfreg_success['KingdomId'] = $kingdom_id;
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::SelfRegister", $_selfreg_success, 'Player', $new_mundane_id, null);

        return Success([
            'mundane_id'   => $new_mundane_id,
            'token'        => $this->mundane->token,
            'username'     => $this->mundane->username,
            'park_id'      => $park_id,
            'park_name'    => $park_name,
            'kingdom_id'   => $kingdom_id,
            'kingdom_name' => $kingdom_name,
        ]);
    }


    /** @return list<int> the ids that are not Legends */
    public function without_legends($ids)
    {
        return array_values(array_filter($ids, function ($id) {
            return !Legend::isLegend((int)$id);
        }));
    }

    public function hydrated_players($ids)
    {
        $sql = "select k.name as kingdom, k.kingdom_id, p.name as park, p.park_id, m.mundane_id, m.persona 
              from " . DB_PREFIX . "mundane m
                left join " . DB_PREFIX . "park p on m.park_id = p.park_id
                left join " . DB_PREFIX . "kingdom k on m.kingdom_id = k.kingdom_id
              where m.mundane_id in (" . implode(",", $ids) . ")";

        $r = $this->db->query($sql);

        $response = array();
        if ($r !== false && $r->size() > 0) {
            $response = array();
            while ($r->next()) {
                $response[$r->mundane_id] = array(
                    'KingdomId' => $r->kingdom_id,
                    'Kingdom' => $r->kingdom,
                    'ParkId' => $r->park_id,
                    'Park' => $r->park,
                    'MundaneId' => $r->mundane_id,
                    'Persona' => $r->persona,
                    'id' => $r->mundane_id
                );
            }
        }
        return $response;
    }

    public function player_info($id)
    {
        if (strlen($id) == 32) {
            $id = Ork3::$Lib->authorization->IsAuthorized($id);
        }
        $this->mundane->clear();
        $this->mundane->mundane_id = $id;
        if (!$this->mundane->find()) {
            return false;
        } else {
            return array(
                'id' => $this->mundane->mundane_id, 'park_id' => $this->mundane->park_id, 'kingdom_id' => $this->mundane->kingdom_id,
                'MundaneId' => $this->mundane->mundane_id, 'ParkId' => $this->mundane->park_id, 'KingdomId' => $this->mundane->kingdom_id,
                'Surname' => $this->mundane->surname, 'GivenName' => $this->mundane->given_name, 'PasswordExpires' => $this->mundane->password_expires,
        'Persona' => $this->mundane->persona
                );
        }
    }

    // Bust caches affected by a change to this player's recommendation data:
    //   - Report.PlayerAwardRecommendations under the three scopes (player,
    //     kingdom, park) that could hold this player's row.
    //   - Report.PlayerAwardRecommendationsCount (the profile tab badge), which is
    //     keyed on the ROLLED-UP kingdom id list, so it is busted per kingdom in the
    //     rollup rather than by the recipient's own kingdom id alone.
    //   - Player.GetPlayerProfileDetails — recommendation/second changes
    //     show up on the player's awards tab and the 60s cache there
    //     needs invalidating.
    // Every recommendation cache namespace must be busted from here; adding one
    // without wiring it in is how the app and the DB drift apart for a whole TTL.
    // Pass kingdom_id/park_id when the caller already knows them (e.g.
    // merge/delete after the row is gone); otherwise we look them up.
    private function bust_player_award_recs_cache($mundane_id, $kingdom_id = null, $park_id = null)
    {
        if (!valid_id($mundane_id)) {
            return;
        }
        if ($kingdom_id === null || $park_id === null) {
            $info = $this->player_info($mundane_id);
            if (!$info) {
                return;
            }
            if ($kingdom_id === null) {
                $kingdom_id = (int)($info['KingdomId'] ?? 0);
            }
            if ($park_id    === null) {
                $park_id    = (int)($info['ParkId']    ?? 0);
            }
        }
        $kid = (int)$kingdom_id;
        $pid = (int)$park_id;
        $mid = (int)$mundane_id;
        // Keys MUST be composed by Report::RecommendationsCacheKey() — the same
        // builder the read/write side uses. GhettoCache keys are positional value
        // joins, so a locally rebuilt array silently drifts and every bust here
        // becomes a no-op.
        // Scope triples [KingdomId, ParkId, PlayerId]; each is turned into its cache
        // keys below.
        $scopes = [[0, 0, $mid]];
        if ($kid > 0) {
            // Both list namespaces scope through Kingdom::GetStatsKingdomIds(), so a
            // parent kingdom that folds this principality into its statistics caches
            // this player's recs under the PARENT's id. Bust the same id set the badge
            // does, or the badge count updates and the list it labels does not.
            foreach ($this->recCountBadgeKingdomIds($kid) as $listKid) {
                $scopes[] = [(int)$listKid, 0, 0];
            }
        }
        if ($pid > 0) {
            $scopes[] = [0, $pid, 0];
        }
        foreach ($scopes as [$scopeKid, $scopePid, $scopeMid]) {
            // Report.PlayerAwardRecommendations keys on the scope PLUS IncludeDismissed
            // and the version tokens; ghettocache->key() is a positional implode, so a
            // bust that omits any tail field deletes nothing at all. The helper is the
            // read side's own key builder, so the two cannot drift.
            foreach ([false, true] as $incl) {
                Ork3::$Lib->ghettocache->bust(
                    'Report.PlayerAwardRecommendations',
                    Report::RecommendationsCacheKey($scopeKid, $scopePid, $scopeMid, $incl)
                );
            }
        }
        // Profile tab badge. Its key is the ROLLED-UP kingdom id list, so bust it for
        // the player's own kingdom and for a parent kingdom that folds this one into
        // its statistics — RecommendedBy 0 is the badge every viewer sees.
        if ($kid > 0) {
            foreach ($this->recCountBadgeKingdomIds($kid) as $badgeKid) {
                $kidList = implode(',', array_map('intval', Ork3::$Lib->kingdom->GetStatsKingdomIds($badgeKid)));
                Ork3::$Lib->ghettocache->bust(
                    'Report.PlayerAwardRecommendationsCount',
                    Ork3::$Lib->ghettocache->key([
                        'KingdomIds'    => $kidList,
                        'RecommendedBy' => 0,
                        'V'             => Report::REC_CACHE_VERSION,
                    ])
                );
            }
        }
        $this->bustPlayerProfileCaches($mid);
    }

    // The kingdom itself plus its parent, when it is a principality — the two ids whose
    // rolled-up badge count can include this player's recommendations.
    private function recCountBadgeKingdomIds($kingdom_id)
    {
        $ids = [(int)$kingdom_id];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int)$kingdom_id
        );
        if ($rs && $rs->Next() && (int)$rs->parent_kingdom_id > 0) {
            $ids[] = (int)$rs->parent_kingdom_id;
        }
        return $ids;
    }

    /**
     * Merge step: the survivor takes over the merged-away player's RBAC roles and officer
     * history, as they take over the seats themselves. Where both hold the same role in
     * the same scope, the later expiry wins.
     */
    private function _mergeOfficerGrants(int $from, int $to): void
    {
        $ur = DB_PREFIX . 'user_role';
        foreach ([
            "UPDATE {$ur} d JOIN {$ur} s
                ON s.mundane_id = {$from} AND s.role_id = d.role_id AND s.kingdom_id = d.kingdom_id AND s.park_id = d.park_id
               AND s.event_id = d.event_id AND s.unit_id = d.unit_id AND s.source = d.source
               SET d.expires_at = IF(d.expires_at IS NULL OR s.expires_at IS NULL, NULL, GREATEST(d.expires_at, s.expires_at))
             WHERE d.mundane_id = {$to}",
            "UPDATE IGNORE {$ur} SET mundane_id = {$to} WHERE mundane_id = {$from}",
            "DELETE FROM {$ur} WHERE mundane_id = {$from}",
            'UPDATE ' . DB_PREFIX . "officer_history SET mundane_id = {$to} WHERE mundane_id = {$from}",
        ] as $sql) {
            $this->db->Clear();
            if (!$this->db->ExecuteChecked($sql)) {
                logtrace('MergePlayer: officer grants step failed', ['from' => $from, 'to' => $to, 'sql' => $sql]);
            }
        }
        Ork3::$Lib->rbacservice->InvalidateUserCache($to);
        $this->db->Clear();
    }

    public function MergePlayer($request)
    {

        if ((($fromMundane = $this->player_info($request['FromMundaneId'])) === false)
                || (($toMundane = $this->player_info($request['ToMundaneId'])) === false)
                || $request['FromMundaneId'] == $request['ToMundaneId']) {
            return InvalidParameter();
        }

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        // A Legend can't be lost in a merge: refuse before anything changes.
        // Two Legends merge only for someone who may manage both records.
        $_fromLegend = Legend::isLegend((int)$fromMundane['id']);
        $_toLegend   = Legend::isLegend((int)$toMundane['id']);
        if ($_fromLegend !== $_toLegend) {
            return NoAuthorization(Legend::REFUSED);
        }
        if ($_fromLegend && !(Legend::mayManage((int)$mundane_id, (int)$fromMundane['id'])
                && Legend::mayManage((int)$mundane_id, (int)$toMundane['id']))) {
            return NoAuthorization(Legend::REFUSED);
        }

        // Authority scales with how far the merge reaches: across kingdoms it is an
        // installation-level act (global.player.merge). The two narrower arms stay on the
        // legacy kingdom/park authority rows on purpose: a merge deletes the source record
        // with its awards and attendance, so it must NOT be delegable by 'player.edit',
        // the routine data-entry key that draws the Edit button. Putting these arms on
        // RBAC needs a dedicated player.merge key, which does not exist yet.
        if (
            (($toMundane['KingdomId'] != $fromMundane['KingdomId'])
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'global.player.merge', 'global', 0, AUTH_EDIT))
            || (($toMundane['ParkId'] != $fromMundane['ParkId'] && $toMundane['KingdomId'] == $fromMundane['KingdomId'])
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $toMundane['KingdomId'], AUTH_EDIT))
            || (($toMundane['ParkId'] == $fromMundane['ParkId'])
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $toMundane['ParkId'], AUTH_EDIT))) {

            $from_player = $this->GetPlayer(array('MundaneId' => $request['FromMundaneId']));
            $to_player = $this->GetPlayer(array('MundaneId' => $request['ToMundaneId']));

            if ($from_player['Status']['Status'] != 0 || $to_player['Status']['Status'] != 0) {
                return InvalidParameter("One of the players could not be found.");
            }

            // The survivor takes over every office, role and grant of the merged player,
            // so that may not be more than this person could hand out themselves.
            if (!Legend::isOrkAdmin((int)$mundane_id) && Legend::holdsRoleBeyond((int)$mundane_id, (int)$fromMundane['id'], AUTH_CREATE)) {
                return NoAuthorization(null, 'The player being merged away holds an office or access that you cannot give out. Ask someone who can to do the merge, or have it removed first.');
            }

            // Both snapshots are taken before the merge (the source row is about to
            // be deleted), but they are recorded as one prior_state -- filing the
            // destination's PRE-merge state under post_state, as this used to,
            // described a state that never existed after the operation. The real
            // post_state is written after the merge completes, below.
            $_merge_prior = [
                'from' => $from_player['Player'],
                'to'   => $to_player['Player'],
            ];

            // Memories and audit rows follow the survivor. Done first, and checked: if
            // one write fails, stop before anything else changes or the source row goes.
            $_lf = (int)$fromMundane['id'];
            $_lt = (int)$toMundane['id'];
            // Not only for a Legend: a player whose status was undone still has hidden memories
            // and log rows, and the source row is about to go. The survivor keeps its own year.
            // Re-homed log rows are wrapped as an object so Legend::undo, which reads only
            // list-shaped convert rows, never takes the source's snapshot.
            $_rehome = [
                // Memories the merged-away player wrote on any wall now credit the survivor.
                'UPDATE ' . DB_PREFIX . 'legend_memory SET author_id = ' . $_lt . ' WHERE author_id = ' . $_lf,
                'UPDATE ' . DB_PREFIX . 'legend_memory SET mundane_id = ' . $_lt . ' WHERE mundane_id = ' . $_lf,
                'UPDATE ' . DB_PREFIX . 'legend_log SET mundane_id = ' . $_lt . ", cleared_json = CONCAT('{\"mergedFrom\":" . $_lf . ",\"cleared\":', cleared_json, '}') WHERE mundane_id = " . $_lf,
            ];
            foreach ($_rehome as $_q) {
                $this->db->Clear();
                if (!$this->db->ExecuteChecked($_q)) {
                    return ProcessingError('The merge was stopped before the player was removed: memories could not be moved.');
                }
            }

            $sql = "DELETE FROM
						" . DB_PREFIX . "attendance
					WHERE
						mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'
						AND date in (SELECT date FROM
									(select distinct date from " . DB_PREFIX . "attendance
										WHERE
											mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "') as d)";
            $this->db->query($sql);
            $sql = "update " . DB_PREFIX ."attendance set mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' where mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "update " . DB_PREFIX ."authorization set mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' where mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "update " . DB_PREFIX ."event set mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' where mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "delete from " . DB_PREFIX ."mundane where mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "update " . DB_PREFIX ."officer set mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' where mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $this->_mergeOfficerGrants((int)$fromMundane['id'], (int)$toMundane['id']);
            $sql = "update " . DB_PREFIX ."awards set mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' where mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "update " . DB_PREFIX ."awards set given_by_id = '" . mysql_real_escape_string($toMundane['id']) . "' where given_by_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "update " . DB_PREFIX ."split set src_mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' where src_mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "update " . DB_PREFIX ."transaction set recorded_by = '" . mysql_real_escape_string($toMundane['id']) . "' where recorded_by = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "update " . DB_PREFIX ."unit set owner_id = '" . mysql_real_escape_string($toMundane['id']) . "' where owner_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "update " . DB_PREFIX ."unit_mundane set mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' where mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "update " . DB_PREFIX ."mundane_note set mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' where mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "DELETE FROM " . DB_PREFIX . "event_rsvp
					WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'
					AND event_calendardetail_id IN (
						SELECT event_calendardetail_id FROM (
							SELECT event_calendardetail_id FROM " . DB_PREFIX . "event_rsvp
							WHERE mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "'
						) AS existing
					)";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "event_rsvp SET mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            // class_reconciliation: unique key on (class_id, mundane_id). Where both players
            // have a row for a class, SUM the reconciled credits into the destination row
            // (dropping the source's would lose credits), then move the remaining rows.
            $_rc_from = (int)$fromMundane['id'];
            $_rc_to   = (int)$toMundane['id'];
            $this->db->Clear();
            $_rc_rs = $this->db->DataSet("SELECT class_id, reconciled FROM " . DB_PREFIX . "class_reconciliation WHERE mundane_id = $_rc_from");
            $_rc_rows = [];
            if ($_rc_rs) {
                while ($_rc_rs->Next()) {
                    $_rc_rows[] = ['class_id' => (int)$_rc_rs->class_id, 'reconciled' => (int)$_rc_rs->reconciled];
                }
            }
            $_merge_prior['source_class_reconciliation'] = $_rc_rows;
            $this->db->Clear();
            $sql = "UPDATE " . DB_PREFIX . "class_reconciliation d
					JOIN " . DB_PREFIX . "class_reconciliation s ON s.class_id = d.class_id AND s.mundane_id = $_rc_from
					SET d.reconciled = d.reconciled + s.reconciled
					WHERE d.mundane_id = $_rc_to";
            $this->db->query($sql);
            $sql = "DELETE s FROM " . DB_PREFIX . "class_reconciliation s
					JOIN " . DB_PREFIX . "class_reconciliation d ON d.class_id = s.class_id AND d.mundane_id = $_rc_to
					WHERE s.mundane_id = $_rc_from";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "class_reconciliation SET mundane_id = $_rc_to WHERE mundane_id = $_rc_from";
            $this->db->query($sql);
            // whats_new_seen: unique key on (mundane_id, version) — deduplicate first
            $sql = "DELETE FROM " . DB_PREFIX . "whats_new_seen
					WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'
					AND version IN (
						SELECT version FROM (
							SELECT version FROM " . DB_PREFIX . "whats_new_seen
							WHERE mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "'
						) AS existing
					)";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "whats_new_seen SET mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            // Simple transfers
            $sql = "UPDATE " . DB_PREFIX . "recommendations SET mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "recommendations SET recommended_by_id = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE recommended_by_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            // recommendation_seconds: unique key on (recommendations_id, supporter_mundane_id) — soft-delete from-rows that would collide before remapping.
            $sql = "UPDATE " . DB_PREFIX . "recommendation_seconds fr
				JOIN " . DB_PREFIX . "recommendation_seconds toR
					ON toR.recommendations_id = fr.recommendations_id
					AND toR.supporter_mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "'
				SET fr.deleted_at = NOW(), fr.deleted_by = '" . mysql_real_escape_string($toMundane['id']) . "'
				WHERE fr.supporter_mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "' AND fr.deleted_at IS NULL";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "recommendation_seconds SET supporter_mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE supporter_mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "' AND deleted_at IS NULL";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "dues SET mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "bracket_officiant SET mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "participant_mundane SET mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "game SET mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "application SET mundane_id = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            // idp_auth: delete FROM player's IDP link — TO player keeps their login
            $sql = "DELETE FROM " . DB_PREFIX . "idp_auth WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            // mundane_design: TO player keeps its own design; drop the FROM player's orphaned row.
            $sql = "DELETE FROM " . DB_PREFIX . "mundane_design WHERE mundane_id = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            // selfreg_link: both mundane references were left pointing at the row we
            // just deleted, so a consumed self-registration link and the officer
            // credit for issuing it both dangled after a merge.
            $sql = "UPDATE " . DB_PREFIX . "selfreg_link SET used_by = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE used_by = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            $sql = "UPDATE " . DB_PREFIX . "selfreg_link SET created_by = '" . mysql_real_escape_string($toMundane['id']) . "' WHERE created_by = '" . mysql_real_escape_string($fromMundane['id']) . "'";
            $this->db->query($sql);
            // Bust the merged-into player's class cache; the source row is gone.
            $_ck = Ork3::$Lib->ghettocache->key(['MundaneId' => (int)$toMundane['id']]);
            Ork3::$Lib->ghettocache->bust('Player.GetPlayerClasses', $_ck);
            // Recommendations were re-pointed to the destination — bust both
            // players' Report.PlayerAwardRecommendations cache scopes.
            $this->bust_player_award_recs_cache((int)$fromMundane['id'], (int)$fromMundane['kingdom_id'], (int)$fromMundane['park_id']);
            $this->bust_player_award_recs_cache((int)$toMundane['id'], (int)$toMundane['kingdom_id'], (int)$toMundane['park_id']);

            $_merged = $this->GetPlayer(array('MundaneId' => $request['ToMundaneId']));
            Ork3::$Lib->dangeraudit->audit(
                __CLASS__ . "::" . __FUNCTION__,
                $request,
                'Player',
                $request['FromMundaneId'],
                $_merge_prior,
                ($_merged['Status']['Status'] == 0) ? $_merged['Player'] : null
            );
            return Success();
        } else {
            return NoAuthorization();
        }

    }

    public function MovePlayer($request)
    {

        $player = $this->GetPlayer(array('MundaneId' => $request['MundaneId']));

        $this->mundane->clear();
        $this->mundane->mundane_id = $request['MundaneId'];
        $park = new yapo($this->db, DB_PREFIX . 'park');
        $park->clear();
        $park->park_id = $request['ParkId'];
        if (!$this->mundane->find() || !$park->find()) {
            return InvalidParameter();
        }

        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        // A Legend moves only by an ORK admin, whatever park authority the caller holds.
        if (!Legend::mayMove((int)$mundane_id, (int)$request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        // Park-level authority over EITHER end is enough to move a player. The
        // OR is deliberate and the source comments say so: recruitment normally
        // means the destination park's officer pulls a player in, and a park
        // losing a member should be able to push them out. That stays.
        //
        // AUTH_CREATE, not AUTH_EDIT, is the level: the park permission help
        // (orkui/template/default/Admin_permissions.tpl) tells officers that
        // "Add, move, and merge players within the park" is a CREATE power and
        // that EDIT covers attendance and record edits only. This check read
        // AUTH_EDIT for years and quietly contradicted that; corrected 2026-10-04
        // (Ken) so the code matches the published contract. HasAuthority passes
        // the requested role up the tree, so this also means a kingdom officer
        // needs kingdom CREATE, which is what the kingdom help text says too.
        $_parkAuthority =
               Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.move', 'park', $park->park_id, AUTH_CREATE)          // destination
            || Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.move', 'park', $this->mundane->park_id, AUTH_CREATE); // source

        // NO separate cross-kingdom gate. $_parkAuthority above is the whole
        // test: the officer of either park may move the player, and the move
        // carries the kingdom with it.
        //
        // HISTORY. F003 (2026-08-07) found that one park grant silently rewrote
        // the player's KINGDOM as well as their park. The first fix demanded
        // kingdom-level authority, which broke ordinary relocation -- the park
        // page's Move Player modal is gated on park authority, so a receiving PM
        // was offered a transfer the library then refused. The follow-up added an
        // AUTH_PARK-over-BOTH-ends clause called the "both PMs agree" transfer,
        // but && means ONE person holding both grants: 22 people out of the 1,653
        // with park authority. It never fired for the case it was written for.
        //
        // DECISION (Ken + Avery, 2026-10-04): the guard cost more than it bought
        // and was over-zealous. The people who do this work are park PMs with the
        // player standing in front of them -- joining or leaving -- and neither
        // could act. Player::MovePlayer has been audited since 2016 (19,053
        // entries carrying by_whom_id, the timestamp and the player's full prior
        // state), so a wrongful move is attributable and reversible. Detection is
        // the control here, not prevention.
        //
        // This is the revert named in db-migrations/README-2026-08-07-regression-
        // fixes.md under F003. To reinstate a gate, add a $_crossKingdomAuthority
        // term back and AND it into the condition below.

        if ($mundane_id > 0 && $_parkAuthority) {

            Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $request['MundaneId'], $player['Player']);

            // Capture the old kingdom/park before the save so we can bust both
            // the source and destination Report.PlayerAwardRecommendations caches.
            $_oldKid = (int)$this->mundane->kingdom_id;
            $_oldPid = (int)$this->mundane->park_id;

            $this->mundane->park_id = $request['ParkId'];
            $this->mundane->kingdom_id = $park->kingdom_id;
            $this->mundane->park_member_since = date('Y-m-d');

            // Waivers are signed per-kingdom and held by that kingdom, so a player
            // arriving from another kingdom has no waiver on file at the destination
            // and must be re-waivered there. A move between two parks inside the SAME
            // kingdom does not invalidate anything, so the existing waiver state is
            // left untouched. This is decided from the actual kingdom change rather
            // than a request flag: no caller passed one, so every move (park-to-park
            // included) was silently clearing the waiver.
            if ($_oldKid !== (int)$park->kingdom_id) {
                $this->mundane->waivered = 0;
            }

            $this->mundane->save();
            $this->bust_player_award_recs_cache((int)$request['MundaneId'], $_oldKid, $_oldPid);
            $this->bust_player_award_recs_cache((int)$request['MundaneId'], (int)$park->kingdom_id, (int)$park->park_id);
            return Success();
        } else {
            return NoAuthorization();
        }
    }

    public function _ClearSuspensions()
    {
        $sql = "update " . DB_PREFIX . "mundane set suspended = 0, suspended_by_id = null, suspended_at = null, suspended_until = null, suspension = null, suspension_propagates = 1 where suspended_until < curdate() and suspended_until is not null and suspended_until != '0000-00-00'";
        $this->db->query($sql);
    }

    /**
     * Infer SuspendedById when not explicitly submitted (T-ADM-05).
     */
    public function InferSuspendedById(int $mundaneId, int $submittedById, int $sessionUserId): int
    {
        if ($submittedById > 0) {
            return $submittedById;
        }

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT suspended_by_id, suspended FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $mundaneId . ' LIMIT 1'
        );
        $existingById = 0;
        $isSuspended = false;
        if ($rs && $rs->Next()) {
            $existingById = (int) $rs->suspended_by_id;
            $isSuspended = (bool) $rs->suspended;
        }

        return $isSuspended ? ($existingById ?: 0) : $sessionUserId;
    }

    public function SetPlayerSuspension($request)
    {
        $this->mundane->clear();
        $this->mundane->mundane_id = $request['MundaneId'];
        if (!$this->mundane->find()) {
            return InvalidParameter();
        }

        $this->_ClearSuspensions();

        if ($request['MundaneId'] == 1) {
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $request['MundaneId'], null);
            return InvalidParameter('No thanks. This has been logged.');
        }

        if (!isset($request['Suspended'])) {
            return InvalidParameter('You must choose a suspension state: ' . print_r($request, 1));
        }

        $prior_suspension = [
            'Suspended'            => (int)$this->mundane->suspended,
            'SuspendedById'        => $this->mundane->suspended_by_id,
            'SuspendedUntil'       => $this->mundane->suspended_until,
            'Suspension'           => $this->mundane->suspension,
            'SuspensionPropagates' => (int)$this->mundane->suspension_propagates,
        ];

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && (Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.suspend', 'kingdom', $this->mundane->kingdom_id, AUTH_EDIT)
                    || Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_ADMIN))) {
            $this->mundane->suspended = $request['Suspended'];
            if (!$request['Suspended']) {
                $mid_safe = (int)$this->mundane->mundane_id;
                $this->db->query("UPDATE " . DB_PREFIX . "mundane SET suspended = 0, suspended_by_id = NULL, suspended_at = NULL, suspended_until = NULL, suspension = NULL, suspension_propagates = 1 WHERE mundane_id = {$mid_safe}");
                Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $request['MundaneId'], $prior_suspension);
                return;
            } else {
                $this->mundane->suspended_by_id = $request['SuspendedById'];
                $this->mundane->suspended_at = $request['SuspendedAt'];
                if (isset($request['SuspendedUntil'])) {
                    $this->mundane->suspended_until = $request['SuspendedUntil'];
                }
                if (isset($request['Suspension'])) {
                    $this->mundane->suspension = $request['Suspension'];
                }
                $this->mundane->suspension_propagates = isset($request['SuspensionPropagates']) ? (int)(bool)$request['SuspensionPropagates'] : 1;
            }
            $this->mundane->save();
            $post_suspension = [
                'Suspended'            => (int)$this->mundane->suspended,
                'SuspendedById'        => $this->mundane->suspended_by_id,
                'SuspendedUntil'       => $this->mundane->suspended_until,
                'Suspension'           => $this->mundane->suspension,
                'SuspensionPropagates' => (int)$this->mundane->suspension_propagates,
            ];
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $request['MundaneId'], $prior_suspension, $post_suspension);
        } else {
            return NoAuthorization();
        }
    }

    public function load_model($name)
    {
        if (file_exists(DIR_MODEL . 'model.' . $name . '.php')) {
            require_once(DIR_MODEL . 'model.' . $name . '.php');
            $model_name = 'Model_' . $name;
            $this->$name = new $model_name();
        }
    }

    // Trim large/blob fields out of the audit payload so danger_audit rows stay
    // queryable. Body content lives in ork_mundane_design — the audit only needs
    // to record that it changed, by whom, for whom.
    private function audit_redact_profile($request, $prior, $post)
    {
        $LARGE_TEXT = ['AboutPersona', 'AboutStory', 'MilestoneConfig'];
        $BLOB       = ['Image', 'Waiver', 'Heraldry'];

        foreach ($LARGE_TEXT as $f) {
            if (array_key_exists($f, $request) && !is_null($request[$f])) {
                $request[$f] = ['changed' => true, 'len' => strlen((string)$request[$f])];
            }
            if (isset($prior[$f])) {
                $prior[$f] = ['len' => strlen((string)$prior[$f])];
            }
            if (isset($post[$f])) {
                $post[$f]  = ['len' => strlen((string)$post[$f])];
            }
        }
        foreach ($BLOB as $f) {
            if (!empty($request[$f])) {
                $mime = $request[$f.'MimeType'] ?? null;
                $request[$f] = ['uploaded' => true, 'bytes' => strlen((string)$request[$f]), 'mime' => $mime];
            }
        }
        return [$request, $prior, $post];
    }

    // Decide whether an UpdatePlayer call is worth an audit row. File uploads
    // and password changes always count. Otherwise, walk the prior→post diff
    // and only audit when something non-cosmetic changed. Tweaking colours,
    // photo focus, name prefix/suffix, etc. should not produce an audit entry.
    private function audit_should_log($request, $prior, $post)
    {
        if (!empty($request['PasswordChanged'])) {
            return true;
        }
        // Raw request: blob fields are still base64 strings here (redaction
        // runs only on the path that actually writes the audit row).
        foreach (['Image', 'Waiver', 'Heraldry'] as $f) {
            if (!empty($request[$f])) {
                return true;
            }
        }

        // Cosmetic profile-design fields — changes here are not audit-worthy.
        // Name-builder fields, pronunciation guide, and privacy toggles are
        // intentionally NOT cosmetic: they affect identity presentation and
        // what's exposed publicly, so changes there should land in the log.
        $cosmetic = [
            'AboutPersona' => 1, 'AboutStory' => 1, 'MilestoneConfig' => 1,
            'ColorPrimary' => 1, 'ColorAccent' => 1, 'ColorSecondary' => 1, 'HeroGradient' => 1, 'HeroOverlay' => 1,
            'NameFont' => 1,
            'PhotoFocusX' => 1, 'PhotoFocusY' => 1, 'PhotoFocusSize' => 1,
            'ShowBeltline' => 1, 'ShowFeastPrefs' => 1, 'BeltDisplay' => 1,
            'BasicFonts' => 1, 'DyslexiaFonts' => 1,
        ];
        // Fields whose value always shifts even on no-op saves — ignore.
        $ignore = [
            'Heraldry' => 1, 'Image' => 1, // URLs carry ?modified cache-buster
            'Waiver' => 1,
            'DuesThrough' => 1, 'LastDuesThrough' => 1, 'DuesPaidList' => 1, // dues path has its own audits
        ];

        $keys = array_unique(array_merge(array_keys((array)$prior), array_keys((array)$post)));
        foreach ($keys as $k) {
            if (isset($ignore[$k]) || isset($cosmetic[$k])) {
                continue;
            }
            $a = $prior[$k] ?? null;
            $b = $post[$k]  ?? null;
            if ($a != $b) {
                return true;
            }
        }
        return false;
    }

    public function UpdatePlayer($request)
    {
        logtrace("UpdatePlayer()", $request);
        $mundane = $this->player_info($request['MundaneId']);
        $requester_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        // A Legend: only a kingdom officer or ORK admin may edit, and nobody may
        // change the login fields or Active (the account is closed for good).
        if (Legend::isLegend((int)$request['MundaneId'])) {
            if (Legend::blocksEdit((int)$requester_id, (int)$request['MundaneId'])) {
                return NoAuthorization(Legend::REFUSED);
            }
            $this->mundane->clear();
            $this->mundane->mundane_id = $request['MundaneId'];
            if ($this->mundane->find()) {
                $_legendUser   = (string)$this->mundane->username;
                $_legendEmail  = (string)$this->mundane->email;
                $_legendActive = (int)$this->mundane->active;
                // Trimmed on both sides: the browser trims a stored value with stray whitespace,
                // and that isn't a change the officer made.
                if ((!is_null($request['UserName']) && trim((string)$request['UserName']) !== trim($_legendUser))
                    || (!is_null($request['Email']) && trim((string)$request['Email']) !== trim($_legendEmail))
                    || trimlen($request['Password']) > 0
                    || (!is_null($request['Active']) && ($request['Active'] ? 1 : 0) !== $_legendActive)) {
                    return NoAuthorization(Legend::REFUSED);
                }
            }
        }

        if ($request['RemoveDues'] === "Revoke Dues") {
            // No way to reliably gap revoke for the Dues transition. mORK will need to update their code
            return NoAuthorization('Outdated Request Method.');

            $this->load_model('Treasury');
            return $this->Treasury->RemoveLastDuesPaid(array(
                'MundaneId' => $request['MundaneId'],
                'Token' => $request['Token']
            ));
        }

        if (trimlen($request['UserName']) > 0) {
            $this->mundane->clear();
            // Trim before the uniqueness check so it is asking about the same
            // value that will actually be stored below.
            $this->mundane->username = trim($request['UserName']);
            if ($this->mundane->find()) {
                if ($this->mundane->mundane_id != $request['MundaneId']) {
                    return InvalidParameter('This username is already in use.');
                }
            }
        }

        $notices = '';
        if (valid_id($requester_id) && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($requester_id, 'player.edit', 'park', $mundane['ParkId'], AUTH_EDIT)
            || $requester_id == $request['MundaneId']) {

            if (Ork3::$Lib->authorization->HasAuthority($request['MundaneId'], AUTH_ADMIN, 0, AUTH_EDIT)
                && !Ork3::$Lib->authorization->HasAuthority($requester_id, AUTH_ADMIN, 0, AUTH_EDIT)) {
                die("You have attempted an illegal operation.  Only an Admin may update an Admin. Your attempt has been logged.");
            }

            $player = $this->GetPlayer(array('MundaneId' => $request['MundaneId']));

            $this->mundane->clear();
            $this->mundane->mundane_id = $request['MundaneId'];
            if ($this->mundane->find()) {

                $this->mundane->modified = date('Y-m-d H:i:s', time());
                $this->mundane->given_name = is_null($request['GivenName']) ? $this->mundane->given_name : $request['GivenName'];
                $this->mundane->surname = is_null($request['Surname']) ? $this->mundane->surname : $request['Surname'];
                $this->mundane->other_name = is_null($request['OtherName']) ? $this->mundane->other_name : $request['OtherName'];
                // Trim on write. An untrimmed username is a self-inflicted
                // lockout: a player renaming themselves in the account-details
                // modal who leaves a trailing space stores it, and every later
                // login has to match it. Player 170872 did exactly that on
                // 2026-07-22 and could not log in again -- see the note on the
                // username lookup in Authorization::Authorize_h. The lookup now
                // forgives it; trimming here stops the bad data being created.
                // Matches the self-registration path, which already trims.
                $this->mundane->username = is_null($request['UserName']) ? $this->mundane->username : trim($request['UserName']);
                // Profanity check on persona (display name) before save.
                if (!is_null($request['Persona']) && trim($request['Persona']) !== '') {
                    require_once(__DIR__ . '/class.ProfanityFilter.php');
                    $pf = new ProfanityFilter();
                    if ($pf->containsProfanity($request['Persona'])) {
                        return InvalidParameter('Persona', ProfanityFilter::ERROR_MESSAGE);
                    }
                }
                $this->mundane->persona = is_null($request['Persona']) ? $this->mundane->persona : trim($request['Persona']);
                $this->mundane->pronoun_id = is_null($request['PronounId']) ? $this->mundane->pronoun_id : $request['PronounId'];
                $this->mundane->pronoun_custom = is_null($request['PronounCustom']) ? $this->mundane->pronoun_custom : $request['PronounCustom'];

                // Profile customization fields — own profile or ORK admin.
                // Stored in ork_mundane_design (paired 1:1 row) since 2026-04-23.
                $design = null;
                $_canEditDesign = ($requester_id == $request['MundaneId'])
                    || Ork3::$Lib->authorization->HasAuthority($requester_id, AUTH_ADMIN, null, null);
                if ($_canEditDesign) {
                    $design = new yapo($this->db, DB_PREFIX . 'mundane_design');
                    $design->clear();
                    $design->mundane_id = $this->mundane->mundane_id;
                    $_designExisted = $design->find() > 0;

                    // Snapshot current values so we can preserve them when the request
                    // omits a field. After clear(), $design->X would throw because the
                    // record_set is gone — capture before clearing.
                    $_cur = [];
                    if ($_designExisted) {
                        foreach (['about_persona','about_story','color_primary','color_accent','color_secondary',
                                  'hero_gradient','hero_overlay','name_prefix','name_suffix','suffix_comma',
                                  'photo_focus_x','photo_focus_y','photo_focus_size',
                                  'show_beltline','show_feast_prefs','belt_display','pronunciation_guide',
                                  'show_mundane_first','show_mundane_last','show_email',
                                  'milestone_config','name_font','name_shadow'] as $_f) {
                            $_cur[$_f] = $design->{$_f};
                        }
                    }

                    // Yapo's save() chooses INSERT vs UPDATE off HasActiveRecord (= record_set
                    // is non-null). A 0-row find() leaves record_set non-null but empty, which
                    // drops save() into the UPDATE branch and silently matches zero rows.
                    // Re-clear and re-set on the !existed path forces the INSERT branch.
                    if (!$_designExisted) {
                        $design->clear();
                        $design->mundane_id = $this->mundane->mundane_id;
                    }

                    $_pick = function ($req_val, $col) use ($_designExisted, $_cur) {
                        if (!is_null($req_val)) {
                            return $req_val;
                        }
                        return $_designExisted ? $_cur[$col] : null;
                    };

                    // Profanity check on free-text profile fields before save.
                    require_once(__DIR__ . '/class.ProfanityFilter.php');
                    $pf = new ProfanityFilter();
                    if (!is_null($request['AboutPersona']) && $pf->containsProfanity($request['AboutPersona'])) {
                        return InvalidParameter('AboutPersona', ProfanityFilter::ERROR_MESSAGE);
                    }
                    if (!is_null($request['AboutStory']) && $pf->containsProfanity($request['AboutStory'])) {
                        return InvalidParameter('AboutStory', ProfanityFilter::ERROR_MESSAGE);
                    }
                    if (!is_null($request['NamePrefix']) && $pf->containsProfanity($request['NamePrefix'])) {
                        return InvalidParameter('NamePrefix', ProfanityFilter::ERROR_MESSAGE);
                    }
                    if (!is_null($request['NameSuffix']) && $pf->containsProfanity($request['NameSuffix'])) {
                        return InvalidParameter('NameSuffix', ProfanityFilter::ERROR_MESSAGE);
                    }
                    if (!is_null($request['PronunciationGuide']) && $pf->containsProfanity($request['PronunciationGuide'])) {
                        return InvalidParameter('PronunciationGuide', ProfanityFilter::ERROR_MESSAGE);
                    }

                    $design->about_persona = $_pick($request['AboutPersona'], 'about_persona');
                    $design->about_story = $_pick($request['AboutStory'], 'about_story');
                    $design->color_primary = $_pick($request['ColorPrimary'], 'color_primary');
                    $design->color_accent = $_pick($request['ColorAccent'], 'color_accent');
                    $design->color_secondary = $_pick($request['ColorSecondary'], 'color_secondary');
                    // HeroGradient is an Amtpride preset key validated against the keys of
                    // system/lib/ork3/pride_gradients.php. Anything else is coerced to '' (NOT
                    // null): yapo's update_base() filters SET fields with isset(), which is false
                    // for null, so assigning null would silently omit the column and leave a stale
                    // pride key in the DB. '' is a valid "no flag" sentinel the template treats as empty.
                    if (array_key_exists('HeroGradient', $request)) {
                        static $_prideKeys = null;
                        if ($_prideKeys === null) {
                            $_prideKeys = array_keys(require __DIR__ . '/pride_gradients.php');
                        }
                        $design->hero_gradient = (is_string($request['HeroGradient']) && in_array($request['HeroGradient'], $_prideKeys, true)) ? $request['HeroGradient'] : '';
                    } else {
                        $design->hero_gradient = $_designExisted ? $_cur['hero_gradient'] : '';
                    }
                    $validOverlays = ['low','med','high','vignette'];
                    $design->hero_overlay = (isset($request['HeroOverlay']) && in_array($request['HeroOverlay'], $validOverlays)) ? $request['HeroOverlay'] : ($_designExisted ? $_cur['hero_overlay'] : 'med');
                    $design->name_prefix = $_pick($request['NamePrefix'], 'name_prefix');
                    $design->name_suffix = $_pick($request['NameSuffix'], 'name_suffix');
                    $design->suffix_comma = is_null($request['SuffixComma']) ? ($_designExisted ? (int)$_cur['suffix_comma'] : 0) : (int)$request['SuffixComma'];
                    $design->photo_focus_x = is_null($request['PhotoFocusX']) ? ($_designExisted ? (int)$_cur['photo_focus_x'] : 50) : (int)$request['PhotoFocusX'];
                    $design->photo_focus_y = is_null($request['PhotoFocusY']) ? ($_designExisted ? (int)$_cur['photo_focus_y'] : 50) : (int)$request['PhotoFocusY'];
                    $design->photo_focus_size = is_null($request['PhotoFocusSize']) ? ($_designExisted ? (int)$_cur['photo_focus_size'] : 100) : (int)$request['PhotoFocusSize'];
                    $design->show_beltline = is_null($request['ShowBeltline']) ? ($_designExisted ? (int)$_cur['show_beltline'] : 1) : (int)$request['ShowBeltline'];
                    // ShowFeastPrefs defaults to 0 (opt-in) since feast prefs carry allergen info.
                    $design->show_feast_prefs = is_null($request['ShowFeastPrefs']) ? ($_designExisted ? (int)$_cur['show_feast_prefs'] : 0) : (int)$request['ShowFeastPrefs'];
                    $design->pronunciation_guide = $_pick($request['PronunciationGuide'], 'pronunciation_guide');
                    $design->show_mundane_first = is_null($request['ShowMundaneFirst']) ? ($_designExisted ? (int)$_cur['show_mundane_first'] : 0) : (int)$request['ShowMundaneFirst'];
                    $design->show_mundane_last = is_null($request['ShowMundaneLast']) ? ($_designExisted ? (int)$_cur['show_mundane_last'] : 0) : (int)$request['ShowMundaneLast'];
                    $design->show_email = is_null($request['ShowEmail']) ? ($_designExisted ? (int)$_cur['show_email'] : 0) : (int)$request['ShowEmail'];
                    $design->milestone_config = $_pick($request['MilestoneConfig'], 'milestone_config');
                    $design->name_font   = $_pick($request['NameFont'], 'name_font');
                    $design->name_shadow = is_null($request['NameShadow'] ?? null) ? ($_designExisted ? (int)$_cur['name_shadow'] : 0) : (int)$request['NameShadow'];
                    $validBeltDisplays = ['white','own','none'];
                    $design->belt_display = (isset($request['BeltDisplay']) && in_array($request['BeltDisplay'], $validBeltDisplays)) ? $request['BeltDisplay'] : ($_designExisted ? $_cur['belt_display'] : 'white');
                }

                // reeve or corpora qual changes
                // TODO: add error messaging
                if (Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($requester_id, 'player.qualification.edit', 'park', $this->mundane->park_id, AUTH_EDIT) || Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($requester_id, 'player.qualification.edit', 'kingdom', $this->mundane->kingdom_id, AUTH_EDIT) || Ork3::$Lib->authorization->HasAuthority($requester_id, AUTH_ADMIN, 0, AUTH_EDIT)) {
                    $this->mundane->reeve_qualified = is_null($request['ReeveQualified']) ? $this->mundane->reeve_qualified : $request['ReeveQualified'];
                    $this->mundane->reeve_qualified_until = is_null($request['ReeveQualifiedUntil']) ? $this->mundane->reeve_qualified_until : ($request['ReeveQualifiedUntil'] === '0000-00-00' ? null : $request['ReeveQualifiedUntil']);
                    $this->mundane->corpora_qualified = is_null($request['CorporaQualified']) ? $this->mundane->corpora_qualified : $request['CorporaQualified'];
                    $this->mundane->corpora_qualified_until = is_null($request['CorporaQualifiedUntil']) ? $this->mundane->corpora_qualified_until : ($request['CorporaQualifiedUntil'] === '0000-00-00' ? null : $request['CorporaQualifiedUntil']);
                }

                $this->mundane->save();
                if (array_key_exists('Waivered', $request) && !is_null($request['Waivered'])) {
                    $this->set_waiver($request);
                }
                $this->mundane->save();
                $this->set_image($request);
                if ($design !== null) {
                    $design->save();
                }
                $this->mundane->save();
                logtrace("Mundane DB 1", $this->mundane);
                $this->mundane->email = is_null($request['Email']) ? $this->mundane->email : $request['Email'];
                if (trimlen($request['Password']) > 0) {
                    logtrace("Update password", $request['Password']);
                    $this->mundane->password_expires = date("Y-m-d H:i:s", time() + 60 * 60 * 24 * 365 * 2);
                    $salt = md5(rand().microtime().$this->mundane->email);
                    $this->mundane->password_salt = $salt;

                    Authorization::SaltPassword($salt, strtoupper(trim($this->mundane->username)) . trim($request['Password']), $this->mundane->password_expires);
                } else {
                    logtrace("No password update", $request['Password']);
                }
                logtrace("Mundane DB 2", $this->mundane);
                $this->mundane->restricted = is_null($request['Restricted']) ? $this->mundane->restricted : ($request['Restricted'] ? 1 : 0);
                $this->mundane->basic_fonts = is_null($request['BasicFonts']) ? $this->mundane->basic_fonts : ($request['BasicFonts'] ? 1 : 0);
                $this->mundane->dyslexia_fonts = is_null($request['DyslexiaFonts']) ? $this->mundane->dyslexia_fonts : ($request['DyslexiaFonts'] ? 1 : 0);

                if (Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($requester_id, 'player.active_status.set', 'park', $mundane['ParkId'], AUTH_EDIT)) {
                    $this->mundane->active = is_null($request['Active']) ? $this->mundane->active : ($request['Active'] ? 1 : 0);
                }
                if (Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($requester_id, 'player.edit', 'park', $mundane['ParkId'], AUTH_EDIT)) {
                    $pms = $request['ParkMemberSince'];
                    $this->mundane->park_member_since = is_null($pms) ? $this->mundane->park_member_since : (($pms === '' || $pms === '0000-00-00') ? null : $pms);
                }
                if (strlen($request['Heraldry'])) {
                    Ork3::$Lib->heraldry->SetPlayerHeraldry($request);
                }
                if ($request['DuesDate']) {
                    // Add dues to new system as well until mORK is updated
                    $dues = $this->AddDues([ 'Token' => $request['Token'], 'ParkId' => $mundane['ParkId'], 'MundaneId' => $mundane['MundaneId'], 'KingdomId' => $mundane['KingdomId'], 'DuesFrom' => $request['DuesDate'], 'Terms' => $request['DuesSemesters'] ]);

                    $this->load_model('Treasury');
                    $duespaid = $this->Treasury->DuesPaidToPark(array(
                        'MundaneId' => $request['MundaneId'],
                        'Token' => $request['Token'],
                        'TransactionDate' => $request['DuesDate'],
                        'Semesters' => $request['DuesSemesters']
                    ));
                    if ($duespaid['Status'] > 0) {
                        return InvalidParameter();
                    }
                }
                logtrace("Player Updated", array($request, $this->mundane->lastSql()));
                $this->mundane->save();
                $post_player = $this->GetPlayer(['MundaneId' => $request['MundaneId']]);
                $_audit_req = $request;
                $_audit_req['PasswordChanged'] = trimlen($request['Password'] ?? '') > 0 ? 1 : 0;
                unset($_audit_req['Password']);
                if ($this->audit_should_log($_audit_req, $player['Player'], $post_player['Player'])) {
                    list($_audit_req, $_audit_prior, $_audit_post) =
                        $this->audit_redact_profile($_audit_req, $player['Player'], $post_player['Player']);
                    $_audit_req['SelfEdit']    = ($requester_id == $request['MundaneId']) ? 1 : 0;
                    $_audit_req['AdminEdit']   = (!$_audit_req['SelfEdit'] && Ork3::$Lib->authorization->HasAuthority($requester_id, AUTH_ADMIN, 0, AUTH_EDIT)) ? 1 : 0;
                    // Same key as the edit gate, so a role-only editor is recorded truthfully.
                    $_audit_req['OfficerEdit'] = (!$_audit_req['SelfEdit'] && !$_audit_req['AdminEdit'] && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($requester_id, 'player.edit', 'park', $mundane['ParkId'], AUTH_EDIT)) ? 1 : 0;
                    Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $_audit_req, 'Player', $request['MundaneId'], $_audit_prior, $_audit_post);
                }
                return Success($notices);
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveHeraldry($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        logtrace("RemoveHeraldry", $request);
        $mundane = $this->player_info($request['MundaneId']);
        $requester_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $r = Ork3::$Lib->heraldry->RemovePlayerHeraldry($request);
        if (is_array($r) && (int)($r['Status'] ?? 0) === 0) {
            $this->audit_media_remove(__FUNCTION__, $request, 'Heraldry', $requester_id, $mundane);
        }
        return $r;
    }

    public function SetHeraldry($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        logtrace("SetHeraldry", $request);
        $mundane = $this->player_info($request['MundaneId']);
        $requester_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.heraldry.manage', 'park', $mundane['ParkId'], AUTH_EDIT)
                || $requester_id == $request['MundaneId']) {
            $this->mundane->clear();
            $this->mundane->mundane_id = $request['MundaneId'];
            if ($this->mundane->find()) {
                $r = Ork3::$Lib->heraldry->SetPlayerHeraldry($request);
                $this->audit_media_upload(__FUNCTION__, $request, 'Heraldry', $requester_id, $mundane);
                return $r;
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    private function media_fetch($prefix, $request)
    {
        logtrace("media_fetch", $request);
        $url = $prefix . 'Url';
        $media = $prefix;
        $mime = $prefix . 'MimeType';
        if (strlen($request[$url]) > 0 && Common::url_exists($request[$url])) {
            $mime_type = Common::exif_to_mime(@exif_imagetype($request[$url]), $request[$url]);
            if (Common::supported_mime_types($mime_type) && Ork3::$Lib->heraldry->url_file_size($request[$url]) < 1365334) {
                $request[$media] = base64_encode(file_get_contents($request[$url]));
                $request[$mime] = $mime_type;
            }
        }
        return $request;
    }

    // Returns a REAL Status. This used to return Success() on every path --
    // oversized, wrong mime, undecodable bytes, failed write -- so mORK and the
    // website were both told an upload worked when nothing had been written and
    // no error was shown anywhere. Same class as the F004/F013/F015/F016/F018/
    // F019/F023 "reported work it had not done" batch; set_image was missed.
    //
    // The detail strings are deliberately specific: they are the only signal a
    // client gets, and distinguishing "wrong mime" from "bytes would not decode"
    // is what identifies e.g. an iOS photo picker handing over HEIC labelled
    // image/jpeg (GD cannot decode HEIC, so decode fails while the mime gate
    // passes).
    public function set_image($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        logtrace("set_image", $request);
        $request = $this->media_fetch('Image', $request);

        $payload = (string) ($request['Image'] ?? '');
        $mime     = (string) ($request['ImageMimeType'] ?? '');

        // No image in this request at all. UpdatePlayer calls set_image() on
        // every profile save, image or not, so "nothing supplied" must stay a
        // success -- otherwise every ordinary edit would report a failure.
        if (strlen($payload) === 0) {
            return Success();
        }

        if (strlen($payload) >= 1365334) {
            return InvalidParameter('Image is too large (limit is about 1MB; received ' . strlen($payload) . ' base64 characters).');
        }

        if (!Common::supported_mime_types($mime) || Common::is_pdf_mime_type($mime)) {
            return InvalidParameter('Unsupported image type "' . $mime . '". Images must be jpeg, gif, or png.');
        }

        $playerimage = @imagecreatefromstring(base64_decode($payload));
        if ($playerimage === false) {
            return InvalidParameter('Image data could not be decoded (declared ' . $mime . ', ' . strlen($payload) . ' base64 characters). The file may not really be a jpeg/gif/png.');
        }

        $base    = DIR_PLAYER_IMAGE . sprintf("%06d", $this->mundane->mundane_id);
        $use_png = Common::gd_has_transparency($playerimage);
        $target  = $base . ($use_png ? '.png' : '.jpg');

        if (file_exists($base . '.jpg')) {
            unlink($base . '.jpg');
        }
        if (file_exists($base . '.png')) {
            unlink($base . '.png');
        }

        if ($use_png) {
            imagealphablending($playerimage, false);
            imagesavealpha($playerimage, true);
            $written = imagepng($playerimage, $target);
        } else {
            $written = imagejpeg($playerimage, $target);
        }

        // GD returns false on a failed write, but also check the file landed --
        // both old files were just unlinked, so a silent write failure would
        // leave the player with no image at all while reporting success.
        if ($written === false || !file_exists($target) || filesize($target) === 0) {
            return ProcessingError('Image could not be written to storage.');
        }

        $this->mundane->has_image = 1;
        logtrace("set_image() complete", array('target' => $target, 'bytes' => filesize($target)));
        return Success();
    }

    private function resolve_player_image_url($mundane_id, $modified)
    {
        $name = sprintf('%06d', $mundane_id);
        $ext  = file_exists(DIR_PLAYER_IMAGE . $name . '.png') ? 'png' : 'jpg';
        $file = DIR_PLAYER_IMAGE . $name . '.' . $ext;
        // Trust filemtime() over the DB `modified` column: the timestamp
        // always advances on save, whereas a same-second re-upload or
        // no-op UPDATE can leave `modified` untouched and browsers happily
        // keep the old cached image.
        $v = file_exists($file) ? filemtime($file) : strtotime($modified);
        return HTTP_PLAYER_IMAGE . $name . '.' . $ext . '?' . $v;
    }

    public function set_waiver($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        logtrace("set_waiver()", $request);
        $mundane = $this->player_info($request['MundaneId']);

        $notices = '';
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.waiver.manage', 'park', $mundane['ParkId'], AUTH_EDIT)) {
            $request = $this->media_fetch('Waiver', $request);
            if ($request['Waivered'] && strlen($request['Waiver']) > 0 && strlen($request['Waiver']) < 465000 && Common::supported_mime_types($request['WaiverMimeType']) && !Common::is_pdf_mime_type($request['WaiverMimeType'])) {
                logtrace("set_waiver() - image", $request);
                $waiver = @imagecreatefromstring(base64_decode($request['Waiver']));
                if ($waiver !== false) {
                    $base = DIR_WAIVERS . sprintf("%06d", $request['MundaneId']);
                    $use_png = Common::gd_has_transparency($waiver);

                    if (file_exists($base . '.jpg')) {
                        unlink($base . '.jpg');
                    }
                    if (file_exists($base . '.png')) {
                        unlink($base . '.png');
                    }

                    if ($use_png) {
                        imagealphablending($waiver, false);
                        imagesavealpha($waiver, true);
                        imagepng($waiver, $base . '.png');
                        $this->mundane->waiver_ext = 'png';
                    } else {
                        imagejpeg($waiver, $base . '.jpg');
                        $this->mundane->waiver_ext = 'jpg';
                    }
                    $this->mundane->waivered = 1;
                } else {
                    $notices .= 'There was an error uploading or decoding your image.<br />';
                    return InvalidParameter($notices);
                }
            } elseif ($request['Waivered'] && strlen($request['Waiver']) > 0 && strlen($request['Waiver']) < 465000 && Common::is_pdf_mime_type($request['WaiverMimeType'])) {
                logtrace("set_waiver() - pdf", $request);
                $waiver = @base64_decode($request['Waiver']);
                if ($waiver !== false) {
                    if (file_exists(DIR_WAIVERS.(sprintf("%06d", $request['MundaneId'])).'.pdf')) {
                        unlink(DIR_WAIVERS.(sprintf("%06d", $request['MundaneId'])).'.pdf');
                    }
                    file_put_contents(DIR_WAIVERS.(sprintf("%06d", $this->mundane->mundane_id)).'.pdf', $waiver, LOCK_EX);
                    $this->mundane->waivered = 1;
                    $this->mundane->waiver_ext = 'pdf';
                } else {
                    $notices .= 'There was an error decoding your image.<br />';
                    return InvalidParameter($notices);
                }
            } elseif ($request['Waivered']) {
                logtrace("set_waiver() - force waivered", $request);
                $this->mundane->waivered = 1;
                $notices .= 'Waivers must be jpeg, gifs, pngs, or pdfs, and may be no larger than 340KB.<br />';
            } else {
                logtrace("set_waiver() - force waivered (false)", $request);
                $this->mundane->waivered = 0;
            }
        } else {
            logtrace("set_waiver no auth;", 0);
            return NoAuthorization($notices);
        }
        return Success($notices);
    }

    public function SetRestriction($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        $mundane = $this->player_info($request['MundaneId']);

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.edit', 'park', $mundane['ParkId'], AUTH_EDIT)) {
            $this->mundane->clear();
            $this->mundane->mundane_id = $request['MundaneId'];
            if ($this->mundane->find()) {
                $this->mundane->restricted = $request['Restricted'] ? 1 : 0;
                $this->mundane->save();
                return Success();
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveImage($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        logtrace("RemoveImage", $request);
        $mundane = $this->player_info($request['MundaneId']);
        $requester_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.heraldry.manage', 'park', $mundane['ParkId'], AUTH_EDIT)
                || $requester_id == $request['MundaneId']) {
            $this->mundane->clear();
            $this->mundane->mundane_id = $request['MundaneId'];
            if ($this->mundane->find()) {
                $path = DIR_PLAYER_IMAGE . sprintf('%06d', $request['MundaneId']) . '.jpg';
                if (file_exists($path)) {
                    unlink($path);
                }
                $this->mundane->has_image = 0;
                $this->mundane->save();
                $this->reset_photo_focus($request['MundaneId']);
                $this->audit_media_remove(__FUNCTION__, $request, 'Image', $requester_id, $mundane);
                return Success();
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function SetImage($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        logtrace("SetImage", $request);
        $mundane = $this->player_info($request['MundaneId']);
        $requester_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.heraldry.manage', 'park', $mundane['ParkId'], AUTH_EDIT)
                || $requester_id == $request['MundaneId']) {
            $this->mundane->clear();
            $this->mundane->mundane_id = $request['MundaneId'];
            if ($this->mundane->find()) {
                $r = $this->set_image($request);
                $this->mundane->save();
                $this->reset_photo_focus($request['MundaneId']);
                $this->audit_media_upload(__FUNCTION__, $request, 'Image', $requester_id, $mundane);
                return $r;
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function SetWaiver($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        logtrace("SetWaiver", $request);
        $mundane = $this->player_info($request['MundaneId']);
        $requester_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.waiver.manage', 'park', $mundane['ParkId'], AUTH_EDIT)) {
            $this->mundane->clear();
            $this->mundane->mundane_id = $request['MundaneId'];
            if ($this->mundane->find()) {
                $r = $this->set_waiver($request);
                $this->mundane->save();
                $this->audit_media_upload(__FUNCTION__, $request, 'Waiver', $requester_id, $mundane);
                return $r;
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    // Tiny audit helper for the file-upload entry points (SetImage, SetWaiver,
    // and similar) that don't go through UpdatePlayer's diff-based audit path.
    private function audit_media_upload($fn, $request, $kind, $requester_id, $mundane)
    {
        $bytes = isset($request[$kind]) ? strlen((string)$request[$kind]) : 0;
        if ($bytes <= 0) {
            return;
        } // upload didn't carry payload — nothing to record
        $payload = [
            'MundaneId'  => $request['MundaneId'],
            $kind        => ['uploaded' => true, 'bytes' => $bytes, 'mime' => $request[$kind.'MimeType'] ?? null],
            'SelfEdit'   => ($requester_id == $request['MundaneId']) ? 1 : 0,
            'AdminEdit'  => ($requester_id != $request['MundaneId'] && Ork3::$Lib->authorization->HasAuthority($requester_id, AUTH_ADMIN, 0, AUTH_EDIT)) ? 1 : 0,
            'OfficerEdit' => ($requester_id != $request['MundaneId'] && !Ork3::$Lib->authorization->HasAuthority($requester_id, AUTH_ADMIN, 0, AUTH_EDIT) && $this->media_officer_edit($kind, $requester_id, $mundane)) ? 1 : 0,
        ];
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . $fn, $payload, 'Player', $request['MundaneId'], null, null);
    }

    // The OfficerEdit audit flag for a media change, on the same key the entry
    // point gated it with, so a role-only officer is recorded truthfully.
    private function media_officer_edit($kind, $requester_id, $mundane)
    {
        $key = ($kind === 'Waiver') ? 'player.waiver.manage' : 'player.heraldry.manage';
        return (bool) Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($requester_id, $key, 'park', $mundane['ParkId'], AUTH_EDIT);
    }

    // Photo focus values (x/y/size) are pixel-percentages of the player's photo,
    // so they're meaningless once the photo is removed or replaced. Reset to
    // schema defaults whenever the underlying image changes. UPDATE matching
    // 0 rows is harmless when no design row exists yet.
    private function reset_photo_focus($mundane_id)
    {
        $id = (int)$mundane_id;
        if ($id <= 0) {
            return;
        }
        // Clear any leftover bound params from a prior Yapo save — without this,
        // PDO would try to bind them to this placeholder-free UPDATE and fail
        // silently (ERRMODE_WARNING), leaving the row unchanged.
        $this->db->Clear();
        $this->db->Execute("UPDATE " . DB_PREFIX . "mundane_design SET photo_focus_x = 50, photo_focus_y = 50, photo_focus_size = 100 WHERE mundane_id = $id");
    }

    // Audit helper for AddSecondToRecommendation / WithdrawSecond. The
    // requester is the currently-authorized session, the entity is the
    // recipient of the parent recommendation, and the payload carries the
    // rec/second ids plus actor flags so admin actions are easy to filter.
    private function audit_second_change($fn, $payload, $entity_id, $requester_id)
    {
        $requester_id = (int)$requester_id;
        $supporter_id = (int)($payload['SupporterMundaneId'] ?? $requester_id);
        $payload['SelfAction']    = ($requester_id === $supporter_id) ? 1 : 0;
        $payload['AdminAction']   = 0;
        $payload['OfficerAction'] = 0;
        if (!$payload['SelfAction'] && (int)$entity_id > 0) {
            if (Ork3::$Lib->authorization->HasAuthority($requester_id, AUTH_ADMIN, 0, AUTH_EDIT)) {
                $payload['AdminAction'] = 1;
            } else {
                $info = $this->player_info((int)$entity_id);
                // Same key as WithdrawSecond's officer arm.
                if (!empty($info['ParkId']) && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($requester_id, 'player.recommendation.manage', 'park', (int)$info['ParkId'], AUTH_CREATE)) {
                    $payload['OfficerAction'] = 1;
                }
            }
        }
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . $fn, $payload, 'Player', (int)$entity_id, null, null);
    }

    // Companion to audit_media_upload for the Remove* entry points.
    private function audit_media_remove($fn, $request, $kind, $requester_id, $mundane)
    {
        $payload = [
            'MundaneId'  => $request['MundaneId'],
            $kind        => ['removed' => true],
            'SelfEdit'   => ($requester_id == $request['MundaneId']) ? 1 : 0,
            'AdminEdit'  => ($requester_id != $request['MundaneId'] && Ork3::$Lib->authorization->HasAuthority($requester_id, AUTH_ADMIN, 0, AUTH_EDIT)) ? 1 : 0,
            'OfficerEdit' => ($requester_id != $request['MundaneId'] && !Ork3::$Lib->authorization->HasAuthority($requester_id, AUTH_ADMIN, 0, AUTH_EDIT) && $this->media_officer_edit($kind, $requester_id, $mundane)) ? 1 : 0,
        ];
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . $fn, $payload, 'Player', $request['MundaneId'], null, null);
    }

    public function SetBan($request)
    {
        // penalty_box is installation-wide -- a ban is not scoped to the park that set
        // it -- so this is a global permission, satisfied by the legacy admin row too.
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'global.player.ban', 'global', 0, AUTH_EDIT)) {
            $this->mundane->clear();
            $this->mundane->mundane_id = $request['MundaneId'];
            if ($this->mundane->find()) {
                $this->mundane->penalty_box = $request['Banned'] ? 1 : 0;
                $this->mundane->save();
                return Success();
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    /** May this person clear every waiver in this kingdom or park? */
    public function may_reset_waivers($mundane_id, $scope, $scope_id)
    {
        if ((int)$mundane_id <= 0 || !in_array($scope, ['kingdom', 'park'], true)) {
            return false;
        }
        if (Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            return true;
        }
        return valid_id($scope_id) && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority(
            $mundane_id,
            $scope . '.details.edit',
            $scope,
            (int)$scope_id,
            $scope === 'kingdom' ? AUTH_CREATE : AUTH_EDIT
        );
    }

    public function ResetWaivers($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        // Clearing every waiver at once belongs to the people who run the kingdom or park
        // (Monarch, Regent, Prime Minister), not to everyone who may mark one waiver.
        // KingdomId wins below when both are sent, so it decides the gate as well.
        if (valid_id($request['KingdomId'] ?? 0)) {
            $allowed = $this->may_reset_waivers($mundane_id, 'kingdom', (int)$request['KingdomId']);
        } else {
            $allowed = $this->may_reset_waivers($mundane_id, 'park', (int)($request['ParkId'] ?? 0));
        }
        if (!$allowed) {
            return NoAuthorization();
        }

        // A bulk clear of every waiver in a park or kingdom wrote no audit row at
        // all. Record which players were actually cleared, so the change is
        // reviewable and reversible.
        if (valid_id($request['KingdomId'])) {
            $scope_col = 'kingdom_id';
            $scope_id  = (int)$request['KingdomId'];
            $entity    = 'Kingdom';
            $message   = 'Waivers have been reset for all players in the kingdom.';
        } elseif (valid_id($request['ParkId'])) {
            $scope_col = 'park_id';
            $scope_id  = (int)$request['ParkId'];
            $entity    = 'Park';
            $message   = 'Waivers have been reset for all players in the park.';
        } else {
            return InvalidParameter('Either KingdomId or ParkId must be specified.');
        }

        $cleared = array();
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT mundane_id FROM " . DB_PREFIX . "mundane WHERE " . $scope_col . " = " . $scope_id . " AND waivered = 1 AND is_legend = 0"
        );
        if ($rs) {
            while ($rs->Next()) {
                $cleared[] = (int)$rs->mundane_id;
            }
        }
        $this->db->Clear();
        $this->db->query("UPDATE " . DB_PREFIX . "mundane SET waivered = 0 WHERE " . $scope_col . " = " . $scope_id . " AND is_legend = 0");

        Ork3::$Lib->dangeraudit->audit(
            __CLASS__ . '::' . __FUNCTION__,
            $request,
            $entity,
            $scope_id,
            ['waivered_mundane_ids' => $cleared, 'count' => count($cleared)],
            ['waivered' => 0]
        );

        return Success($message);
    }

    public function AddAward($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        logtrace("AddAward()", $request);

        $this->mundane->clear();
        $this->mundane->mundane_id = $request['RecipientId'];
        if (!$this->mundane->find()) {
            return InvalidParameter();
        }
        $recipient = array( 'KingdomId' => $this->mundane->kingdom_id, 'ParkId' => $this->mundane->park_id );

        if (valid_id($request['AwardId'])) {
            list($request['KingdomAwardId'], $request['AwardId']) = Ork3::$Lib->award->LookupAward(array('KingdomId' => $recipient['KingdomId'], 'AwardId' => $request['AwardId']));
        } elseif (valid_id($request['KingdomAwardId'])) {
            list($kingdom_id, $request['AwardId']) = Ork3::$Lib->award->LookupKingdomAward(array('KingdomAwardId' => $request['KingdomAwardId']));
        } else {
            return InvalidParameter();
        }

        // Guard against an unresolved kingdomaward (LookupAward/LookupKingdomAward
        // returned a zero/invalid id) — saving here would create an orphaned grant.
        if (!valid_id($request['KingdomAwardId'])) {
            return InvalidParameter();
        }

        // "Where given" is required on every grant. A blank pair used to be written
        // as at_park_id = 0 / at_kingdom_id = 0 -- printable and reportable by nobody
        // but the recipient. This is the enforcement point; controllers only
        // pre-check it for a friendlier message.
        if (!valid_id($request['ParkId'] ?? 0) && !valid_id($request['KingdomId'] ?? 0)) {
            return InvalidParameter('Where was this award given? Choose a location from the list.');
        }

        if (valid_id($mundane_id)
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.award.manage', 'park', $recipient['ParkId'], AUTH_CREATE)) {
            if (valid_id($request['ParkId'])) {
                $Park = new Park();
                $park_info = $Park->GetParkShortInfo($request);
                if ($park_info['Status']['Status'] != 0) {
                    return InvalidParameter();
                }
            }
            if (valid_id($request['GivenById'])) {
                $given_by = $this->GetPlayer(array('MundaneId' => $request['GivenById']));
            }

            logtrace("GivenBy", $given_by);
            $awards = new yapo($this->db, DB_PREFIX . 'awards');
            $awards->clear();
            $awards->kingdomaward_id = $request['KingdomAwardId'];
            $awards->award_id = $request['AwardId'];
            $awards->custom_name = $request['CustomName'] ?? '';
            $awards->alias_award_id = (!empty($request['AliasAwardId']) && (int)$request['AliasAwardId'] > 0) ? (int)$request['AliasAwardId'] : null;
            $awards->mundane_id = $request['RecipientId'];
            $awards->rank = $request['Rank'];
            $awards->date = $request['Date'];
            $awards->given_by_id = $request['GivenById'];
            $awards->at_park_id = valid_id($request['ParkId']) ? $request['ParkId'] : 0;
            $awards->at_kingdom_id = valid_id($request['KingdomId']) ? $request['KingdomId'] : 0;
            $awards->at_event_id = valid_id($request['EventId']) ? $request['EventId'] : 0;
            $awards->note = $request['Note'];
            $awards->by_whom_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
            $awards->entered_at = date("Y-m-d H:i:s");
            // If no event, then go Park!
            if (valid_id($request['GivenById'])) {
                $awards->park_id = valid_id($given_by['Player']['ParkId']) ? $given_by['Player']['ParkId'] : 0;
                // If no event and valid parkid, go Park! Otherwise, go Kingdom.  Unless it's an event.  Then go ... ZERO!
                $awards->kingdom_id = valid_id($given_by['Player']['KingdomId']) ? $given_by['Player']['KingdomId'] : 0;
            }
            // Events are awesome.

            if (!empty($awards->alias_award_id)) {
                $ctid = $this->getCustomTitleAwardId();
                $aid = (int)$awards->alias_award_id;
                $chk = $this->db->query("SELECT award_id, is_title, peerage, officer_role FROM " . DB_PREFIX . "award WHERE award_id = " . $aid . " LIMIT 1");
                $bad = true;
                if ($chk && $chk->size() > 0) {
                    $chk->next();
                    if ((int)$chk->award_id !== $ctid && $chk->officer_role === 'none'
                        && ((int)$chk->is_title === 1 || !in_array($chk->peerage, array('', 'None'), true))) {
                        $bad = false;
                    }
                }
                if ($bad) {
                    return InvalidParameter();
                }
            }

            // Zodiac positions are months, not levels: write the month, never the
            // rank. AddAward is a create, so there is no legacy rank to preserve for
            // every UI path -- rank is zeroed for this award unless the caller is
            // the SOAP/JSON API (see the ApiClient carve-out below).
            if (Award::IsMonthlyLadder((int) $request['AwardId'])) {
                $zodiacMonth = (int) ($request['ZodiacMonth'] ?? 0);
                if ($zodiacMonth !== 0 && !Award::IsValidZodiacMonth($zodiacMonth)) {
                    return InvalidParameter('Choose a month between January and December.');
                }
                // yapo drops null from writes; 0 is the "no month recorded" value.
                $awards->zodiac_month = $zodiacMonth;

                // UI paths never write a Zodiac rank. The SOAP/JSON API keeps accepting
                // one for backwards compatibility: an integration written before this
                // change must not start failing. Such a grant is monthless and shows up
                // in reconciliation, exactly like the 2,024 monthless Zodiacs already in
                // the corpus. An inbound Rank is stored as a rank and is NEVER
                // reinterpreted as a month -- a client sending Rank=5 meaning "fifth
                // Zodiac" must not silently receive May.
                $awards->rank = empty($request['ApiClient']) ? 0 : (int) ($request['Rank'] ?? 0);
            }

            // Rule 1: an unranked grant of an effective ladder award is allowed only
            // when the recipient is already at or past max -- the star path. See
            // RejectUnrankedLadderGrant()'s docblock. This is a create, so there is
            // no existing row to exclude from the held-rank check.
            $rank = (int) ($request['Rank'] ?? 0);
            $rejection = $this->RejectUnrankedLadderGrant(
                (int) $request['AwardId'],
                (int) $request['KingdomAwardId'],
                (int) $request['RecipientId'],
                $rank
            );
            if ($rejection !== null) {
                return $rejection;
            }

            $awards->save();

            // yapo::save() re-Finds by primary key after an INSERT, so awards_id
            // now holds the real inserted row id (the awards table has no unique
            // key that could make LAST_INSERT_ID stale here — each grant is a new
            // row). Surface it so callers (Court finalize) can link the committed
            // ork_awards row deterministically instead of guessing by date.
            $new_award_id = (int)$awards->awards_id;

            // Best-effort audit: the ork_awards row is ALREADY committed above. If
            // auditing throws, it must NOT propagate — Court::commitStagedAward
            // treats a thrown AddAward as failure and reverts the court line to
            // 'staged', which on a re-run would double-commit the permanent record.
            // Swallow post-insert failures so the write stays singular and linked.
            try {
                Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $request['RecipientId'], $this->get_award($awards));
            } catch (\Throwable $e) {
                // audit is non-authoritative; the grant already succeeded
            }

            // Return shape: the usual FLAT Success payload
            //   ['Status' => 0, 'Error' => …, 'Detail' => '']
            // (callers read $r['Status'] as an int, 0 = success) PLUS an extra
            // 'AwardId' key carrying the inserted awards_id. Adding a key leaves
            // every existing Status/Error/Detail reader untouched.
            //
            // 'AwardsId' is the same inserted awards_id under the name the Scrollery
            // callers read (Controller_Award::handle_success, PlayerAjax addaward's
            // print link). Court finalize and the Recs-Manager grant read 'AwardId'.
            // Both keys are returned so neither set of callers has to change.
            $success = Success('');
            $success['AwardId'] = $new_award_id;
            $success['AwardsId'] = $new_award_id;

            // "Give from rec": the award is recorded, so the rec it was given from
            // closes as GRANTED here, where an award provably exists, never from a
            // client-sent flag. Like the audit above, a failure here must not undo or
            // fail the grant; it is reported as RecClosed/RecError instead.
            $rec_id = (int)($request['RecommendationsId'] ?? 0);
            if ($rec_id > 0) {
                try {
                    $recError = $this->close_recommendation_as_granted(
                        $rec_id,
                        (int)$request['RecipientId'],
                        (int)$mundane_id,
                        (int)$request['AwardId'],
                        (int)$request['KingdomAwardId'],
                        $new_award_id
                    );
                } catch (\Throwable $e) {
                    error_log('Player::AddAward rec close failed (rec ' . $rec_id . '): ' . $e->getMessage());
                    $recError = 'server error';
                }
                $success['RecClosed'] = $recError === '';
                if ($recError !== '') {
                    $success['RecError'] = $recError;
                }
            }
            return $success;
        } else {
            return NoAuthorization();
        }
    }

    /**
     * Ladder context for a kingdomaward row, resolved in one query: whether it is an
     * effective ladder (Award::LadderSql() -- official OR kingdom-raised, never just
     * the official flag), its max_level (0 = unspecified, resolved by
     * Award::MaxRankFor()), and a display name for the Rule 1 rejection message
     * (the kingdom's own name for the award, falling back to the base award's name).
     *
     * `official_award_id` is the award_id to compare ACROSS kingdoms on, or 0 when
     * this ladder has no cross-kingdom identity. It is ka.award_id -- the
     * authoritative join, never the caller-supplied AwardId -- and only when the
     * row is an OFFICIAL ladder (Award::OfficialLadderSql()). "award_id > 0" is
     * deliberately NOT the test: all nine kingdom-raised ladders on the live
     * corpus carry ka.award_id = 94, the shared "Custom Award" placeholder that
     * 130 unrelated kingdomawards also use, so keying them on award_id would pool
     * every one of those into a single bucket -- the exact defect a048b895 fixed
     * on the read side. Award::GetAwardOptionGroups() splits its two ladder
     * optgroups on official-ness for the same reason, and the client picks its
     * key space from that split (a Kingdom Ladder option carries
     * data-award-id='0' whatever ka.award_id says), so this must match it.
     *
     * @return array{is_ladder: bool, max_level: int, award_name: string, official_award_id: int}
     */
    private function GetLadderContext(int $kingdomAwardId): array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ' . Award::LadderSql('ka', 'a') . ' AS is_ladder, ka.max_level, ka.award_id,
                    ' . Award::OfficialLadderSql('a') . ' AS official_is_ladder,
                    COALESCE(NULLIF(ka.name, \'\'), a.name, \'\') AS award_name
             FROM ' . DB_PREFIX . 'kingdomaward ka
             LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
             WHERE ka.kingdomaward_id = ' . $kingdomAwardId
        );
        if (!$rs || !$rs->Next()) {
            return ['is_ladder' => false, 'max_level' => 0, 'award_name' => '', 'official_award_id' => 0];
        }

        $officialAwardId = (int) $rs->official_is_ladder === 1 ? (int) $rs->award_id : 0;

        return [
            'is_ladder' => (int) $rs->is_ladder === 1,
            'max_level' => (int) $rs->max_level,
            'award_name' => (string) $rs->award_name,
            'official_award_id' => $officialAwardId,
        ];
    }

    /**
     * The recipient's highest currently-held (non-revoked) rank on this ladder
     * award -- the star test compares this against Award::MaxRankFor().
     *
     * SCOPED THE SAME WAY THE CLIENT SCOPES IT. Player::GetAwardMaxRanks() is what
     * decides whether the "star" pill is offered at all, and it answers in two key
     * spaces: an OFFICIAL ladder (ka.award_id > 0) is MAX()ed across every
     * kingdomaward sharing that award_id, while a kingdom ladder (award_id = 0, or
     * the shared 94 "Custom Award" placeholder) is answered per kingdomaward_id.
     * This lookup must use the same scope or the two disagree, and they did: a
     * WHERE kingdomaward_id = N reads only the recipient's CURRENT kingdom's row,
     * so a player who reached Order of the Rose rank 10 in kingdom A and then
     * transferred to kingdom B saw the star render (held 10 >= max 10, from the
     * cross-kingdom map), clicked it, and was refused with "...or use the star if
     * they have already reached 10" -- which they had. On the live corpus 248
     * (mundane, official-ladder) pairs are at rank 10+ overall but below 10 under
     * their current kingdom's row; every one of them was a false rejection the
     * officer could not argue with, because the UI showed the opposite.
     *
     * $officialAwardId comes from GetLadderContext() and is non-zero ONLY for an
     * official ladder -- see that method for why "ka.award_id > 0" is the wrong
     * test (nine kingdom-raised ladders share the award_id 94 placeholder with 130
     * unrelated kingdomawards).
     *
     * $excludeAwardsId (0 = none) drops one specific ork_awards row from the
     * MAX(rank). UpdateAward()/ReconcileAward() pass the row being written so
     * that row's own pre-write rank can never justify the very write that is
     * about to change (or zero out) it -- the held rank must come from every
     * OTHER grant on this ladder. AddAward() has no existing row, so it never
     * passes one. Widening the scope does not weaken it: the excluded row is
     * excluded by awards_id, which is unique across every kingdom.
     */
    private function CurrentLadderRank(
        int $recipientId,
        int $kingdomAwardId,
        int $officialAwardId = 0,
        int $excludeAwardsId = 0
    ): int {
        // Official ladder -> one Amtgard-wide identity, compared across kingdoms.
        // Kingdom ladder -> no cross-kingdom identity at all, so its own row is the
        // only honest scope.
        $scope = $officialAwardId > 0
            ? 'ka.award_id = ' . $officialAwardId
            : 'aw.kingdomaward_id = ' . $kingdomAwardId;

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT MAX(aw.`rank`) AS max_rank
             FROM ' . DB_PREFIX . 'awards aw
             INNER JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = aw.kingdomaward_id
             WHERE aw.mundane_id = ' . $recipientId . '
               AND aw.revoked = 0
               AND ' . $scope
               . ($excludeAwardsId > 0 ? ' AND aw.awards_id != ' . $excludeAwardsId : '')
        );

        return ($rs && $rs->Next()) ? (int) $rs->max_rank : 0;
    }

    /**
     * Rule 1: a ladder grant must carry a rank in 1..max, unless the recipient
     * already holds a rank at or past max on this ladder -- the star path.
     * Granting (or leaving) a ladder award unranked for someone below max is
     * the mistake that produced the rankless ladder grants this feature exists
     * to stop. Order of the Zodiac (award_id 30) is exempt (Award::IsMonthlyLadder()):
     * it is granted once per calendar month, so a monthless grant must still be
     * accepted for the 2,024 that already exist.
     *
     * Sole spelling of Rule 1 -- AddAward(), UpdateAward() and ReconcileAward()
     * all call this rather than re-deriving it, so the check and the message
     * can never drift into separate copies again.
     *
     * $excludeAwardsId lets an edit/reconcile caller exclude the very row being
     * written from the held-rank lookup (see CurrentLadderRank()) -- on those
     * paths the operative rank is the one the row is being changed TO, and an
     * edit that removes the rank which reached max must not be able to use
     * that about-to-be-overwritten value to justify itself.
     *
     * @return array{Status:int,Error:string,Detail:mixed}|null flat
     *         InvalidParameter() array to return verbatim when the grant must
     *         be refused, null when the write may proceed.
     */
    private function RejectUnrankedLadderGrant(
        int $awardId,
        int $kingdomAwardId,
        int $recipientId,
        int $submittedRank,
        int $excludeAwardsId = 0
    ): ?array {
        if ($submittedRank !== 0 || Award::IsMonthlyLadder($awardId)) {
            return null;
        }
        $ladder = $this->GetLadderContext($kingdomAwardId);
        if (!$ladder['is_ladder']) {
            return null;
        }
        $maxRank = Award::MaxRankFor($awardId, $ladder['max_level']);
        $currentRank = $this->CurrentLadderRank(
            $recipientId,
            $kingdomAwardId,
            $ladder['official_award_id'],
            $excludeAwardsId
        );
        if (Award::OffersStar($awardId, $ladder['max_level'], $currentRank)) {
            return null;
        }
        $awardName = $ladder['award_name'] !== '' ? $ladder['award_name'] : 'This award';

        return InvalidParameter(sprintf(
            '%s is a ranked award — choose a rank, or use %s if they have already reached %d.',
            $awardName,
            "\u{2731}",
            $maxRank
        ));
    }

    private function revoke_award(& $awards, $revocation, $revoker_id)
    {
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $awards->mundane_id, $this->get_award($awards));

        $awards->stripped_from = $awards->mundane_id;
        $awards->mundane_id = 0;
        $awards->revoked = 1;
        $awards->revoked_at = date("Y-m-d H:i:s");
        $awards->revocation = $revocation;
        $awards->revoked_by_id = $revoker_id;

        $awards->save();
    }

    public function RevokeAllAwards($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $awards = new yapo($this->db, DB_PREFIX . 'awards');
        $awards->clear();
        $awards->mundane_id = $request['MundaneId'];
        if ($awards->find() && valid_id($mundane_id)) {
            $mundane = $this->player_info($awards->mundane_id);
            // Same permission AND same legacy role as RevokeAward: an AUTH_CREATE row
            // satisfies any requested role while an AUTH_EDIT row satisfies only EDIT, so
            // asking for AUTH_EDIT here would let a legacy EDIT-only holder wipe every
            // award a player has while being unable to revoke a single one.
            if (valid_id($request['MundaneId'])
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.award.manage', 'park', $mundane['ParkId'], AUTH_CREATE)) {

                // Collect all IDs first: save() calls Clear()+Find() after each save,
                // replacing the result set, so next() would exit the loop after one iteration.
                $award_ids = [];
                do {
                    $award_ids[] = $awards->awards_id;
                } while ($awards->next());

                foreach ($award_ids as $aid) {
                    $awards->clear();
                    $awards->awards_id = $aid;
                    if ($awards->find()) {
                        $this->revoke_award($awards, $request["Revocation"], $mundane_id);
                    }
                }

                return Success(count($award_ids));
            } else {
                return NoAuthorization();
            }
        } else {
            return InvalidParameter();
        }
    }

    public function RevokeAward($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $awards = new yapo($this->db, DB_PREFIX . 'awards');
        $awards->clear();
        $awards->awards_id = $request['AwardsId'];
        if (valid_id($request['AwardsId']) && $awards->find() && $mundane_id > 0) {
            $mundane = $this->player_info($awards->mundane_id);
            if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $awards->mundane_id)) {
                return NoAuthorization(Legend::REFUSED);
            }
            if (valid_id($mundane_id)
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.award.manage', 'park', $mundane['ParkId'], AUTH_CREATE)) {

                $this->revoke_award($awards, $request["Revocation"], $mundane_id);

                return Success($awards->awards_id);
            } else {
                return NoAuthorization();
            }
        } else {
            return InvalidParameter();
        }
    }

    public function ReactivateAward($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $awards = new yapo($this->db, DB_PREFIX . 'awards');
        $awards->clear();
        $awards->awards_id = $request['AwardsId'];
        if (valid_id($request['AwardsId']) && $awards->find() && $mundane_id > 0) {
            // AUTHORIZE FIRST, then validate the award's state. The order matters: checking
            // "is this award revoked?" before the gate answered that question for any
            // logged-in player who could name an awards_id, which is a state disclosure to
            // someone with no authority over the award at all. It also made the refusal
            // code depend on the award's state -- InvalidParameter for a live award,
            // NoAuthorization for a revoked one -- so an unauthorized caller could tell the
            // two apart. The subject's park is resolvable in EITHER state: a revoked row
            // parks the original recipient in stripped_from and zeroes mundane_id, a live
            // row does the reverse.
            $subject_id = valid_id($awards->stripped_from) ? (int)$awards->stripped_from : (int)$awards->mundane_id;
            if (!valid_id($subject_id)) {
                return InvalidParameter('That award has no recipient on file.');
            }
            $recipient = $this->player_info($subject_id);
            // Same permission as RevokeAward, whose effect this undoes. Leaving the undo
            // on the legacy path meant an Award Manager could revoke and not reinstate.
            if (!Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.award.manage', 'park', $recipient['ParkId'], AUTH_CREATE)) {
                return NoAuthorization();
            }

            // Must be a currently revoked award with a valid original recipient on file.
            if ((int)$awards->revoked !== 1 || !valid_id($awards->stripped_from)) {
                return InvalidParameter('That award is not currently revoked.');
            }
            if (Legend::blocksEdit((int) $mundane_id, (int) $awards->stripped_from)) {
                return NoAuthorization(Legend::REFUSED);
            }

            Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $awards->stripped_from, $this->get_award($awards));

            $_awards_id            = (int)$awards->awards_id;
            $awards->mundane_id    = $awards->stripped_from;
            $awards->stripped_from = 0;
            $awards->revoked       = 0;
            // yapo drops null-valued fields from the UPDATE entirely, so assigning
            // null left revoked_at and revocation at their old values -- a
            // reactivated award kept the reason and timestamp of a revocation that
            // had been undone. (revoked_by_id cleared only because 0 is not null.)
            // revocation is varchar NOT NULL, so '' both clears it and survives
            // yapo's null-skip.
            $awards->revocation    = '';
            $awards->revoked_by_id = 0;
            $awards->save();
            // revoked_at is a nullable DATE. Assigning '' would store the zero
            // date rather than NULL (yapo passes the value straight through --
            // ValidateField is commented out in Yapo::__set), so it is cleared
            // with an explicit statement to get a true NULL.
            $this->db->Clear();
            $this->db->Execute('UPDATE ' . DB_PREFIX . 'awards SET revoked_at = NULL WHERE awards_id = ' . $_awards_id);

            return Success($awards->awards_id);
        } else {
            return InvalidParameter();
        }
    }

    /**
     * Where an EDITED award was given, as the (at_park_id, at_kingdom_id, at_event_id)
     * triple to store. Shared by UpdateAward and ReconcileAward.
     *
     * An event carries its own park and kingdom (ork_event), the same pair the
     * location search hands Add Award, so an event award keeps them. Both edit paths
     * used to zero them whenever an event was set, which dropped the award out of
     * every park- and kingdom-scoped list the first time anyone edited it.
     *
     * Returns null when the location is blank (no park, no kingdom, no event) or names
     * an event that does not exist. $park_info is GetParkShortInfo for a posted ParkId.
     */
    private function edited_award_location($request, $awards, $park_info)
    {
        if (valid_id($request['EventId'] ?? 0)) {
            $event_id = (int)$request['EventId'];
            $ev = $this->db->query('SELECT park_id, kingdom_id FROM ' . DB_PREFIX . 'event WHERE event_id = ' . $event_id . ' LIMIT 1');
            if (!$ev || $ev->size() == 0) {
                return null;
            }
            $ev->next();
            $park_id    = (int)$ev->park_id;
            $kingdom_id = (int)$ev->kingdom_id;
            if ($park_id > 0 && $kingdom_id == 0) {
                $pk = $this->db->query('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $park_id . ' LIMIT 1');
                if ($pk && $pk->size() > 0) {
                    $pk->next();
                    $kingdom_id = (int)$pk->kingdom_id;
                }
            }
            // An event hosted by neither a park nor a kingdom: keep what the award
            // already carries for that same event rather than erase it.
            if ($park_id == 0 && $kingdom_id == 0 && (int)$awards->at_event_id === $event_id) {
                $park_id    = (int)$awards->at_park_id;
                $kingdom_id = (int)$awards->at_kingdom_id;
            }
            return array($park_id, $kingdom_id, $event_id);
        }
        if (valid_id($request['ParkId'] ?? 0)) {
            return array((int)$request['ParkId'], (int)$park_info['ParkInfo']['KingdomId'], 0);
        }
        if (valid_id($request['KingdomId'] ?? 0)) {
            return array(0, (int)$request['KingdomId'], 0);
        }
        return null;
    }

    public function UpdateAward($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $awards = new yapo($this->db, DB_PREFIX . 'awards');
        $awards->clear();
        $awards->awards_id = $request['AwardsId'];
        if (valid_id($request['AwardsId']) && $awards->find()) {
            $mundane = $this->player_info($awards->mundane_id);
            if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $awards->mundane_id)) {
                return NoAuthorization(Legend::REFUSED);
            }
            if (valid_id($mundane_id)
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.award.manage', 'park', $mundane['ParkId'], AUTH_CREATE)) {
                if (valid_id($request['ParkId'])) {
                    $Park = new Park();
                    $info = $Park->GetParkShortInfo(array( 'ParkId' => $request['ParkId'] ));
                    if ($info['Status']['Status'] != 0) {
                        return InvalidParameter();
                    }
                }

                // "Where given" is required on an edit as it is on a grant (AddAward).
                $location = $this->edited_award_location($request, $awards, $info ?? null);
                if ($location === null) {
                    return InvalidParameter('Where was this award given? Choose a location from the list.');
                }

                // Snapshot prior state for audit before any writes; post-state is
                // captured after the UPDATE so the audit log can render a real diff.
                $_audit_prior   = $this->get_award($awards);
                $_audit_mundane = $awards->mundane_id;

                $set_rank       = intval($request['Rank']);
                $set_date       = $request['Date'] ? date('Y-m-d', strtotime($request['Date'])) : $awards->date;
                $set_given_by_id = intval($request['GivenById']);
                $set_note       = addslashes($request['Note']);
                list($set_at_park_id, $set_at_kingdom_id, $set_at_event_id) = $location;
                $set_awards_id  = intval($request['AwardsId']);

                // Custom Title reclassification: allow switching between Custom Award and Custom Title sentinels,
                // updating custom_name, alias_award_id, and kingdomaward_id in the same write.
                $extra_sql = '';
                $ctid = $this->getCustomTitleAwardId();
                // Rule 1 (below) must check the award/kingdomaward the row is being
                // changed TO, not the one it currently holds -- these track that,
                // defaulting to the existing row and updated if reclassified.
                $guardAwardId = (int) $awards->award_id;
                $guardKingdomAwardId = (int) $awards->kingdomaward_id;
                if (array_key_exists('AwardId', $request) && valid_id($request['AwardId'])) {
                    $req_award_id = (int)$request['AwardId'];
                    if ($req_award_id === 94 || $req_award_id === $ctid) {
                        $extra_sql .= ', award_id=' . $req_award_id;
                        $guardAwardId = $req_award_id;
                        // Also rewrite kingdomaward_id so AwardsForPlayer's ka->a join yields the
                        // correct base award (is_title flag, peerage, etc). Find the matching
                        // kingdomaward row in the same kingdom as the existing row.
                        $curKaKingdomId = 0;
                        if (valid_id($awards->kingdomaward_id)) {
                            $kq = $this->db->query("SELECT kingdom_id FROM " . DB_PREFIX . "kingdomaward WHERE kingdomaward_id = " . (int)$awards->kingdomaward_id . " LIMIT 1");
                            if ($kq && $kq->size() > 0) {
                                $kq->next();
                                $curKaKingdomId = (int)$kq->kingdom_id;
                            }
                        }
                        if ($curKaKingdomId > 0) {
                            $targetName = ($req_award_id === $ctid) ? 'Custom Title' : 'Custom Award';
                            $tq = $this->db->query("SELECT kingdomaward_id FROM " . DB_PREFIX . "kingdomaward WHERE kingdom_id = " . $curKaKingdomId . " AND award_id = " . $req_award_id . " AND name = '" . addslashes($targetName) . "' LIMIT 1");
                            if ($tq && $tq->size() > 0) {
                                $tq->next();
                                $extra_sql .= ', kingdomaward_id=' . (int)$tq->kingdomaward_id;
                                $guardKingdomAwardId = (int)$tq->kingdomaward_id;
                            }
                        }
                    }
                }
                if (array_key_exists('CustomName', $request)) {
                    $extra_sql .= ", custom_name='" . addslashes($request['CustomName']) . "'";
                }
                if (array_key_exists('AliasAwardId', $request)) {
                    $new_alias = (!empty($request['AliasAwardId']) && (int)$request['AliasAwardId'] > 0) ? (int)$request['AliasAwardId'] : 0;
                    if ($new_alias > 0) {
                        // Validate alias target
                        $chk = $this->db->query("SELECT award_id, is_title, peerage, officer_role FROM " . DB_PREFIX . "award WHERE award_id = " . $new_alias . " LIMIT 1");
                        $bad = true;
                        if ($chk && $chk->size() > 0) {
                            $chk->next();
                            if ((int)$chk->award_id !== $ctid && $chk->officer_role === 'none'
                                && ((int)$chk->is_title === 1 || !in_array($chk->peerage, array('', 'None'), true))) {
                                $bad = false;
                            }
                        }
                        if ($bad) {
                            return InvalidParameter();
                        }
                        $extra_sql .= ', alias_award_id=' . $new_alias;
                    } else {
                        $extra_sql .= ', alias_award_id=NULL';
                    }
                }

                // Rule 1: mirrors AddAward's guard, but the operative rank is the one
                // the row is being changed TO, and the "held rank" that can justify an
                // unranked write must exclude this row's own (about-to-be-overwritten)
                // rank -- see RejectUnrankedLadderGrant()'s docblock.
                $rejection = $this->RejectUnrankedLadderGrant($guardAwardId, $guardKingdomAwardId, (int) $awards->mundane_id, $set_rank, $set_awards_id);
                if ($rejection !== null) {
                    return $rejection;
                }

                // Zodiac positions are months, not levels. Unlike AddAward, an edit
                // must NEVER write rank here -- a legacy rank (the level it was
                // before this feature existed) must survive an edit that only adds
                // or changes a month. Only write zodiac_month when the caller
                // actually supplied one, so an edit that doesn't touch the month
                // (e.g. a note-only edit) can't silently clear it.
                $rank_sql = 'rank=' . $set_rank . ', ';
                if (Award::IsMonthlyLadder($guardAwardId)) {
                    $rank_sql = '';
                    if (array_key_exists('ZodiacMonth', $request)) {
                        $zodiacMonth = (int) $request['ZodiacMonth'];
                        if ($zodiacMonth !== 0 && !Award::IsValidZodiacMonth($zodiacMonth)) {
                            return InvalidParameter('Choose a month between January and December.');
                        }
                        // yapo drops null from writes; 0 is the "no month recorded" value.
                        $extra_sql .= ', zodiac_month=' . $zodiacMonth;
                    }
                }

                $sql = 'UPDATE ' . DB_PREFIX . 'awards SET ' . $rank_sql . 'date=\'' . addslashes($set_date) . '\', given_by_id=' . $set_given_by_id . ', note=\'' . $set_note . '\', at_park_id=' . $set_at_park_id . ', at_kingdom_id=' . $set_at_kingdom_id . ', at_event_id=' . $set_at_event_id . $extra_sql . ' WHERE awards_id=' . $set_awards_id;
                $this->db->query($sql);

                // Re-fetch post-state and audit prior + post so the audit-log diff renderer
                // can show what actually changed (not just intent from the request).
                $_audit_after = $_audit_prior;
                $awards->clear();
                $awards->awards_id = $set_awards_id;
                if ($awards->find()) {
                    $_audit_after = $this->get_award($awards);
                }
                Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $_audit_mundane, $_audit_prior, $_audit_after);

                $this->bustPlayerProfileCaches((int) $_audit_mundane);

                return Success($set_awards_id);
            } else {
                // Typo'd InvalidParamter() until now -- no such function exists, so
                // reaching this branch was a fatal, not a rejection. Long dormant
                // because the JSON API refused Player/UpdateAward0 at the derived
                // parameter gate before it could get here; that gate is now fixed,
                // which makes this reachable. Bare, matching this method's other
                // rejections.
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function ReconcileAward($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $awards = new yapo($this->db, DB_PREFIX . 'awards');
        $awards->clear();
        $awards->awards_id = $request['AwardsId'];
        $found = valid_id($request['AwardsId']) && $awards->find();
        if ($found) {
            $mundane = $this->player_info($awards->mundane_id);
            if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $awards->mundane_id)) {
                return NoAuthorization(Legend::REFUSED);
            }
            $hasAuth = valid_id($mundane_id) && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.award.manage', 'park', $mundane['ParkId'], AUTH_EDIT);
            if ($hasAuth) {

                // Validate park and compute new location values for comparison
                $info = null;
                if (valid_id($request['ParkId'])) {
                    $Park = new Park();
                    $info = $Park->GetParkShortInfo(array( 'ParkId' => $request['ParkId'] ));
                    if ($info['Status']['Status'] != 0) {
                        return InvalidParameter();
                    }
                }

                $new_kingdomaward_id = valid_id($request['KingdomAwardId']) ? $request['KingdomAwardId'] : $awards->kingdomaward_id;
                // "Where given" is required here too; see edited_award_location().
                $location = $this->edited_award_location($request, $awards, $info);
                if ($location === null) {
                    return InvalidParameter('Where was this award given? Choose a location from the list.');
                }
                list($new_at_park_id, $new_at_kingdom_id, $new_at_event_id) = $location;
                $new_custom_name = isset($request['CustomName']) ? $request['CustomName'] : (valid_id($request['KingdomAwardId']) ? '' : $awards->custom_name);

                // Skip save and audit if nothing actually changed.
                //
                // ZodiacMonth has to be part of this conjunction. Order of the
                // Zodiac's reconcilability is decided by zodiac_month = 0 (see the
                // filter in GetReconcileSuggestions()), NOT by the award mapping --
                // so a reconcilable Zodiac is already sitting on the right
                // kingdomaward_id, at rank 0, with the same note and location. Every
                // other term matched, and the short-circuit returned Success(false)
                // before the zodiac_month write below ever ran: the UI read
                // status === 0, painted the row "Reconciled", and the month was never
                // stored. Safe for every non-Zodiac award: controllers always send
                // ZodiacMonth = 0 and the stored column is 0, and a caller that omits
                // the key entirely (the API, or a rank-only reconcile) is exempted by
                // the array_key_exists() guard, matching the write below.
                $no_op = ($new_kingdomaward_id == $awards->kingdomaward_id
                    && intval($request['Rank']) == intval($awards->rank)
                    && (!array_key_exists('ZodiacMonth', $request)
                        || (int) $request['ZodiacMonth'] === (int) $awards->zodiac_month)
                    && $request['GivenById'] == $awards->given_by_id
                    && $request['Note'] == $awards->note
                    && $new_custom_name == $awards->custom_name
                    && $new_at_park_id == $awards->at_park_id
                    && $new_at_kingdom_id == $awards->at_kingdom_id
                    && $new_at_event_id == $awards->at_event_id
                    && intval($awards->by_whom_id) > 0);
                if ($no_op) {
                    return Success(false);
                }

                $set_kingdomaward_id = valid_id($request['KingdomAwardId']) ? intval($request['KingdomAwardId']) : intval($awards->kingdomaward_id);
                $set_award_id = intval($awards->award_id);
                $set_custom_name = isset($request['CustomName']) ? $request['CustomName'] : '';
                if (valid_id($request['KingdomAwardId'])) {
                    list($kingdom_id, $set_award_id) = Ork3::$Lib->award->LookupKingdomAward(array('KingdomAwardId' => $request['KingdomAwardId']));
                }
                $set_rank = intval($request['Rank']);
                $set_date = valid_id($request['Date']) ? date('Y-m-d', strtotime($request['Date'])) : $awards->date;
                $set_given_by_id = intval($request['GivenById']);
                $set_note = $request['Note'];
                $set_awards_id = intval($request['AwardsId']);

                // Rule 1: mirrors AddAward's guard, but the operative rank is the one
                // the row is being changed TO (award_id/kingdomaward_id after any
                // reclassification above), and the "held rank" that can justify an
                // unranked write must exclude this row's own (about-to-be-overwritten)
                // rank -- see RejectUnrankedLadderGrant()'s docblock.
                $rejection = $this->RejectUnrankedLadderGrant((int) $set_award_id, (int) $set_kingdomaward_id, (int) $awards->mundane_id, $set_rank, $set_awards_id);
                if ($rejection !== null) {
                    return $rejection;
                }

                // Order of the Zodiac (Award::IsMonthlyLadder()) reconciles to a month,
                // not a rank. The legacy rank -- whatever level the old system captured
                // -- must survive this write untouched, so `rank` is left out of the SQL
                // below entirely. Mirrors UpdateAward's own Zodiac branch: only write
                // zodiac_month when the caller actually supplied one, so a reconcile
                // that doesn't touch the month (or a caller that predates ZodiacMonth,
                // e.g. LadderGrantRuleTest's Rule-1-exemption coverage) can't be forced
                // to supply one just to stay a no-op on rank.
                $rank_sql = 'rank=' . intval($set_rank) . ', ';
                $zodiac_sql = '';
                if (Award::IsMonthlyLadder((int) $set_award_id)) {
                    $rank_sql = '';
                    if (array_key_exists('ZodiacMonth', $request)) {
                        $set_zodiac_month = (int) $request['ZodiacMonth'];
                        if ($set_zodiac_month !== 0 && !Award::IsValidZodiacMonth($set_zodiac_month)) {
                            return InvalidParameter('Choose a month between January and December.');
                        }
                        // yapo drops null from writes; 0 is the "no month recorded" value.
                        $zodiac_sql = 'zodiac_month=' . $set_zodiac_month . ', ';
                    }
                }

                // Snapshot prior state before the write so the audit-log diff renderer
                // has a real before/after pair for ReconcileAward (shares Player::UpdateAward's
                // diff case in Admin_auditlog.tpl).
                $_audit_prior   = $this->get_award($awards);
                $_audit_mundane = $awards->mundane_id;

                $sql = 'UPDATE ' . DB_PREFIX . 'awards SET kingdomaward_id=' . intval($set_kingdomaward_id) . ', award_id=' . intval($set_award_id) . ', custom_name=\'' . addslashes($set_custom_name) . '\', ' . $rank_sql . $zodiac_sql . 'date=\'' . addslashes($set_date) . '\', given_by_id=' . intval($set_given_by_id) . ', at_park_id=' . intval($new_at_park_id) . ', at_kingdom_id=' . intval($new_at_kingdom_id) . ', at_event_id=' . intval($new_at_event_id) . ', note=\'' . addslashes($set_note) . '\', by_whom_id=' . intval($mundane_id) . ' WHERE awards_id=' . intval($set_awards_id);
                $this->db->query($sql);

                // Re-fetch post-state for the audit diff.
                $_audit_after = $_audit_prior;
                $awards->clear();
                $awards->awards_id = $set_awards_id;
                if ($awards->find()) {
                    $_audit_after = $this->get_award($awards);
                }
                Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $_audit_mundane, $_audit_prior, $_audit_after);

                $this->bustPlayerProfileCaches((int) $_audit_mundane);

                return Success($set_awards_id);
            } else {
                return NoAuthorization();
            }
        } else {
            return InvalidParameter();
        }
    }

    private function get_award(& $awards)
    {
        $award = new stdClass();
        $award->awards_id = $awards->awards_id;
        $award->kingdomaward_id = $awards->kingdomaward_id;
        $award->mundane_id = $awards->mundane_id;
        $award->unit_id = $awards->unit_id;
        $award->park_id = $awards->park_id;
        $award->kingdom_id = $awards->kingdom_id;
        $award->team_id = $awards->team_id;
        $award->rank = $awards->rank;
        $award->date = $awards->date;
        $award->given_by_id = $awards->given_by_id;
        $award->note = $awards->note;
        $award->at_park_id = $awards->at_park_id;
        $award->at_kingdom_id = $awards->at_kingdom_id;
        $award->at_event_id = $awards->at_event_id;
        $award->custom_name = $awards->custom_name;
        $award->alias_award_id = $awards->alias_award_id;
        $award->award_id = $awards->award_id;
        return $award;
    }

    public function RemoveAward($request)
    {
        logtrace("RemoveAward()", $request);
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $awards = new yapo($this->db, DB_PREFIX . 'awards');
        $awards->clear();
        $awards->awards_id = $request['AwardsId'];
        if (valid_id($request['AwardsId']) && $awards->find()) {
            $mundane = $this->player_info($awards->mundane_id);
            if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $awards->mundane_id)) {
                return NoAuthorization(Legend::REFUSED);
            }
            if (valid_id($mundane_id)
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.award.manage', 'park', $mundane['ParkId'], AUTH_CREATE)) {

                Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', $awards->mundane_id, $this->get_award($awards));

                $awards->delete();
            } else {
                return NoAuthorization();
            }
        } else {
            return InvalidParameter();
        }
    }

    public function AddDues($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if (!valid_id($mundane_id)) {
            return NoAuthorization();
        }
        if (!valid_id($request['MundaneId'] ?? 0)) {
            return InvalidParameter('A player must be selected.');
        }
        if (Legend::isLegend((int)$request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }

        // Authorize against the target player's OWN park, never the ParkId that
        // came in on the request. That value arrives from a hidden form input,
        // so trusting it let an officer write a dues row for a player in a park
        // they hold no authority over -- and because the row was then stamped
        // with the attacker's park, the victim park never saw it while
        // RevokeDues (which authorizes on the *player's* park) refused to undo
        // it. RevokeDues is the correct model; this follows it.
        $thePlayer = $this->player_info($request['MundaneId']);
        if (!$thePlayer || !valid_id($thePlayer['ParkId'])) {
            return InvalidParameter('Cannot find player.');
        }

        if (!Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'park.dues.manage', 'park', $thePlayer['ParkId'], AUTH_EDIT)) {
            return NoAuthorization();
        }

        $dues = new yapo($this->db, DB_PREFIX . 'dues');
        $dues->clear();
        $dues->mundane_id = $request['MundaneId'];
        $dues->created_by = $mundane_id;
        $dues->created_on = date('Y-m-d');
        // Stamp the row with the player's real scope so the park that actually
        // holds the player can see and revoke it.
        $dues->park_id = $thePlayer['ParkId'];
        $dues->kingdom_id = $thePlayer['KingdomId'];
        $dues->dues_from = date('Y-m-d', strtotime($request['DuesFrom']));
        if (!empty($request['Months'])) {
            $n    = max(1, (int)$request['Months']);
            $unit = ($request['DuesPeriodType'] === 'week') ? 'weeks' : 'months';
            $dues->dues_until = date('Y-m-d', strtotime($request['DuesFrom'] . ' + ' . $n . ' ' . $unit));
            $dues->terms = $n;
        } else {
            $dues->dues_until = $this->determine_dues_until($thePlayer['KingdomId'], $request['DuesFrom'], $request['Terms']);
            $dues->terms = $request['Terms'];
        }
        $dues->dues_for_life = $request['DuesForLife'];
        $dues->save();

        Ork3::$Lib->dangeraudit->audit(
            __CLASS__ . "::" . __FUNCTION__,
            $request,
            'Player',
            (int)$request['MundaneId'],
            null,
            [
                'dues_id'       => (int)$dues->dues_id,
                'mundane_id'    => (int)$request['MundaneId'],
                'park_id'       => (int)$thePlayer['ParkId'],
                'kingdom_id'    => (int)$thePlayer['KingdomId'],
                'dues_from'     => $dues->dues_from,
                'dues_until'    => $dues->dues_until,
                'terms'         => $dues->terms,
                'dues_for_life' => (int)$dues->dues_for_life,
            ]
        );

        return Success($dues->dues_id);
    }

    private function determine_dues_until($kingdom_id, $dues_from = null, $terms = null)
    {
        $kconfig = Common::get_configs($kingdom_id);
        $dues_config = $kconfig['DuesPeriod'];
        $n = (int)$dues_config['Value']->Period * (int)$terms;
        $dues_until = date('Y-m-d', strtotime($dues_from . ' + ' . $n . ' ' . $dues_config['Value']->Type));
        return $dues_until;
    }

    public function GetDues($request)
    {
        // $request['MundaneId'] $request['ExcludeRevoked'] $request['Active']
        if (valid_id($request['MundaneId'])) {
            $this->dues->clear();
            $this->dues->mundane_id = $request['MundaneId'];
            $sql = "select * from ork_dues where mundane_id = $request[MundaneId]";

            if (!empty($request['ExcludeRevoked'])) {
                $this->dues->revoked = 0;
                $sql .= " and revoked = 0";
            }
            if (!empty($request['Active'])) {
                // ... wtf
                //$this->dues->dues_until_conjunction = ' AND ( `dues_for_life` = 1 OR ';
                //$this->dues->dues_until_term = "> '" . date('Y-m-d') . "') " . ' AND "" = ' ;
                $sql .= " and (dues_for_life = 1 or dues_until > '" . date('Y-m-d') . "')";
            }

            $this->db->clear();
            $this->db->mundane_id = $request['MundaneId'];
            $this->db->dues_until = date('Y-m-d');
            $dues = $this->db->query($sql);

            $duesReport = array();
            $now = time();
            if ($dues->size() > 0) {
                while ($dues->next()) {
                    if (!empty($request['Active']) && $now > strtotime($dues->dues_until) && $dues->dues_for_life == 0) {
                        continue;
                    }
                    $duesReport[] = array(
                            'DuesId' => $dues->dues_id,
                            'KingdomId' => $dues->kingdom_id,
                            'KingdomName' => $this->Kingdom->get_kingdom_name($dues->kingdom_id),
                            'ParkId' => $dues->kingdom_id,
                            'ParkName' => $this->Park->get_park_name($dues->park_id),
                            'DuesUntil' => $dues->dues_until,
                            'DuesFrom' => $dues->dues_from,
                            'DuesForLife' => $dues->dues_for_life,
                            'Revoked' => $dues->revoked
                        );
                }
            }
        }
        return $duesReport;
    }

    // TODO:
    public function RevokeDues($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $dues = new yapo($this->db, DB_PREFIX . 'dues');
        $dues->clear();
        $dues->dues_id = $request['DuesId'];
        if (valid_id($request['DuesId']) && $dues->find()) {
            $mundane = $this->player_info($dues->mundane_id);
            if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $dues->mundane_id)) {
                return NoAuthorization(Legend::REFUSED);
            }
            if (valid_id($mundane_id)
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'park.dues.manage', 'park', $mundane['ParkId'], AUTH_EDIT)) {
                $prior_state = [
                    'dues_id'       => (int)$dues->dues_id,
                    'mundane_id'    => (int)$dues->mundane_id,
                    'kingdom_id'    => (int)$dues->kingdom_id,
                    'park_id'       => (int)$dues->park_id,
                    'dues_from'     => $dues->dues_from,
                    'dues_until'    => $dues->dues_until,
                    'dues_for_life' => (int)$dues->dues_for_life,
                ];
                $dues->revoked = 1;
                $dues->revoked_on = date('Y-m-d');
                $dues->revoked_by = $mundane_id;
                $dues->save();
                Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', (int)$dues->mundane_id, $prior_state);
                return Success($dues->dues_id);
            } else {
                return NoAuthorization();
            }
        } else {
            return InvalidParameter();
        }
    }

    public function AddAwardRecommendation($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        $this->mundane->clear();
        $this->mundane->mundane_id = $request['MundaneId'];
        if (!$this->mundane->find()) {
            return InvalidParameter();
        }
        // Only the profile page (FromProfile) may recommend a Legend: it is how friends honor them.
        if (empty($request['FromProfile']) && Legend::isLegend((int)$request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        $recipient = array( 'KingdomId' => $this->mundane->kingdom_id, 'ParkId' => $this->mundane->park_id );

        // Monarchy Only: the level comes from the creator's HIGHEST authority over the
        // recipient (kingdom officer → 2, park officer → 1). A request for it from
        // anyone else is refused outright rather than silently saved as public.
        $monarchyOnly = 0;
        if (!empty($request['MonarchyOnly'])) {
            $monarchyOnly = Ork3::$Lib->recommendationvisibility->creatorLevel((int)$mundane_id, (int)$request['MundaneId']);
            if ($monarchyOnly === 0) {
                return InvalidParameter("Only officers of this player's park or kingdom can mark a recommendation Monarchy Only.");
            }
        }

        if (valid_id($request['AwardId'])) {
            list($request['KingdomAwardId'], $request['AwardId']) = Ork3::$Lib->award->LookupAward(array('KingdomId' => $recipient['KingdomId'], 'AwardId' => $request['AwardId']));
        } elseif (valid_id($request['KingdomAwardId'])) {
            list($kingdom_id, $request['AwardId']) = Ork3::$Lib->award->LookupKingdomAward(array('KingdomAwardId' => $request['KingdomAwardId']));
        } else {
            return InvalidParameter();
        }

        // Zodiac positions are months, not levels. Validate before any of the
        // rank/dedup checks below, which all assume a nonzero rank means a level.
        $zodiacMonth = 0;
        if (Award::IsMonthlyLadder((int) $request['AwardId'])) {
            $zodiacMonth = (int) ($request['ZodiacMonth'] ?? 0);
            if ($zodiacMonth !== 0 && !Award::IsValidZodiacMonth($zodiacMonth)) {
                return InvalidParameter('Choose a month between January and December.');
            }
        }

        // Block recommendations for a ladder the player has already topped out on
        // (either via the Master-peerage companion award or by holding the ladder's max rank).
        // Also block direct recommendations for a Master peerage the player already holds.
        $ladderMap  = Award::GetLadderMasterMap();
        $recAwardId = (int)$request['AwardId'];
        $persona    = $this->mundane->persona;
        $mid        = (int)$request['MundaneId'];

        // Build reverse map: master_award_id => ['MasterName' => ...]
        $masterNameById = [];
        foreach ($ladderMap as $lid => $lInfo) {
            foreach ((array)$lInfo['MasterAwardIds'] as $mAid) {
                $masterNameById[(int)$mAid] = $lInfo['MasterName'];
            }
        }

        // Case A: recommending a Master peerage the player already holds (any kingdomaward)
        if ($recAwardId > 0 && isset($masterNameById[$recAwardId])) {
            $this->db->clear();
            $held = $this->db->query(
                "select a.awards_id from " . DB_PREFIX . "awards a
				 where a.mundane_id = {$mid} and a.award_id = {$recAwardId} limit 1"
            );
            if ($held !== false && $held->size() > 0) {
                return InvalidParameter($persona . ' has already achieved the rank of ' . $masterNameById[$recAwardId] . '. Maybe consider recommending for a different award?');
            }
        }

        // Case B: recommending a ladder where the player has topped out or holds the Master peerage.
        // Zodiac is exempt: its twelve positions are months, not ranks, so there is no
        // "top" to reach — a month can be granted or recommended again, indicated, never
        // blocked. (Case A above still applies to Zodiac: a direct recommendation for
        // Master Zodiac when the player already holds it is still a genuine duplicate.)
        if (isset($ladderMap[$recAwardId]) && !Award::IsMonthlyLadder($recAwardId)) {
            $info = $ladderMap[$recAwardId];

            $masterIdsCsv = implode(',', array_map('intval', $info['MasterAwardIds']));
            $this->db->clear();
            $masterHeld   = $this->db->query(
                "select a.awards_id from " . DB_PREFIX . "awards a
				 where a.mundane_id = {$mid} and a.award_id in ({$masterIdsCsv}) limit 1"
            );
            if ($masterHeld !== false && $masterHeld->size() > 0) {
                return InvalidParameter($persona . ' has already achieved the rank of ' . $info['MasterName'] . '. Maybe consider recommending for a different award?');
            }

            $maxRank   = (int)$info['MaxRank'];
            $this->db->clear();
            $topResult = $this->db->query(
                "select max(a.rank) as max_rank from " . DB_PREFIX . "awards a
				 where a.mundane_id = {$mid} and a.award_id = {$recAwardId}"
            );
            if ($topResult !== false && $topResult->size() > 0 && $topResult->next() && (int)$topResult->max_rank >= $maxRank) {
                return InvalidParameter($persona . ' has already reached the top rank of ' . $info['LadderName'] . '. Maybe consider recommending for a different award?');
            }
        }

        // Custom awards (is_ladder = 0 AND is_title = 0) and the "Custom Title"
        // sentinel allow unlimited duplicates and unlimited recommendations —
        // their real name is free-text entered at grant time and is never stored
        // on the recommendation row, so the dedup check (which keys on the shared
        // kingdomaward_id) would wrongly block genuinely different customs.
        //
        // is_ladder here must be the EFFECTIVE flag (Award::LadderSql()), not the
        // bare official a.is_ladder column: a kingdom can raise a shared catalog
        // award (e.g. "Custom Award") to ladder status via ka.is_ladder=1 without
        // ever touching the official row, and that kingdom ladder must not be
        // misdetected as a custom award — doing so would exempt it from the
        // duplicate-recommendation guard every official ladder gets.
        $isCustomAward = false;
        $isCustomTitle = false;
        $this->db->clear();
        $awardMeta = $this->db->query(
            "SELECT a.name, " . Award::LadderSql('ka', 'a') . " AS is_ladder, a.is_title
			 FROM " . DB_PREFIX . "award a
			 LEFT JOIN " . DB_PREFIX . "kingdomaward ka ON ka.kingdomaward_id = " . (int)$request['KingdomAwardId'] . "
			 WHERE a.award_id = " . (int)$request['AwardId'] . " LIMIT 1"
        );
        if ($awardMeta && $awardMeta->next()) {
            $isCustomAward = ((int)$awardMeta->is_ladder === 0 && (int)$awardMeta->is_title === 0);
            $isCustomTitle = ((int)$awardMeta->is_title === 1 && $awardMeta->name === 'Custom Title');
        }

        // Check for existing award rank (ladder awards only — custom awards and
        // titles have rank = 0 and may legitimately be held multiple times).
        $check_rank = 0;
        if (trimlen($request['Rank']) > 0) {
            $check_rank = $request['Rank'];
        }
        if ($check_rank > 0) {
            $existingAward = new yapo($this->db, DB_PREFIX . 'awards');
            $existingAward->clear();
            $existingAward->kingdomaward_id = $request['KingdomAwardId'];
            $existingAward->mundane_id = $request['MundaneId'];
            $existingAward->rank = $check_rank;
            $existingAward->find();
            if ($existingAward->awards_id) {
                return InvalidParameter('They already have that award.');
            }
        }

        // Check for duplicate recommendations from the same user
        // (skipped for custom awards and custom titles — see note above).
        if (!$isCustomAward && !$isCustomTitle) {
            $dupeRec = new yapo($this->db, DB_PREFIX . 'recommendations');
            $dupeRec->clear();
            $dupeRec->kingdomaward_id = $request['KingdomAwardId'];
            $dupeRec->mundane_id = $request['MundaneId'];
            $dupeRec->recommended_by_id = $mundane_id;
            // For a monthly ladder the MONTH is the identity, not the rank. The
            // write below stores rank = 0 for every Zodiac recommendation, so
            // keying this guard on rank alone collapses all twelve months onto a
            // single key -- recommend January, then March, and March is refused
            // with "You already recommended that award and level." Keying on the
            // month restores the per-month distinction the pre-branch rank
            // carried. Legacy rows (rank 1..12, zodiac_month 0) cannot false-match
            // this (rank 0, zodiac_month 1..12) pair, so nothing new is blocked;
            // and repeating the SAME month is still refused, which is correct --
            // the dedupe is per-recommender, and repeat GRANTS remain legal.
            if (Award::IsMonthlyLadder((int) $request['AwardId'])) {
                $dupeRec->rank = 0;
                $dupeRec->zodiac_month = $zodiacMonth;
            } elseif (trimlen($request['Rank']) > 0) {
                $dupeRec->rank = $request['Rank'];
            } else {
                $dupeRec->rank = 0;
            }
            if ($dupeRec->find()) {
                do {
                    if (!$dupeRec->deleted_at) {
                        return InvalidParameter('You already recommended that award and level.');
                    }
                } while ($dupeRec->next());
            }
        }

        if (valid_id($mundane_id)) {
            $awardRec = new yapo($this->db, DB_PREFIX . 'recommendations');
            $awardRec->clear();
            $awardRec->kingdomaward_id = $request['KingdomAwardId'];
            $awardRec->award_id = $request['AwardId'];
            $awardRec->mundane_id = $request['MundaneId'];
            if (Award::IsMonthlyLadder((int) $request['AwardId'])) {
                // Zodiac positions are months, not levels. Write the month; never
                // the rank -- mirrors AddAward's create-path write.
                $awardRec->rank = 0;
                $awardRec->zodiac_month = $zodiacMonth;
            } else {
                $awardRec->rank = $check_rank;
            }
            $awardRec->date_recommended = date('Y-m-d');
            $awardRec->recommended_by_id = $mundane_id;
            $awardRec->reason = $request['Reason'];
            $awardRec->mask_giver = !empty($request['Anonymous']) ? 1 : 0;
            $awardRec->monarchy_only = $monarchyOnly;
            $awardRec->save();
            $this->bust_player_award_recs_cache($request['MundaneId']);
            return Success('Recommendation Added!');
        } else {
            return NoAuthorization();
        }
    }

    public function SnoozeAwardRecommendation($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        $rec_id = (int)($request['RecommendationsId'] ?? 0);
        if (!$rec_id) {
            return InvalidParameter();
        }
        if ($this->rec_hidden_from((int)$mundane_id, $rec_id)) {
            return InvalidParameter('Recommendation not found.');
        }

        $awardRec = new yapo($this->db, DB_PREFIX . 'recommendations');
        $awardRec->clear();
        $awardRec->recommendations_id = $rec_id;
        if (!$awardRec->find()) {
            return InvalidParameter('Recommendation not found.');
        }

        // Auth: may manage recommendations for the recipient's park
        $recipientInfo = $this->player_info($awardRec->mundane_id);
        if (!Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.recommendation.manage', 'park', $recipientInfo['ParkId'], AUTH_EDIT)) {
            return NoAuthorization();
        }

        // Resolve the monarchy of the scope the officer is MANAGING, not the recipient's
        // park: a kingdom-scope snooze must be lifted by a Coronation, not by an unrelated
        // local park election. Callers that know their scope pass it; anything that does
        // not falls back to the recipient's park (the historical behavior).
        $scopeParkId    = isset($request['ScopeParkId']) ? (int)$request['ScopeParkId'] : -1;
        $scopeKingdomId = isset($request['ScopeKingdomId']) ? (int)$request['ScopeKingdomId'] : 0;
        if ($scopeParkId < 0) {
            $scopeParkId    = (int)$recipientInfo['ParkId'];
            $scopeKingdomId = 0;
        }
        if ($scopeKingdomId <= 0) {
            $scopeKingdomId = (int)$recipientInfo['KingdomId'];
            if ($scopeParkId > 0) {
                $this->db->Clear();
                $pk = $this->db->query("SELECT kingdom_id FROM " . DB_PREFIX . "park WHERE park_id = {$scopeParkId}");
                if ($pk && $pk->size() > 0 && $pk->next()) {
                    $scopeKingdomId = (int)$pk->kingdom_id;
                }
            }
        }

        // The scope arrives from the ROUTE, and the auth check above only proves authority
        // over the RECIPIENT's park — nothing tied the two together, so a caller could pin a
        // snooze to an unrelated kingdom's Crown, where it would never lift. Validate here
        // rather than in each controller: this also covers the park route and the bulk
        // endpoint, which share this one entry point.
        //
        // PRINCIPALITY DECISION (concern 4): a parent-kingdom manager sees principality
        // recipients folded in by GetStatsKingdomIds, and snoozing one pins it to the PARENT
        // kingdom's Crown. That is deliberate — the snooze means "not for THIS court's next
        // agenda", and the court doing the reviewing is the parent kingdom's. So the parent
        // kingdom is an accepted scope alongside the recipient's own kingdom, and nothing
        // else is.
        // The READ side is scope-agnostic and follows from this: $snoozedExpr resolves the
        // seat from the stored scope regardless of who is looking, so a rec the parent
        // snoozed also reads as snoozed in the PRINCIPALITY's own Manager and lifts only at
        // the parent's Coronation — which the principality's own officers cannot cycle. That
        // is not a regression (snooze state was equally global before this change), but it is
        // the half of the decision a future reader will trip on, so it is written down here.
        $recipientKingdomId = (int)$recipientInfo['KingdomId'];
        $allowedKingdomIds  = [$recipientKingdomId];
        if ($recipientKingdomId > 0) {
            $this->db->Clear();
            $pk = $this->db->query("SELECT parent_kingdom_id FROM " . DB_PREFIX . "kingdom WHERE kingdom_id = {$recipientKingdomId}");
            if ($pk && $pk->size() > 0 && $pk->next() && (int)$pk->parent_kingdom_id > 0) {
                $allowedKingdomIds[] = (int)$pk->parent_kingdom_id;
            }
        }
        if (!in_array($scopeKingdomId, $allowedKingdomIds, true)) {
            return InvalidParameter('Snooze scope does not match this recommendation.');
        }
        // A park scope must likewise be the recipient's own park; any other park's
        // monarchy is as unrelated as another kingdom's Crown.
        if ($scopeParkId > 0 && $scopeParkId !== (int)$recipientInfo['ParkId']) {
            return InvalidParameter('Snooze scope does not match this recommendation.');
        }

        // ORDER BY officer_id DESC LIMIT 1: a seat can carry more than one officer row,
        // and MAX(mundane_id) picked an arbitrary one.
        $this->db->Clear();
        $sql = "SELECT
			COALESCE((SELECT o.mundane_id FROM " . DB_PREFIX . "officer o WHERE o.kingdom_id = {$scopeKingdomId} AND o.park_id = {$scopeParkId} AND o.role IN (" . self::officerRoleInSql('Monarch') . ") ORDER BY o.officer_id DESC LIMIT 1), 0) AS monarch_id,
			COALESCE((SELECT o.mundane_id FROM " . DB_PREFIX . "officer o WHERE o.kingdom_id = {$scopeKingdomId} AND o.park_id = {$scopeParkId} AND o.role IN (" . self::officerRoleInSql('Regent') . ") ORDER BY o.officer_id DESC LIMIT 1), 0) AS regent_id";
        $r = $this->db->query($sql);
        $monarch_id = 0;
        $regent_id = 0;
        if ($r && $r->size() > 0 && $r->next()) {
            $monarch_id = (int)$r->monarch_id;
            $regent_id  = (int)$r->regent_id;
        }

        // A snooze lifts when the snapshotted seats change, and the IsSnoozed recompute
        // COALESCEs a missing seat to 0 — so a snapshot of (0, 0) taken while both seats
        // are vacant compares equal forever and the snooze can never lift. Refuse it with
        // a message instead of writing a permanent hide.
        if ($monarch_id === 0 && $regent_id === 0) {
            return InvalidParameter('No Monarch or Regent is recorded for this scope, so a snooze could never expire. Record the Crown first.');
        }

        $awardRec->snoozed_by_id      = $mundane_id;
        $awardRec->snoozed_monarch_id = $monarch_id;
        $awardRec->snoozed_regent_id  = $regent_id;
        // Persist WHICH throne was snapshotted so the IsSnoozed recomputes read the same seat.
        $awardRec->snoozed_kingdom_id = $scopeKingdomId;
        $awardRec->snoozed_park_id    = $scopeParkId;
        $awardRec->save();
        // The Kingdom/Park recommendation tabs read a 5-minute cached list; without
        // this the "snoozed" state lags the button by up to five minutes there.
        $this->bust_player_award_recs_cache((int)$awardRec->mundane_id);
        return Success('Recommendation snoozed.');
    }

    public function UnsnoozeAwardRecommendation($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        $rec_id = (int)($request['RecommendationsId'] ?? 0);
        if (!$rec_id) {
            return InvalidParameter();
        }
        if ($this->rec_hidden_from((int)$mundane_id, $rec_id)) {
            return InvalidParameter('Recommendation not found.');
        }

        $awardRec = new yapo($this->db, DB_PREFIX . 'recommendations');
        $awardRec->clear();
        $awardRec->recommendations_id = $rec_id;
        if (!$awardRec->find()) {
            return InvalidParameter('Recommendation not found.');
        }

        // Same gate as SnoozeAwardRecommendation.
        $recipientInfo = $this->player_info($awardRec->mundane_id);
        if (!Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.recommendation.manage', 'park', $recipientInfo['ParkId'], AUTH_EDIT)) {
            return NoAuthorization();
        }

        // yapo's save() skips null-valued fields (isset() guard in YapoSave), so
        // assigning null above never cleared these columns and unsnooze silently
        // no-op'd. Clear them with a direct UPDATE instead.
        $this->db->Clear();
        $this->db->query(
            "UPDATE " . DB_PREFIX . "recommendations
			 SET snoozed_by_id = NULL, snoozed_monarch_id = NULL, snoozed_regent_id = NULL,
			     snoozed_kingdom_id = NULL, snoozed_park_id = NULL
			 WHERE recommendations_id = " . (int)$rec_id
        );
        $this->bust_player_award_recs_cache((int)$awardRec->mundane_id);
        return Success('Recommendation unsnoozed.');
    }

    // Pass-to-local toggle: a kingdom/principality officer delegates this recommendation to
    // the recipient's home park to award (intent signal). Authority: player.recommendation.manage
    // over the recipient's kingdom, legacy kingdom CREATE (the principality-auth traversal also
    // lets a parent-kingdom officer through). Raw UPDATE (not yapo) so we can null the by/at columns on un-pass.
    public function SetRecommendationPassedToLocal($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        $rec_id = (int)($request['RecommendationsId'] ?? 0);
        if (!$rec_id) {
            return InvalidParameter();
        }
        $passed = !empty($request['Passed']) ? 1 : 0;
        if ($this->rec_hidden_from((int)$mundane_id, $rec_id)) {
            return InvalidParameter('Recommendation not found.');
        }

        $awardRec = new yapo($this->db, DB_PREFIX . 'recommendations');
        $awardRec->clear();
        $awardRec->recommendations_id = $rec_id;
        if (!$awardRec->find()) {
            return InvalidParameter('Recommendation not found.');
        }

        $recipientInfo = $this->player_info($awardRec->mundane_id);
        $kingdom_id = (int)($recipientInfo['KingdomId'] ?? 0);
        if (!Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.recommendation.manage', 'kingdom', $kingdom_id, AUTH_CREATE)) {
            return NoAuthorization();
        }

        // Read before the write: only a recommendation that was not already passed
        // down is news to the park's officers.
        $wasPassed = (int)$awardRec->passed_to_local === 1;

        $this->db->Clear();
        if ($passed) {
            $this->db->query("UPDATE " . DB_PREFIX . "recommendations
				SET passed_to_local = 1, passed_to_local_by = " . (int)$mundane_id . ", passed_to_local_at = NOW()
				WHERE recommendations_id = " . $rec_id);
            if (!$wasPassed) {
                try {
                    Ork3::$Lib->notification->notifyRecommendationPassedDown($rec_id, (int)$mundane_id);
                } catch (\Throwable $e) { /* best-effort */
                }
            }
        } else {
            $this->db->query("UPDATE " . DB_PREFIX . "recommendations
				SET passed_to_local = 0, passed_to_local_by = NULL, passed_to_local_at = NULL
				WHERE recommendations_id = " . $rec_id);
        }

        // Passing a Monarchy Only rec down (or back up) changes its effective level,
        // i.e. which officers may see it: open Court Planner lines must re-fetch.
        if ((int)$awardRec->monarchy_only !== 0) {
            Ork3::$Lib->court->bumpOpenLinesForRec($rec_id);
        }
        $this->bust_player_award_recs_cache((int)$awardRec->mundane_id);
        if (isset(Ork3::$Lib->dangeraudit)) {
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', (int)$awardRec->mundane_id, ['passed_to_local' => $passed]);
        }
        return Success('Recommendation pass-to-local updated.');
    }

    // Monarchy Only toggle from the Recommendations Manager. Hide: the level is the
    // actor's highest authority over the recipient, and never lowers an existing
    // hide (GREATEST) — a park officer re-hiding a passed-down kingdom rec must not
    // turn it into a park-level one that un-passing could no longer restore.
    // Unhide: only an officer at the rec's STORED level (authorship is not enough
    // to lift an officer's hide, and a passed-down kingdom hide stays the kingdom's).
    //
    // What the answer reveals. Only an officer over the recipient (or an ORK admin)
    // can ever change this flag, and only on a rec they can see. Everyone else — a
    // non-officer, the recipient, an author who is not an officer, a park officer
    // facing a kingdom-level hide (not passed down) — gets EXACTLY the response a
    // nonexistent id gets, before the rec's state is consulted. So the method tells
    // them nothing: not whether the id exists, not whether it is hidden. An officer
    // who can see the rec gets real answers (Success, "already visible", or the
    // stored-level refusal for a passed-down kingdom hide they can see but not lift);
    // none of those tell them anything their own Recs Manager does not already show.
    public function SetRecommendationMonarchyOnly($request)
    {
        if (($mundane_id = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '')) === 0) {
            return NoAuthorization();
        }
        $rec_id = (int)($request['RecommendationsId'] ?? 0);
        if (!$rec_id) {
            return InvalidParameter();
        }
        $vis   = Ork3::$Lib->recommendationvisibility;
        $rec   = $vis->loadRec($rec_id);
        $level = ($rec === null || $mundane_id === $rec['MundaneId'])
            ? 0
            : $vis->officerLevel($mundane_id, $rec['KingdomId'], $rec['ParkId']);
        if ($rec === null || $level === 0 || !$vis->canSee($mundane_id, $rec)) {
            return InvalidParameter('Recommendation not found.');
        }
        if (!empty($request['Hidden'])) {
            $set = 'monarchy_only = GREATEST(monarchy_only, ' . $level . ')';
        } else {
            if ($rec['MonarchyOnly'] === 0) {
                return Success('Recommendation is already visible.');
            }
            if (!$vis->canManageHidden($mundane_id, $rec)) {
                return NoAuthorization('Only an officer who can see this recommendation at its level can make it visible.');
            }
            $set = 'monarchy_only = 0';
        }
        $this->db->Clear();
        $this->db->Execute('UPDATE ' . DB_PREFIX . 'recommendations SET ' . $set . ' WHERE recommendations_id = ' . $rec_id);
        // Open Court Planners drawn from this rec must re-fetch it (and refuse stale
        // writes still carrying the reason they rendered while it was public).
        Ork3::$Lib->court->bumpOpenLinesForRec($rec_id);

        $this->bust_player_award_recs_cache($rec['MundaneId'], $rec['KingdomId'], $rec['ParkId']);
        if (isset(Ork3::$Lib->dangeraudit)) {
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . __FUNCTION__, $request, 'Player', $rec['MundaneId'], ['monarchy_only' => !empty($request['Hidden']) ? 1 : 0]);
        }
        return Success('Recommendation visibility updated.');
    }

    /**
     * SQL IN() body matching both stored forms of an officer role ('Monarch' and
     * 'monarch'): the officer position migration canonicalized ork_officer.role.
     */
    private static function officerRoleInSql($role)
    {
        return implode(',', array_map(function ($v) {
            return "'" . str_replace("'", "''", (string)$v) . "'";
        }, PermissionRegistry::OfficerRoleVariants([$role])));
    }

    /**
     * Monarchy Only gate for a write that acts on ONE recommendation by id: true when
     * the rec exists, is Monarchy Only, and $viewer (the TOKEN's user) may not see it.
     * Callers check it first and answer with their own "not found" response, so a
     * hidden rec is indistinguishable from a missing one to anyone outside its
     * audience — including the recipient. Private, and underscored: never JSON-callable.
     */
    private function rec_hidden_from(int $viewer, int $rec_id): bool
    {
        $vis = Ork3::$Lib->recommendationvisibility;
        $rec = $vis->loadRec($rec_id);

        return $rec !== null && !$vis->canSee($viewer, $rec);
    }

    // Authorization and attribution both come from the TOKEN. RequestedBy is
    // caller-supplied and this method is reachable through the public JSON service,
    // so it is ignored here: trusting it let any logged-in user dismiss any
    // recommendation by claiming to be its author or recipient, and forge deleted_by
    // and the Granted notification's actor.
    //
    // This is a DISMISSAL, always. A caller-sent Granted flag is ignored: "granted"
    // is recorded only by the private grant path (grant_recommendation), which
    // requires a live award on the permanent record to back it.
    public function DeleteAwardRecommendation($request)
    {
        if (($mundane_id = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        $awardRec = $this->load_rec_for_close($mundane_id, (int)($request['RecommendationsId'] ?? 0));
        if (is_array($awardRec)) {
            return $awardRec;
        }

        // Already closed: leave it as it was closed. Re-stamping would let a stale
        // Dismiss (a tab opened before the grant) relabel a granted rec as dismissed.
        if ((int)$awardRec->deleted_by > 0) {
            return Success('Already closed');
        }

        $this->soft_dismiss_recommendation($awardRec, $mundane_id, false, $request, __FUNCTION__);
        return Success('Recommendation Removed!');
    }

    /**
     * Load one rec for a token-authorized close (dismiss or cluster grant). Returns the
     * loaded yapo, or the error response to return. A Monarchy Only rec this viewer may
     * not see answers exactly like a missing one, before any other check: the
     * recipient must not be able to close (or probe for) a hidden rec about themselves.
     * Authority: park CREATE over the recipient's park, or the rec's giver/recipient.
     */
    private function load_rec_for_close(int $mundane_id, int $rec_id)
    {
        if (!valid_id($rec_id) || $this->rec_hidden_from($mundane_id, $rec_id)) {
            return InvalidParameter('There was a problem with the request.');
        }

        $awardRec = new yapo($this->db, DB_PREFIX . 'recommendations');
        $awardRec->clear();
        $awardRec->recommendations_id = $rec_id;
        if (!$awardRec->find()) {
            return InvalidParameter('There was a problem with the request.');
        }

        $recipientInfo = $this->player_info($awardRec->mundane_id);
        $can_close = Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.recommendation.manage', 'park', $recipientInfo['ParkId'], AUTH_CREATE)
            || $mundane_id === (int)$awardRec->recommended_by_id
            || $mundane_id === (int)$awardRec->mundane_id;
        if (!$can_close) {
            return InvalidParameter('Only the giver, recipient, or Admin may dismiss a recommendation.');
        }
        return $awardRec;
    }

    /**
     * The close itself, shared by DeleteAwardRecommendation (dismiss) and
     * grant_recommendation (grant): Granted notification first, then the soft delete,
     * audit, seconds cascade and cache bust.
     *
     * A grant and a dismissal are both soft deletes; `resolution` is what tells them
     * apart ('granted' / 'dismissed'), so the closed-recs views can label a granted
     * rec as granted and refuse to Restore it (see RestoreAwardRecommendation).
     * Only grant_recommendation may pass $granted = true, with the backing award as
     * $granted_awards_id (stored so the closed-recs views can link the award).
     */
    private function soft_dismiss_recommendation($awardRec, int $actor, bool $granted, array $request, string $fn, int $granted_awards_id = 0)
    {
        $prior_rec = [
            'recommendations_id' => (int)$awardRec->recommendations_id,
            'mundane_id'         => (int)$awardRec->mundane_id,
            'kingdomaward_id'    => (int)$awardRec->kingdomaward_id,
            'award_id'           => (int)$awardRec->award_id,
            'rank'               => (int)$awardRec->rank,
            'recommended_by_id'  => (int)$awardRec->recommended_by_id,
            'date_recommended'   => $awardRec->date_recommended,
            'reason'             => $awardRec->reason,
        ];
        $cascade_at = date('Y-m-d H:i:s');
        // Granted: notify advocates BEFORE the rec/seconds soft-delete.
        if ($granted) {
            try {
                Ork3::$Lib->notification->notifyRecommendationGranted(
                    (int)$awardRec->recommendations_id,
                    $actor
                );
            } catch (\Throwable $e) { /* best-effort */
            }
        }
        $awardRec->deleted_by = $actor;
        $awardRec->deleted_at = $cascade_at;
        $awardRec->resolution = $granted ? self::REC_RESOLUTION_GRANTED : self::REC_RESOLUTION_DISMISSED;
        $awardRec->granted_awards_id = $granted ? max(0, $granted_awards_id) : 0;
        $awardRec->save();
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . $fn, $request, 'Player', (int)$awardRec->mundane_id, $prior_rec);
        // Cascade soft-delete to any active seconds on this recommendation.
        $this->db->Clear();
        $this->db->query("UPDATE " . DB_PREFIX . "recommendation_seconds SET deleted_at = '" . $cascade_at . "', deleted_by = " . $actor . " WHERE recommendations_id = " . (int)$awardRec->recommendations_id . " AND deleted_at IS NULL");
        $this->bust_player_award_recs_cache((int)$awardRec->mundane_id);
    }

    /**
     * awards_id of a live award on the permanent record that backs granting this rec,
     * or 0. The one definition of "an award backs this recommendation" (the
     * resolution backfill migration applies the same rule in SQL):
     *   - same recipient, not revoked (a revoked award is moved off mundane_id and
     *     flagged revoked, so both are checked);
     *   - same kingdomaward, or the same canonical award (a rec for a kingdom's alias
     *     of an award is backed by the canonical award given under another row),
     *     except the generic Custom Award / Custom Title ids;
     *   - ladder: award rank >= rec rank (a rec with rank 0 matches any rank);
     *   - given or entered on/after the rec: GREATEST(date, DATE(entered_at)) >=
     *     date_recommended, so a backdated court entry still backs a rec made before
     *     it was keyed in, but an award held before the rec was written does not.
     * $only_awards_id restricts the test to that one award (AddAward's own row).
     */
    private function backing_award_id($awardRec, int $only_awards_id = 0): int
    {
        $mid  = (int)$awardRec->mundane_id;
        $ka   = (int)$awardRec->kingdomaward_id;
        $aid  = (int)$awardRec->award_id;
        $rank = (int)$awardRec->rank;
        $date = (string)$awardRec->date_recommended;
        if ($mid <= 0 || $ka <= 0) {
            return 0;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
            $date = '0000-00-00';
        }
        $date = substr($date, 0, 10);
        // Custom Award / Custom Title share one canonical id across unrelated honours.
        $canonical = $aid > 0 && !in_array($aid, AwardProvenance::GENERIC_AWARD_IDS, true);
        $sql = 'SELECT a.awards_id FROM ' . DB_PREFIX . 'awards a
			 WHERE a.mundane_id = ' . $mid . '
			   AND COALESCE(a.revoked, 0) = 0
			   AND (a.kingdomaward_id = ' . $ka . ($canonical ? ' OR a.award_id = ' . $aid : '') . ')
			   ' . ($rank > 0 ? 'AND a.rank >= ' . $rank : '') . '
			   AND GREATEST(a.date, IF(a.entered_at > \'1000-01-01\', DATE(a.entered_at), a.date)) >= \'' . $date . '\'
			   ' . ($only_awards_id > 0 ? 'AND a.awards_id = ' . $only_awards_id : '') . '
			 ORDER BY a.awards_id DESC LIMIT 1';
        $this->db->Clear();
        $rs = $this->db->DataSet($sql);
        if ($rs && $rs->Next()) {
            return (int)$rs->awards_id;
        }
        return 0;
    }

    /**
     * THE grant path: the only way a recommendation is recorded as 'granted'. Callers
     * authorize first (AddAward's own authority, load_rec_for_close, or the court line).
     * Requires a backing award (backing_award_id); without one the rec is left exactly
     * as it is and the reason is returned, so nothing is ever labelled granted that
     * the permanent record does not show.
     *
     *   - live rec      -> closed as granted (advocates notified, seconds cascaded);
     *   - already granted -> nothing to do;
     *   - closed as dismissed (or unlabelled legacy) -> RELABELLED granted. deleted_by /
     *     deleted_at are re-stamped to the granter / now so the closed-recs panel's
     *     "Granted by X on D" is true (keeping the dismisser would credit them with the
     *     grant). No second notification: the rec's advocates already had their
     *     closure, and its seconds stay as the dismissal left them.
     *
     * Returns ['ok' => bool, 'changed' => bool, 'error' => string].
     */
    private function grant_recommendation($awardRec, int $actor, array $auditRequest, string $fn, int $only_awards_id = 0): array
    {
        $closed = (int)$awardRec->deleted_by > 0;
        if ($closed && (string)$awardRec->resolution === self::REC_RESOLUTION_GRANTED) {
            // A grant recorded before granted_awards_id existed (and missed by the
            // backfill) picks up its award link the next time it is granted again.
            if ((int)$awardRec->granted_awards_id <= 0 && ($backing = $this->backing_award_id($awardRec, $only_awards_id)) > 0) {
                $this->db->Clear();
                $this->db->Execute('UPDATE ' . DB_PREFIX . 'recommendations SET granted_awards_id = ' . (int)$backing
                    . ' WHERE recommendations_id = ' . (int)$awardRec->recommendations_id . ' AND granted_awards_id = 0');
            }
            return ['ok' => true, 'changed' => false, 'error' => ''];
        }
        $backing = $this->backing_award_id($awardRec, $only_awards_id);
        if ($backing <= 0) {
            return ['ok' => false, 'changed' => false, 'error' => 'no award on the player\'s record backs it (a different award, a lower rank, or given before the recommendation)'];
        }
        $auditRequest['BackingAwardsId'] = $backing;
        if (!$closed) {
            $this->soft_dismiss_recommendation($awardRec, $actor, true, $auditRequest, $fn, $backing);
            return ['ok' => true, 'changed' => true, 'error' => ''];
        }

        $rec_id = (int)$awardRec->recommendations_id;
        $prior_rec = [
            'recommendations_id' => $rec_id,
            'mundane_id'         => (int)$awardRec->mundane_id,
            'kingdomaward_id'    => (int)$awardRec->kingdomaward_id,
            'rank'               => (int)$awardRec->rank,
            'deleted_at'         => $awardRec->deleted_at,
            'deleted_by'         => (int)$awardRec->deleted_by,
            'resolution'         => (string)$awardRec->resolution,
        ];
        $this->db->Clear();
        $this->db->Execute(
            "UPDATE " . DB_PREFIX . "recommendations
			    SET resolution = '" . self::REC_RESOLUTION_GRANTED . "', granted_awards_id = " . (int)$backing . ", deleted_by = " . (int)$actor . ", deleted_at = '" . date('Y-m-d H:i:s') . "'
			  WHERE recommendations_id = " . $rec_id . "
			    AND deleted_by > 0
			    AND (resolution IS NULL OR resolution <> '" . self::REC_RESOLUTION_GRANTED . "')"
        );
        $auditRequest['Relabel'] = 1;
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . $fn, $auditRequest, 'Player', (int)$awardRec->mundane_id, $prior_rec);
        $this->bust_player_award_recs_cache((int)$awardRec->mundane_id);
        return ['ok' => true, 'changed' => true, 'error' => ''];
    }

    /**
     * Grant the recommendation a court line was drawn from, when that line commits.
     * In-process only — Court::commitStagedAward calls it after AddAward saved the
     * line's award; the underscore keeps it off the JSON service (JsonServer refuses
     * any method name containing "_"). It deliberately skips the Monarchy Only
     * refusal: the court line itself authorizes acting on ITS OWN rec (a kingdom
     * officer put it there), and without this a park court that grants a kingdom-level
     * hide left the rec live, so it could be granted again. Only that one rec id, and
     * only when it is about the line's recipient. Goes through grant_recommendation, so
     * it needs a backing award, and relabels a rec dismissed before the court granted
     * it. Siblings still go through the token-authorized ResolveRecommendationCluster.
     * $line_awards_id is the award the line just committed: tried first so the rec
     * links to THAT award, falling back to any backing award on the record.
     * Returns true when the rec is (now) granted.
     */
    public function resolve_court_line_recommendation($rec_id, $line_mundane_id, $actor_uid, $line_awards_id = 0)
    {
        $line_awards_id  = (int)$line_awards_id;
        $rec_id          = (int)$rec_id;
        $line_mundane_id = (int)$line_mundane_id;
        $actor_uid       = (int)$actor_uid;
        if ($rec_id <= 0 || $line_mundane_id <= 0 || $actor_uid <= 0) {
            return false;
        }
        $awardRec = new yapo($this->db, DB_PREFIX . 'recommendations');
        $awardRec->clear();
        $awardRec->recommendations_id = $rec_id;
        if (!$awardRec->find() || (int)$awardRec->mundane_id !== $line_mundane_id) {
            return false;
        }
        $audit = ['RecommendationsId' => $rec_id, 'Source' => 'CourtCommit'];
        if ($line_awards_id > 0) {
            $res = $this->grant_recommendation($awardRec, $actor_uid, $audit + ['AwardsId' => $line_awards_id], __FUNCTION__, $line_awards_id);
            if ($res['ok']) {
                return true;
            }
        }
        $res = $this->grant_recommendation($awardRec, $actor_uid, $audit, __FUNCTION__);
        return $res['ok'];
    }

    /**
     * Close the rec an award was just given from as GRANTED. Called only by AddAward,
     * after the ork_awards row is saved, and backed by THAT row: the rec must exist, be
     * visible to the actor (a hidden Monarchy Only rec answers like a missing one), be
     * about the award's recipient, and the award just given must back it
     * (backing_award_id: same award, rank >= the rec's rank, not before the rec).
     * Otherwise the rec is left open. AddAward's own park authority over the recipient
     * already covers DeleteAwardRecommendation's dismiss check. An already-granted rec
     * is left as it is; one closed as dismissed is relabelled granted. Returns '' when
     * the rec is (or already was) granted, else why not. Private: never JSON-callable.
     */
    private function close_recommendation_as_granted(int $rec_id, int $recipient_id, int $actor, int $award_id, int $kingdomaward_id, int $awards_id): string
    {
        if ($rec_id <= 0 || $recipient_id <= 0 || $actor <= 0 || $awards_id <= 0 || $this->rec_hidden_from($actor, $rec_id)) {
            return 'not found';
        }
        $awardRec = new yapo($this->db, DB_PREFIX . 'recommendations');
        $awardRec->clear();
        $awardRec->recommendations_id = $rec_id;
        if (!$awardRec->find()) {
            return 'not found';
        }
        if ((int)$awardRec->mundane_id !== $recipient_id) {
            return 'not about this player';
        }
        if ((int)$awardRec->kingdomaward_id !== $kingdomaward_id
            && !($award_id > 0 && (int)$awardRec->award_id === $award_id)) {
            return 'it is for a different award';
        }
        $res = $this->grant_recommendation($awardRec, $actor, [
            'RecommendationsId' => $rec_id, 'Source' => 'AddAward', 'AwardsId' => $awards_id,
        ], __FUNCTION__, $awards_id);
        return $res['ok'] ? '' : $res['error'];
    }

    /**
     * The one definition of "this recommendation is still live", as a SQL fragment.
     *
     * A soft delete stamps deleted_by (the dismissing token's user); historic rows
     * (written back when deleted_by came from a caller-supplied RequestedBy that could
     * be omitted) carry deleted_by = 0, which is NOT a deletion. Reading deleted_at
     * instead — as the cluster resolver used to — makes those rows invisible to the resolver while the Manager still lists them
     * as pending, so a granted award can be granted again.
     *
     * NOT yet the single source of truth: class.Report.php (PlayerAwardRecommendations,
     * PlayerAwardRecommendationsPage and the two count queries) still inlines the
     * identical string, and class.Notification.php still filters on deleted_at. Route
     * new liveness tests through here, and fold those call sites in when they are next
     * touched.
     */
    public static function LiveRecommendationClause($alias = 'recs')
    {
        return "({$alias}.deleted_by IS NULL OR {$alias}.deleted_by = 0)";
    }

    // Resolve a (recipient, kingdomaward, rank) cluster as "granted" after the award
    // was given (Recs Manager group-grant, CourtAjax finalize). Each member is
    // authorized from the Token alone (load_rec_for_close: Monarchy Only members the
    // viewer may not see are skipped, so a park court cannot close a kingdom-level
    // hide; RequestedBy is never forwarded) and then granted through
    // grant_recommendation, which needs a backing award on the record.
    //
    // Members: every live rec in the cluster, plus closed ones not labelled granted
    // (dismissed before the award was given): those are relabelled when backed, never
    // re-notified. A LIVE member with no backing award (say the officer granted a lower
    // rank than the rec asked for) is left open and the call answers with an error and
    // the counts, so the UI does not report a clean grant. No-ops on an empty cluster.
    public function ResolveRecommendationCluster($request)
    {
        if (($actor = (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '')) == 0) {
            return NoAuthorization();
        }
        $mundane_id = (int)($request['MundaneId'] ?? 0);
        $ka_id      = (int)($request['KingdomAwardId'] ?? 0);
        $rank       = (int)($request['Rank'] ?? 0);
        if (!valid_id($mundane_id) || !valid_id($ka_id)) {
            return ['Status' => 0, 'Resolved' => 0, 'Unbacked' => 0];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT recommendations_id FROM ' . DB_PREFIX . 'recommendations recs
			  WHERE mundane_id = ' . $mundane_id . '
			    AND kingdomaward_id = ' . $ka_id . '
			    AND COALESCE(recs.rank, 0) = ' . $rank . '
			    AND (' . self::LiveRecommendationClause('recs') . "
			         OR recs.resolution IS NULL OR recs.resolution <> '" . self::REC_RESOLUTION_GRANTED . "')"
        );
        $ids = [];
        if ($rs) {
            while ($rs->Next()) {
                $ids[] = (int)$rs->recommendations_id;
            }
        }

        $resolved = 0;
        $unbacked = 0;
        $lastError = '';
        foreach ($ids as $rid) {
            $awardRec = $this->load_rec_for_close($actor, $rid);
            if (is_array($awardRec)) {
                continue;
            }
            $wasLive = (int)$awardRec->deleted_by <= 0;
            $res = $this->grant_recommendation($awardRec, $actor, [
                'RecommendationsId' => $rid, 'Source' => 'ResolveRecommendationCluster',
            ], __FUNCTION__);
            if ($res['ok'] && $res['changed']) {
                $resolved++;
            } elseif (!$res['ok'] && $wasLive) {
                $unbacked++;
                $lastError = $res['error'];
            }
        }
        if ($unbacked > 0) {
            $err = InvalidParameter('The recommendation was left open: ' . $lastError . '.');
            $err['Resolved'] = $resolved;
            $err['Unbacked'] = $unbacked;
            return $err;
        }
        return ['Status' => 0, 'Resolved' => $resolved, 'Unbacked' => 0];
    }

    public function RestoreAwardRecommendation($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        if (!valid_id($request['RecommendationsId'] ?? 0)
            || $this->rec_hidden_from((int)$mundane_id, (int)$request['RecommendationsId'])) {
            return InvalidParameter('There was a problem with the request.');
        }

        $awardRec = new yapo($this->db, DB_PREFIX . 'recommendations');
        $awardRec->clear();
        $awardRec->recommendations_id = $request['RecommendationsId'];
        if (!$awardRec->find()) {
            return InvalidParameter('There was a problem with the request.');
        }

        $recipientInfo = $this->player_info($awardRec->mundane_id);
        // Officer-only by design: Delete also has a self-service arm for the giver or
        // recipient, but restoring a withdrawn recommendation is not self-service.
        if (!Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.recommendation.manage', 'park', $recipientInfo['ParkId'], AUTH_CREATE)) {
            return NoAuthorization();
        }

        // Truthy check, not empty()/isset(): the Yapo wrapper class has no __isset,
        // so isset() and empty() report false even when __get returns a valid value.
        // Direct truthy evaluation goes through __get and reads the real column value.
        if (!$awardRec->deleted_at) {
            return Success('Already Active');
        }

        // A granted rec is closed because the award was given. Reopening it would put
        // a live Grant button back on an honor the player already holds (a double
        // grant). A grant given in error is undone on the award itself (revoke or
        // delete), not here.
        if ((string)$awardRec->resolution === self::REC_RESOLUTION_GRANTED) {
            return InvalidParameter('This recommendation was granted, so it cannot be restored. To undo the grant, revoke or delete the award on the player\'s profile.');
        }

        $prior_rec = [
            'recommendations_id' => (int)$awardRec->recommendations_id,
            'mundane_id'         => (int)$awardRec->mundane_id,
            'kingdomaward_id'    => (int)$awardRec->kingdomaward_id,
            'award_id'           => (int)$awardRec->award_id,
            'rank'               => (int)$awardRec->rank,
            'recommended_by_id'  => (int)$awardRec->recommended_by_id,
            'date_recommended'   => $awardRec->date_recommended,
            'reason'             => $awardRec->reason,
            'deleted_at'         => $awardRec->deleted_at,
            'deleted_by'         => (int)$awardRec->deleted_by,
            'resolution'         => (string)$awardRec->resolution,
        ];
        $priorDeletedAt = $awardRec->deleted_at;
        $priorDeletedBy = (int)$awardRec->deleted_by;

        // Yapo's null-binding doesn't reliably emit SQL NULL on TIMESTAMP columns; use a raw UPDATE.
        $this->db->Clear();
        $this->db->Execute(
            "UPDATE " . DB_PREFIX . "recommendations SET deleted_at = NULL, deleted_by = NULL, resolution = NULL, granted_awards_id = 0 WHERE recommendations_id = " . (int)$awardRec->recommendations_id
        );

        Ork3::$Lib->dangeraudit->audit(__CLASS__ . "::" . __FUNCTION__, $request, 'Player', (int)$awardRec->mundane_id, $prior_rec);

        // Cascade restore only the seconds that were soft-deleted in the same operation
        // (matched by deleted_at + deleted_by). Seconds individually withdrawn before or
        // after the parent's deletion stay deleted.
        $this->db->Clear();
        $this->db->Execute(
            "UPDATE " . DB_PREFIX . "recommendation_seconds SET deleted_at = NULL, deleted_by = NULL
			 WHERE recommendations_id = " . (int)$awardRec->recommendations_id . "
			   AND deleted_at = '" . addslashes($priorDeletedAt) . "'
			   AND deleted_by = " . $priorDeletedBy
        );

        $this->bust_player_award_recs_cache((int)$awardRec->mundane_id);
        return Success('Recommendation Restored!');
    }


    /**
     * Add a "second" (supporting endorsement) to an existing award recommendation.
     * Eligibility:
     *   - Parent rec must exist and not be soft-deleted.
     *   - Supporter must not be the recipient.
     *   - Supporter must not be the originator.
     *   - Supporter must not have their own active primary rec for the same award/rank/player.
     * If the supporter previously seconded then withdrew, the row is resurrected with new notes.
     */
    public function AddSecondToRecommendation($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        if (!valid_id($request['RecommendationsId'])) {
            return InvalidParameter('Invalid recommendation.');
        }

        if ($this->rec_hidden_from((int)$mundane_id, (int)$request['RecommendationsId'])) {
            return InvalidParameter('Recommendation not found.');
        }

        $awardRec = new yapo($this->db, DB_PREFIX . 'recommendations');
        $awardRec->clear();
        $awardRec->recommendations_id = $request['RecommendationsId'];
        if (!$awardRec->find() || $awardRec->deleted_at) {
            return InvalidParameter('Recommendation not found.');
        }

        if ((int)$awardRec->mundane_id === (int)$mundane_id) {
            return InvalidParameter('You cannot second a recommendation for yourself.');
        }
        if ((int)$awardRec->recommended_by_id === (int)$mundane_id) {
            return InvalidParameter('You are the original recommender — edit your reason instead of seconding.');
        }

        // Check for own active primary rec on the same award/rank/player.
        $ownRec = new yapo($this->db, DB_PREFIX . 'recommendations');
        $ownRec->clear();
        $ownRec->kingdomaward_id = $awardRec->kingdomaward_id;
        $ownRec->mundane_id = $awardRec->mundane_id;
        $ownRec->rank = $awardRec->rank;
        $ownRec->recommended_by_id = $mundane_id;
        if ($ownRec->find()) {
            do {
                if (!$ownRec->deleted_at) {
                    return InvalidParameter('You already have your own recommendation for this award and rank.');
                }
            } while ($ownRec->next());
        }

        $notes = isset($request['Notes']) ? substr(trim($request['Notes']), 0, 400) : '';

        // Resurrect any prior soft-deleted second by this supporter on this rec.
        $existing = new yapo($this->db, DB_PREFIX . 'recommendation_seconds');
        $existing->clear();
        $existing->recommendations_id = $request['RecommendationsId'];
        $existing->supporter_mundane_id = $mundane_id;
        if ($existing->find()) {
            if (!$existing->deleted_at) {
                return InvalidParameter('You have already seconded this recommendation.');
            }
            // Yapo's null-binding doesn't reliably write SQL NULL to TIMESTAMP
            // columns through PDO::execute(array). Use raw SQL to clear
            // deleted_at / deleted_by alongside the notes/updated_at update.
            $_existingId = (int)$existing->recommendation_seconds_id;
            $this->db->Clear();
            $this->db->notes = $notes;
            $this->db->updated_at = date('Y-m-d H:i:s');
            $this->db->Execute("UPDATE " . DB_PREFIX . "recommendation_seconds
				SET notes = :notes, updated_at = :updated_at, deleted_at = NULL, deleted_by = NULL
				WHERE recommendation_seconds_id = $_existingId");
            $this->db->Clear();
            $this->bust_player_award_recs_cache((int)$awardRec->mundane_id);
            $this->audit_second_change(__FUNCTION__, [
                'RecommendationsId'        => (int)$request['RecommendationsId'],
                'RecommendationSecondsId'  => $_existingId,
                'NotesLen'                 => strlen($notes),
                'Resurrected'              => 1,
                'AwardId'                  => (int)$awardRec->award_id,
                'KingdomAwardId'           => (int)$awardRec->kingdomaward_id,
                'Rank'                     => (int)$awardRec->rank,
            ], (int)$awardRec->mundane_id, $mundane_id);
            $response = Success($_existingId);
            $response['SupporterPersona'] = $this->supporter_persona($mundane_id);
            return $response;
        }

        $second = new yapo($this->db, DB_PREFIX . 'recommendation_seconds');
        $second->clear();
        $second->recommendations_id = $request['RecommendationsId'];
        $second->supporter_mundane_id = $mundane_id;
        $second->notes = $notes;
        $second->save();
        $this->bust_player_award_recs_cache((int)$awardRec->mundane_id);
        $this->audit_second_change(__FUNCTION__, [
            'RecommendationsId'        => (int)$request['RecommendationsId'],
            'RecommendationSecondsId'  => (int)$second->recommendation_seconds_id,
            'NotesLen'                 => strlen($notes),
            'Resurrected'              => 0,
            'AwardId'                  => (int)$awardRec->award_id,
            'KingdomAwardId'           => (int)$awardRec->kingdomaward_id,
            'Rank'                     => (int)$awardRec->rank,
        ], (int)$awardRec->mundane_id, $mundane_id);
        $response = Success($second->recommendation_seconds_id);
        $response['SupporterPersona'] = $this->supporter_persona($mundane_id);
        return $response;
    }

    private function supporter_persona($mundaneId)
    {
        $this->mundane->clear();
        $this->mundane->mundane_id = (int) $mundaneId;
        if ($this->mundane->find()) {
            return (string) $this->mundane->persona;
        }

        return '';
    }

    /**
     * Edit the notes on an existing second. Only the supporter may edit their own notes.
     */
    public function EditSecondNotes($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        if (!valid_id($request['RecommendationSecondsId'])) {
            return InvalidParameter('Invalid second.');
        }

        $second = new yapo($this->db, DB_PREFIX . 'recommendation_seconds');
        $second->clear();
        $second->recommendation_seconds_id = $request['RecommendationSecondsId'];
        // A second on a Monarchy Only rec the viewer may not see reads as missing, even
        // to its own supporter (the rec may have been hidden after they seconded it).
        if (!$second->find() || $second->deleted_at
            || $this->rec_hidden_from((int)$mundane_id, (int)$second->recommendations_id)) {
            return InvalidParameter('Second not found.');
        }
        if ((int)$second->supporter_mundane_id !== (int)$mundane_id) {
            return InvalidParameter('Only the supporter may edit their own notes.');
        }

        $second->notes = isset($request['Notes']) ? substr(trim($request['Notes']), 0, 400) : '';
        $second->updated_at = date('Y-m-d H:i:s');
        $second->save();
        // Look up the parent recommendation to find the recipient whose
        // caches need busting.
        $parent = new yapo($this->db, DB_PREFIX . 'recommendations');
        $parent->clear();
        $parent->recommendations_id = $second->recommendations_id;
        if ($parent->find()) {
            $this->bust_player_award_recs_cache((int)$parent->mundane_id);
        }
        return Success($second->recommendation_seconds_id);
    }

    /**
     * Withdraw (soft-delete) a second. Allowed by the supporter or by anyone with park-level
     * recommendation-delete authority on the recipient.
     */
    public function WithdrawSecond($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        if (!valid_id($request['RecommendationSecondsId'])) {
            return InvalidParameter('Invalid second.');
        }

        $second = new yapo($this->db, DB_PREFIX . 'recommendation_seconds');
        $second->clear();
        $second->recommendation_seconds_id = $request['RecommendationSecondsId'];
        if (!$second->find() || $second->deleted_at
            || $this->rec_hidden_from((int)$mundane_id, (int)$second->recommendations_id)) {
            return InvalidParameter('Second not found.');
        }

        // Load parent rec up-front — needed both for the admin-authority check
        // and for the audit row (recipient's mundane_id).
        $parent = new yapo($this->db, DB_PREFIX . 'recommendations');
        $parent->clear();
        $parent->recommendations_id = $second->recommendations_id;
        $parent_found = $parent->find();

        $can_withdraw = ((int)$second->supporter_mundane_id === (int)$mundane_id);
        if (!$can_withdraw && $parent_found) {
            $recipientInfo = $this->player_info($parent->mundane_id);
            // The officer arm of "the supporter or an admin": same permission that governs
            // the recommendation this second hangs off.
            if (Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.recommendation.manage', 'park', $recipientInfo['ParkId'], AUTH_CREATE)) {
                $can_withdraw = true;
            }
        }
        if (!$can_withdraw) {
            return InvalidParameter('Only the supporter or an admin may withdraw a second.');
        }

        $supporter_id = (int)$second->supporter_mundane_id;
        $rec_id       = (int)$second->recommendations_id;
        $second_id    = (int)$second->recommendation_seconds_id;
        $second->deleted_at = date('Y-m-d H:i:s');
        $second->deleted_by = $mundane_id;
        $second->save();
        if ($parent_found) {
            $this->bust_player_award_recs_cache((int)$parent->mundane_id);
        }
        $this->audit_second_change(__FUNCTION__, [
            'RecommendationsId'        => $rec_id,
            'RecommendationSecondsId'  => $second_id,
            'SupporterMundaneId'       => $supporter_id,
            'AwardId'                  => $parent_found ? (int)$parent->award_id : 0,
            'KingdomAwardId'           => $parent_found ? (int)$parent->kingdomaward_id : 0,
            'Rank'                     => $parent_found ? (int)$parent->rank : 0,
        ], $parent_found ? (int)$parent->mundane_id : 0, $mundane_id);
        return Success('Second withdrawn.');
    }

    /**
     * Allow the originator of a recommendation to edit their own reason text.
     * Recipients and admins are intentionally NOT allowed here — admins delete and re-create
     * via existing tools.
     */
    public function EditAwardRecommendationReason($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) == 0) {
            return NoAuthorization();
        }

        if (!valid_id($request['RecommendationsId'])) {
            return InvalidParameter('Invalid recommendation.');
        }
        if ($this->rec_hidden_from((int)$mundane_id, (int)$request['RecommendationsId'])) {
            return InvalidParameter('Recommendation not found.');
        }

        $awardRec = new yapo($this->db, DB_PREFIX . 'recommendations');
        $awardRec->clear();
        $awardRec->recommendations_id = $request['RecommendationsId'];
        if (!$awardRec->find() || $awardRec->deleted_at) {
            return InvalidParameter('Recommendation not found.');
        }
        if ((int)$awardRec->recommended_by_id !== (int)$mundane_id) {
            return InvalidParameter('Only the original recommender may edit the reason.');
        }

        $awardRec->reason = isset($request['Reason']) ? substr(trim($request['Reason']), 0, 400) : '';
        $awardRec->save();
        $this->bust_player_award_recs_cache((int)$awardRec->mundane_id);
        return Success('Reason updated.');
    }

    /**
     * Live (non-deleted) recommendations by OTHER people for the same player/award/rank,
     * used to warn a submitter that someone already recommended this. Anonymous ("mask
     * giver") recommendations are reported without the recommender's name. Capped at 5.
     */
    public function GetPeerAwardRecommendations($mundane_id, $kingdomaward_id, $rank, $exclude_mundane_id, $token = '')
    {
        $mundane_id         = (int)$mundane_id;
        $kingdomaward_id    = (int)$kingdomaward_id;
        $rank               = (int)$rank;
        $exclude_mundane_id = (int)$exclude_mundane_id;

        // COALESCE, not a bare compare: a non-ladder recommendation may store NULL rank,
        // and `r.rank = 0` silently drops those rows.
        $rank_clause = ' AND COALESCE(r.rank, 0) = ' . ($rank > 0 ? $rank : 0);

        $vis    = Ork3::$Lib->recommendationvisibility;
        $viewer = $vis->viewerFromToken($token);
        $this->db->Clear();
        $kr = $this->db->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundane_id . ' LIMIT 1');
        $recipKingdom = ($kr && $kr->Next()) ? (int)$kr->kingdom_id : 0;

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT r.date_recommended, r.mask_giver, rbi.persona AS recommender_persona
			 FROM ' . DB_PREFIX . 'recommendations r
			 LEFT JOIN ' . DB_PREFIX . 'mundane rbi ON rbi.mundane_id = r.recommended_by_id
			 LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = r.mundane_id
			 WHERE r.mundane_id = ' . $mundane_id .
             ' AND r.kingdomaward_id = ' . $kingdomaward_id .
             $rank_clause .
             ' AND ' . self::LiveRecommendationClause('r') . '
			 AND r.recommended_by_id != ' . $exclude_mundane_id .
            ' AND ' . $vis->sqlPredicate($viewer, 'r', 'm', [$recipKingdom]) .
            ' LIMIT 5'
        );

        $existing = array();
        if ($rs && $rs->Size() > 0) {
            while ($rs->Next()) {
                $isAnon = (int)$rs->mask_giver === 1;
                $existing[] = array(
                    'DateRecommended'   => $rs->date_recommended,
                    'IsAnonymous'       => $isAnon,
                    'RecommendedByName' => $isAnon ? null : $rs->recommender_persona,
                );
            }
        }
        return $existing;
    }

    /**
     * JSON-exposed. Drops the seconds of Monarchy Only recommendations: the caller
     * here is unauthenticated and chooses the ids. In-process readers that have
     * already applied RecommendationVisibility call seconds_for_recommendations().
     */
    public function GetSecondsForRecommendations($recommendation_ids, $viewer_id)
    {
        $ids = array_filter(array_map('intval', (array)$recommendation_ids));
        if (!$ids) {
            return [];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT recommendations_id FROM ' . DB_PREFIX . 'recommendations WHERE monarchy_only = 0 AND recommendations_id IN (' . implode(',', $ids) . ')');
        $public = [];
        if ($rs) {
            while ($rs->Next()) {
                $public[] = (int)$rs->recommendations_id;
            }
        }
        return $public ? $this->seconds_for_recommendations($public, $viewer_id) : [];
    }

    /**
     * For a list of recommendation IDs, return active seconds grouped by recommendations_id.
     * Each entry includes the supporter's mundane_id, persona, notes, created_at, and updated_at.
     * The viewer_id is used to compute the IsMine flag and (caller) for masking decisions.
     * Unfiltered: only in-process readers that apply RecommendationVisibility
     * themselves may call it. The underscore is the guard — JsonServer refuses any
     * method name containing `_`. A lowercase first letter is NOT a guard: PHP method
     * names are case-insensitive, so `Player/SecondsForRecommendations` would pass
     * the validator and dispatch here.
     */
    public function seconds_for_recommendations($recommendation_ids, $viewer_id)
    {
        if (!is_array($recommendation_ids) || count($recommendation_ids) === 0) {
            return array();
        }
        $ids = array();
        foreach ($recommendation_ids as $rid) {
            $rid = (int)$rid;
            if ($rid > 0) {
                $ids[] = $rid;
            }
        }
        if (count($ids) === 0) {
            return array();
        }
        $idList = implode(',', $ids);
        $viewer_id = (int)$viewer_id;
        $this->db->Clear();
        $sql = "SELECT s.recommendation_seconds_id, s.recommendations_id, s.supporter_mundane_id, s.notes, s.created_at, s.updated_at,
			m.persona AS supporter_persona
			FROM " . DB_PREFIX . "recommendation_seconds s
			LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = s.supporter_mundane_id
			WHERE s.recommendations_id IN ($idList) AND s.deleted_at IS NULL
			ORDER BY s.recommendations_id, s.created_at ASC";
        $r = $this->db->query($sql);
        $out = array();
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $rid = (int)$r->recommendations_id;
                if (!isset($out[$rid])) {
                    $out[$rid] = array();
                }
                $out[$rid][] = array(
                    'RecommendationSecondsId' => (int)$r->recommendation_seconds_id,
                    'SupporterMundaneId' => (int)$r->supporter_mundane_id,
                    'SupporterName' => $r->supporter_persona,
                    'Notes' => $r->notes,
                    'CreatedAt' => $r->created_at,
                    'UpdatedAt' => $r->updated_at,
                    'IsMine' => ((int)$r->supporter_mundane_id === $viewer_id),
                );
            }
        }
        return $out;
    }

    public function GetCustomMilestones($mundane_id)
    {
        $milestones = new yapo($this->db, DB_PREFIX . 'player_milestones');
        $milestones->clear();
        $milestones->mundane_id = (int)$mundane_id;
        $results = array();
        if ($milestones->find()) {
            do {
                $results[] = array(
                    'MilestoneId' => $milestones->milestone_id,
                    'MundaneId' => $milestones->mundane_id,
                    'Icon' => $milestones->icon,
                    'Description' => $milestones->description,
                    'MilestoneDate' => $milestones->milestone_date,
                );
            } while ($milestones->next());
        }
        return $results;
    }

    public function AddCustomMilestone($request)
    {
        $requester_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if (!valid_id($requester_id) || (int)$requester_id !== (int)$request['MundaneId']) {
            return NoAuthorization();
        }
        require_once(__DIR__ . '/class.ProfanityFilter.php');
        $pf = new ProfanityFilter();
        if ($pf->containsProfanity(trim($request['Description'] ?? ''))) {
            return InvalidParameter('Description', ProfanityFilter::ERROR_MESSAGE);
        }
        $milestones = new yapo($this->db, DB_PREFIX . 'player_milestones');
        $milestones->clear();
        $milestones->mundane_id = (int)$request['MundaneId'];
        $icon = trim($request['Icon']) ?: 'fa-star';
        if (!preg_match('/^fa-[a-z0-9-]+$/', $icon)) {
            $icon = 'fa-star';
        }
        $milestones->icon = $icon;
        $milestones->description = trim($request['Description']);
        $milestones->milestone_date = date('Y-m-d', strtotime($request['MilestoneDate']));
        $milestones->save();
        return Success($milestones->milestone_id);
    }

    public function UpdateCustomMilestone($request)
    {
        $requester_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if (!valid_id($requester_id) || (int)$requester_id !== (int)$request['MundaneId']) {
            return NoAuthorization();
        }
        require_once(__DIR__ . '/class.ProfanityFilter.php');
        $pf = new ProfanityFilter();
        $desc = trim($request['Description'] ?? '');
        if ($desc !== '' && $pf->containsProfanity($desc)) {
            return InvalidParameter('Description', ProfanityFilter::ERROR_MESSAGE);
        }
        $milestones = new yapo($this->db, DB_PREFIX . 'player_milestones');
        $milestones->clear();
        $milestones->milestone_id = (int)$request['MilestoneId'];
        $milestones->mundane_id = (int)$request['MundaneId'];
        if (!$milestones->find()) {
            return InvalidParameter('Milestone not found.');
        }
        $icon = trim($request['Icon']);
        if ($icon && !preg_match('/^fa-[a-z0-9-]+$/', $icon)) {
            $icon = '';
        }
        $milestones->icon = $icon ?: $milestones->icon;
        $milestones->description = trim($request['Description']) ?: $milestones->description;
        $milestones->milestone_date = !empty($request['MilestoneDate']) ? date('Y-m-d', strtotime($request['MilestoneDate'])) : $milestones->milestone_date;
        $milestones->save();
        return Success($milestones->milestone_id);
    }

    public function DeleteCustomMilestone($request)
    {
        $requester_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if (!valid_id($requester_id) || (int)$requester_id !== (int)$request['MundaneId']) {
            return NoAuthorization();
        }
        $milestones = new yapo($this->db, DB_PREFIX . 'player_milestones');
        $milestones->clear();
        $milestones->milestone_id = (int)$request['MilestoneId'];
        $milestones->mundane_id = (int)$request['MundaneId'];
        if (!$milestones->find()) {
            return InvalidParameter('Milestone not found.');
        }
        $milestones->delete();
        return Success();
    }

    public function get_latest_attendance_date($mundane_id)
    {
        $key = Ork3::$Lib->ghettocache->key(array((int)$mundane_id));
        if (($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, $key, 300)) !== false) {
            return $cache;
        }
        $sql = "select max(date) as latest_date from " . DB_PREFIX . "attendance where mundane_id = " . (int)$mundane_id;
        $r = $this->db->query($sql);
        if ($r === false || $r->size() == 0) {
            return null;
        }
        $r->next();
        $date = $r->latest_date;
        $out = $date ? date('Y-m-d', strtotime($date)) : null;
        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, $key, $out);
    }

    // Earliest valid attendance credit date — floors at 1988-01-01 (Amtgard's
    // founding year) to filter out corrupt/zero dates from legacy imports.
    public function get_earliest_attendance_date($mundane_id)
    {
        $key = Ork3::$Lib->ghettocache->key(array((int)$mundane_id));
        if (($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, $key, 300)) !== false) {
            return $cache;
        }
        $sql = "select min(date) as earliest_date from " . DB_PREFIX . "attendance
		        where mundane_id = " . (int)$mundane_id . "
		          and date is not null
		          and date >= '1988-01-01'";
        $r = $this->db->query($sql);
        if ($r === false || $r->size() == 0) {
            return null;
        }
        $r->next();
        $date = $r->earliest_date;
        $out = $date ? date('Y-m-d', strtotime($date)) : null;
        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, $key, $out);
    }

    public function GetDietaryPreferences($mundane_id)
    {
        $mundane_id = (int)$mundane_id;
        if (!$mundane_id) {
            return null;
        }
        $sql = "SELECT * FROM " . DB_PREFIX . "mundane_dietary WHERE mundane_id = $mundane_id LIMIT 1";
        $r = $this->db->query($sql);
        if ($r === false || $r->size() == 0) {
            return $this->_dietary_defaults($mundane_id);
        }
        $r->next();
        return $this->_dietary_row($r);
    }

    public function SaveDietaryPreferences($mundane_id, $data)
    {
        $mundane_id = (int)$mundane_id;
        if (!$mundane_id) {
            return false;
        }
        $b = function ($k) use ($data) {
            return (int)!empty($data[$k]);
        };
        $a = function ($k) use ($data) {
            return max(0, min(2, (int)($data[$k] ?? 0)));
        };
        $sql = "INSERT INTO " . DB_PREFIX . "mundane_dietary
			(`mundane_id`, `is_anonymous`, `no_restrictions`,
			 `diet_vegetarian`, `diet_vegan`, `diet_halal`, `diet_kosher`, `diet_keto`, `diet_paleo`,
			 `restrict_dairy`, `restrict_eggs`, `restrict_fish`, `restrict_honey`, `restrict_poultry`, `restrict_beef`, `restrict_pork`, `restrict_shellfish`,
			 `allergen_milk`, `allergen_eggs`, `allergen_fish`, `allergen_shellfish`, `allergen_treenuts`, `allergen_peanuts`,
			 `allergen_wheat`, `allergen_soy`, `allergen_sesame`, `allergen_garlic`, `allergen_gluten`, `allergen_onion`, `allergen_mushroom`,
			 `allergen_corn`, `allergen_coconut`, `allergen_cocoa`, `allergen_nightshades`)
			VALUES
			($mundane_id, {$b('IsAnonymous')}, {$b('NoRestrictions')},
			 {$b('DietVegetarian')}, {$b('DietVegan')}, {$b('DietHalal')}, {$b('DietKosher')}, {$b('DietKeto')}, {$b('DietPaleo')},
			 {$b('RestrictDairy')}, {$b('RestrictEggs')}, {$b('RestrictFish')}, {$b('RestrictHoney')}, {$b('RestrictPoultry')}, {$b('RestrictBeef')}, {$b('RestrictPork')}, {$b('RestrictShellfish')},
			 {$a('AllergenMilk')}, {$a('AllergenEggs')}, {$a('AllergenFish')}, {$a('AllergenShellfish')}, {$a('AllergenTreenuts')}, {$a('AllergenPeanuts')},
			 {$a('AllergenWheat')}, {$a('AllergenSoy')}, {$a('AllergenSesame')}, {$a('AllergenGarlic')}, {$a('AllergenGluten')}, {$a('AllergenOnion')}, {$a('AllergenMushroom')},
			 {$a('AllergenCorn')}, {$a('AllergenCoconut')}, {$a('AllergenCocoa')}, {$a('AllergenNightshades')})
			ON DUPLICATE KEY UPDATE
			 `is_anonymous`       = {$b('IsAnonymous')},
			 `no_restrictions`    = {$b('NoRestrictions')},
			 `diet_vegetarian`    = {$b('DietVegetarian')},  `diet_vegan`    = {$b('DietVegan')},
			 `diet_halal`         = {$b('DietHalal')},       `diet_kosher`   = {$b('DietKosher')},
			 `diet_keto`          = {$b('DietKeto')},        `diet_paleo`    = {$b('DietPaleo')},
			 `restrict_dairy`     = {$b('RestrictDairy')},   `restrict_eggs` = {$b('RestrictEggs')},
			 `restrict_fish`      = {$b('RestrictFish')},    `restrict_honey`= {$b('RestrictHoney')},
			 `restrict_poultry`   = {$b('RestrictPoultry')}, `restrict_beef`     = {$b('RestrictBeef')}, `restrict_pork` = {$b('RestrictPork')},
			 `restrict_shellfish` = {$b('RestrictShellfish')},
			 `allergen_milk`      = {$a('AllergenMilk')},    `allergen_eggs` = {$a('AllergenEggs')},
			 `allergen_fish`      = {$a('AllergenFish')},    `allergen_shellfish`= {$a('AllergenShellfish')},
			 `allergen_treenuts`  = {$a('AllergenTreenuts')},`allergen_peanuts`  = {$a('AllergenPeanuts')},
			 `allergen_wheat`     = {$a('AllergenWheat')},   `allergen_soy`  = {$a('AllergenSoy')},
			 `allergen_sesame`    = {$a('AllergenSesame')},  `allergen_garlic`   = {$a('AllergenGarlic')},
			 `allergen_gluten`    = {$a('AllergenGluten')},  `allergen_onion`    = {$a('AllergenOnion')},   `allergen_mushroom` = {$a('AllergenMushroom')},
			 `allergen_corn`        = {$a('AllergenCorn')},    `allergen_coconut`    = {$a('AllergenCoconut')},
			 `allergen_cocoa`       = {$a('AllergenCocoa')},   `allergen_nightshades`= {$a('AllergenNightshades')}";
        $this->db->Clear();
        $this->db->Execute($sql);
        return true;
    }

    private function _dietary_defaults($mundane_id)
    {
        return [
            'MundaneId' => (int)$mundane_id, 'IsAnonymous' => 1, 'NoRestrictions' => 0,
            'DietVegetarian' => 0, 'DietVegan' => 0, 'DietHalal' => 0, 'DietKosher' => 0, 'DietKeto' => 0, 'DietPaleo' => 0,
            'RestrictDairy' => 0, 'RestrictEggs' => 0, 'RestrictFish' => 0, 'RestrictHoney' => 0,
            'RestrictPoultry' => 0, 'RestrictBeef' => 0, 'RestrictPork' => 0, 'RestrictShellfish' => 0,
            'AllergenMilk' => 0, 'AllergenEggs' => 0, 'AllergenFish' => 0, 'AllergenShellfish' => 0,
            'AllergenTreenuts' => 0, 'AllergenPeanuts' => 0, 'AllergenWheat' => 0, 'AllergenSoy' => 0,
            'AllergenSesame' => 0, 'AllergenGarlic' => 0, 'AllergenGluten' => 0, 'AllergenOnion' => 0, 'AllergenMushroom' => 0,
            'AllergenCorn' => 0, 'AllergenCoconut' => 0, 'AllergenCocoa' => 0, 'AllergenNightshades' => 0,
        ];
    }

    private function _dietary_row($r)
    {
        return [
            'MundaneId' => (int)$r->mundane_id, 'IsAnonymous' => (int)$r->is_anonymous, 'NoRestrictions' => (int)$r->no_restrictions,
            'DietVegetarian' => (int)$r->diet_vegetarian, 'DietVegan'    => (int)$r->diet_vegan,
            'DietHalal'      => (int)$r->diet_halal,      'DietKosher'   => (int)$r->diet_kosher,
            'DietKeto'       => (int)$r->diet_keto,        'DietPaleo'   => (int)$r->diet_paleo,
            'RestrictDairy'     => (int)$r->restrict_dairy,    'RestrictEggs'     => (int)$r->restrict_eggs,
            'RestrictFish'      => (int)$r->restrict_fish,     'RestrictHoney'    => (int)$r->restrict_honey,
            'RestrictPoultry'   => (int)$r->restrict_poultry,  'RestrictBeef'     => (int)$r->restrict_beef,     'RestrictPork' => (int)$r->restrict_pork,
            'RestrictShellfish' => (int)$r->restrict_shellfish,
            'AllergenMilk'      => (int)$r->allergen_milk,     'AllergenEggs'     => (int)$r->allergen_eggs,
            'AllergenFish'      => (int)$r->allergen_fish,     'AllergenShellfish' => (int)$r->allergen_shellfish,
            'AllergenTreenuts'  => (int)$r->allergen_treenuts, 'AllergenPeanuts'  => (int)$r->allergen_peanuts,
            'AllergenWheat'     => (int)$r->allergen_wheat,    'AllergenSoy'      => (int)$r->allergen_soy,
            'AllergenSesame'    => (int)$r->allergen_sesame,   'AllergenGarlic'   => (int)$r->allergen_garlic,
            'AllergenGluten'    => (int)$r->allergen_gluten,   'AllergenOnion'    => (int)$r->allergen_onion,    'AllergenMushroom' => (int)$r->allergen_mushroom,
            'AllergenCorn'        => (int)$r->allergen_corn,        'AllergenCoconut'     => (int)$r->allergen_coconut,
            'AllergenCocoa'       => (int)$r->allergen_cocoa,       'AllergenNightshades' => (int)$r->allergen_nightshades,
        ];
    }

    // Earliest valid attendance credit date at a specific park — used as a
    // fallback for "Park Member Since" when the mundane record lacks one.
    public function get_earliest_park_attendance_date($mundane_id, $park_id)
    {
        if (!(int)$mundane_id || !(int)$park_id) {
            return null;
        }
        $key = Ork3::$Lib->ghettocache->key(array((int)$mundane_id, (int)$park_id));
        if (($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, $key, 300)) !== false) {
            return $cache;
        }
        $sql = "select min(date) as earliest_date from " . DB_PREFIX . "attendance
		        where mundane_id = " . (int)$mundane_id . "
		          and park_id = " . (int)$park_id . "
		          and date is not null
		          and date >= '1988-01-01'";
        $r = $this->db->query($sql);
        if ($r === false || $r->size() == 0) {
            return null;
        }
        $r->next();
        $date = $r->earliest_date;
        $out = $date ? date('Y-m-d', strtotime($date)) : null;
        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, $key, $out);
    }

    /**
     * Viewer accessibility-font preferences (T-INF-04).
     *
     * @return array{BasicFonts: int, DyslexiaFonts: int}
     */
    public function GetViewerPreferences(int $mundaneId): array
    {
        if (!valid_id($mundaneId)) {
            return ['BasicFonts' => 0, 'DyslexiaFonts' => 0];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT basic_fonts, dyslexia_fonts FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = '
            . (int) $mundaneId . ' LIMIT 1'
        );
        if ($rs && $rs->Next()) {
            return [
                'BasicFonts' => (int) $rs->basic_fonts,
                'DyslexiaFonts' => (int) $rs->dyslexia_fonts,
            ];
        }

        return ['BasicFonts' => 0, 'DyslexiaFonts' => 0];
    }

    /**
     * Where the player stands on dues, for the expiry notice (class.DuesNotice.php):
     * the furthest non-revoked dues-until date and whether any non-revoked lifetime
     * row exists. One indexed query; runs on every page for the logged-in viewer,
     * so it deliberately does not go through GetDues (two passes plus name lookups).
     *
     * @return array{DuesUntil: string, DuesForLife: int}  DuesUntil '' when no dues on file
     */
    public function GetDuesStanding(int $mundaneId): array
    {
        $none = ['DuesUntil' => '', 'DuesForLife' => 0];
        if (!valid_id($mundaneId)) {
            return $none;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT MAX(dues_until) AS dues_until, MAX(dues_for_life) AS dues_for_life FROM ' . DB_PREFIX . 'dues'
            . ' WHERE mundane_id = ' . (int) $mundaneId . ' AND revoked = 0'
        );
        if ($rs && $rs->Next()) {
            return [
                'DuesUntil'   => (string) ($rs->dues_until ?? ''),
                'DuesForLife' => (int) $rs->dues_for_life,
            ];
        }

        return $none;
    }

    /**
     * Home kingdom context for the logged-in user (T-INF-05).
     *
     * @return array{KingdomId: int, ParentKingdomId: int}
     */
    public function GetHomeKingdom(int $mundaneId): array
    {
        if (!valid_id($mundaneId)) {
            return ['KingdomId' => 0, 'ParentKingdomId' => 0];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT p.kingdom_id, k.parent_kingdom_id FROM ' . DB_PREFIX . 'mundane m
             INNER JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id
             INNER JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id
             WHERE m.mundane_id = ' . (int) $mundaneId . ' LIMIT 1'
        );
        if ($rs && $rs->Size() > 0 && $rs->Next()) {
            return [
                'KingdomId' => (int) $rs->kingdom_id,
                'ParentKingdomId' => (int) $rs->parent_kingdom_id,
            ];
        }

        return ['KingdomId' => 0, 'ParentKingdomId' => 0];
    }

    /**
     * Record that the user dismissed the What's New modal (T-WN-01).
     */
    public function DismissWhatsNew(int $mundaneId, string $version): array
    {
        if (!valid_id($mundaneId)) {
            return InvalidParameter('MundaneId is required.');
        }
        $version = preg_replace('/[^a-zA-Z0-9_\-]/', '', $version);
        if ($version === '') {
            return InvalidParameter('Version is required.');
        }
        $this->db->Clear();
        $this->db->Execute(
            'INSERT IGNORE INTO ' . DB_PREFIX . "whats_new_seen (mundane_id, version) VALUES ("
            . (int) $mundaneId . ", '" . mysql_real_escape_string($version) . "')"
        );

        return Success();
    }

    /**
     * Whether the user has already seen a What's New version (T-WN-01).
     */
    public function GetWhatsNewSeen(int $mundaneId, string $version): bool
    {
        if (!valid_id($mundaneId) || $version === '') {
            return false;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT 1 FROM ' . DB_PREFIX . "whats_new_seen WHERE mundane_id = " . (int) $mundaneId
            . " AND version = '" . mysql_real_escape_string($version) . "' LIMIT 1"
        );

        return (bool) ($rs && $rs->Next());
    }

    /**
     * Display persona for a mundane id (R-18 residual $DB removal).
     */
    public function GetPersona(int $mundaneId): string
    {
        if (!valid_id($mundaneId)) {
            return '';
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $mundaneId . ' LIMIT 1'
        );
        if ($rs && $rs->Next() && $rs->persona !== null && $rs->persona !== '') {
            return (string) $rs->persona;
        }

        return '';
    }

    /**
     * Whether the logged-in viewer should see the email prompt modal.
     */
    public function NeedsEmailPrompt(int $mundaneId): bool
    {
        if (!valid_id($mundaneId)) {
            return false;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT email FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $mundaneId . ' LIMIT 1'
        );

        return $rs && $rs->Next() && trim((string) ($rs->email ?? '')) === '';
    }

    /**
     * Home kingdom/park quick-link context for nav chrome (T-INF-05 extension).
     *
     * @return array{
     *   park_id: int,
     *   park_name: string,
     *   kingdom_id: int,
     *   kingdom_name: string,
     *   parent_kingdom_id: int,
     *   parent_kingdom_name: string
     * }|null
     */
    public function GetHomeNavContext(int $mundaneId): ?array
    {
        if (!valid_id($mundaneId)) {
            return null;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT p.park_id, p.name AS park_name, k.kingdom_id, k.name AS kingdom_name,
                    k.parent_kingdom_id, pk.name AS parent_kingdom_name
             FROM ' . DB_PREFIX . 'mundane m
             LEFT JOIN ' . DB_PREFIX . 'park p ON m.park_id = p.park_id
             LEFT JOIN ' . DB_PREFIX . 'kingdom k ON p.kingdom_id = k.kingdom_id
             LEFT JOIN ' . DB_PREFIX . 'kingdom pk ON k.parent_kingdom_id = pk.kingdom_id
             WHERE m.mundane_id = ' . (int) $mundaneId . ' LIMIT 1'
        );
        if (!$rs || !$rs->Next() || !(int) $rs->park_id) {
            return null;
        }

        return [
            'park_id' => (int) $rs->park_id,
            'park_name' => (string) $rs->park_name,
            'kingdom_id' => (int) $rs->kingdom_id,
            'kingdom_name' => (string) $rs->kingdom_name,
            'parent_kingdom_id' => (int) $rs->parent_kingdom_id,
            'parent_kingdom_name' => (string) ($rs->parent_kingdom_name ?? ''),
        ];
    }

    /**
     * Revoked awards and titles stripped from a player profile (editor view).
     *
     * @return array{RevokedAwards: list<array<string, mixed>>, RevokedTitles: list<array<string, mixed>>}|array{Status: mixed, Error?: mixed, Detail?: mixed}
     */
    public function GetRevokedAwardsForPlayer($request): array
    {
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $auth = $this->_authorizePlayerProfileViewer($request, $mundaneId);
        if ($auth !== null) {
            return $auth;
        }
        if (!valid_id($mundaneId)) {
            return ['RevokedAwards' => [], 'RevokedTitles' => []];
        }
        // Mirror active-grant / revoke classification: alias-backed titles must
        // use COALESCE(officer_role) + GREATEST(is_title) across award/alias/ka.
        $baseSql = 'SELECT a.awards_id, a.rank, a.date, a.revoked_at, a.revocation,
                COALESCE(NULLIF(a.custom_name,\'\'), ka.name, alias.name, aw.name) AS award_name,
                m.persona AS revoked_by,
                COALESCE(alias.officer_role, aw.officer_role) AS effective_officer_role,
                GREATEST(IFNULL(ka.is_title, 0), IFNULL(alias.is_title, 0), IFNULL(aw.is_title, 0)) AS effective_is_title
            FROM ' . DB_PREFIX . 'awards a
            LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON a.kingdomaward_id = ka.kingdomaward_id
            LEFT JOIN ' . DB_PREFIX . 'award aw ON a.award_id = aw.award_id
            LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = a.alias_award_id
            LEFT JOIN ' . DB_PREFIX . 'mundane m ON a.revoked_by_id = m.mundane_id
            WHERE a.stripped_from = ' . (int) $mundaneId . '
              AND a.revoked = 1';
        $awardsSql = $baseSql . "
              AND (COALESCE(alias.officer_role, aw.officer_role) = 'none'
                   OR COALESCE(alias.officer_role, aw.officer_role) IS NULL)
              AND GREATEST(IFNULL(ka.is_title, 0), IFNULL(alias.is_title, 0), IFNULL(aw.is_title, 0)) = 0
            ORDER BY a.revoked_at DESC, a.date DESC";
        $titlesSql = $baseSql . "
              AND (COALESCE(alias.officer_role, aw.officer_role) != 'none'
                   OR GREATEST(IFNULL(ka.is_title, 0), IFNULL(alias.is_title, 0), IFNULL(aw.is_title, 0)) = 1)
            ORDER BY a.revoked_at DESC, a.date DESC";

        return [
            'RevokedAwards' => $this->fetchRevokedAwardRows($awardsSql),
            'RevokedTitles' => $this->fetchRevokedAwardRows($titlesSql),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchRevokedAwardRows(string $sql): array
    {
        $this->db->Clear();
        $result = $this->db->DataSet($sql);
        $rows = [];
        if ($result && $result->Size() > 0) {
            while ($result->Next()) {
                $rows[] = [
                    'AwardsId' => (int) $result->awards_id,
                    'AwardName' => (string) $result->award_name,
                    'Rank' => $result->rank,
                    'Date' => $result->date,
                    'RevokedAt' => $result->revoked_at,
                    'Revocation' => $result->revocation,
                    'RevokedBy' => $result->revoked_by,
                ];
            }
        }

        return $rows;
    }

}
