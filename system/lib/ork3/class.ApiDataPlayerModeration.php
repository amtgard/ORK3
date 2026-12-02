<?php

/**
 * Player moderation writes for API v2 (W-02; orkservice/Api/src/V2/Resources/PlayerModeration*WriteResource.php).
 *
 * Two kinds of method live here:
 *   - bound readers (`moderation_state`), the read-back after a write: never a GhettoCache'd domain getter (P3-14);
 *   - write wrappers (P3-06) around legacy methods that answer outside the standard flat vocabulary, take an actor
 *     from input, or need a cache bust or a check the website's controller did. Each returns the standard flat shape
 *     `['Status' => int, 'Error' => string, 'Detail' => mixed]` (0 ok; -1 not found; 3 conflict; 4 invalid; 5 not
 *     authorized; 1 internal) plus named payload keys, so the handler unwraps it with `DomainResult::flat`.
 *
 * Every wrapper builds the domain request key by key (P3-12) and fills "by whom" from the actor it is given, never
 * from input (P3-10). Authority is the route's policy plus the domain's own check; nothing here grants anything.
 * New SQL: bound parameters or (int) casts only (gate 5); the constructor does no I/O.
 */
class ApiDataPlayerModeration extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * The moderation columns of one player, read fresh (primary key lookup), or null when there is no such player.
     *
     * @return array{active: bool, restricted: bool, banned: bool, waivered: bool, suspended: bool,
     *               suspended_at: string, suspended_until: string, suspension_reason: string,
     *               suspension_propagates: bool, suspended_by_id: int, is_legend: bool, park_id: int, kingdom_id: int}|null
     */
    public function moderation_state(int $player_id): ?array
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT active, restricted, penalty_box, waivered, suspended, suspended_at, suspended_until, suspension,'
            . ' suspension_propagates, suspended_by_id, is_legend, park_id, kingdom_id'
            . ' FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :pid'
        );
        $this->check($rs, 'moderation_state');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $r = $rs->CurrentFieldSet();
        return [
            'active' => (int)$r['active'] === 1,
            'restricted' => (int)$r['restricted'] === 1,
            'banned' => (int)$r['penalty_box'] === 1,
            'waivered' => (int)$r['waivered'] === 1,
            'suspended' => (int)$r['suspended'] === 1,
            // raw column text ('' for NULL); the handler normalises with Support/Values (J-7)
            'suspended_at' => (string)$r['suspended_at'],
            'suspended_until' => (string)$r['suspended_until'],
            'suspension_reason' => (string)$r['suspension'],
            // NULL is the domain's default (propagates) for rows written before the column existed
            'suspension_propagates' => $r['suspension_propagates'] === null || (int)$r['suspension_propagates'] === 1,
            'suspended_by_id' => (int)$r['suspended_by_id'],
            'is_legend' => (int)$r['is_legend'] === 1,
            'park_id' => (int)$r['park_id'],
            'kingdom_id' => (int)$r['kingdom_id'],
        ];
    }

    /**
     * `Player::SetRestriction`, then the roster and profile busts the website's `update_player` does after a
     * restriction change (a restricted player must stop matching by real name in roster searches at once).
     */
    public function set_restriction(int $player_id, bool $restricted, string $token): array
    {
        $r = (new Player())->SetRestriction([
            'Token' => $token,
            'MundaneId' => $player_id,
            'Restricted' => $restricted ? 1 : 0,
        ]);
        $r = self::flat($r);
        if ($r['Status'] === 0) {
            $this->bust($player_id);
        }
        return $r;
    }

    /**
     * `Player::SetPlayerSuspension` with the actor fields filled on the server (P3-25a, P3-10):
     *   - `SuspendedById` through `InferSuspendedById` with the actor: a new suspension names the actor; an edit of a
     *     standing suspension keeps whoever suspended (the website's KingdomAjax rule);
     *   - `SuspendedAt` is the server date for a new suspension, and the standing start for an edit (the website's
     *     form posts the existing start back on an edit).
     * The domain answers `null` on success (P3-06), mapped to 0 here. Afterwards the roster and profile busts of the
     * website's `suspend_player`.
     *
     * @param array{suspended: bool, suspended_until?: ?string, reason?: ?string, propagates?: ?bool} $in validated input
     */
    public function set_suspension(int $player_id, array $in, int $actor_id, string $token): array
    {
        $current = $this->moderation_state($player_id);
        if ($current === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $until = (string)($in['suspended_until'] ?? '');
        if ($in['suspended'] && $until !== '' && $this->before_today($until)) {
            // the domain clears every suspension whose end is past (_ClearSuspensions): it would not stick
            return ['Status' => 4, 'Error' => 'Invalid parameter', 'Detail' => 'suspended_until is before today.'];
        }
        $player = new Player();
        $request = [
            'Token' => $token,
            'MundaneId' => $player_id,
            'Suspended' => (bool)$in['suspended'],
        ];
        if ($in['suspended']) {
            $byId = $player->InferSuspendedById($player_id, 0, $actor_id);
            $request['SuspendedById'] = $byId > 0 ? $byId : null; // null: yapo leaves the stored value as it is
            $standing = $current['suspended'] && preg_match('/^\d{4}-\d{2}-\d{2}$/', $current['suspended_at']) === 1 && $current['suspended_at'] !== '0000-00-00';
            $request['SuspendedAt'] = $standing ? $current['suspended_at'] : date('Y-m-d');
            // '' clears (the website sends the trimmed form value, '' for "none")
            $request['SuspendedUntil'] = $until;
            $request['Suspension'] = (string)($in['reason'] ?? '');
            if (isset($in['propagates'])) {
                $request['SuspensionPropagates'] = $in['propagates'] ? 1 : 0;
            }
        }
        $r = $player->SetPlayerSuspension($request);
        $r = $r === null ? ['Status' => 0, 'Error' => '', 'Detail' => null] : self::flat($r);
        if ($r['Status'] === 0) {
            $this->bust($player_id);
        }
        return $r;
    }

    /**
     * The player's reconciled credits, one row per class, in class order (a fresh bound read; the domain's
     * `GetPlayerClasses` is GhettoCache'd).
     *
     * @return list<array{class_id: int, reconciled: int}>
     */
    public function reconciled_credits(int $player_id): array
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT class_id, reconciled FROM ' . DB_PREFIX . 'class_reconciliation WHERE mundane_id = :pid ORDER BY class_id'
        );
        $this->check($rs, 'reconciled_credits');
        $out = [];
        while ($rs && $rs->Next()) {
            $out[] = ['class_id' => (int)$rs->class_id, 'reconciled' => (int)$rs->reconciled];
        }
        return $out;
    }

    /**
     * `Player::SetPlayerReconciledCredits` for the given classes (P3-25f). Every class id must be in the list
     * `GET /reference/attendance-classes` serves (`Attendance::GetClasses` with `Active = 1`): otherwise status 4 with
     * `UnknownClassIds`, and nothing is written. The domain busts `Player.GetPlayerClasses`; the profile cache, which
     * embeds the classes, is busted here.
     *
     * @param list<array{class_id: int, reconciled: int}> $rows validated (class ids unique, 0..9999)
     */
    public function set_reconciled_credits(int $player_id, array $rows, string $token): array
    {
        $classes = (new Attendance())->GetClasses(['Active' => 1]);
        $known = [];
        foreach ((array)($classes['Classes'] ?? []) as $c) {
            $known[(int)$c['ClassId']] = true;
        }
        $unknown = [];
        foreach ($rows as $i => $row) {
            if (!isset($known[(int)$row['class_id']])) {
                $unknown[$i] = (int)$row['class_id'];
            }
        }
        if ($unknown !== []) {
            return ['Status' => 4, 'Error' => 'Invalid parameter', 'Detail' => 'Unknown attendance class.', 'UnknownClassIds' => $unknown];
        }
        $reconcile = [];
        foreach ($rows as $row) {
            $reconcile[] = ['ClassId' => (int)$row['class_id'], 'Quantity' => (int)$row['reconciled']];
        }
        $r = self::flat((new Player())->SetPlayerReconciledCredits([
            'Token' => $token,
            'MundaneId' => $player_id,
            'Reconcile' => $reconcile,
        ]));
        if ($r['Status'] === 0) {
            (new Player())->bustPlayerProfileCaches($player_id);
        }
        return $r;
    }

    /**
     * `Player::ResetWaivers` for exactly one scope (P3-13, P3-25b): the other scope id is sent as 0, so the domain
     * checks authority on, and clears, the same org. `Reset` is the number of waivers the call clears (non-Legend
     * players of the scope with a waiver), counted immediately before the domain's own update; a waiver set between the
     * two statements is cleared but not counted. No roster bust, as on the website (rosters lag up to 20 minutes).
     *
     * @param string $scope 'kingdom' or 'park'
     */
    public function reset_waivers(string $scope, int $id, string $token): array
    {
        if ($scope !== 'kingdom' && $scope !== 'park') {
            throw new \InvalidArgumentException('reset_waivers: scope must be kingdom or park');
        }
        $this->db->Clear();
        $this->db->sid = $id;
        $rs = $this->db->DataSet(
            $scope === 'kingdom'
                ? 'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'mundane WHERE kingdom_id = :sid AND waivered = 1 AND is_legend = 0'
                : 'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'mundane WHERE park_id = :sid AND waivered = 1 AND is_legend = 0'
        );
        $this->check($rs, 'reset_waivers');
        $count = $rs && $rs->Next() ? (int)$rs->n : 0;
        $r = self::flat((new Player())->ResetWaivers([
            'Token' => $token,
            'KingdomId' => $scope === 'kingdom' ? $id : 0,
            'ParkId' => $scope === 'park' ? $id : 0,
        ]));
        $r['Reset'] = $r['Status'] === 0 ? $count : 0;
        return $r;
    }

    /**
     * `Player::MergePlayer` of `$from_id` into `$to_id` (P3-25d). Before the domain runs:
     *   - the source must still exist, else 3 (409; a retry after a merge that went through);
     *   - the source must hold no `ork_authorization` row, unless the actor is a global admin, else 3 (409):
     *     `MergePlayer` moves every grant of the source to the survivor and checks only the destination's scope, so
     *     without this a park officer could merge a Monarch's account into another and inherit its grants.
     *     **Stricter than the website.** The admin check is the masked `Ork3::$Lib->authorization` (U-P3-2): an admin
     *     without `admin:write` counts as a non-admin here too.
     * The domain's `ProcessingError` (3, "memories could not be moved") is an internal failure, mapped to 1 (500), not
     * a conflict. No transaction: the domain rewrites about 30 tables in sequence (accepted, P3-25d). Rosters: the
     * source's are busted before the merge (its row is deleted by it), the survivor's roster and profile after.
     */
    public function merge_player(int $to_id, int $from_id, int $actor_id, string $token): array
    {
        if ($this->moderation_state($from_id) === null) {
            return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'The source player no longer exists.'];
        }
        $this->db->Clear();
        $this->db->mid = $from_id;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = :mid');
        $this->check($rs, 'merge_player');
        $grants = $rs && $rs->Next() ? (int)$rs->n : 0;
        if ($grants > 0 && !Ork3::$Lib->authorization->HasAuthority($actor_id, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'The source player holds authorization grants; only an ORK admin may merge them.'];
        }
        $player = new Player();
        $player->bustRosterCachesForPlayer($from_id);
        $r = self::flat($player->MergePlayer([
            'Token' => $token,
            'FromMundaneId' => $from_id,
            'ToMundaneId' => $to_id,
        ]));
        if ($r['Status'] === 3) {
            $r['Status'] = 1;
        }
        if ($r['Status'] === 0) {
            $this->bust($to_id);
        }
        return $r;
    }

    /**
     * `Player::MovePlayer` to `$park_id` with `Waivered` fixed to 0, as on the website (P3-12, H-02 RT-26), between the
     * roster busts of the website's `move_player` (before: the source park's rosters, after: the destination's) and
     * the profile bust.
     */
    public function move_player(int $player_id, int $park_id, string $token): array
    {
        $player = new Player();
        $player->bustRosterCachesForPlayer($player_id);
        $r = self::flat($player->MovePlayer([
            'Token' => $token,
            'MundaneId' => $player_id,
            'ParkId' => $park_id,
            'Waivered' => 0,
        ]));
        if ($r['Status'] === 0) {
            $this->bust($player_id);
        }
        return $r;
    }

    /** Whether a Y-m-d date is before today by the database clock (the clock `_ClearSuspensions` compares with). */
    private function before_today(string $date): bool
    {
        $this->db->Clear();
        $this->db->d = $date;
        $rs = $this->db->DataSet('SELECT CASE WHEN :d < CURDATE() THEN 1 ELSE 0 END AS past');
        $this->check($rs, 'before_today');
        return $rs && $rs->Next() && (int)$rs->past === 1;
    }

    // -- helpers ----------------------------------------------------------------------------------------------

    /** The profile and roster busts of orkui/model/model.Player.php (`bust_player_details_cache`, `bust_player_roster_caches`). */
    private function bust(int $player_id): void
    {
        $player = new Player();
        $player->bustPlayerProfileCaches($player_id);
        $player->bustRosterCachesForPlayer($player_id);
    }

    /** A legacy flat result with an int status; anything else is an internal error (1), never success. */
    private static function flat(mixed $r): array
    {
        if (!is_array($r) || !isset($r['Status']) || is_array($r['Status'])) {
            return ['Status' => 1, 'Error' => '', 'Detail' => null];
        }
        return ['Status' => (int)$r['Status'], 'Error' => (string)($r['Error'] ?? ''), 'Detail' => $r['Detail'] ?? null];
    }

    private function check(mixed $rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataPlayerModeration::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
