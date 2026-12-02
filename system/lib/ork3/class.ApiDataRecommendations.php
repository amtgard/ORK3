<?php

/**
 * Award recommendation writes for API v2 (orkservice/Api/src/V2/Resources/Recommendations*WriteResource.php, task W-15).
 * Every call into a Player recommendation method goes through here, so the handler sees the standard FLAT status
 * (P3-06): ['Status' => 0|3|4|5|-1, 'Detail' => ...]; a 422 may name its input in 'Field' (the API property name);
 * 'Busy' => true when a named lock was not granted in time (503).
 *
 * The handler runs the read gate first (RecommendationMapping::requireVisible: Monarchy Only plus the private-kingdom
 * gate, P3-38a), so a recommendation the caller may not see never reaches a method here. What the Player methods still
 * refuse after that gate is an authority or state refusal, which they report as InvalidParameter (4); each wrapper
 * remaps it (the per-method map is in each docblock).
 *
 * Request keys are built one by one (P3-12): `FromProfile` (the Legend bypass) and `Granted` (the "granted"
 * notification) are never sent.
 *
 * `ork_recommendations` is MyISAM: row locks and rollback do not exist for it, so the writes that must not run twice
 * at once take a named lock (ApiNamedLock).
 *
 * New SQL: bound parameters or (int) casts only (gate 5); public methods have an underscore in their name.
 */
class ApiDataRecommendations extends Ork3
{
    /** Seconds a write waits for a concurrent one on the same lock (503 `busy`, Retry-After this long). */
    public const BUSY_RETRY_AFTER = 5;
    private const LOCK_WAIT = 5;
    /** Width of `reason` and of a second's `notes`. */
    public const TEXT_MAX = 400;
    /** Highest rank of a ladder the catalog's ladder map does not know (kingdom-original ladders). */
    private const DEFAULT_LADDER_MAX = 10;

    public function __construct()
    {
        parent::__construct();
    }

    // ---- reads -------------------------------------------------------------------------------------------------

