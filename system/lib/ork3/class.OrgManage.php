<?php

/*************************************************************************
 * OrgManage — the ONLY write path for org structure (bodies, seats,
 * holders, consent) and the actor-filtered tree the admin tool edits.
 *
 * AUTHORIZATION (enforced here, never only in the UI)
 *   - ORK super-admin (HasAuthority(uid, AUTH_ADMIN, 0, AUTH_ADMIN)) may do
 *     everything.
 *   - A CURRENT holder (start_date <= today, end_date NULL or >= today) of a manual seat flagged
 *     can_edit_subtree is a delegate over that seat's STRICT descendants:
 *     rename/reorder/move-within/delete those seats and assign/update/vacate
 *     their holders, and add seats beneath the flagged seat or any of its
 *     descendants. Never the flagged seat itself, its ancestors or siblings.
 *     Holding several flagged seats grants the union.
 *   - Delegates may never send body_id, scope_*, holder_mode, officer_*,
 *     can_edit_subtree or public_office: such a request is REJECTED (not
 *     silently trimmed), so a UI bug cannot masquerade as a saved edit.
 *   - An officer (derived) seat cannot carry can_edit_subtree — for anyone.
 *   Rights are recomputed from the DB on every call; nothing is cached, so a
 *   seat changing hands moves the right with it immediately.
 *
 * EVERY successful write is danger-audited (no Token, no email — any
 * *email* key is masked) and busts the org render cache for its scope.
 *
 * Mutators return array{ok:bool, error?:string, id?:int}.
 *
 * Not JSON-whitelisted (orkservice/Json/index.php); must never be — every
 * public method here would become an anonymous endpoint.
 *
 * No SQL here: all reads/writes go through OrgStore.
 *************************************************************************/

class OrgManage
{
    /** Seat fields only an ORK admin may send. */
    private const ADMIN_ONLY_SEAT_FIELDS = array(
        'body_id', 'scope_type', 'scope_id', 'holder_mode',
        'officer_role', 'officer_kingdom_id', 'can_edit_subtree', 'public_office',
    );

    /** Every seat field SaveSeat understands (seat_id selects update vs create). */
    private const SEAT_FIELDS = array(
        'body_id', 'parent_seat_id', 'scope_type', 'scope_id', 'title', 'sort', 'holder_mode',
        'officer_role', 'officer_kingdom_id', 'can_edit_subtree', 'public_office', 'contact_email',
    );

    private const HOLDER_ASSIGN_OPTS   = array('end_date', 'contact_mode', 'photo_url', 'bio');
    private const HOLDER_UPDATE_FIELDS = array('start_date', 'end_date', 'contact_mode', 'photo_url', 'bio');

    /** Officer roles a derived seat may resolve from (v1: kingdom Monarch only). */
    private const OFFICER_ROLES = array('Monarch');

    private const AICOM_SLUG = 'aicom';

    /** Ended terms per seat returned as Forest() history (beyond it: history_truncated). */
    private const HISTORY_PER_SEAT = 50;

    /** Player identity columns Forest() never returns (the tool shows persona only). */
    private const FOREST_PRIVATE_KEYS = array('email', 'given_name', 'surname');

    /** Free-text fields recorded in the audit only as a "[set:length]" marker. */
    private const AUDIT_FREE_TEXT = array('bio', 'photo_url');

    /** @var OrgStore|null */
    private $_store = null;

    public function __construct()
    {
        // Instantiated for every request by startup.php: keep this free of work.
    }

    /* ------------------------------------------------------------------
     * Rights
     * ------------------------------------------------------------------ */

