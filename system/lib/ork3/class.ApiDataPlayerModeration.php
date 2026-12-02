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
     * `Report::SetPlayerActiveStatus` (standard flat result; the domain busts its own caches), after the
     * `authority_covered` guard (orchestrator ruling on W-02: retiring another player who holds authority the actor does
     * not hold or cover is 403).
     */
    public function set_active(int $player_id, bool $active, int $actor_id, string $token): array
    {
        if (!$this->authority_covered($actor_id, $player_id)) {
            return self::uncovered();
        }
        return self::flat((new Report())->SetPlayerActiveStatus([
            'Token' => $token,
            'MundaneId' => $player_id,
            'Active' => $active ? 1 : 0,
        ]));
    }

    /** `Player::SetBan` (standard flat result), after the `authority_covered` guard. */
    public function set_ban(int $player_id, bool $banned, int $actor_id, string $token): array
    {
        if (!$this->authority_covered($actor_id, $player_id)) {
            return self::uncovered();
        }
        return self::flat((new Player())->SetBan([
            'Token' => $token,
            'MundaneId' => $player_id,
            'Banned' => $banned ? 1 : 0,
        ]));
    }

    /**
     * The CANONICAL "is the target's authority covered by the actor" check (orchestrator rulings on W-02; the only
     * implementation: W-01's credential, email and officer-field writes call it too). Moderation of ANOTHER player
     * (suspension, ban, restriction, deactivation) is refused (403) when the target holds org authority beyond the
     * actor's, so a kingdom officer cannot suspend a global admin and lock them out of the ORK, nor a park officer retire
     * their own Monarch. Stricter than the website.
     *
     * What counts:
     *   - the actor is the target: true (self-service is the route policy's business);
     *   - an `ork_authorization` row with role `admin` and every scope column zero (the global-admin grant): the actor
     *     must be a global admin;
     *   - any other `ork_authorization` row: for EACH non-zero `park_id` and `kingdom_id` on it (a legacy row may carry
     *     both, and a different kingdom than its park's), `HasAuthority(actor, Park|Kingdom, id, <row role>)`;
     *   - each `ork_officer` seat: Monarch, Regent and Prime Minister need `create`, Champion, GMR and any other seat
     *     `edit`, over the seat's park (when set) or kingdom.
     * What does not count (they confer no power over players or orgs):
     *   - `unit_id` and `event_id` on a grant row, and event staff rows (unit leaders and event staff stay moderatable by
     *     their Monarch);
     *   - a non-admin row with every scope column zero (inert);
     *   - event ownership (`ork_event.mundane_id`). The merge guard (`merge_player`) does count it, because a merge
     *     hands the ownership, and its AUTH_EVENT, to the survivor.
     * A grant or seat in another kingdom is covered only by someone who covers that scope (ruling 7), with one
     * exception in the LENIENT set (wave 3B fix, W-08 review I-1; updates ruling 7 for moderation only): a park or
     * kingdom grant, or a seat, OUTSIDE the target's home kingdom family (the home kingdom's top kingdom and that top's
     * principalities) is also covered when the actor holds `create` over the target's home kingdom (`HasAuthority`
     * walks a principality up to its top kingdom, so the family's top Monarch counts). Otherwise anyone with park create
     * in kingdom A could shield a kingdom B player from their own Monarch by granting them `edit` on a park of A (250 of
     * 2,027 park and kingdom grants on the dev copy are held by players homed in another kingdom, so such grants are
     * legitimate and cannot simply be refused). The STRICT set keeps ruling 7: a credential takeover must not hand over
     * another kingdom's power.
     *
     * Checks run on `Ork3::$Lib->authorization`, which is the masked instance on an API write (U-P3-2): an admin
     * covers everything only through a key with `admin:write`.
     *
     * STRICT set (`$strict = true`; orchestrator ruling at the W-01 re-review): credential and email writes to another
     * player hand the whole account to the actor, so they ALSO count, in addition to everything above:
     *   - `event_id` on a grant row: `HasAuthority(actor, Event, event_id, <row role>)`;
     *   - `unit_id` on a grant row: covered when the actor holds unit-officer authority over that unit
     *     (`Authorization::HasUnitOfficerAuthority`, the check the kernel's `unit.officer` policy uses: a global admin,
     *     or EDIT authority over a park or kingdom where an ACTIVE member of the unit is homed; for a unit with no
     *     active member, any park or kingdom of anyone ever on its roster), or `HasAuthority(actor, Unit, unit_id,
     *     <row role>)`. Wave 3B fix (W-09 review): any player can plant a unit manager grant on another (create a unit,
     *     add them, hand them ownership); a unit officer already holds the power the grant carries, so the victim's own
     *     park officer is not locked out of their credentials. A unit whose roster sits only elsewhere still needs an
     *     officer of THAT park or kingdom;
     *   - every event the target owns (`ork_event.mundane_id`): `HasAuthority(actor, Event, event_id, edit)`, or
     *     `create` over the target's home kingdom (wave 3B fix part 3: one legacy personal event no longer shields a
     *     player's credentials from their own Monarch; the API itself creates events only for kingdoms and parks);
     *   - every event on whose occurrence staff the target sits with `can_manage` (`ork_event_staff`; CL-P3B: a managing
     *     staffer adds and removes staff and changes the occurrence) or `can_attendance` (wave 3B fix part 3: attendance
     *     staff record attendance credits): `HasAuthority(actor, Event, event_id, edit)`, or `create` over the target's
     *     home kingdom, the event-grant rule below. Schedule and feast staff are not counted.
     *   - In the strict set an `event_id` or `unit_id` grant is ALSO covered when the actor holds `create` over the
     *     target's home kingdom (wave 3B fix, W-08 review I-2: anyone can create a personal event or a unit and grant the
     *     victim `edit` on it, and a personal event has no roster path; Monarch level, never a park officer).
     * Moderation callers keep the lenient set (`false`).
     */
    public function authority_covered(int $actor_id, int $target_id, bool $strict = false): bool
    {
        if ($actor_id > 0 && $actor_id === $target_id) {
            return true;
        }
        $auth = Ork3::$Lib->authorization;
        // Lazily: whether the actor holds create over the target's home kingdom, and the home kingdom family.
        $homeCreate = null;
        $family = null;
        $holdsHomeCreate = function () use (&$homeCreate, $auth, $actor_id, $target_id): bool {
            if ($homeCreate === null) {
                $home = (int)($this->moderation_state($target_id)['kingdom_id'] ?? 0);
                $homeCreate = $home > 0 && (bool)$auth->HasAuthority($actor_id, AUTH_KINGDOM, $home, AUTH_CREATE);
            }
            return $homeCreate;
        };
        $outsideFamily = function (int $kingdom) use (&$family, $target_id): bool {
            if ($family === null) {
                $family = $this->kingdom_family((int)($this->moderation_state($target_id)['kingdom_id'] ?? 0));
            }
            return $kingdom > 0 && !in_array($kingdom, $family, true);
        };
        // lenient only: an out-of-family park or kingdom scope is also covered by home-kingdom create (I-1)
        $foreignCovered = fn (int $kingdom): bool => !$strict && $outsideFamily($kingdom) && $holdsHomeCreate();
        $this->db->Clear();
        $this->db->mid = $target_id;
        $rs = $this->db->DataSet('SELECT park_id, kingdom_id, event_id, unit_id, role FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = :mid');
        $this->check($rs, 'authority_covered');
        $grants = [];
        while ($rs && $rs->Next()) {
            $grants[] = $rs->CurrentFieldSet();
        }
        foreach ($grants as $g) {
            $role = (string)$g['role'];
            $park = (int)$g['park_id'];
            $kingdom = (int)$g['kingdom_id'];
            if ($park === 0 && $kingdom === 0 && (int)$g['event_id'] === 0 && (int)$g['unit_id'] === 0) {
                if ($role === AUTH_ADMIN && !$auth->HasAuthority($actor_id, AUTH_ADMIN, 0, AUTH_ADMIN)) {
                    return false; // the global-admin grant
                }
                continue; // otherwise an inert row
            }
            if ($park > 0 && !$auth->HasAuthority($actor_id, AUTH_PARK, $park, $role)
                && !$foreignCovered($this->park_kingdom($park))) {
                return false;
            }
            if ($kingdom > 0 && !$auth->HasAuthority($actor_id, AUTH_KINGDOM, $kingdom, $role)
                && !$foreignCovered($kingdom)) {
                return false;
            }
            if ($strict && (int)$g['event_id'] > 0 && !$auth->HasAuthority($actor_id, AUTH_EVENT, (int)$g['event_id'], $role)
                && !$holdsHomeCreate()) {
                return false;
            }
            if ($strict && (int)$g['unit_id'] > 0
                && !$auth->HasUnitOfficerAuthority($actor_id, (int)$g['unit_id'])
                && !$auth->HasAuthority($actor_id, AUTH_UNIT, (int)$g['unit_id'], $role)
                && !$holdsHomeCreate()) {
                return false;
            }
            // lenient set: unit_id / event_id are not counted
        }
        if ($strict) {
            $this->db->Clear();
            $this->db->mid = $target_id;
            $rs = $this->db->DataSet('SELECT event_id FROM ' . DB_PREFIX . 'event WHERE mundane_id = :mid');
            $this->check($rs, 'authority_covered');
            $owned = [];
            while ($rs && $rs->Next()) {
                $owned[] = (int)$rs->event_id;
            }
            foreach ($owned as $eventId) {
                // wave 3B fix part 3: home-kingdom create covers owned (legacy personal) events, as every event rule
                if (!$auth->HasAuthority($actor_id, AUTH_EVENT, $eventId, AUTH_EDIT) && !$holdsHomeCreate()) {
                    return false;
                }
            }
            // CL-P3B: managing staff (`can_manage`) of an occurrence hold that event's power, like an event grant;
            // wave 3B fix part 3: so do attendance staff (`can_attendance`), who record attendance credits.
            $this->db->Clear();
            $this->db->mid = $target_id;
            $rs = $this->db->DataSet('SELECT DISTINCT d.event_id FROM ' . DB_PREFIX . 'event_staff s'
                . ' JOIN ' . DB_PREFIX . 'event_calendardetail d ON d.event_calendardetail_id = s.event_calendardetail_id'
                . ' WHERE s.mundane_id = :mid AND (s.can_manage = 1 OR s.can_attendance = 1)');
            $this->check($rs, 'authority_covered');
            $managed = [];
            while ($rs && $rs->Next()) {
                $managed[] = (int)$rs->event_id;
            }
            foreach ($managed as $eventId) {
                if ($eventId > 0 && !$auth->HasAuthority($actor_id, AUTH_EVENT, $eventId, AUTH_EDIT) && !$holdsHomeCreate()) {
                    return false;
                }
            }
        }
        $this->db->Clear();
        $this->db->mid = $target_id;
        $rs = $this->db->DataSet('SELECT park_id, kingdom_id, role FROM ' . DB_PREFIX . 'officer WHERE mundane_id = :mid');
        $this->check($rs, 'authority_covered');
        $seats = [];
        while ($rs && $rs->Next()) {
            $seats[] = $rs->CurrentFieldSet();
        }
        foreach ($seats as $seat) {
            $need = in_array((string)$seat['role'], ['Monarch', 'Regent', 'Prime Minister'], true) ? AUTH_CREATE : AUTH_EDIT;
            $ok = (int)$seat['park_id'] > 0
                ? $auth->HasAuthority($actor_id, AUTH_PARK, (int)$seat['park_id'], $need)
                    || $foreignCovered($this->park_kingdom((int)$seat['park_id']))
                : $auth->HasAuthority($actor_id, AUTH_KINGDOM, (int)$seat['kingdom_id'], $need)
                    || $foreignCovered((int)$seat['kingdom_id']);
            if (!$ok) {
                return false;
            }
        }
        return true;
    }

    /**
     * `Player::SetRestriction`, then the roster and profile busts the website's `update_player` does after a
     * restriction change (a restricted player must stop matching by real name in roster searches at once).
     */
    public function set_restriction(int $player_id, bool $restricted, int $actor_id, string $token): array
    {
        if (!$this->authority_covered($actor_id, $player_id)) {
            return self::uncovered();
        }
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
     *   - a suspension is STANDING when it is set and its end is empty or not yet past by the database clock;
     *   - `SuspendedById`: a new suspension (or one replacing an expired one) names the actor; an edit of a standing
     *     suspension keeps whoever suspended (`InferSuspendedById`, the website's KingdomAjax rule);
     *   - `SuspendedAt`: `CURDATE()` for a new suspension, the standing start for an edit;
     *   - `SuspensionPropagates`: as sent; an edit that omits it keeps the standing value.
     * Refused with 5 (403) when the target holds authority the actor does not cover (`authority_covered`).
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
        if (!$this->authority_covered($actor_id, $player_id)) {
            return self::uncovered();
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
            $today = $this->db_today();
            // Standing = suspended and not yet expired by the database clock. An expired suspension is cleared by the
            // domain's _ClearSuspensions before it writes, so a new one then names this actor and starts today.
            $curUntil = $current['suspended_until'];
            $standing = $current['suspended']
                && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $curUntil) !== 1 || $curUntil === '0000-00-00' || $curUntil >= $today);
            if ($standing) {
                $byId = $player->InferSuspendedById($player_id, 0, $actor_id); // the standing officer (0 when none recorded)
                $request['SuspendedById'] = $byId > 0 ? $byId : null; // null: yapo leaves the stored value as it is
                $at = $current['suspended_at'];
                $request['SuspendedAt'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $at) === 1 && $at !== '0000-00-00' ? $at : $today;
            } else {
                $request['SuspendedById'] = $actor_id;
                $request['SuspendedAt'] = $today;
            }
            // '' clears (the website sends the trimmed form value, '' for "none")
            $request['SuspendedUntil'] = $until;
            $request['Suspension'] = (string)($in['reason'] ?? '');
            if (isset($in['propagates'])) {
                $request['SuspensionPropagates'] = $in['propagates'] ? 1 : 0;
            } elseif ($standing) {
                // an edit that does not name the scope keeps the standing one (the domain would default it to 1)
                $request['SuspensionPropagates'] = $current['suspension_propagates'] ? 1 : 0;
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
     *   - the source must hold no authority, unless the actor is a global admin, else 3 (409): no `ork_authorization`
     *     row, no `ork_officer` seat (QualTest, Court and recommendation visibility read seats) and no owned
     *     `ork_event` (ownership gives AUTH_EVENT). `MergePlayer` moves all three to the survivor and checks only the
     *     destination's scope, so without this a park officer could merge a Monarch's (or another kingdom's GMR's)
     *     account into another and inherit its authority.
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
        if (!Ork3::$Lib->authorization->HasAuthority($actor_id, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            $held = $this->authority_held($from_id);
            if ($held !== null) {
                return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'The source player holds ' . $held . '; only an ORK admin may merge them.'];
            }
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
     * the profile bust. Refused with 5 (403), before anything changes, when the target holds authority the actor does
     * not cover (lenient `authority_covered`, wave 3A review I-2): otherwise an officer of the destination park alone
     * could pull another kingdom's Monarch into their park and become that Monarch's officer.
     */
    public function move_player(int $player_id, int $park_id, int $actor_id, string $token): array
    {
        if (!$this->authority_covered($actor_id, $player_id)) {
            return self::uncovered();
        }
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

    /**
     * A kingdom's family: its top kingdom (itself, or its parent when it is a principality) and every principality of
     * that top. Empty for 0.
     *
     * @return list<int>
     */
    private function kingdom_family(int $kingdom_id): array
    {
        if ($kingdom_id <= 0) {
            return [];
        }
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $rs = $this->db->DataSet('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :kid');
        $this->check($rs, 'kingdom_family');
        $parent = $rs && $rs->Next() ? (int)$rs->parent_kingdom_id : 0;
        $top = $parent > 0 ? $parent : $kingdom_id;
        $this->db->Clear();
        $this->db->top = $top;
        $this->db->top2 = $top;
        $rs = $this->db->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :top OR parent_kingdom_id = :top2');
        $this->check($rs, 'kingdom_family');
        $out = [];
        while ($rs && $rs->Next()) {
            $out[] = (int)$rs->kingdom_id;
        }
        return $out;
    }

    /** The kingdom a park belongs to, 0 when unknown. */
    private function park_kingdom(int $park_id): int
    {
        $this->db->Clear();
        $this->db->pid = $park_id;
        $rs = $this->db->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = :pid');
        $this->check($rs, 'park_kingdom');
        return $rs && $rs->Next() ? (int)$rs->kingdom_id : 0;
    }

    /** What authority the player holds, as a phrase for the 409 detail, or null when none (merge guard, P3-25d). */
    private function authority_held(int $player_id): ?string
    {
        $this->db->Clear();
        $this->db->mid = $player_id;
        $this->db->mid2 = $player_id;
        $this->db->mid3 = $player_id;
        $rs = $this->db->DataSet(
            'SELECT (SELECT COUNT(*) FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = :mid) AS grants,'
            . ' (SELECT COUNT(*) FROM ' . DB_PREFIX . 'officer WHERE mundane_id = :mid2) AS seats,'
            . ' (SELECT COUNT(*) FROM ' . DB_PREFIX . 'event WHERE mundane_id = :mid3) AS events'
        );
        $this->check($rs, 'authority_held');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        if ((int)$rs->grants > 0) {
            return 'authorization grants';
        }
        if ((int)$rs->seats > 0) {
            return 'an officer seat';
        }
        return (int)$rs->events > 0 ? 'event ownership' : null;
    }

    /** Today by the database clock (`Y-m-d`), the clock `_ClearSuspensions` compares with. */
    private function db_today(): string
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT CURDATE() AS d');
        $this->check($rs, 'db_today');
        return $rs && $rs->Next() ? substr((string)$rs->d, 0, 10) : date('Y-m-d');
    }

    /** Status 5 for a target whose authority the actor does not cover. */
    private static function uncovered(): array
    {
        return ['Status' => 5, 'Error' => 'Not authorized', 'Detail' => 'The player holds authority you do not hold.'];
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
