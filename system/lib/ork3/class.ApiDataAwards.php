<?php

/**
 * Player award writes for API v2 (orkservice/Api/src/V2/Resources/PlayerAwardsWriteResource.php, task W-03). The
 * orchestration the website keeps in controllers (PlayerAjax::grantaward and the Recommendations Manager's second
 * client POST) lives here so it is not in the transport tier, and every call into a legacy method that does not answer
 * the standard flat status goes through a wrapper that does (P3-06).
 *
 * Results are the standard FLAT shape: ['Status' => 0|3|4|5|-1, 'Error' => ..., 'Detail' => ...]; a 422 can name the
 * offending input in 'Field' (the API property name, e.g. 'kingdom_award_id'). Success carries extra keys per method.
 *
 * New SQL: bound parameters or (int) casts only (gate 5); public methods have an underscore in their name.
 */
class ApiDataAwards extends Ork3
{
    /** Seconds a grant waits for another grant of the same honor before giving up (503 `busy`, Retry-After this long). */
    public const BUSY_RETRY_AFTER = 5;
    private const LOCK_WAIT = 5;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Today, Y-m-d, on the DATABASE clock (UTC). PHP runs on America/Chicago, so `date('Y-m-d')` is a different day for six hours
     * every evening; every "no award dated after today" rule of API v2 (grant, PATCH, the cluster close's cap, court finalize) reads
     * this one clock instead (CL-P3C). UTC is the later of the two, so it refuses fewer real "today"s (only zones east of UTC, early in
     * their morning, are a day ahead of it).
     */
    public function db_today(): string
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT CURDATE() AS d');
        $this->assertOk($rs, 'db_today');
        if (!$rs || !$rs->Next()) {
            throw new \RuntimeException('ApiDataAwards::db_today: no row');
        }
        return substr((string)$rs->CurrentFieldSet()['d'], 0, 10);
    }