    public function CanAdmin(int $actorId): bool
    {
        if ($actorId <= 0) {
            return false;
        }
        return (bool)Ork3::$Lib->authorization->HasAuthority($actorId, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    /**
     * Seat ids the actor may edit: every seat for an admin; otherwise the
     * strict descendants of each flagged seat the actor currently holds.
     *
     * @return int[] ascending
     */
    public function EditableSeatIds(int $actorId): array
    {
        $ids = array_keys($this->_rights($actorId)['edit']);
        sort($ids);
        return $ids;
    }

    /**
     * Whether the actor may open the admin tool at all: an ORK admin, or a
     * current holder of a flagged manual seat. That is every actor with an
     * editable seat, plus a delegate whose flagged seat has no descendants
     * yet (they still need the tool to add the first seat beneath it).
     */
    public function HasToolAccess(int $actorId): bool
    {
        $rights = $this->_rights($actorId);
        // An admin has access even before any seat exists.
        return $rights['admin'] || !empty($rights['attach']);
    }

    /**
     * The org "today" (OrgStore::Today()), for the admin page's JS so its
     * current/scheduled/ended badges follow the same date as the server.
     */
    public function Today(): string
    {
        return OrgStore::Today();
    }

    /* ------------------------------------------------------------------
     * Bodies
     * ------------------------------------------------------------------ */

    /** Create (no body_id) or update a body. Admin only. */
    public function SaveBody(int $actorId, array $d): array
    {
        if (!$this->CanAdmin($actorId)) {
            return $this->_deny('Only an ORK administrator may create or edit bodies.');
        }
        $id = $this->_store()->_SaveBody($d);
        if ($id <= 0) {
            return $this->_deny('The body could not be saved: a name and slug are required, the slug must be unique in its scope, and a body with seats cannot change scope.');
        }
        $scope = array(
            'type' => isset($d['scope_type']) ? $d['scope_type'] : 'global',
            'id'   => isset($d['scope_id']) ? $d['scope_id'] : 0,
        );
        $post = null;
        foreach ($this->_store()->_ListBodies($scope) as $b) {
            if ($b['body_id'] === $id) {
                $post = $b;
            }
        }
        $applied = array();
        foreach (array('body_id', 'scope_type', 'scope_id', 'name', 'slug', 'sort') as $f) {
            if (array_key_exists($f, $d)) {
                $applied[$f] = $d[$f];
            }
        }
        $this->_audit(__FUNCTION__, $actorId, $applied, 'OrgBody', $id, null, $post);
        $this->_bust($post !== null ? $post['scope_type'] : 'global', $post !== null ? $post['scope_id'] : 0);
        return array('ok' => true, 'id' => $id);
    }

    /* ------------------------------------------------------------------
     * Seats
     * ------------------------------------------------------------------ */

    /**
     * Create (no seat_id) or update a seat. See the class header for who may
     * send what. A changed parent_seat_id is checked exactly like MoveSeat().
     */
    public function SaveSeat(int $actorId, array $d): array
    {
        if ($actorId <= 0) {
            return $this->_deny('You must be signed in.');
        }
        $rights = $this->_rights($actorId);
        $admin  = $rights['admin'];
        $seatId = isset($d['seat_id']) ? (int)$d['seat_id'] : 0;

        $fields = array();
        foreach (self::SEAT_FIELDS as $f) {
            if (array_key_exists($f, $d)) {
                $fields[$f] = $d[$f];
            }
        }
        if (!$admin) {
            $bad = array_values(array_intersect(self::ADMIN_ONLY_SEAT_FIELDS, array_keys($fields)));
            if (!empty($bad)) {
                return $this->_deny('Only an ORK administrator may set: ' . implode(', ', $bad) . '.');
            }
        }
        if (array_key_exists('title', $fields) && trim((string)$fields['title']) === '') {
            return $this->_deny('A seat needs a title.');
        }
        if (array_key_exists('parent_seat_id', $fields)) {
            $p = (int)$fields['parent_seat_id'];
            $fields['parent_seat_id'] = $p > 0 ? $p : null;
        }

        return $seatId > 0
            ? $this->_updateSeat($rights, $actorId, $seatId, $fields)
            : $this->_createSeat($rights, $actorId, $fields);
    }

    /** Reparent a seat. $newParentId 0 = make it a root (admin only). */
    public function MoveSeat(int $actorId, int $seatId, int $newParentId): array
    {
        if ($actorId <= 0) {
            return $this->_deny('You must be signed in.');
        }
        $rights = $this->_rights($actorId);
        $seat   = $this->_store()->_GetSeat($seatId);
        if ($seat === null) {
            return $this->_deny('Seat not found.');
        }
        if (!isset($rights['edit'][$seatId])) {
            return $this->_deny('You may not edit this seat.');
        }
        $err = $this->_moveError($rights, $seat, $newParentId);
        if ($err !== null) {
            return $this->_deny($err);
        }
        if (!$this->_store()->_UpdateSeat($seatId, array('parent_seat_id' => $newParentId > 0 ? $newParentId : null))) {
            return $this->_deny('The seat could not be moved.');
        }
        $this->_audit(
            __FUNCTION__,
            $actorId,
            array('seat_id' => $seatId, 'new_parent_seat_id' => $newParentId),
            'OrgSeat',
            $seatId,
            array('parent_seat_id' => $seat['parent_seat_id']),
            array('parent_seat_id' => $newParentId > 0 ? $newParentId : null)
        );
        $this->_bust($seat['scope_type'], $seat['scope_id']);
        return array('ok' => true, 'id' => $seatId);
    }

    /**
     * Delete a seat together with every seat beneath it. Current holders are
     * unseated by the delete (their holder rows cascade). Deleting erases
     * holder history (past and current terms), so only an ORK admin may delete
     * a subtree that has any holder rows; a delegate may delete empty seats
     * within their subtree. The erased seats and terms go into the audit
     * prior-state.
     */
    public function DeleteSeat(int $actorId, int $seatId): array
    {
        if ($actorId <= 0) {
            return $this->_deny('You must be signed in.');
        }
        $rights = $this->_rights($actorId);
        $seat   = $this->_store()->_GetSeat($seatId);
        if ($seat === null) {
            return $this->_deny('Seat not found.');
        }
        if (!isset($rights['edit'][$seatId])) {
            return $this->_deny('You may not delete this seat.');
        }
        $ids = $this->_store()->_SubtreeDeepestFirst($seatId);
        foreach ($ids as $sid) {
            if (!isset($rights['edit'][$sid])) {
                return $this->_deny('You may not delete every seat beneath this one.');
            }
        }
        // Monarch (derived, officer) seats mirror ORK officer data: this tool
        // never removes one, alone or as part of a subtree -- unless its
        // kingdom no longer has a Monarch (retired, or the Freeholds), which
        // SyncKingdomSeats reports as an orphan; an admin may clear those.
        $live = $this->_store()->_ActiveKingdoms();
        foreach ($ids as $sid) {
            $s = $this->_store()->_GetSeat($sid);
            if ($s !== null && $s['holder_mode'] === 'officer'
                && !($rights['admin'] && $s['officer_kingdom_id'] !== null && !isset($live[$s['officer_kingdom_id']]))) {
                return $this->_deny($sid === $seatId
                    ? 'Monarch seats come from ORK officer data and cannot be deleted here.'
                    : 'A seat beneath this one is a Monarch seat. Monarch seats come from ORK officer data and cannot be deleted or moved here, so this seat cannot be deleted.');
            }
        }
        $history = $this->_store()->_ListHolders($ids, false);
        if (!empty($history) && !$rights['admin']) {
            return $this->_deny('This seat, or a seat beneath it, has holders, and their history must be kept. Ask an ORK administrator to remove it.');
        }
        $current = $this->_store()->_ListHolders($ids, true);
        $seats = array();
        foreach ($ids as $sid) {
            $seats[$sid] = $this->_store()->_GetSeat($sid);
            $seats[$sid]['holders'] = array();
        }
        foreach ($history as $h) {
            $seats[(int)$h['seat_id']]['holders'][] = array(
                'holder_id'    => $h['holder_id'],
                'mundane_id'   => $h['mundane_id'],
                'start_date'   => $h['start_date'],
                'end_date'     => $h['end_date'],
                'contact_mode' => $h['contact_mode'],
            );
        }
        if (!$this->_store()->_DeleteSubtree($seatId)) {
            return $this->_deny('The seat could not be deleted.');
        }
        $prior = $seats[$seatId];
        $prior['descendants'] = array_values(array_diff_key($seats, array($seatId => true)));
        $this->_audit(__FUNCTION__, $actorId, array('seat_id' => $seatId), 'OrgSeat', $seatId, $prior, null);
        $this->_bust($seat['scope_type'], $seat['scope_id']);
        $people = array();
        foreach ($current as $h) {
            $people[(int)$h['mundane_id']] = true;
        }
        return array('ok' => true, 'id' => $seatId, 'seats_deleted' => count($ids), 'people_unseated' => count($people));
    }

    /* ------------------------------------------------------------------
     * Holders
     * ------------------------------------------------------------------ */

    /**
     * Put a player in a manual seat from $startDate (Y-m-d), open-ended unless
     * $opts['end_date'] (Y-m-d, on/after the start; '' or absent = open) is given.
     *
     * @param array $opts end_date, contact_mode ('none'|'seat'|'personal'), photo_url, bio
     */
    public function AssignHolder(int $actorId, int $seatId, int $mundaneId, string $startDate, array $opts): array
    {
        $gate = $this->_holderSeatGate($actorId, $seatId);
        if (isset($gate['error'])) {
            return $this->_deny($gate['error']);
        }
        $bad = array_values(array_diff(array_keys($opts), self::HOLDER_ASSIGN_OPTS));
        if (!empty($bad)) {
            return $this->_deny('Unsupported holder option(s): ' . implode(', ', $bad) . '.');
        }
        if ($mundaneId <= 0) {
            return $this->_deny('Choose a player.');
        }
        if (!OrgStore::IsDate($startDate)) {
            return $this->_deny('The start date must be a valid date (YYYY-MM-DD).');
        }
        $endDate = null;
        if (array_key_exists('end_date', $opts)) {
            $endDate = ($opts['end_date'] === null || trim((string)$opts['end_date']) === '') ? null : trim((string)$opts['end_date']);
            unset($opts['end_date']);
        }
        if ($endDate !== null) {
            if (!OrgStore::IsDate($endDate)) {
                return $this->_deny('The end date must be a valid date (YYYY-MM-DD).');
            }
            if ($endDate < $startDate) {
                return $this->_deny('The end date cannot be before the start date.');
            }
        }
        $overlap = $this->_overlapError($seatId, $mundaneId, $startDate, $endDate, 0);
        if ($overlap !== null) {
            return $this->_deny($overlap);
        }
        $row = array_merge($opts, array('seat_id' => $seatId, 'mundane_id' => $mundaneId, 'start_date' => $startDate));
        if ($endDate !== null) {
            $row['end_date'] = $endDate;
        }
        $id  = $this->_store()->_InsertHolder($row);
        if ($id <= 0) {
            return $this->_deny('The holder could not be saved. Check the player, the start date (YYYY-MM-DD) and the contact mode.');
        }
        $this->_audit(
            __FUNCTION__,
            $actorId,
            array_merge($opts, array('seat_id' => $seatId, 'mundane_id' => $mundaneId, 'start_date' => $startDate, 'end_date' => $endDate)),
            'OrgHolder',
            $id,
            null,
            $this->_store()->_GetHolder($id)
        );
        $this->_bust($gate['seat']['scope_type'], $gate['seat']['scope_id']);
        return array('ok' => true, 'id' => $id);
    }

    /**
     * Update a holder's dates, contact mode, photo or bio. A date change
     * (including clearing end_date, i.e. reopening a term) runs the same
     * overlap rule as AssignHolder(), ignoring the row being edited.
     */
    public function UpdateHolder(int $actorId, int $holderId, array $fields): array
    {
        $holder = $this->_store()->_GetHolder($holderId);
        if ($holder === null) {
            return $this->_deny($actorId > 0 ? 'Holder not found.' : 'You must be signed in.');
        }
        $gate = $this->_holderSeatGate($actorId, $holder['seat_id']);
        if (isset($gate['error'])) {
            return $this->_deny($gate['error']);
        }
        unset($fields['holder_id']);
        $bad = array_values(array_diff(array_keys($fields), self::HOLDER_UPDATE_FIELDS));
        if (!empty($bad)) {
            return $this->_deny('These holder fields cannot be changed: ' . implode(', ', $bad) . '.');
        }
        if (empty($fields)) {
            return $this->_deny('Nothing to update.');
        }
        $start = array_key_exists('start_date', $fields) ? (string)$fields['start_date'] : $holder['start_date'];
        $end   = array_key_exists('end_date', $fields) ? $fields['end_date'] : $holder['end_date'];
        $end   = ($end === null || trim((string)$end) === '') ? null : trim((string)$end);
        if (array_key_exists('start_date', $fields) || array_key_exists('end_date', $fields)) {
            if (!OrgStore::IsDate($start) || ($end !== null && !OrgStore::IsDate($end))) {
                return $this->_deny('The dates must be valid dates (YYYY-MM-DD).');
            }
            if ($end !== null && $end < $start) {
                return $this->_deny('The end date cannot be before the start date.');
            }
            $overlap = $this->_overlapError($holder['seat_id'], $holder['mundane_id'], $start, $end, $holderId);
            if ($overlap !== null) {
                return $this->_deny($overlap);
            }
        }
        if (!$this->_store()->_UpdateHolder($holderId, $fields)) {
            return $this->_deny('The holder could not be saved. Check the dates (YYYY-MM-DD) and the contact mode.');
        }
        $this->_audit(__FUNCTION__, $actorId, array_merge($fields, array('holder_id' => $holderId)), 'OrgHolder', $holderId, $holder, $this->_store()->_GetHolder($holderId));
        $this->_bust($gate['seat']['scope_type'], $gate['seat']['scope_id']);
        return array('ok' => true, 'id' => $holderId);
    }

    /** End a holder's term on $endDate (Y-m-d). History is kept. */
    public function VacateHolder(int $actorId, int $holderId, string $endDate): array
    {
        $holder = $this->_store()->_GetHolder($holderId);
        if ($holder === null) {
            return $this->_deny($actorId > 0 ? 'Holder not found.' : 'You must be signed in.');
        }
        $gate = $this->_holderSeatGate($actorId, $holder['seat_id']);
        if (isset($gate['error'])) {
            return $this->_deny($gate['error']);
        }
        if ($endDate < $holder['start_date']) {
            return $this->_deny('The end date cannot be before the start date.');
        }
        if (!$this->_store()->_EndHolder($holderId, $endDate)) {
            return $this->_deny('The end date must be a valid date (YYYY-MM-DD).');
        }
        $this->_audit(
            __FUNCTION__,
            $actorId,
            array('holder_id' => $holderId, 'end_date' => $endDate),
            'OrgHolder',
            $holderId,
            array('end_date' => $holder['end_date']),
            array('end_date' => $endDate)
        );
        $this->_bust($gate['seat']['scope_type'], $gate['seat']['scope_id']);
        return array('ok' => true, 'id' => $holderId);
    }

    /* ------------------------------------------------------------------
     * Consent
     * ------------------------------------------------------------------ */

    /**
     * Set the CALLER's own name/email sharing consent. There is deliberately
     * no actor parameter: the controller passes the session user, and there
     * is no way to name anyone else. Each value: null (unset), 0, 1.
     */
    public function SetOwnConsent(int $mundaneId, ?int $name, ?int $email): array
    {
        return $this->SetOwnConsentFields($mundaneId, array('name' => $name, 'email' => $email));
    }

    /**
     * Like SetOwnConsent() but writes only the choices given ('name' and/or
     * 'email' => null|0|1); the other column is left exactly as stored, so a
     * save of one choice can never overwrite the other with a stale read.
     */
    public function SetOwnConsentFields(int $mundaneId, array $fields): array
    {
        if ($mundaneId <= 0) {
            return $this->_deny('You must be signed in.');
        }
        $fields = array_intersect_key($fields, array('name' => 1, 'email' => 1));
        if (empty($fields)) {
            return $this->_deny('Choose a sharing setting to save.');
        }
        $prior = $this->_store()->_GetConsent(array($mundaneId));
        if (!$this->_store()->_SetConsentFields($mundaneId, $fields)) {
            return $this->_deny('Sharing choices must be unset, yes or no.');
        }
        $params = array('mundane_id' => $mundaneId);
        foreach ($fields as $k => $v) {
            $params[$k . '_consent'] = $v;
        }
        $this->_audit(
            'SetOwnConsent',
            $mundaneId,
            $params,
            'Player',
            $mundaneId,
            $prior[$mundaneId] ?? null,
            $fields
        );
        // Consent applies wherever the player appears; v1 org data is global.
        $this->_bust('global', 0);
        return array('ok' => true, 'id' => $mundaneId);
    }

    /**
     * The CALLER's own consent, for their settings form. Like SetOwnConsent()
     * there is no target parameter: pass the session user.
     *
     * @return array{name:?int, email:?int} null = unset
     */
    public function OwnConsent(int $mundaneId): array
    {
        if ($mundaneId <= 0) {
            return array('name' => null, 'email' => null);
        }
        $got = $this->_store()->_GetConsent(array($mundaneId));
        return $got[$mundaneId] ?? array('name' => null, 'email' => null);
    }

    /* ------------------------------------------------------------------
     * Derived AICOM seats
     * ------------------------------------------------------------------ */

    /**
     * Ensure one officer-mode Monarch seat per active, non-principality
     * kingdom under the AICOM root seat (body slug 'aicom', no parent).
     * Idempotent. Never deletes or rewrites existing seats (an admin may have
     * retitled or rearranged them); seats whose kingdom is no longer an
     * active top-level kingdom are reported as orphaned.
     *
     * @param array $scope v1 data is global; tests use a private scope
     * @return array{ok:bool,error?:string,created:int[],existing:int,orphaned:array}
     */
    public function SyncKingdomSeats(int $actorId, array $scope = array('type' => 'global', 'id' => 0)): array
    {
        if (!$this->CanAdmin($actorId)) {
            return $this->_deny('Only an ORK administrator may sync kingdom seats.');
        }
        $store = $this->_store();
        $aicom = null;
        foreach ($store->_ListBodies($scope) as $b) {
            if ($b['slug'] === self::AICOM_SLUG) {
                $aicom = $b;
            }
        }
        if ($aicom === null) {
            return $this->_deny('There is no AICOM body (slug "aicom") yet. Create it and its root seat first.');
        }
        $seats = $store->_ListSeats($scope);
        $root  = null;
        foreach ($seats as $s) {
            if ($s['body_id'] === $aicom['body_id'] && $s['parent_seat_id'] === null
                && ($root === null || $s['seat_id'] < $root['seat_id'])) {
                $root = $s;
            }
        }
        if ($root === null) {
            return $this->_deny('The AICOM body has no root seat yet. Create the AICOM root seat first.');
        }

        $byKingdom = array();
        foreach ($seats as $s) {
            if ($s['holder_mode'] === 'officer' && $s['officer_role'] === 'Monarch' && $s['officer_kingdom_id'] !== null) {
                $byKingdom[$s['officer_kingdom_id']][] = $s;
            }
        }
        $active  = $store->_ActiveKingdoms();
        $created = array();
        $failed  = array();
        foreach ($active as $kid => $name) {
            if (isset($byKingdom[$kid])) {
                continue;
            }
            $id = $store->_InsertSeat(array(
                'body_id'            => $aicom['body_id'],
                'parent_seat_id'     => $root['seat_id'],
                'title'              => $name . ' Monarch',
                'holder_mode'        => 'officer',
                'officer_role'       => 'Monarch',
                'officer_kingdom_id' => $kid,
                'sort'               => 100,   // after the hand-built seats under the root (Representatives, Executive Committee)
                'can_edit_subtree'   => 0,
                'public_office'      => 0,
            ));
            if ($id > 0) {
                $created[] = $id;
            } else {
                $failed[] = $kid;
            }
        }
        $orphaned = array();
        foreach ($byKingdom as $kid => $list) {
            if (!isset($active[$kid])) {
                foreach ($list as $s) {
                    $orphaned[] = array('seat_id' => $s['seat_id'], 'title' => $s['title'], 'officer_kingdom_id' => $kid);
                }
            }
        }

        if (!empty($created)) {
            $this->_audit(
                __FUNCTION__,
                $actorId,
                array('scope' => $scope),
                'OrgSeat',
                $root['seat_id'],
                null,
                array('created_seat_ids' => $created)
            );
            $this->_bust($root['scope_type'], $root['scope_id']);
        }
        $out = array(
            'ok'       => empty($failed),
            'created'  => $created,
            'existing' => count($active) - count($created) - count($failed),
            'orphaned' => $orphaned,
        );
        if (!empty($failed)) {
            $out['error'] = 'Seats could not be created for kingdom id(s): ' . implode(', ', $failed) . '.';
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * Admin-tool tree
     * ------------------------------------------------------------------ */

    /**
     * The scope's seat forest as the actor may see it in the admin tool.
     * Admin: every seat, all editable. Delegate: each flagged seat they hold
     * (editable=false, can_add_children=true) with its descendants
     * (editable=true). Anyone else: [].
     *
     * Each node: the seat row plus editable, can_add_children, holders
     * (manual seats: current holders, then scheduled ones whose start_date is
     * still ahead; each row carries `scheduled` bool), history (manual seats:
     * up to HISTORY_PER_SEAT ended terms, most recently ended first),
     * history_truncated (more ended terms exist than were returned), monarch
     * (officer seats: the resolved Monarch, read-only, or null when vacant)
     * and children. Holder email and real names (given_name, surname) are
     * NEVER included, for any caller: the tool shows persona only.
     */
    public function Forest(int $actorId, array $scope): array
    {
        if ($actorId <= 0) {
            return array();
        }
        $rights = $this->_rights($actorId);
        $admin  = $rights['admin'];
        $seats  = array();
        foreach ($this->_store()->_ListSeats($scope) as $s) {
            if ($admin || isset($rights['attach'][$s['seat_id']])) {
                $seats[] = $s;
            }
        }
        if (empty($seats)) {
            return array();
        }

        $manualIds = array();
        $hasOfficer = false;
        foreach ($seats as $s) {
            if ($s['holder_mode'] === 'manual') {
                $manualIds[] = $s['seat_id'];
            } else {
                $hasOfficer = true;
            }
        }
        // "Current" comes from the store (its OrgStore::Today() rule); every
        // other row is either scheduled (not started yet) or ended. A
        // non-current row with no end date, or one starting after today, can
        // only be scheduled. Both use the same today.
        $currentIds = array();
        foreach ($this->_store()->_ListHolders($manualIds, true) as $h) {
            $currentIds[$h['holder_id']] = true;
        }
        $today     = OrgStore::Today();
        $holders   = array();
        $scheduled = array();
        $history   = array();
        $truncated = array();
        foreach ($this->_store()->_ListHolders($manualIds, false) as $h) {
            // Nothing in the tool shows them: never return them, for anyone.
            foreach (self::FOREST_PRIVATE_KEYS as $k) {
                unset($h[$k]);
            }
            if (isset($currentIds[$h['holder_id']])) {
                $h['scheduled'] = false;
                $holders[$h['seat_id']][] = $h;
            } elseif ($h['end_date'] === null || $h['start_date'] > $today) {
                $h['scheduled'] = true;
                $scheduled[$h['seat_id']][] = $h;
            } else {
                $history[$h['seat_id']][] = $h;
            }
        }
        foreach ($scheduled as $sid => $list) {
            $holders[$sid] = array_merge($holders[$sid] ?? array(), $list);
        }
        foreach ($history as $sid => $list) {
            usort($list, function ($a, $b) {
                return array($b['end_date'], $b['holder_id']) <=> array($a['end_date'], $a['holder_id']);
            });
            $truncated[$sid] = count($list) > self::HISTORY_PER_SEAT;
            $history[$sid]   = array_slice($list, 0, self::HISTORY_PER_SEAT);
        }
        $monarchs = $hasOfficer ? $this->_store()->_ActiveKingdomMonarchs() : array();

        $rows = array();
        foreach ($seats as $s) {
            $id = $s['seat_id'];
            $s['id']               = $id;
            $s['parent_id']        = $s['parent_seat_id'] === null ? 0 : $s['parent_seat_id'];
            $s['editable']         = isset($rights['edit'][$id]);
            $s['can_add_children'] = $s['holder_mode'] === 'manual' && isset($rights['attach'][$id]);
            $s['holders']          = $holders[$id] ?? array();
            $s['history']          = $history[$id] ?? array();
            $s['history_truncated'] = $truncated[$id] ?? false;
            $s['monarch']          = null;
            if ($s['holder_mode'] === 'officer') {
                $m = $s['officer_kingdom_id'] !== null ? ($monarchs[$s['officer_kingdom_id']] ?? null) : null;
                if ($m !== null) {
                    $s['monarch'] = array(
                        'mundane_id'   => $m['mundane_id'],
                        'persona'      => $m['persona'],
                        'restricted'   => $m['restricted'],
                        'kingdom_id'   => $m['kingdom_id'],
                        'kingdom_name' => $m['kingdom_name'],
                    );
                }
            }
            $rows[] = $s;
        }
        return OrgTree::Build($rows);
    }

    /**
     * Bodies the actor may see in the admin tool: every body in the scope for
     * an admin; for a delegate, only the bodies their visible seats belong to
     * (the tree's body chips). Anyone else: [].
     *
     * @return array list of {body_id, scope_type, scope_id, name, slug, sort}
     */
    public function Bodies(int $actorId, array $scope): array
    {
        if ($actorId <= 0) {
            return array();
        }
        $rights = $this->_rights($actorId);
        if (!$rights['admin'] && empty($rights['attach'])) {
            return array();
        }
        $bodies = $this->_store()->_ListBodies($scope);
        if ($rights['admin']) {
            return $bodies;
        }
        $used = array();
        foreach ($this->_store()->_ListSeats($scope) as $s) {
            if (isset($rights['attach'][$s['seat_id']])) {
                $used[$s['body_id']] = true;
            }
        }
        $out = array();
        foreach ($bodies as $b) {
            if (isset($used[$b['body_id']])) {
                $out[] = $b;
            }
        }
        return $out;
    }

    /**
     * Active top-level kingdoms for an admin's derived-seat kingdom picker,
     * ordered by name; [] for anyone else (delegates cannot set officer fields).
     *
     * @return array list of {kingdom_id, name}
     */
    public function OfficerKingdoms(int $actorId): array
    {
        if (!$this->CanAdmin($actorId)) {
            return array();
        }
        $out = array();
        foreach ($this->_store()->_ActiveKingdoms() as $id => $name) {
            $out[] = array('kingdom_id' => (int)$id, 'name' => (string)$name);
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * Internals
     * ------------------------------------------------------------------ */

    private function _store(): OrgStore
    {
        if (isset(Ork3::$Lib->orgstore) && Ork3::$Lib->orgstore instanceof OrgStore) {
            return Ork3::$Lib->orgstore;
        }
        if ($this->_store === null) {
            $this->_store = new OrgStore();
        }
        return $this->_store;
    }

    /**
     * The actor's rights, computed now from current holders.
     *
     * @return array{admin:bool, edit:array<int,true>, attach:array<int,true>, map:array<int,int>}
     *   edit   = seats they may change/delete/staff
     *   attach = seats they may add children under or move seats beneath
     *            (edit ∪ the flagged seats themselves)
     */
    private function _rights(int $actorId): array
    {
        $store = $this->_store();
        $map   = $store->_SeatParentMap();
        $out   = array('admin' => false, 'edit' => array(), 'attach' => array(), 'map' => $map);
        if ($actorId <= 0) {
            return $out;
        }
        if ($this->CanAdmin($actorId)) {
            $all = array_fill_keys(array_keys($map), true);
            $out['admin']  = true;
            $out['edit']   = $all;
            $out['attach'] = $all;
            return $out;
        }
        foreach ($store->_CurrentSeatIdsForPlayer($actorId) as $held) {
            $seat = $store->_GetSeat($held);
            if ($seat === null || $seat['can_edit_subtree'] !== 1 || $seat['holder_mode'] !== 'manual') {
                continue;
            }
            $out['attach'][$held] = true;
            foreach (OrgTree::Descendants($map, $held) as $d) {
                $out['edit'][$d]   = true;
                $out['attach'][$d] = true;
            }
        }
        return $out;
    }

    /** @return string|null why the move is refused, or null when allowed */
    private function _moveError(array $rights, array $seat, int $newParentId)
    {
        if ($seat['holder_mode'] === 'officer') {
            return 'Monarch seats come from ORK officer data and cannot be moved here.';
        }
        if ($newParentId <= 0) {
            return $rights['admin'] ? null : 'Only an ORK administrator may make a seat top-level.';
        }
        $parent = $this->_store()->_GetSeat($newParentId);
        if ($parent === null) {
            return 'The new parent seat was not found.';
        }
        if (OrgTree::WouldCycle($rights['map'], $seat['seat_id'], $newParentId)) {
            return 'A seat cannot be moved under itself or one of its own descendants.';
        }
        if (!$rights['admin'] && !isset($rights['attach'][$newParentId])) {
            return 'You may only move seats within a subtree you manage.';
        }
        if ($parent['scope_type'] !== $seat['scope_type'] || $parent['scope_id'] !== $seat['scope_id']) {
            return 'A seat can only move under a parent in the same scope.';
        }
        return null;
    }

    /** @return string|null why the officer/flag combination is refused */
    private function _officerError(string $mode, int $flag, $role, $kingdomId)
    {
        if ($mode !== 'manual' && $mode !== 'officer') {
            return 'Holder mode must be manual or officer.';
        }
        if ($mode !== 'officer') {
            return null;
        }
        if ($flag === 1) {
            return 'A derived (officer) seat cannot carry subtree edit rights.';
        }
        if (!in_array((string)$role, self::OFFICER_ROLES, true) || (int)$kingdomId <= 0) {
            return 'A derived (officer) seat needs officer_role "Monarch" and a kingdom.';
        }
        return null;
    }

    private function _createSeat(array $rights, int $actorId, array $fields): array
    {
        $admin    = $rights['admin'];
        $parentId = isset($fields['parent_seat_id']) ? (int)$fields['parent_seat_id'] : 0;
        $parent   = null;
        if ($parentId <= 0) {
            if (!$admin) {
                return $this->_deny('Only an ORK administrator may create a top-level seat.');
            }
        } else {
            $parent = $this->_store()->_GetSeat($parentId);
            if ($parent === null) {
                return $this->_deny('The parent seat was not found.');
            }
            if (!$admin && !isset($rights['attach'][$parentId])) {
                return $this->_deny('You may only add seats within a subtree you manage.');
            }
        }
        if (!isset($fields['title'])) {
            return $this->_deny('A seat needs a title.');
        }
        if ((!isset($fields['body_id']) || (int)$fields['body_id'] <= 0) && $parent !== null) {
            $fields['body_id'] = $parent['body_id'];   // delegates always inherit; admins by default
        }
        if (!isset($fields['body_id']) || (int)$fields['body_id'] <= 0) {
            return $this->_deny('A top-level seat needs a body.');
        }
        $mode = isset($fields['holder_mode']) ? (string)$fields['holder_mode'] : 'manual';
        $flag = !empty($fields['can_edit_subtree']) ? 1 : 0;
        $err  = $this->_officerError($mode, $flag, $fields['officer_role'] ?? null, $fields['officer_kingdom_id'] ?? null);
        if ($err !== null) {
            return $this->_deny($err);
        }
        $fields['parent_seat_id'] = $parentId > 0 ? $parentId : null;

        $id = $this->_store()->_InsertSeat($fields);
        if ($id <= 0) {
            return $this->_deny('The seat could not be saved. Its parent must be in the same scope as its body.');
        }
        $post = $this->_store()->_GetSeat($id);
        $this->_audit('SaveSeat', $actorId, $fields, 'OrgSeat', $id, null, $post);
        $this->_bust($post['scope_type'], $post['scope_id']);
        return array('ok' => true, 'id' => $id);
    }

    private function _updateSeat(array $rights, int $actorId, int $seatId, array $fields): array
    {
        $seat = $this->_store()->_GetSeat($seatId);
        if ($seat === null) {
            return $this->_deny('Seat not found.');
        }
        if (!isset($rights['edit'][$seatId])) {
            return $this->_deny('You may not edit this seat.');
        }
        if (array_key_exists('parent_seat_id', $fields)) {
            $newParent = (int)$fields['parent_seat_id'];
            if ($newParent !== (int)$seat['parent_seat_id']) {
                $err = $this->_moveError($rights, $seat, $newParent);
                if ($err !== null) {
                    return $this->_deny($err);
                }
            }
        }
        // A Monarch (officer) seat keeps its link to ORK officer data: changing
        // its mode, role or kingdom would unseat the monarch it shows.
        if ($seat['holder_mode'] === 'officer') {
            foreach (array('holder_mode' => 'officer', 'officer_role' => $seat['officer_role'], 'officer_kingdom_id' => $seat['officer_kingdom_id']) as $col => $keep) {
                if (array_key_exists($col, $fields) && (string)$fields[$col] !== (string)$keep) {
                    return $this->_deny('Monarch seats come from ORK officer data: their holder mode, role and kingdom cannot be changed here.');
                }
            }
        }
        $mode = array_key_exists('holder_mode', $fields) ? (string)$fields['holder_mode'] : $seat['holder_mode'];
        $flag = array_key_exists('can_edit_subtree', $fields) ? (!empty($fields['can_edit_subtree']) ? 1 : 0) : $seat['can_edit_subtree'];
        $role = array_key_exists('officer_role', $fields) ? $fields['officer_role'] : $seat['officer_role'];
        $kid  = array_key_exists('officer_kingdom_id', $fields) ? $fields['officer_kingdom_id'] : $seat['officer_kingdom_id'];
        $err  = $this->_officerError($mode, $flag, $role, $kid);
        if ($err !== null) {
            return $this->_deny($err);
        }
        if ($mode === 'officer' && $seat['holder_mode'] !== 'officer'
            && !empty($this->_store()->_ListHolders(array($seatId), true))) {
            return $this->_deny('Vacate this seat\'s current holders before making it a derived (officer) seat.');
        }
        if (empty($fields)) {
            return $this->_deny('Nothing to update.');
        }

        if (!$this->_store()->_UpdateSeat($seatId, $fields)) {
            return $this->_deny('The seat could not be saved. A seat with child seats cannot change body, and its parent must share its scope.');
        }
        $post = $this->_store()->_GetSeat($seatId);
        $this->_audit('SaveSeat', $actorId, array_merge(array('seat_id' => $seatId), $fields), 'OrgSeat', $seatId, $seat, $post);
        $this->_bust($seat['scope_type'], $seat['scope_id']);
        if ($post !== null && ($post['scope_type'] !== $seat['scope_type'] || $post['scope_id'] !== $seat['scope_id'])) {
            $this->_bust($post['scope_type'], $post['scope_id']);
        }
        return array('ok' => true, 'id' => $seatId);
    }

    /**
     * Shared gate for holder writes: signed in, the seat exists, is manual,
     * and the actor may edit it.
     *
     * @return array{seat?:array, error?:string}
     */
    private function _holderSeatGate(int $actorId, int $seatId): array
    {
        if ($actorId <= 0) {
            return array('error' => 'You must be signed in.');
        }
        $seat = $this->_store()->_GetSeat($seatId);
        if ($seat === null) {
            return array('error' => 'Seat not found.');
        }
        $rights = $this->_rights($actorId);
        if (!isset($rights['edit'][$seatId])) {
            return array('error' => 'You may not change the holders of this seat.');
        }
        if ($seat['holder_mode'] !== 'manual') {
            return array('error' => 'A derived (officer) seat takes its holder from ORK officer data.');
        }
        return array('seat' => $seat);
    }

    /**
     * One player may not hold one seat twice at once. Terms are inclusive
     * date ranges (end null = open-ended); [s1,e1] and [s2,e2] overlap when
     * s1 <= e2 and s2 <= e1. Other players' rows never count, and the row
     * being edited ($excludeHolderId) is ignored. A term that ended before
     * $start (or starts after $end) does not block.
     *
     * @return string|null why the term is refused, or null when it is free
     */
    private function _overlapError(int $seatId, int $mundaneId, string $start, ?string $end, int $excludeHolderId)
    {
        foreach ($this->_store()->_ListHolders(array($seatId), false) as $h) {
            if ($h['mundane_id'] !== $mundaneId || $h['holder_id'] === $excludeHolderId) {
                continue;
            }
            $startsInTime = $end === null || $h['start_date'] <= $end;
            $endsInTime   = $h['end_date'] === null || $h['end_date'] >= $start;
            if (!$startsInTime || !$endsInTime) {
                continue;
            }
            $span = $this->_fmtDate($h['start_date']) . ' to ' . ($h['end_date'] === null ? 'open-ended' : $this->_fmtDate($h['end_date']));
            if ($h['start_date'] > OrgStore::Today()) {
                return 'That player is already scheduled to hold this seat (' . $span . '); those dates overlap it.';
            }
            return 'Those dates overlap this player\'s other term in this seat (' . $span . '). End or adjust that term first.';
        }
        return null;
    }

    private function _fmtDate(string $ymd): string
    {
        $t = strtotime($ymd);
        return $t === false ? $ymd : date('M j, Y', $t);
    }

    private function _deny(string $message): array
    {
        return array('ok' => false, 'error' => $message);
    }

    /**
     * Danger-audit one successful write. The actor id rides in the parameters
     * (the audit's by_whom_id comes from the session cache, absent in CLI/cron).
     * Token-like keys are dropped and every *email* value is masked, at any depth.
     */
    private function _audit(string $fn, int $actorId, array $params, string $entity, int $entityId, $prior, $post): void
    {
        $params = $this->_auditSafe($params);
        $params['ActorId'] = $actorId;
        Ork3::$Lib->dangeraudit->audit(
            __CLASS__ . '::' . $fn,
            $params,
            $entity,
            $entityId,
            $this->_auditSafe($prior),
            $this->_auditSafe($post)
        );
    }

    private function _auditSafe($value, int $depth = 0)
    {
        if (!is_array($value) || $depth > 6) {
            return $value;
        }
        $out = array();
        foreach ($value as $k => $v) {
            $key = strtolower((string)$k);
            if (strpos($key, 'token') !== false || strpos($key, 'password') !== false) {
                continue;
            }
            // Addresses and free text never go in verbatim (an email typed into a
            // bio would otherwise be stored): record only that a value is set
            // and its length. email_consent and friends are ints and pass through.
            if (is_string($v) && (strpos($key, 'email') !== false || in_array($key, self::AUDIT_FREE_TEXT, true))) {
                $out[$k] = $v === '' ? '' : '[set:' . strlen($v) . ']';
                continue;
            }
            $out[$k] = $this->_auditSafe($v, $depth + 1);
        }
        return $out;
    }

    private function _bust($scopeType, $scopeId): void
    {
        try {
            CmsRenderCache::BustOrg((string)$scopeType, (int)$scopeId);
        } catch (\Throwable $e) {
            // A cache failure must never fail a committed write.
        }
    }
}