    /** The recommendation row (live or dismissed) with the recipient's home scope; null when it does not exist. */
    public function rec_row(int $rec_id): ?array
    {
        if ($rec_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->rid = $rec_id;
        $rs = $this->db->DataSet(
            'SELECT r.recommendations_id, r.mundane_id, r.kingdomaward_id, r.award_id, r.rank, r.recommended_by_id,'
            . ' r.deleted_by, r.passed_to_local, r.monarchy_only, COALESCE(m.kingdom_id, 0) AS kingdom_id, COALESCE(m.park_id, 0) AS park_id'
            . ' FROM ' . DB_PREFIX . 'recommendations r LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = r.mundane_id'
            . ' WHERE r.recommendations_id = :rid'
        );
        $this->check($rs, 'rec_row');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $r = $rs->CurrentFieldSet();
        return [
            'recommendation_id' => (int)$r['recommendations_id'],
            'recipient_id' => (int)$r['mundane_id'],
            'kingdom_award_id' => (int)$r['kingdomaward_id'],
            'rank' => (int)$r['rank'],
            'author_id' => (int)$r['recommended_by_id'],
            // Player::LiveRecommendationClause: deleted_by 0 (historic rows) is not a dismissal.
            'dismissed' => (int)$r['deleted_by'] > 0,
            'kingdom_id' => (int)$r['kingdom_id'],
            'park_id' => (int)$r['park_id'],
        ];
    }

    /** A second's row; null when it does not exist. */
    public function second_row(int $second_id): ?array
    {
        if ($second_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->sid = $second_id;
        $rs = $this->db->DataSet(
            'SELECT recommendation_seconds_id, recommendations_id, supporter_mundane_id, deleted_at FROM ' . DB_PREFIX
            . 'recommendation_seconds WHERE recommendation_seconds_id = :sid'
        );
        $this->check($rs, 'second_row');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $r = $rs->CurrentFieldSet();
        return [
            'second_id' => (int)$r['recommendation_seconds_id'],
            'recommendation_id' => (int)$r['recommendations_id'],
            'supporter_id' => (int)$r['supporter_mundane_id'],
            'withdrawn' => $r['deleted_at'] !== null && (string)$r['deleted_at'] !== '',
        ];
    }

    /**
     * Is the recommendation's recipient inside a court scope (a batch's kingdom or park)? A park scope holds the
     * recipients homed in that park; a kingdom scope the recipients homed in it or in a principality its
     * recommendation lists fold in (Kingdom::GetStatsKingdomIds, as the website's Recommendations Manager lists them).
     */
    public function in_scope(int $recipient_kingdom, int $recipient_park, int $kingdom_id, int $park_id): bool
    {
        if ($park_id > 0) {
            return $recipient_park === $park_id;
        }
        if ($kingdom_id <= 0 || $recipient_kingdom <= 0) {
            return false;
        }
        $ids = array_map('intval', (array)Ork3::$Lib->kingdom->GetStatsKingdomIds($kingdom_id));
        return in_array($recipient_kingdom, $ids, true);
    }

    /** Live recommendations of one (recipient, kingdom award, rank) cluster (Player::LiveRecommendationClause). */
    public function live_cluster_count(int $player_id, int $ka_id, int $rank): int
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $this->db->ka = $ka_id;
        $this->db->rk = $rank;
        // sql-gate: ok - Player::LiveRecommendationClause() is a fixed literal fragment for the literal alias 'recs' (the one liveness rule)
        $rs = $this->db->DataSet(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'recommendations recs WHERE recs.mundane_id = :pid AND recs.kingdomaward_id = :ka'
            . ' AND recs.rank = :rk AND ' . \Player::LiveRecommendationClause('recs')
        );
        $this->check($rs, 'live_cluster_count');
        return $rs && $rs->Next() ? (int)$rs->CurrentFieldSet()['n'] : 0;
    }

    // ---- recommendations ---------------------------------------------------------------------------------------

    /**
     * POST /recommendations. Checks first (422 on the field): the recipient exists and is not suspended, is not the
     * caller; the kingdom award exists and belongs to the recipient's kingdom family (their home kingdom, or its parent
     * when it is a principality; the domain checks neither, P3-38c); the rank is 0 (none) or, for a ladder, at most the
     * ladder's top rank. Then, under a named lock per (author, recipient, kingdom award, rank) so two concurrent
     * requests cannot both pass the domain's duplicate check, Player::AddAwardRecommendation, and the new id is read
     * back by (author, recipient, kingdom award, rank, live) (the domain returns none, P3-38c).
     *
     * Domain map: 0 -> 0 with RecommendationId; 4 naming Monarchy Only -> 422 on monarchy_only; any other 4 (already
     * recommended by this author, already held, ladder topped out) -> 3 (409); 5 (a Legend, Legend::REFUSED) -> 5.
     *
     * @param array{player_id:int,kingdom_award_id:int,rank:int,reason:string,anonymous:bool,monarchy_only:bool} $in
     */
    public function add_recommendation(int $actor_id, string $token, array $in): array
    {
        $recipient = (int)$in['player_id'];
        $kaId = (int)$in['kingdom_award_id'];
        $rank = (int)$in['rank'];
        if ($recipient === $actor_id) {
            return self::invalid('player_id', 'You cannot recommend yourself.');
        }
        $who = $this->recipient($recipient);
        if ($who === null) {
            return self::invalid('player_id', 'No such player.');
        }
        $ka = $this->kingdom_award($kaId, $who['root']);
        if ($ka === null || !$ka['in_family']) {
            return self::invalid('kingdom_award_id', "No such award in this player's kingdom.");
        }
        if ($rank > $ka['max_rank']) {
            return self::invalid('rank', $ka['max_rank'] === 0
                ? 'This award has no ranks; leave rank out.'
                : 'The highest rank of this award is ' . $ka['max_rank'] . '.');
        }
        $lock = ApiNamedLock::lock_name('recadd:' . $actor_id . ':' . $recipient . ':' . $kaId . ':' . $rank);
        $locks = new ApiNamedLock();
        if (!$locks->acquire_lock($lock, self::LOCK_WAIT)) {
            return self::busy();
        }
        try {
            $before = $this->newest_live($actor_id, $recipient, $kaId, $rank);
            $r = $this->player()->AddAwardRecommendation([
                'Token' => $token,
                'MundaneId' => $recipient,
                'KingdomAwardId' => $kaId,
                'AwardId' => 0,
                'Rank' => $rank > 0 ? $rank : '',
                'Reason' => (string)$in['reason'],
                'Anonymous' => !empty($in['anonymous']) ? 1 : 0,
                'MonarchyOnly' => !empty($in['monarchy_only']) ? 1 : 0,
            ]);
            $status = self::statusOf($r);
            if ($status === 4) {
                $detail = (string)($r['Detail'] ?? '');
                return stripos($detail, 'Monarchy Only') !== false
                    ? self::invalid('monarchy_only', $detail)
                    : ['Status' => 3, 'Detail' => $detail];
            }
            if ($status !== 0) {
                return ['Status' => $status === 5 ? 5 : 1, 'Detail' => (string)($r['Detail'] ?? '')];
            }
            $after = $this->newest_live($actor_id, $recipient, $kaId, $rank);
            if ($after <= $before) {
                return ['Status' => 1, 'Detail' => 'The recommendation was not recorded.'];
            }
            return ['Status' => 0, 'RecommendationId' => $after];
        } finally {
            $locks->release_all([$lock]);
        }
    }

    /**
     * PATCH /recommendations/{id} (reason). Only the author (the domain's rule, checked here first so the refusal is
     * 403, not the domain's 4). Domain map: 0 -> 0; anything else -> 1.
     */
    public function edit_reason(int $actor_id, string $token, int $rec_id, string $reason): array
    {
        $rec = $this->rec_row($rec_id);
        if ($rec === null || $rec['dismissed']) {
            return ['Status' => -1];
        }
        if ($rec['author_id'] !== $actor_id) {
            return ['Status' => 5, 'Detail' => 'Only the recommender may change the reason.'];
        }
        $r = $this->player()->EditAwardRecommendationReason(['Token' => $token, 'RecommendationsId' => $rec_id, 'Reason' => $reason]);
        return self::plain($r, [4 => 1]);
    }

    /**
     * DELETE /recommendations/{id}: dismiss, never as granted (`Granted` is not sent, P3-12). The author, the recipient
     * and officers with create over the recipient's park may (RT-23). Domain map: 0 -> 0; 4 (after the read gate the
     * only one left is the authority refusal) -> 5; 5 -> 5.
     */
    public function dismiss(string $token, int $rec_id): array
    {
        $r = $this->player()->DeleteAwardRecommendation(['Token' => $token, 'RecommendationsId' => $rec_id]);
        return self::plain($r, [4 => 5]);
    }

    /**
     * POST /recommendations/{id}/restore. Officers with create over the recipient's park (the domain's rule). A live
     * recommendation answers success ("Already Active"). Domain map: 0 -> 0; 4 -> -1; 5 -> 5, except on a dismissed
     * recommendation, where it is -1: dismissed recommendations are listed to officers only, so a refused caller must
     * not tell a dismissed one from a missing one.
     */
    public function restore(string $token, int $rec_id, bool $dismissed): array
    {
        $r = $this->player()->RestoreAwardRecommendation(['Token' => $token, 'RecommendationsId' => $rec_id]);
        return self::plain($r, $dismissed ? [4 => -1, 5 => -1] : [4 => -1]);
    }

    /**
     * PUT /recommendations/{id}/snooze. The scope whose Crown lifts the snooze: a kingdom (the recipient's own or its
     * parent) or the recipient's park; with neither, the recipient's park (the domain's historical default). Officers
     * with edit over the recipient's park (the domain's rule). Domain map: 0 -> 0; 5 -> 5; 4 naming the scope -> 422
     * on the field sent; any other 4 (no Monarch or Regent recorded, so the snooze could never lift) -> 3.
     */
    public function snooze(string $token, int $rec_id, int $kingdom_id, int $park_id): array
    {
        $req = ['Token' => $token, 'RecommendationsId' => $rec_id];
        if ($kingdom_id > 0) {
            $req['ScopeKingdomId'] = $kingdom_id;
            $req['ScopeParkId'] = 0;
        } elseif ($park_id > 0) {
            $req['ScopeParkId'] = $park_id;
        }
        $r = $this->player()->SnoozeAwardRecommendation($req);
        if (self::statusOf($r) === 4) {
            $detail = (string)($r['Detail'] ?? '');
            if (stripos($detail, 'scope does not match') !== false) {
                return self::invalid($kingdom_id > 0 ? 'kingdom_id' : 'park_id', 'This scope is not the recipient\'s park, kingdom or parent kingdom.');
            }
            return ['Status' => 3, 'Detail' => $detail];
        }
        return self::plain($r, []);
    }

    /** DELETE /recommendations/{id}/snooze. Officers with edit over the recipient's park. Domain map: 0 -> 0; 5 -> 5; 4 -> -1. */
    public function unsnooze(string $token, int $rec_id): array
    {
        $r = $this->player()->UnsnoozeAwardRecommendation(['Token' => $token, 'RecommendationsId' => $rec_id]);
        return self::plain($r, [4 => -1]);
    }

    /**
     * PUT /recommendations/{id}/visibility (Monarchy Only). The domain sets the level itself: the caller's highest
     * authority over the recipient, never lowering an existing hide; lifting needs an officer at the stored level.
     * Domain map: 0 -> 0 (also "already visible"); 4 (after the read gate: the caller is no officer over the
     * recipient) -> 5; 5 (cannot lift at this level) -> 5.
     */
    public function set_monarchy_only(string $token, int $rec_id, bool $hidden): array
    {
        $r = $this->player()->SetRecommendationMonarchyOnly(['Token' => $token, 'RecommendationsId' => $rec_id, 'Hidden' => $hidden ? 1 : 0]);
        $out = self::plain($r, [4 => 5]);
        if ($out['Status'] === 5) {
            $out['Detail'] = $hidden
                ? 'Only officers of this player\'s park or kingdom can mark a recommendation Monarchy Only.'
                : 'Only an officer who can see this recommendation at its level can make it visible.';
        }
        return $out;
    }

    /**
     * POST /recommendations/{id}/pass-to-local. Officers with create over the recipient's kingdom (the domain's rule;
     * a parent kingdom's officers through the principality traversal). Domain map: 0 -> 0; 5 -> 5; 4 -> -1.
     */
    public function set_passed_to_local(string $token, int $rec_id, bool $passed): array
    {
        $r = $this->player()->SetRecommendationPassedToLocal(['Token' => $token, 'RecommendationsId' => $rec_id, 'Passed' => $passed ? 1 : 0]);
        return self::plain($r, [4 => -1]);
    }

    // ---- seconds -----------------------------------------------------------------------------------------------

    /**
     * POST /recommendations/{id}/seconds. The recipient may not second (403, checked here so the domain's 4 is not
     * read as a validation error); one second per player per recommendation (the domain and the table's unique key),
     * serialised by a named lock per (recommendation, supporter) so a concurrent pair answers 409, not a broken insert.
     * Domain map: 0 -> 0 with SecondId; 4 (the author, an own recommendation for the same award and rank, already
     * seconded) -> 3; 5 -> 5.
     */
    public function add_second(int $actor_id, string $token, int $rec_id, string $notes): array
    {
        $rec = $this->rec_row($rec_id);
        if ($rec === null || $rec['dismissed']) {
            return ['Status' => -1];
        }
        if ($rec['recipient_id'] === $actor_id) {
            return ['Status' => 5, 'Detail' => 'You cannot second a recommendation for yourself.'];
        }
        $lock = ApiNamedLock::lock_name('recsecond:' . $rec_id . ':' . $actor_id);
        $locks = new ApiNamedLock();
        if (!$locks->acquire_lock($lock, self::LOCK_WAIT)) {
            return self::busy();
        }
        try {
            $r = $this->player()->AddSecondToRecommendation(['Token' => $token, 'RecommendationsId' => $rec_id, 'Notes' => $notes]);
            $out = self::plain($r, [4 => 3]);
            if ($out['Status'] === 0) {
                $id = (int)($r['Detail'] ?? 0);
                if ($id <= 0) {
                    return ['Status' => 1, 'Detail' => 'The second was not recorded.'];
                }
                $out['SecondId'] = $id;
            }
            return $out;
        } finally {
            $locks->release_all([$lock]);
        }
    }

    /**
     * PATCH /recommendations/{id}/seconds/{second_id} (notes). Only the supporter (checked here: 403). A withdrawn
     * second is 404. Domain map: 0 -> 0; anything else -> 1.
     */
    public function edit_second(int $actor_id, string $token, int $second_id, string $notes): array
    {
        $s = $this->second_row($second_id);
        if ($s === null || $s['withdrawn']) {
            return ['Status' => -1];
        }
        if ($s['supporter_id'] !== $actor_id) {
            return ['Status' => 5, 'Detail' => 'Only the supporter may change the notes of a second.'];
        }
        $r = $this->player()->EditSecondNotes(['Token' => $token, 'RecommendationSecondsId' => $second_id, 'Notes' => $notes]);
        return self::plain($r, [4 => 1]);
    }

    /**
     * DELETE /recommendations/{id}/seconds/{second_id}: withdraw. The supporter, or officers with create over the
     * recipient's park (the domain's rule). A withdrawn second is 404. Domain map: 0 -> 0; 4 (after the checks here:
     * the authority refusal) -> 5.
     */
    public function withdraw_second(string $token, int $second_id): array
    {
        $s = $this->second_row($second_id);
        if ($s === null || $s['withdrawn']) {
            return ['Status' => -1];
        }
        $r = $this->player()->WithdrawSecond(['Token' => $token, 'RecommendationSecondsId' => $second_id]);
        return self::plain($r, [4 => 5]);
    }

    // ---- cluster resolution ------------------------------------------------------------------------------------

    /**
     * POST /recommendations/cluster-resolutions: close every live recommendation of a (recipient, kingdom award, rank)
     * cluster as granted (each one's advocates are notified), after the honor was granted without naming a
     * recommendation. Checks: the kingdom award belongs to the recipient's kingdom family (422), and the recipient
     * holds the honor, not revoked (409: no "granted" notice for an honor nobody granted). Runs under the honor's
     * grant lock (ApiDataAwards::grant_lock_name), so it serialises with grants of the same honor. Player::
     * ResolveRecommendationCluster checks no token itself: each member goes through DeleteAwardRecommendation with the
     * caller's token, which skips the Monarchy Only members the caller may not see.
     *
     * @return array flat status; on success Resolved (closed now) and Remaining (live members left: hidden ones)
     */
    public function resolve_cluster(string $token, int $player_id, int $ka_id, int $rank): array
    {
        $who = $this->recipient($player_id);
        if ($who === null) {
            return ['Status' => -1];
        }
        $ka = $this->kingdom_award($ka_id, $who['root']);
        if ($ka === null || !$ka['in_family']) {
            return self::invalid('kingdom_award_id', "No such award in this player's kingdom.");
        }
        $lock = \ApiDataAwards::grant_lock_name($player_id, $ka_id, $rank);
        $locks = new ApiNamedLock();
        if (!$locks->acquire_lock($lock, self::LOCK_WAIT)) {
            return self::busy();
        }
        try {
            if (!$this->holds($player_id, $ka_id, $rank)) {
                return ['Status' => 3, 'Detail' => 'The player does not hold this award at this rank; grant it first.'];
            }
            $r = $this->player()->ResolveRecommendationCluster([
                'Token' => $token, 'MundaneId' => $player_id, 'KingdomAwardId' => $ka_id, 'Rank' => $rank,
            ]);
            if (self::statusOf($r) !== 0) {
                return ['Status' => 1];
            }
            return ['Status' => 0, 'Resolved' => (int)($r['Resolved'] ?? 0), 'Remaining' => $this->live_cluster_count($player_id, $ka_id, $rank)];
        } finally {
            $locks->release_all([$lock]);
        }
    }

    // ---- private -----------------------------------------------------------------------------------------------

    /** The domain object (a seam: a test overrides it to make a domain call fail). */
    protected function player(): Player
    {
        return new Player();
    }

    /** The recipient's family root (home kingdom, or its parent for a principality); null when unknown or suspended. */
    private function recipient(int $player_id): ?array
    {
        if ($player_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT m.mundane_id, m.suspended, COALESCE(NULLIF(k.parent_kingdom_id, 0), k.kingdom_id, 0) AS root FROM ' . DB_PREFIX . 'mundane m'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id WHERE m.mundane_id = :pid'
        );
        $this->check($rs, 'recipient');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $r = $rs->CurrentFieldSet();
        if ((int)$r['suspended'] === 1) {
            return null;
        }
        return ['root' => (int)$r['root']];
    }

    /** The kingdom award: whether it is in the family `$root`, and its top rank (0 for an unranked award). */
    private function kingdom_award(int $ka_id, int $root): ?array
    {
        if ($ka_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->ka = $ka_id;
        $rs = $this->db->DataSet(
            'SELECT ka.kingdomaward_id, ka.award_id, ka.is_ladder AS ka_ladder, a.is_ladder AS a_ladder,'
            . ' COALESCE(NULLIF(kk.parent_kingdom_id, 0), ka.kingdom_id) AS award_root'
            . ' FROM ' . DB_PREFIX . 'kingdomaward ka'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom kk ON kk.kingdom_id = ka.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id'
            . ' WHERE ka.kingdomaward_id = :ka'
        );
        $this->check($rs, 'kingdom_award');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $r = $rs->CurrentFieldSet();
        $max = 0;
        if (\Award::effectiveIsLadder($ka_id, (int)$r['ka_ladder'], (int)$r['a_ladder'])) {
            $map = \Award::GetLadderMasterMap();
            $max = (int)($map[(int)$r['award_id']]['MaxRank'] ?? self::DEFAULT_LADDER_MAX);
        }
        return ['in_family' => $root > 0 && (int)$r['award_root'] === $root, 'max_rank' => $max];
    }

    /** The newest live recommendation of this (author, recipient, kingdom award, rank); 0 when none. */
    private function newest_live(int $author, int $recipient, int $ka_id, int $rank): int
    {
        $this->db->Clear();
        $this->db->au = $author;
        $this->db->pid = $recipient;
        $this->db->ka = $ka_id;
        $this->db->rk = $rank;
        // sql-gate: ok - Player::LiveRecommendationClause() is a fixed literal fragment for the literal alias 'recs' (the one liveness rule)
        $rs = $this->db->DataSet(
            'SELECT COALESCE(MAX(recs.recommendations_id), 0) AS id FROM ' . DB_PREFIX . 'recommendations recs'
            . ' WHERE recs.mundane_id = :pid AND recs.kingdomaward_id = :ka AND recs.rank = :rk AND recs.recommended_by_id = :au'
            . ' AND ' . \Player::LiveRecommendationClause('recs')
        );
        $this->check($rs, 'newest_live');
        return $rs && $rs->Next() ? (int)$rs->CurrentFieldSet()['id'] : 0;
    }

    /** Does the player hold this honor (kingdom award and rank), not revoked? */
    private function holds(int $player_id, int $ka_id, int $rank): bool
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $this->db->ka = $ka_id;
        $this->db->rk = $rank;
        $rs = $this->db->DataSet(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'awards WHERE mundane_id = :pid AND kingdomaward_id = :ka AND rank = :rk AND revoked = 0'
        );
        $this->check($rs, 'holds');
        return $rs && $rs->Next() && (int)$rs->CurrentFieldSet()['n'] > 0;
    }

    /** A flat Player result in the standard vocabulary; `$remap` maps a domain status to another (e.g. 4 => 5). */
    private static function plain(mixed $r, array $remap): array
    {
        $status = self::statusOf($r);
        if ($status !== 0 && isset($remap[$status])) {
            $status = $remap[$status];
        } elseif (!in_array($status, [0, 3, 4, 5, -1], true)) {
            $status = 1;
        }
        return ['Status' => $status, 'Detail' => is_array($r) ? (string)($r['Detail'] ?? '') : ''];
    }

    private static function statusOf(mixed $r): int
    {
        if (!is_array($r) || !isset($r['Status']) || is_array($r['Status'])) {
            return 1;
        }
        return is_numeric($r['Status']) ? (int)$r['Status'] : 1;
    }

    private static function invalid(string $field, string $detail): array
    {
        return ['Status' => 4, 'Field' => $field, 'Detail' => $detail];
    }

    private static function busy(): array
    {
        return ['Status' => 1, 'Busy' => true];
    }

    private function check(mixed $rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataRecommendations::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