    /**
     * Seconds between the database's NOW() and UTC_TIMESTAMP() (0 on a UTC clock). `bin/api-maintenance.php` (daily, and
     * `--only=db-clock` as a deploy check) fails when it is not about 0, because db_today and every rule built on it assume UTC.
     */
    public function db_clock_offset_seconds(): int
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) AS s');
        $this->assertOk($rs, 'db_clock_offset_seconds');
        if (!$rs || !$rs->Next()) {
            throw new \RuntimeException('ApiDataAwards::db_clock_offset_seconds: no row');
        }
        return (int)$rs->CurrentFieldSet()['s'];
    }

    /**
     * The database server's clock as Unix seconds (UNIX_TIMESTAMP(), independent of time_zone). `bin/api-maintenance.php`
     * compares it with PHP's time() (Phase 3 gate F-5): PHP writes times (an `expires_at`) that the database compares with
     * NOW(), so the two hosts must agree.
     */
    public function db_unix_time(): int
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT UNIX_TIMESTAMP() AS t');
        $this->assertOk($rs, 'db_unix_time');
        if (!$rs || !$rs->Next()) {
            throw new \RuntimeException('ApiDataAwards::db_unix_time: no row');
        }
        return (int)$rs->CurrentFieldSet()['t'];
    }

    /**
     * One award row in the shape of ApiDataPlayerRecords::awards_page (PlayerAwardMapping::mapAward reads it), whoever
     * holds it now, plus `mundane_id`, `stripped_from` and `revoked`. Read through a bound query, never a cached getter
     * (P3-14), so a write's read-back sees the write. Null when the row does not exist.
     */
    public function award_row(int $awards_id): ?array
    {
        if ($awards_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->aid = $awards_id;
        $rs = $this->db->DataSet(
            'SELECT aw.awards_id, aw.mundane_id, aw.stripped_from, aw.revoked, aw.kingdomaward_id, aw.rank, aw.date, aw.given_by_id,'
            . ' aw.by_whom_id, aw.note, aw.custom_name, aw.at_park_id, aw.at_kingdom_id,'
            . ' CASE WHEN ' . \ApiDataEvents::PUBLISHED . ' THEN aw.at_event_id ELSE 0 END AS at_event_id,'
            . ' COALESCE(ka.award_id, NULLIF(aw.award_id, 0)) AS award_id,'
            . ' COALESCE(NULLIF(aw.custom_name, \'\'), ka.name, a.name) AS display_name,'
            . ' GREATEST(IFNULL(a.is_title, 0), IFNULL(ka.is_title, 0), IFNULL(alias.is_title, 0)) AS is_title,'
            . ' COALESCE(alias.title_class, a.title_class, ka.title_class) AS title_class,'
            . ' COALESCE(alias.peerage, a.peerage) AS peerage, COALESCE(alias.officer_role, a.officer_role) AS officer_role,'
            . ' COALESCE(alias.is_ladder, a.is_ladder, 0) AS is_ladder,'
            . ' p.name AS park_name, k.name AS kingdom_name, CASE WHEN ' . \ApiDataEvents::PUBLISHED . ' THEN e.name ELSE NULL END AS event_name,'
            . ' gm.persona AS given_by, bm.persona AS entered_by'
            . ' FROM ' . DB_PREFIX . 'awards aw'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = aw.kingdomaward_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = aw.alias_award_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = aw.at_park_id AND aw.at_park_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = aw.at_kingdom_id AND aw.at_kingdom_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = aw.at_event_id AND aw.at_event_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane gm ON gm.mundane_id = aw.given_by_id AND aw.given_by_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane bm ON bm.mundane_id = aw.by_whom_id AND aw.by_whom_id > 0'
            . ' WHERE aw.awards_id = :aid'
        );
        $this->assertOk($rs, 'award_row');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $row = $rs->CurrentFieldSet();
        if (in_array((int)$row['kingdomaward_id'], array_map('intval', \Award::pseudoLadderKingdomAwardIds()), true)) {
            $row['is_ladder'] = 1; // a kingdom-original ladder has no catalogue row to say so (as awards_page)
        }
        return $row;
    }

    /**
     * Grant an award, and when it is given from a recommendation, run the whole website sequence server-side in this
     * one call (P3-26 b):
     *
     *   0. checks: the actor may edit the recipient (Legend::blocksEdit, as every other award write); the kingdom award
     *      exists and belongs to the recipient's kingdom family (their kingdom's root and its principalities); the giver
     *      exists; the place exists (a park's kingdom is derived from the park; an event may be of any kingdom, and the
     *      handler has already required that the caller may see it).
     *   1. a NAMED LOCK per honor, `ork:<database>:grant:<recipient>:<kingdom award>:<rank>` (`ApiNamedLock::lock_name`) (GET_LOCK, LOCK_WAIT seconds; for a
     *      grant from a recommendation also the recommendation's own rank, taken in sorted order), held until the end.
     *      `ork_recommendations` is MyISAM, so row locks and rollback do not exist for it: the named lock is what
     *      serialises two grants of the same honor. Not granted in time: `Busy` (503). Every grant takes it.
     *   2. under the lock, with a recommendation: it is about this recipient, the actor may see it, Monarchy Only and the
     *      private-kingdom gate both (else 422 on recommendation_id), it is for the same kingdom award (else 422 on
     *      kingdom_award_id), the grant is at its rank or higher (`ApiDataRecommendations::rank_fulfils`, else 422 on rank), it is
     *      still live (else 409), and, for a ladder award or a title, the recipient does not already hold it at this rank (any date, not
     *      revoked; else 409 with the field code `already_awarded`; a repeatable award is granted again). Without a recommendation, the same-date duplicate is advisory only
     *      (`DuplicateDate`), as on the website.
     *   3. the note gate (RecommendationVisibility::publishable_text_for_rec).
     *   4. in ONE InnoDB transaction: Player::AddAward (FLAT; the new id is `AwardId`; the row is read back inside the
     *      transaction and must be the recipient's), then Court::reconcileGrantForRecommendation (leave|remove). The
     *      response row is read inside the transaction too, so nothing after the commit can fail the request (a retry
     *      must never re-grant). If the transaction was lost (a deadlock rolls it back), the result is `Busy` and
     *      nothing is reported as granted.
     *   5. after the commit, still under the lock: ApiDataRecommendations::close_granted_cluster for the recommendation's
     *      (recipient, kingdom award, rank), the one close path of W-03, cluster resolution and court finalize (wave 3C review
     *      I-3): the named recommendation, and the others the actor may see that were made on or before the grant's date. It
     *      writes MyISAM rows, so it runs only once the grant is durable.
     *
     * Step 4's court reconcile and step 5 never undo the grant; their failures are reported (`CourtWarning`,
     * `ClusterWarning`, the latter also when visible recommendations of the cluster made after the grant's date remain open;
     * one the actor may not see is never counted). Any refusal before the commit writes nothing.
     *
     * @param array{recipient_id:int,kingdom_award_id:int,rank:int,date:string,given_by_id:int,note:string,park_id:int,
     *              kingdom_id:int,event_id:int,recommendation_id:int,court_action:string} $grant validated input
     * @return array flat status (`Busy` => true for 503); on success also AwardId, Row (award_row of the new award),
     *               DuplicateDate (?string), NoteWithheld (bool), CourtLines (int), CourtWarning (?string),
     *               ClusterResolved (int), ClusterWarning (?string)
     */
    public function grant_with_reconciliation(array $grant, int $actor_id, string $token): array
    {
        $recipient = (int)($grant['recipient_id'] ?? 0);
        $kaId = (int)($grant['kingdom_award_id'] ?? 0);
        $rank = max(0, (int)($grant['rank'] ?? 0));
        $date = (string)($grant['date'] ?? '');
        $givenBy = (int)($grant['given_by_id'] ?? 0);
        $note = (string)($grant['note'] ?? '');
        $parkId = (int)($grant['park_id'] ?? 0);
        $kingdomId = (int)($grant['kingdom_id'] ?? 0);
        $eventId = (int)($grant['event_id'] ?? 0);
        $recId = (int)($grant['recommendation_id'] ?? 0);
        $courtAction = ($grant['court_action'] ?? 'leave') === 'remove' ? 'remove' : 'leave';

        if (Legend::blocksEdit($actor_id, $recipient)) {
            return ['Status' => 5, 'Error' => 'No authorization', 'Detail' => Legend::REFUSED];
        }
        if ($date > $this->db_today()) {
            return self::future_date();
        }
        $award = $this->kingdom_award_for($recipient, $kaId);
        if ($award === null) {
            return self::invalid('kingdom_award_id', 'No such award.');
        }
        if (!$award['in_family']) {
            return self::invalid('kingdom_award_id', 'That award does not belong to the recipient\'s kingdom.');
        }
        if (!$this->player_exists($givenBy)) {
            return self::invalid('given_by_id', 'No such player.');
        }
        $place = $this->place_of(['park_id' => $parkId, 'kingdom_id' => $kingdomId, 'event_id' => $eventId], []);
        if (isset($place['Status'])) {
            return $place;
        }

        // The rec's own rank is only known after reading it, so a rec grant locks after a first (unlocked) read and
        // re-reads everything that matters under the lock.
        $ranks = [$rank];
        if ($recId > 0) {
            $peek = $this->recommendation($recId);
            if ($peek !== null && (int)$peek['mundane_id'] === $recipient) {
                $ranks[] = (int)$peek['rec_rank'];
            }
        }
        $ranks = array_values(array_unique($ranks));
        sort($ranks);
        $held = [];
        foreach ($ranks as $r) {
            $name = self::grant_lock_name($recipient, $kaId, $r);
            if (!$this->lock($name)) {
                $this->unlock_all($held);
                return self::busy();
            }
            $held[] = $name;
        }

        try {
            return $this->grant_locked($recipient, $kaId, $rank, $date, $givenBy, $note, $place, $recId, $courtAction, $award, $actor_id, $token, $ranks);
        } finally {
            $this->unlock_all($held);
        }
    }

    /** The named lock that serialises grants of one honor (recipient, kingdom award, rank). Public for the tests. */
    public static function grant_lock_name(int $recipient, int $ka_id, int $rank): string
    {
        return ApiNamedLock::lock_name('grant:' . $recipient . ':' . $ka_id . ':' . $rank);
    }

    /** Steps 2 to 5 of grant_with_reconciliation, under the honor lock(s). */
    private function grant_locked(int $recipient, int $kaId, int $rank, string $date, int $givenBy, string $note, array $place, int $recId, string $courtAction, array $award, int $actor_id, string $token, array $lockedRanks): array
    {
        $rec = null;
        $duplicate = null;
        if ($recId > 0) {
            $rec = $this->recommendation($recId);
            // The private-kingdom gate GET /recommendations/{id} applies comes first, so its refusal reads as an unknown id
            // (wave 3C review I-2, Minor 3).
            $visible = $rec !== null && (int)$rec['mundane_id'] === $recipient
                && Ork3::$Lib->recommendationvisibility->canSeeRecId($actor_id, $recId)
                && (new ApiDataRecommendations())->private_gate_allows($actor_id, $recipient);
            if (!$visible) {
                return self::invalid('recommendation_id', 'No such recommendation for this player.');
            }
            if (!in_array((int)$rec['rec_rank'], $lockedRanks, true)) {
                return self::busy(); // the rec changed between the first read and the lock: let the client retry
            }
            if ((int)$rec['kingdomaward_id'] !== $kaId) {
                return self::invalid('kingdom_award_id', 'The award must be the one the recommendation is for.');
            }
            if (!ApiDataRecommendations::rank_fulfils($rank, (int)$rec['rec_rank'])) {
                return self::invalid('rank', 'A grant for a recommendation is given at the recommended rank or higher.');
            }
            if ((int)$rec['deleted_by'] > 0) {
                return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'That recommendation has already been granted or dismissed.'];
            }
            // Only a non-repeatable honor (a ladder award or a title) can be "already held"; a Custom Award is repeatable.
            if (($award['is_ladder'] || $award['is_title']) && $this->holds($recipient, $kaId, $rank, null)) {
                return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'The player already holds this award at this rank.', 'Field' => 'recommendation_id', 'Code' => 'already_awarded'];
            }
        } elseif (($award['is_ladder'] || $award['is_title']) && $this->holds($recipient, $kaId, $rank, $date)) {
            // Advisory only, read before the write (afterwards the new row would match itself). A custom award (neither
            // ladder nor title) is legitimately repeatable and never flagged.
            $duplicate = $date;
        }

        $noteWithheld = false;
        if ($recId > 0 && trim($note) !== '') {
            $gated = Ork3::$Lib->recommendationvisibility->publishable_text_for_rec($note, $recId, $recipient);
            $noteWithheld = $gated !== $note;
            $note = $gated;
        }

        $player = new Player();
        $courtLines = 0;
        $courtWarning = null;
        $this->db->BeginTrans();
        try {
            $r = $player->AddAward([
                'Token' => $token,
                'RecipientId' => $recipient,
                'KingdomAwardId' => $kaId,
                'AwardId' => 0,
                'CustomName' => '',
                'AliasAwardId' => 0,
                'Rank' => $rank,
                'Date' => $date,
                'GivenById' => $givenBy,
                'Note' => $note,
                'ParkId' => $place['park_id'],
                'KingdomId' => $place['kingdom_id'],
                'EventId' => $place['event_id'],
            ]);
            // AddAward's result is FLAT: Status is an int, the new id is AwardId (never Status['Status']).
            $status = is_array($r) && isset($r['Status']) && !is_array($r['Status']) ? (int)$r['Status'] : 1;
            $newId = (int)($r['AwardId'] ?? 0);
            if ($status !== 0) {
                $this->db->RollbackTrans();
                return ['Status' => $status, 'Error' => (string)($r['Error'] ?? ''), 'Detail' => $r['Detail'] ?? null];
            }
            // The statement errors PDO only warns about: prove the row is there, and is the recipient's, in this transaction.
            $written = $this->award_raw($newId);
            if ($written === null || (int)$written['mundane_id'] !== $recipient || (int)$written['kingdomaward_id'] !== $kaId) {
                $this->db->RollbackTrans();
                return ['Status' => 1, 'Error' => 'Processing error', 'Detail' => 'The award was not recorded.'];
            }

            if ($rec !== null) {
                try {
                    $courtLines = (int)(new Court())->reconcileGrantForRecommendation($recId, $newId, $givenBy, $rank, $recipient, $kaId, $courtAction, $actor_id);
                } catch (\Throwable $e) {
                    error_log('ApiDataAwards::grant_with_reconciliation court reconcile failed (award ' . $newId . ', rec ' . $recId . '): ' . $e->getMessage());
                    $courtWarning = 'The award was recorded, but its court line could not be updated. Check the court plan.';
                }
            }
            $row = $this->award_row($newId);
            if ($row === null || !$this->db->InTrans()) {
                // A deadlock (or a lost connection) rolled the transaction back underneath us: nothing was granted.
                $this->db->RollbackTrans();
                return self::busy();
            }
        } catch (\Throwable $e) {
            $this->db->RollbackTrans();
            throw $e;
        }
        if (!$this->db->CommitTrans()) {
            return self::busy();
        }

        // Durable from here on: nothing below may turn the request into an error (a retry would grant again).
        $clusterResolved = 0;
        $clusterWarning = null;
        if ($rec !== null) {
            $mundane = (int)$rec['mundane_id'];
            $recKa = (int)$rec['kingdomaward_id'];
            $recRank = (int)$rec['rec_rank'];
            try {
                // THE close path (wave 3C review I-3), shared with cluster resolution and court finalize: the named
                // recommendation, and the visible ones made on or before the grant's date; private-kingdom gated. The honour
                // locks for the recommendation's rank are held here (grant_with_reconciliation took them), as it requires.
                $res = (new ApiDataRecommendations())->close_granted_cluster($actor_id, $token, $mundane, $recKa, $recRank, $date, $recId);
                $clusterResolved = (int)$res['Resolved'];
                $left = (int)$res['Remaining'];
                if ($left > 0) {
                    $clusterWarning = $left . ' recommendation' . ($left === 1 ? '' : 's') . ' for this award and rank '
                        . ($left === 1 ? 'is' : 'are') . ' still open: made after this grant\'s date, ' . ($left === 1 ? 'it is' : 'they are')
                        . ' not closed by it.';
                }
            } catch (\Throwable $e) {
                error_log('ApiDataAwards::grant_with_reconciliation cluster resolve failed (award ' . $newId . ', rec ' . $recId . '): ' . $e->getMessage());
                $clusterWarning = 'The award was recorded, but its recommendations could not be closed. Resolve them by hand.';
            }
        }
        try {
            $player->bustPlayerProfileCaches($recipient);
        } catch (\Throwable $e) {
            error_log('ApiDataAwards::grant_with_reconciliation cache bust failed (award ' . $newId . '): ' . $e->getMessage());
        }

        return [
            'Status' => 0,
            'Error' => 'Success',
            'Detail' => $newId,
            'AwardId' => $newId,
            'Row' => $row,
            'DuplicateDate' => $duplicate,
            'NoteWithheld' => $noteWithheld,
            'CourtLines' => $courtLines,
            'CourtWarning' => $courtWarning,
            'ClusterResolved' => $clusterResolved,
            'ClusterWarning' => $clusterWarning,
        ];
    }

    /**
     * PATCH over Player::UpdateAward, which replaces rank, date, giver, note and place on every call (P3-11): the stored
     * row is read through a bound query, the sent keys are laid over it, and the domain is called once. `note: null`
     * clears the note. The place (park, kingdom, event) is one group: when any of its keys is sent, the place becomes
     * exactly what was sent (a park's kingdom is derived from the park); otherwise the stored place is kept. Without
     * If-Match the read-modify-write race is accepted.
     *
     * UpdateAward's unauthorized branch calls the undefined InvalidParamter() (a fatal \Error); the route policy proves
     * the same authority first so it is unreachable, and an \Error is answered as status 1 (500) all the same.
     *
     * @param array<string,mixed> $changes validated PATCH body (rank, date, given_by_id, note, park_id, kingdom_id, event_id)
     */
    public function update_award(int $awards_id, array $changes, string $token): array
    {
        $cur = $this->award_raw($awards_id);
        if ($cur === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        if (array_key_exists('date', $changes) && (string)$changes['date'] > $this->db_today()) {
            return self::future_date();
        }
        $givenBy = array_key_exists('given_by_id', $changes) ? (int)$changes['given_by_id'] : (int)$cur['given_by_id'];
        if (array_key_exists('given_by_id', $changes) && !$this->player_exists($givenBy)) {
            return self::invalid('given_by_id', 'No such player.');
        }
        $place = $this->place_of($changes, $cur);
        if (isset($place['Status'])) {
            return $place;
        }

        $request = [
            'Token' => $token,
            'AwardsId' => $awards_id,
            'Rank' => array_key_exists('rank', $changes) ? (int)$changes['rank'] : (int)$cur['rank'],
            'Date' => array_key_exists('date', $changes) ? (string)$changes['date'] : (string)$cur['date'],
            'GivenById' => $givenBy,
            'Note' => array_key_exists('note', $changes) ? (string)($changes['note'] ?? '') : (string)$cur['note'],
            'ParkId' => $place['park_id'],
            'KingdomId' => $place['kingdom_id'],
            'EventId' => $place['event_id'],
        ];
        try {
            $r = (new Player())->UpdateAward($request);
        } catch (\Error $e) {
            error_log('ApiDataAwards::update_award: UpdateAward failed for award ' . $awards_id . ': ' . $e->getMessage());
            return ['Status' => 1, 'Error' => 'Processing error', 'Detail' => null];
        }
        return $this->after((array)$r, (int)$cur['mundane_id']);
    }

    /** Player::RemoveAward, which answers null on success (P3-06). */
    public function remove_award(int $awards_id, string $token): array
    {
        $cur = $this->award_raw($awards_id);
        if ($cur === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $r = (new Player())->RemoveAward(['Token' => $token, 'AwardsId' => $awards_id]);
        return $this->after($r === null ? ['Status' => 0, 'Error' => 'Success', 'Detail' => $awards_id] : (array)$r, (int)$cur['mundane_id']);
    }

    /** Player::RevokeAward: strips the award from its holder, with the reason. */
    public function revoke_award(int $awards_id, string $revocation, string $token): array
    {
        $cur = $this->award_raw($awards_id);
        if ($cur === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $r = (new Player())->RevokeAward(['Token' => $token, 'AwardsId' => $awards_id, 'Revocation' => $revocation]);
        return $this->after((array)$r, (int)$cur['mundane_id']);
    }

    /**
     * Player::ReactivateAward for an award revoked from $player_id. A revoked award is held by nobody (mundane_id 0), so
     * the `award_row` fact cannot tie it to the path player: this reads the row and answers -1 (404) unless it was
     * stripped from that player, and 3 (409) for an award of theirs that is not revoked.
     */
    public function reactivate_award(int $awards_id, int $player_id, string $token): array
    {
        $cur = $this->award_raw($awards_id);
        $stripped = $cur !== null && (int)$cur['revoked'] === 1 && (int)$cur['stripped_from'] === $player_id;
        if (!$stripped) {
            if ($cur !== null && (int)$cur['mundane_id'] === $player_id && $player_id > 0) {
                return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'That award is not currently revoked.'];
            }
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $r = (new Player())->ReactivateAward(['Token' => $token, 'AwardsId' => $awards_id]);
        return $this->after((array)$r, $player_id);
    }

    /**
     * Player::RevokeAllAwards in one transaction (the domain revokes row by row with none; `ork_awards` is InnoDB). A
     * player who holds no award answers success with `Revoked` 0, not the domain's InvalidParameter (P3-17), after the
     * Legend check.
     *
     * @return array flat status; on success also Revoked (int)
     */
    public function revoke_all_awards(int $player_id, string $revocation, string $token): array
    {
        // The domain's Legend refusal, first: the zero-awards answer below must not let a park officer past it.
        if (Legend::blocksEdit((int)Ork3::$Lib->authorization->IsAuthorized($token), $player_id)) {
            return ['Status' => 5, 'Error' => 'No authorization', 'Detail' => Legend::REFUSED];
        }
        if ($this->held_count($player_id) === 0) {
            return ['Status' => 0, 'Error' => 'Success', 'Detail' => 0, 'Revoked' => 0];
        }
        $this->db->BeginTrans();
        try {
            $r = (array)(new Player())->RevokeAllAwards(['Token' => $token, 'MundaneId' => $player_id, 'Revocation' => $revocation]);
        } catch (\Throwable $e) {
            $this->db->RollbackTrans();
            throw $e;
        }
        $status = isset($r['Status']) && !is_array($r['Status']) ? (int)$r['Status'] : 1;
        if ($status !== 0) {
            $this->db->RollbackTrans();
            return ['Status' => $status, 'Error' => (string)($r['Error'] ?? ''), 'Detail' => $r['Detail'] ?? null];
        }
        if (!$this->db->CommitTrans()) {
            throw new \RuntimeException('ApiDataAwards::revoke_all_awards: the transaction did not commit');
        }
        $out = $this->after($r, $player_id);
        return $out + ['Revoked' => (int)($r['Detail'] ?? 0)];
    }

    /**
     * Player::ReconcileAward with P3-11's merge: it replaces the award, rank, giver, note and place on every call (and
     * never writes the date), so the stored row is read, the sent keys laid over it, and the domain called once. A new
     * `kingdom_award_id` must exist and belong to the holder's kingdom family (P3-26 e) and clears the custom name, as
     * the website's reconcile does; otherwise the custom name is kept. The place is one group, as in update_award. The
     * domain stamps the record as entered by the actor (by_whom_id) unless nothing changed and it already had an enterer.
     */
    public function reconcile_award(int $awards_id, array $changes, string $token): array
    {
        $cur = $this->award_raw($awards_id);
        if ($cur === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $holder = (int)$cur['mundane_id'];
        $ka = (int)$cur['kingdomaward_id'];
        $customName = (string)$cur['custom_name'];
        if (array_key_exists('kingdom_award_id', $changes) && (int)$changes['kingdom_award_id'] !== $ka) {
            $award = $this->kingdom_award_for($holder, (int)$changes['kingdom_award_id']);
            if ($award === null) {
                return self::invalid('kingdom_award_id', 'No such award.');
            }
            if (!$award['in_family']) {
                return self::invalid('kingdom_award_id', 'That award does not belong to the player\'s kingdom.');
            }
            $ka = (int)$changes['kingdom_award_id'];
            $customName = '';
        }
        $givenBy = array_key_exists('given_by_id', $changes) ? (int)$changes['given_by_id'] : (int)$cur['given_by_id'];
        if (array_key_exists('given_by_id', $changes) && !$this->player_exists($givenBy)) {
            return self::invalid('given_by_id', 'No such player.');
        }
        $place = $this->place_of($changes, $cur);
        if (isset($place['Status'])) {
            return $place;
        }
        $r = (new Player())->ReconcileAward([
            'Token' => $token,
            'AwardsId' => $awards_id,
            'KingdomAwardId' => $ka,
            'CustomName' => $customName,
            'Rank' => array_key_exists('rank', $changes) ? (int)$changes['rank'] : (int)$cur['rank'],
            'Date' => '',
            'GivenById' => $givenBy,
            'Note' => array_key_exists('note', $changes) ? (string)($changes['note'] ?? '') : (string)$cur['note'],
            'ParkId' => $place['park_id'],
            'KingdomId' => $place['kingdom_id'],
            'EventId' => $place['event_id'],
        ]);
        return $this->after((array)$r, $holder);
    }

    /** Awards the player holds now (revoked ones are held by nobody). */
    private function held_count(int $player_id): int
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'awards aw WHERE aw.mundane_id = :pid');
        $this->assertOk($rs, 'held_count');
        return $rs && $rs->Next() ? (int)$rs->n : 0;
    }

    /** A legacy flat result as the standard one; on success the player's profile caches are busted, as the website's model does. */
    private function after(array $r, int $player_id): array
    {
        $status = isset($r['Status']) && !is_array($r['Status']) ? (int)$r['Status'] : 1;
        if ($status === 0) {
            (new Player())->bustPlayerProfileCaches($player_id);
        }
        return ['Status' => $status, 'Error' => (string)($r['Error'] ?? ''), 'Detail' => $r['Detail'] ?? null];
    }

    /**
     * The place of an award after a PATCH: the stored one when no place key was sent, else the sent one, checked
     * (a park's kingdom is derived from the park, and an event's host is filled in; an event may be of any kingdom, since awards given at inter-kingdom
     * events are normal, and the handler has already required that the caller may see it). Returns a 422 result on an unknown park, kingdom or event.
     *
     * @return array{park_id:int,kingdom_id:int,event_id:int}|array{Status:int}
     */
    private function place_of(array $changes, array $cur): array
    {
        $keys = ['park_id', 'kingdom_id', 'event_id'];
        if (array_intersect($keys, array_keys($changes)) === []) {
            return ['park_id' => (int)$cur['at_park_id'], 'kingdom_id' => (int)$cur['at_kingdom_id'], 'event_id' => (int)$cur['at_event_id']];
        }
        $park = (int)($changes['park_id'] ?? 0);
        $kingdom = (int)($changes['kingdom_id'] ?? 0);
        $event = (int)($changes['event_id'] ?? 0);
        if ($park > 0) {
            $kingdom = $this->park_kingdom($park);
            if ($kingdom <= 0) {
                return self::invalid('park_id', 'No such park.');
            }
        } elseif ($kingdom > 0 && !$this->kingdom_exists($kingdom)) {
            return self::invalid('kingdom_id', 'No such kingdom.');
        }
        if ($event > 0) {
            $host = $this->event_host($event);
            if ($host === null) {
                return self::invalid('event_id', 'No such event.');
            }
            // Named by the event alone, the award is filed under its host, as on the website: park and kingdom lists read these.
            if ($park === 0 && $kingdom === 0) {
                $park = $host['park_id'];
                $kingdom = $park > 0 && $host['kingdom_id'] === 0 ? $this->park_kingdom($park) : $host['kingdom_id'];
            }
        }
        return ['park_id' => $park, 'kingdom_id' => $kingdom, 'event_id' => $event];
    }

    /** The stored award columns, unmapped (no draft-event masking: a write must keep what is stored). */
    private function award_raw(int $awards_id): ?array
    {
        if ($awards_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->aid = $awards_id;
        $rs = $this->db->DataSet(
            'SELECT aw.awards_id, aw.mundane_id, aw.stripped_from, aw.revoked, aw.kingdomaward_id, aw.award_id, aw.rank, aw.date,'
            . ' aw.given_by_id, aw.note, aw.custom_name, aw.at_park_id, aw.at_kingdom_id, aw.at_event_id, aw.by_whom_id'
            . ' FROM ' . DB_PREFIX . 'awards aw WHERE aw.awards_id = :aid'
        );
        $this->assertOk($rs, 'award_raw');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return $rs->CurrentFieldSet();
    }

    // ---- checks -------------------------------------------------------------------------------------------------

    /**
     * The kingdom award, whether it belongs to the recipient's kingdom family (the root kingdom of the recipient's home
     * kingdom, or a principality under that root), and its effective ladder and title flags. Null when no such row.
     *
     * @return array{in_family:bool,is_ladder:bool,is_title:bool}|null
     */
    private function kingdom_award_for(int $recipient, int $ka_id): ?array
    {
        if ($ka_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->ka = $ka_id;
        $this->db->pid = $recipient;
        $rs = $this->db->DataSet(
            'SELECT ka.kingdomaward_id, ka.is_ladder AS ka_ladder, ka.is_title AS ka_title, a.is_ladder AS a_ladder, a.is_title AS a_title,'
            . ' COALESCE(NULLIF(kk.parent_kingdom_id, 0), ka.kingdom_id) AS award_root,'
            . ' (SELECT COALESCE(NULLIF(hk.parent_kingdom_id, 0), hk.kingdom_id) FROM ' . DB_PREFIX . 'mundane m'
            . ' JOIN ' . DB_PREFIX . 'kingdom hk ON hk.kingdom_id = m.kingdom_id WHERE m.mundane_id = :pid) AS home_root'
            . ' FROM ' . DB_PREFIX . 'kingdomaward ka'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom kk ON kk.kingdom_id = ka.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id'
            . ' WHERE ka.kingdomaward_id = :ka'
        );
        $this->assertOk($rs, 'kingdom_award_for');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $home = (int)$rs->home_root;
        return [
            'in_family' => $home > 0 && (int)$rs->award_root === $home,
            // The canonical ladder rule (ka flag, base award flag, kingdom-original pseudo ladders) and the effective
            // title test (per-kingdom is_title or the base award's), as Court's duplicate guard reads them.
            'is_ladder' => \Award::effectiveIsLadder($ka_id, (int)$rs->ka_ladder, (int)$rs->a_ladder),
            'is_title' => (int)$rs->ka_title === 1 || (int)$rs->a_title === 1,
        ];
    }

    /**
     * Does the player hold this honor (not revoked)? On that date only when $date is given (the website's advisory
     * ledger probe), any date when null (a grant from a recommendation, P3-26 I3). Served by idx_awards_mundane_ka_rank_date.
     */
    private function holds(int $player_id, int $ka_id, int $rank, ?string $date): bool
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $this->db->ka = $ka_id;
        $this->db->rnk = $rank;
        if ($date !== null) {
            $this->db->d = $date;
        }
        $rs = $this->db->DataSet(
            'SELECT aw.awards_id FROM ' . DB_PREFIX . 'awards aw WHERE aw.mundane_id = :pid AND aw.kingdomaward_id = :ka AND aw.rank = :rnk'
            . ($date !== null ? ' AND aw.date = :d' : '') . ' AND (aw.revoked = 0 OR aw.revoked IS NULL) LIMIT 1'
        );
        $this->assertOk($rs, 'holds');
        return (bool)($rs && $rs->Next());
    }

    /**
     * The recommendation row. `ork_recommendations` is MyISAM: no row lock or rollback exists for it, so callers read it
     * under the honor's named lock (grant_lock_name) to serialise.
     */
    private function recommendation(int $rec_id): ?array
    {
        $this->db->Clear();
        $this->db->rid = $rec_id;
        $rs = $this->db->DataSet(
            'SELECT r.recommendations_id, r.mundane_id, r.kingdomaward_id, COALESCE(r.rank, 0) AS rec_rank, COALESCE(r.deleted_by, 0) AS deleted_by'
            . ' FROM ' . DB_PREFIX . 'recommendations r WHERE r.recommendations_id = :rid'
        );
        $this->assertOk($rs, 'recommendation');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return $rs->CurrentFieldSet();
    }

    /** GET_LOCK with LOCK_WAIT seconds through the shared `ApiNamedLock` (released by `unlock_all` in `finally`). */
    private function lock(string $name): bool
    {
        return (new ApiNamedLock())->acquire_lock($name, (int)self::LOCK_WAIT);
    }

    /** Releases the named locks; never throws (it runs in `finally`, after a grant may already be durable). */
    private function unlock_all(array $names): void
    {
        (new ApiNamedLock())->release_all($names);
    }

    private static function busy(): array
    {
        return ['Status' => 1, 'Error' => 'Busy', 'Detail' => null, 'Busy' => true];
    }

    private function player_exists(int $player_id): bool
    {
        return $player_id > 0 && $this->one('SELECT mundane_id AS id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :id', $player_id) > 0;
    }

    private function kingdom_exists(int $kingdom_id): bool
    {
        return $this->one('SELECT kingdom_id AS id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :id', $kingdom_id) > 0;
    }

    /** The event's own park and kingdom (0 for none), null when there is no such event. @return array{park_id:int,kingdom_id:int}|null */
    private function event_host(int $event_id): ?array
    {
        $this->db->Clear();
        $this->db->id = $event_id;
        $rs = $this->db->DataSet('SELECT park_id, kingdom_id FROM ' . DB_PREFIX . 'event WHERE event_id = :id');
        $this->assertOk($rs, 'event_host');
        return $rs && $rs->Next() ? ['park_id' => (int)$rs->park_id, 'kingdom_id' => (int)$rs->kingdom_id] : null;
    }

    /** The park's kingdom, 0 when there is no such park. */
    private function park_kingdom(int $park_id): int
    {
        return $this->one('SELECT kingdom_id AS id FROM ' . DB_PREFIX . 'park WHERE park_id = :id', $park_id);
    }

    /** The `id` column of the first row of a one-parameter lookup, 0 when none. */
    private function one(string $sql, int $id): int
    {
        if ($id <= 0) {
            return 0;
        }
        $this->db->Clear();
        $this->db->id = $id;
        $rs = $this->db->DataSet($sql);
        $this->assertOk($rs, 'one');
        return $rs && $rs->Next() ? (int)$rs->id : 0;
    }

    /** 422 on `date`: an award is never dated after today (db_today). */
    private static function future_date(): array
    {
        return self::invalid('date', 'An award cannot be dated after today.');
    }

    private static function invalid(string $field, string $message): array
    {
        return ['Status' => 4, 'Error' => 'Invalid parameter', 'Detail' => $message, 'Field' => $field];
    }

    private function assertOk($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataAwards::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
