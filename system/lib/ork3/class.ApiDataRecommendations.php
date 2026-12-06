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
 * Request keys are built one by one (P3-12): `FromProfile` (the Legend bypass) is never sent, and `Granted` (the
 * "granted" notification) only by resolve_cluster, fixed here after its own checks, never from a request.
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
        $ka = $this->kingdom_award($kaId, $who);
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
    public function dismiss_rec(string $token, int $rec_id): array
    {
        $r = $this->player()->DeleteAwardRecommendation(['Token' => $token, 'RecommendationsId' => $rec_id]);
        return self::plain($r, [4 => 5]);
    }

    /**
     * POST /recommendations/{id}/restore. Officers with create over the recipient's park (the domain's rule). A live
     * recommendation answers success ("Already Active"). Domain map: 0 -> 0; 4 -> -1; 5 -> 5, except on a dismissed
     * recommendation, where it is -1: dismissed recommendations are listed to officers only, so a refused caller must
     * not tell a dismissed one from a missing one.
     *
     * Only a dismissal is restored (CL-P3C, W-15 M-3): a recommendation closed as granted is 3 (409) to an officer who could
     * otherwise restore it (-1 to anyone else, as above), so it can never go onto a court line or be granted a second time.
     * See `closed_as_granted` for what counts.
     */
    public function restore_rec(int $actor_id, string $token, int $rec_id, bool $dismissed): array
    {
        if ($dismissed && $this->closed_as_granted($rec_id)) {
            $row = $this->rec_row($rec_id);
            if ($row === null || !Ork3::$Lib->authorization->HasAuthority($actor_id, AUTH_PARK, $row['park_id'], AUTH_CREATE)) {
                return ['Status' => -1];
            }
            return ['Status' => 3, 'Detail' => 'This recommendation was closed as granted; only a dismissed recommendation can be restored.'];
        }
        $r = $this->player()->RestoreAwardRecommendation(['Token' => $token, 'RecommendationsId' => $rec_id]);
        return self::plain($r, $dismissed ? [4 => -1, 5 => -1] : [4 => -1]);
    }

    /**
     * Whether a closed recommendation was closed as granted. The domain keeps no flag on the row: a granted close is a soft
     * delete like a dismissal, told apart only by its `danger_audit` row (`Player::DeleteAwardRecommendation` with `Granted`
     * set, which every API and website grant path, cluster resolution and court finalize send; or
     * `Player::resolve_court_line_recommendation` / the older `close_recommendation_as_granted`, a court commit). So:
     *   1. the newest of those audit rows for this recommendation records a granted close, unless the recipient holds no unrevoked
     *      grant of the kingdom award at its rank or higher (of any date) and a grant at that rank or higher has been revoked
     *      (CL-P3D, Phase 3 gate F-2: only a grant revoked as given in error reopens it); or
     *   2. the recipient holds an unrevoked grant of the same kingdom award at its rank or higher (`rank_fulfils`) dated on or after
     *      the day it was recommended: the honour was given since, so the recommendation is fulfilled whatever its close says. This covers
     *      closes written before the `Granted` flag existed (October 2026) and is the same "fulfils" rule as cluster resolution.
     */
    private function closed_as_granted(int $rec_id): bool
    {
        $this->db->Clear();
        $this->db->rid = $rec_id;
        $rs = $this->db->DataSet(
            'SELECT r.mundane_id, r.kingdomaward_id, COALESCE(r.rank, 0) AS rk, r.date_recommended FROM ' . DB_PREFIX . 'recommendations r'
            . ' WHERE r.recommendations_id = :rid'
        );
        $this->check($rs, 'closed_as_granted');
        if (!$rs || !$rs->Next()) {
            return false;
        }
        $rec = $rs->CurrentFieldSet();
        $recipient = (int)$rec['mundane_id'];

        // 1. The newest recorded close of this recommendation (served by idx_entity_id: the recipient's audit rows).
        $this->db->Clear();
        $this->db->pid = $recipient;
        $rs = $this->db->DataSet(
            'SELECT method_call, parameters FROM ' . DB_PREFIX . 'danger_audit WHERE entity_id = :pid AND entity = \'Player\''
            . " AND method_call IN ('Player::DeleteAwardRecommendation', 'Player::resolve_court_line_recommendation', 'Player::close_recommendation_as_granted')"
            . ' ORDER BY danger_audit_id DESC'
        );
        $this->check($rs, 'closed_as_granted');
        while ($rs && $rs->Next()) {
            $a = $rs->CurrentFieldSet();
            $p = json_decode((string)$a['parameters'], true);
            if (!is_array($p) || (int)($p['RecommendationsId'] ?? 0) !== $rec_id) {
                continue;
            }
            if ((string)$a['method_call'] !== 'Player::DeleteAwardRecommendation' || !empty($p['Granted'])) {
                // The recorded close holds while a grant that fulfils it stands, whatever its date (a backdated grant closes
                // the recommendation it names). It reopens only when a grant that fulfilled it has since been revoked and none
                // stands: the honour was given in error (CL-P3D, Phase 3 gate F-2). A close that left no fulfilling grant (a
                // court line of a lower rank or another award, an undated legacy grant) stays closed: nothing was revoked.
                if ($this->holds_fulfilling($recipient, (int)$rec['kingdomaward_id'], (int)$rec['rk'], '0000-00-00')) {
                    return true;
                }
                return !$this->had_revoked_fulfilling($recipient, (int)$rec['kingdomaward_id'], (int)$rec['rk']);
            }
            break; // the newest close was a plain dismissal
        }

        // 2. The honour was given on or after the day it was recommended.
        $since = substr(trim((string)$rec['date_recommended']), 0, 10);
        return $this->holds_fulfilling($recipient, (int)$rec['kingdomaward_id'], (int)$rec['rk'], preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) ? $since : '0000-00-00');
    }

    /** Does the player hold an unrevoked, dated grant of the kingdom award at this rank or higher (`rank_fulfils`), dated on or after $since? */
    private function holds_fulfilling(int $player, int $kingdom_award, int $rank, string $since): bool
    {
        $this->db->Clear();
        $this->db->pid = $player;
        $this->db->ka = $kingdom_award;
        $this->db->rk = $rank;
        $this->db->since = $since;
        $rs = $this->db->DataSet(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'awards WHERE mundane_id = :pid AND kingdomaward_id = :ka AND COALESCE(rank, 0) >= :rk'
            . " AND revoked = 0 AND date > '0000-00-00' AND date >= :since"
        );
        $this->check($rs, 'closed_as_granted');
        return $rs && $rs->Next() && (int)$rs->CurrentFieldSet()['n'] > 0;
    }

    /** Was a grant of the kingdom award at this rank or higher (`rank_fulfils`) given to the player and later revoked? */
    private function had_revoked_fulfilling(int $player, int $kingdom_award, int $rank): bool
    {
        $this->db->Clear();
        $this->db->pid = $player;
        $this->db->ka = $kingdom_award;
        $this->db->rk = $rank;
        $rs = $this->db->DataSet(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'awards WHERE mundane_id = :pid AND kingdomaward_id = :ka AND COALESCE(rank, 0) >= :rk'
            . ' AND revoked = 1'
        );
        $this->check($rs, 'closed_as_granted');
        return $rs && $rs->Next() && (int)$rs->CurrentFieldSet()['n'] > 0;
    }

    /**
     * PUT /recommendations/{id}/snooze. The scope whose Crown lifts the snooze: a kingdom (the recipient's own or its
     * parent) or the recipient's park; with neither, the recipient's park (the domain's historical default). Officers
     * with edit over the recipient's park (the domain's rule). Domain map: 0 -> 0; 5 -> 5; 4 naming the scope -> 422
     * on the field sent; any other 4 (no Monarch or Regent recorded, so the snooze could never lift) -> 3.
     */
    public function snooze_rec(string $token, int $rec_id, int $kingdom_id, int $park_id): array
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
    public function unsnooze_rec(string $token, int $rec_id): array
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
     * POST /recommendations/cluster-resolutions: close, as granted (each one's advocates are notified), the live
     * recommendations of a (recipient, kingdom award, rank) cluster that an award granted without naming them has
     * fulfilled. Checks: the kingdom award is the recipient's (422); under the honor's grant lock
     * (ApiDataAwards::grant_lock_name, so it serialises with grants of the same honor), the recipient holds an unrevoked
     * grant of the honor dated on or after the oldest live recommendation the caller may see (409 otherwise: no
     * "granted" notice for an old instance of a repeatable award, fix round 1 I-2). Only the recommendations the caller
     * may see (Monarchy Only; the handler has already refused a private kingdom's recommendations to a caller without
     * kingdom create, I-3) and made on or before that grant are closed, each through DeleteAwardRecommendation with the
     * caller's token, as Player::ResolveRecommendationCluster does it, and with its `Granted` flag set here, never taken
     * from the request (P3-12). ResolveRecommendationCluster itself is not called: it closes every live member whatever
     * its date.
     *
     * @return array flat status; on success Resolved (closed now) and Remaining (live members the caller may see, left
     *               open because they are newer than the grant)
     */
    public function resolve_cluster(int $actor_id, string $token, int $player_id, int $ka_id, int $rank): array
    {
        $who = $this->recipient($player_id);
        if ($who === null) {
            return ['Status' => -1];
        }
        $ka = $this->kingdom_award($ka_id, $who);
        if ($ka === null || !$ka['in_family']) {
            return self::invalid('kingdom_award_id', "No such award in this player's kingdom.");
        }
        $lock = \ApiDataAwards::grant_lock_name($player_id, $ka_id, $rank);
        $locks = new ApiNamedLock();
        if (!$locks->acquire_lock($lock, self::LOCK_WAIT)) {
            return self::busy();
        }
        try {
            $live = $this->live_cluster($actor_id, $player_id, $ka_id, $rank);
            if ($live === []) {
                return ['Status' => 0, 'Resolved' => 0, 'Remaining' => 0];
            }
            $granted = $this->latest_grant_date($player_id, $ka_id, $rank);
            if ($granted !== null) {
                $granted = min($granted, $this->today()); // a (legacy) future-dated grant counts as given today (CL-P3C)
            }
            if ($granted === null || strcmp($granted, (string)reset($live)) < 0) {
                return ['Status' => 3, 'Detail' => 'The player holds no grant of this award and rank given on or after its open recommendations; grant it first.'];
            }
            $closed = $this->close_granted_cluster($actor_id, $token, $player_id, $ka_id, $rank, $granted);
            return ['Status' => 0, 'Resolved' => $closed['Resolved'], 'Remaining' => $closed['Remaining']];
        } finally {
            $locks->release_all([$lock]);
        }
    }

    /**
     * THE close path for a granted honour's recommendations, shared by `resolve_cluster` and court finalize
     * (`ApiDataCourts::finalize_court`, W-17 follow-up): closes, as granted, each live recommendation of the (recipient, kingdom
     * award, rank) cluster that $actor_id may see (Monarchy Only) and that was made on or before $granted (the grant's date,
     * Y-m-d, capped at today on the database clock), through DeleteAwardRecommendation with the caller's token and `Granted` = 1 set here. Each one's liveness is
     * re-read just before it is closed and a recommendation closed meanwhile is skipped (review N-3: no second "granted"
     * notice). When the recipient's kingdom keeps recommendations private, only its kingdom create officers may close them
     * (the read gate's private-kingdom step, P2-13): anyone else closes nothing (`Gated`), and is told nothing.
     *
     * The CALLER MUST HOLD the honour's grant lock (ApiDataAwards::grant_lock_name); this method never takes it, because
     * GET_LOCK is re-entrant per connection and one release would leave a second acquisition held.
     *
     * $named_rec (W-03, wave 3C review I-3): the recommendation a grant names is closed whatever its date: it is the one granted.
     *
     * @return array{Resolved:int,Remaining:int,Gated:bool} Remaining: live members the caller may see still open afterwards
     */
    public function close_granted_cluster(int $actor_id, string $token, int $player_id, int $ka_id, int $rank, string $granted, int $named_rec = 0): array
    {
        if (!$this->private_gate_allows($actor_id, $player_id)) {
            return ['Resolved' => 0, 'Remaining' => 0, 'Gated' => true];
        }
        // The grant counts as given no later than today (CL-P3C): a future date never closes a recommendation made after today.
        $granted = min(substr($granted, 0, 10), $this->today());
        $vis = Ork3::$Lib->recommendationvisibility;
        $resolved = 0;
        foreach ($this->live_cluster($actor_id, $player_id, $ka_id, $rank) as $id => $date) {
            if ($id !== $named_rec && strcmp($date, $granted) > 0) {
                continue;
            }
            $now = $vis->loadRec($id);
            if ($now === null || $now['Deleted']) {
                continue;
            }
            $r = $this->player()->DeleteAwardRecommendation(['Token' => $token, 'RecommendationsId' => $id, 'Granted' => 1]);
            if (self::statusOf($r) === 0) {
                $resolved++;
            }
        }
        return ['Resolved' => $resolved, 'Remaining' => count($this->live_cluster($actor_id, $player_id, $ka_id, $rank)), 'Gated' => false];
    }

    /**
     * THE rank rule (wave 3C review I-1), one rule for a court line drawn from a recommendation (add and stage), a W-03 grant
     * from one, and what fulfils one (restore, `closed_as_granted`): a grant or line at $rank answers a recommendation at
     * $rec_rank when it is that rank or higher. Unranked awards are rank 0 on both sides, so they always match.
     */
    public static function rank_fulfils(int $rank, int $rec_rank): bool
    {
        return $rank >= $rec_rank;
    }

    /**
     * The private-kingdom step of the read gate (RecommendationMapping::recsPublic, P2-13) for any route that reads or closes
     * a recipient's recommendations outside `/recommendations/{id}`: true when the recipient's kingdom keeps them public
     * (`AwardRecsPublic`, default public), or $actor_id has kingdom create authority there; false for an unknown or suspended
     * recipient. Shared by the cluster close, court lines (`ApiDataCourts::add_line`) and W-03 grants (wave 3C review I-2).
     */
    public function private_gate_allows(int $actor_id, int $player_id): bool
    {
        $who = $this->recipient($player_id);
        if ($who === null) {
            return false; // unknown or suspended: close nothing (resolve_cluster answers 404 before it gets here)
        }
        $kid = $who['kingdom_id'];
        if ($kid <= 0) {
            return true;
        }
        $stored = (new ApiDataKingdoms())->public_configuration($kid, ['AwardRecsPublic']);
        if (array_key_exists('AwardRecsPublic', $stored)) {
            $v = json_decode(stripslashes((string)$stored['AwardRecsPublic']), true);
            $v = json_last_error() === JSON_ERROR_NONE ? $v : $stored['AwardRecsPublic'];
            if (!(is_scalar($v) && (int)$v === 1)) {
                return (bool)Ork3::$Lib->authorization->HasAuthority($actor_id, AUTH_KINGDOM, $kid, AUTH_CREATE);
            }
        }
        return true;
    }

    // ---- private -----------------------------------------------------------------------------------------------

    /** Today on the database clock (UTC), the one clock for award dates (ApiDataAwards::db_today). */
    private function today(): string
    {
        return (new ApiDataAwards())->db_today();
    }

    /** The domain object (a seam: a test overrides it to make a domain call fail). */
    protected function player(): Player
    {
        return new Player();
    }

    /** The recipient's home kingdom and its parent (0 for a kingdom); null when unknown or suspended. */
    private function recipient(int $player_id): ?array
    {
        if ($player_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT m.mundane_id, m.suspended, m.kingdom_id, COALESCE(k.parent_kingdom_id, 0) AS parent_kingdom_id FROM ' . DB_PREFIX . 'mundane m'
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
        return ['kingdom_id' => (int)$r['kingdom_id'], 'parent_kingdom_id' => (int)$r['parent_kingdom_id']];
    }

    /**
     * The kingdom award: whether it is the recipient's (an award of their own home kingdom, or of its parent kingdom when
     * the home is a principality; never a child or sibling principality's, fix round 1 M-2), and its top rank (0 for an
     * unranked award).
     */
    private function kingdom_award(int $ka_id, array $who): ?array
    {
        if ($ka_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->ka = $ka_id;
        $rs = $this->db->DataSet(
            'SELECT ka.kingdomaward_id, ka.kingdom_id, ka.award_id, ka.is_ladder AS ka_ladder, a.is_ladder AS a_ladder'
            . ' FROM ' . DB_PREFIX . 'kingdomaward ka'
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
        $kid = (int)$r['kingdom_id'];
        $mine = $kid > 0 && ($kid === $who['kingdom_id'] || ($who['parent_kingdom_id'] > 0 && $kid === $who['parent_kingdom_id']));
        return ['in_family' => $mine, 'max_rank' => $max];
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

    /**
     * The conferral date (`awards.date`, Y-m-d) of the newest unrevoked grant of this honor; null when none. `date` is
     * the date the award was given and is set on 98.5% of rows; `entered_at` is missing on 40% (every legacy row) and
     * trails `date` by over 30 days on 17% of recent rows, so it says when a grant was typed in, not when it was given.
     */
    private function latest_grant_date(int $player_id, int $ka_id, int $rank): ?string
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $this->db->ka = $ka_id;
        $this->db->rk = $rank;
        $rs = $this->db->DataSet(
            'SELECT MAX(date) AS d FROM ' . DB_PREFIX . "awards WHERE mundane_id = :pid AND kingdomaward_id = :ka AND COALESCE(rank, 0) = :rk AND revoked = 0 AND date > '0000-00-00'"
        );
        $this->check($rs, 'latest_grant_date');
        $d = $rs && $rs->Next() ? (string)($rs->CurrentFieldSet()['d'] ?? '') : '';
        return $d === '' ? null : substr($d, 0, 10);
    }

    /**
     * The live recommendations of one (recipient, kingdom award, rank) cluster that `$actor` may see
     * (RecommendationVisibility::canSee, the gate requireVisible starts with; the private-kingdom gate is the handler's),
     * oldest first: [recommendation id => date recommended (Y-m-d, '' when none)]. Rank as the domain reads it,
     * COALESCE(rank, 0) (fix round 1 M-1).
     */
    private function live_cluster(int $actor_id, int $player_id, int $ka_id, int $rank): array
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $this->db->ka = $ka_id;
        $this->db->rk = $rank;
        // sql-gate: ok - Player::LiveRecommendationClause() is a fixed literal fragment for the literal alias 'recs' (the one liveness rule)
        $rs = $this->db->DataSet(
            'SELECT recs.recommendations_id, recs.date_recommended FROM ' . DB_PREFIX . 'recommendations recs WHERE recs.mundane_id = :pid'
            . ' AND recs.kingdomaward_id = :ka AND COALESCE(recs.rank, 0) = :rk AND ' . \Player::LiveRecommendationClause('recs')
            . ' ORDER BY recs.date_recommended, recs.recommendations_id'
        );
        $this->check($rs, 'live_cluster');
        $rows = [];
        while ($rs && $rs->Next()) {
            $r = $rs->CurrentFieldSet();
            $date = substr(trim((string)$r['date_recommended']), 0, 10);
            $rows[(int)$r['recommendations_id']] = $date === '0000-00-00' ? '' : $date;
        }
        $vis = Ork3::$Lib->recommendationvisibility;
        $out = [];
        foreach ($rows as $id => $date) {
            $rec = $vis->loadRec($id);
            if ($rec !== null && $vis->canSee($actor_id, $rec)) {
                $out[$id] = $date;
            }
        }
        return $out;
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
