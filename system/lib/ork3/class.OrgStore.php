<?php

/*************************************************************************
 * OrgStore — every SQL statement for the org-structure feature.
 *
 * Bodies (councils/committees), seats (a tree of positions per body),
 * holders (who sits in a seat, with dates), per-player visibility consent,
 * and the active-kingdom monarch map used by derived (officer) seats.
 *
 * All methods are `_`-prefixed: this class must never be whitelisted in the
 * JSON service, and the prefix keeps them off any token-free dispatch anyway.
 * Callers (OrgManage, OrgPublic) own authorization; this layer owns only
 * correct, verified reads and writes.
 *
 * Extends Ork3, not CmsBase: CmsBase carries CMS-only machinery (render
 * cache, scheduled publish, content versioning, soft delete) that org data
 * does not use. Only its Next()-driven _firstRow/_eachRow idiom is needed,
 * replicated below.
 *
 * DB rules followed throughout:
 *   - Clear() before every bound DataSet/ExecuteChecked.
 *   - Raw bound SQL for every write, so NULL binds as SQL NULL (YapoCore
 *     drops null on save).
 *   - Writes go through ExecuteChecked() and are then verified by reading
 *     the row back; GetLastInsertId() is cross-checked, not trusted.
 *   - Ints are cast, enums and dates validated; strings are bound params.
 *
 * "Current holder" = start_date <= today AND (end_date IS NULL OR end_date >= today):
 * a holder scheduled to start in the future is NOT current (not public, no rights).
 * "today" is ALWAYS OrgStore::Today() (the app timezone), bound as a parameter;
 * never the DB's CURDATE(), which runs in another timezone (UTC) and would make
 * tomorrow's holders current in the evening.
 *************************************************************************/

class OrgStore extends Ork3
{
    private const SCOPE_TYPES   = array('global', 'kingdom', 'park');
    private const HOLDER_MODES  = array('manual', 'officer');
    private const CONTACT_MODES = array('none', 'seat', 'personal');

    /** Bind with _bindToday() after Clear(). Two names: each named param is bound once. */
    private const CURRENT_SQL = '(h.start_date <= :org_today_s AND (h.end_date IS NULL OR h.end_date >= :org_today_e))';

    /** Seat columns a caller may write, with their type: int|?int|str|?str|scope|mode|bool. */
    private const SEAT_COLUMNS = array(
        'body_id'            => 'int',
        'parent_seat_id'     => '?int',
        'scope_type'         => 'scope',
        'scope_id'           => 'int',
        'title'              => 'str',
        'sort'               => 'int',
        'holder_mode'        => 'mode',
        'officer_role'       => '?str',
        'officer_kingdom_id' => '?int',
        'can_edit_subtree'   => 'bool',
        'public_office'      => 'bool',
        'contact_email'      => '?str',
    );

    /** Holder columns writable by _UpdateHolder (seat/mundane are fixed per assignment). */
    private const HOLDER_UPDATE_COLUMNS = array(
        'start_date'   => 'date',
        'end_date'     => '?date',
        'contact_mode' => 'contact',
        'photo_url'    => 'str',
        'bio'          => '?str',
    );

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * THE org "today" (Y-m-d, app timezone): the single source for the
     * current-holder rule, the admin tool's scheduled/history split, holder
     * validation messages and the admin page's JS. Never mix in CURDATE() or
     * the browser's date.
     */
    public static function Today(): string
    {
        return date('Y-m-d');
    }

    /** A Y-m-d string that is a real calendar date. Shared with OrgManage. */
    public static function IsDate($v): bool
    {
        if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /* ------------------------------------------------------------------
     * Bodies
     * ------------------------------------------------------------------ */

    /**
     * @param array $scope ['type' => 'global'|'kingdom'|'park', 'id' => int]
     * @return array list of body rows ordered by sort, name
     */
    public function _ListBodies(array $scope)
    {
        list($type, $id) = $this->_scope($scope);
        $this->db->Clear();
        $this->db->scope_type = $type;
        $this->db->scope_id   = $id;
        $rows = $this->_eachRow($this->db->DataSet(
            'SELECT body_id, scope_type, scope_id, name, slug, sort FROM ' . DB_PREFIX . 'org_body'
            . ' WHERE scope_type = :scope_type AND scope_id = :scope_id ORDER BY sort ASC, name ASC, body_id ASC'
        ));
        return array_map(array($this, '_bodyRow'), $rows);
    }

    /**
     * Insert (no/zero body_id) or update (body_id > 0) a body.
     *
     * @param array $row body_id?, scope_type, scope_id, name, slug, sort
     * @return int body_id on success; 0 on failure (missing name/slug, slug
     *             taken in the scope, unknown body_id, or a failed write)
     */
    public function _SaveBody(array $row)
    {
        $bodyId = isset($row['body_id']) ? (int)$row['body_id'] : 0;
        list($type, $scopeId) = $this->_scope(array(
            'type' => isset($row['scope_type']) ? $row['scope_type'] : 'global',
            'id'   => isset($row['scope_id']) ? $row['scope_id'] : 0,
        ));
        $name = isset($row['name']) ? trim((string)$row['name']) : '';
        $slug = isset($row['slug']) ? trim((string)$row['slug']) : '';
        $sort = isset($row['sort']) ? (int)$row['sort'] : 0;
        if ($name === '' || $slug === '') {
            return 0;
        }

        $owner = $this->_bodyIdBySlug($type, $scopeId, $slug);
        if ($owner > 0 && $owner !== $bodyId) {
            return 0;   // slug already used by another body in this scope
        }

        if ($bodyId > 0) {
            $current = $this->_bodyScope($bodyId);
            if ($current === null) {
                return 0;
            }
            // A body's seats carry its scope; moving a body with seats would strand them.
            if ($current !== array($type, $scopeId) && $this->_bodyHasSeats($bodyId)) {
                return 0;
            }
        }

        $this->db->Clear();
        $this->db->scope_type = $type;
        $this->db->scope_id   = $scopeId;
        $this->db->name       = $name;
        $this->db->slug       = $slug;
        $this->db->sort       = $sort;
        if ($bodyId > 0) {
            $this->db->body_id = $bodyId;
            $ok = $this->db->ExecuteChecked(
                'UPDATE ' . DB_PREFIX . 'org_body SET scope_type = :scope_type, scope_id = :scope_id,'
                . ' name = :name, slug = :slug, sort = :sort WHERE body_id = :body_id'
            );
        } else {
            $ok = $this->db->ExecuteChecked(
                'INSERT INTO ' . DB_PREFIX . 'org_body (scope_type, scope_id, name, slug, sort)'
                . ' VALUES (:scope_type, :scope_id, :name, :slug, :sort)'
            );
        }
        if (!$ok) {
            return 0;
        }

        // Authoritative read-back by the unique (scope_type, scope_id, slug) tuple.
        $saved = $this->_bodyIdBySlug($type, $scopeId, $slug);
        if ($bodyId > 0 && $saved !== $bodyId) {
            return 0;
        }
        return $saved;
    }

    /* ------------------------------------------------------------------
     * Seats
     * ------------------------------------------------------------------ */

    /**
     * Every seat in the scope, flat (parent_seat_id null = root), ordered by sort, seat_id.
     *
     * @param array $scope ['type' => ..., 'id' => int]
     * @return array list of seat rows
     */
    public function _ListSeats(array $scope)
    {
        list($type, $id) = $this->_scope($scope);
        $this->db->Clear();
        $this->db->scope_type = $type;
        $this->db->scope_id   = $id;
        $rows = $this->_eachRow($this->db->DataSet(
            'SELECT ' . $this->_seatSelect() . ' FROM ' . DB_PREFIX . 'org_seat'
            . ' WHERE scope_type = :scope_type AND scope_id = :scope_id ORDER BY sort ASC, seat_id ASC'
        ));
        return array_map(array($this, '_seatRow'), $rows);
    }

    /**
     * @return array|null seat row, or null when absent
     */
    public function _GetSeat(int $id)
    {
        if ($id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->seat_id = $id;
        $row = $this->_firstRow($this->db->DataSet(
            'SELECT ' . $this->_seatSelect() . ' FROM ' . DB_PREFIX . 'org_seat WHERE seat_id = :seat_id LIMIT 1'
        ));
        return $row === null ? null : $this->_seatRow($row);
    }

    /**
     * Scope rules (insert and update): a seat's scope_type/scope_id always
     * equal its body's; an explicit mismatch is rejected. A parent seat must
     * be in the same SCOPE but may belong to a different body (e.g. the
     * Executive Committee seat sits under the AICOM root seat).
     *
     * @param array $row SEAT_COLUMNS keys; body_id and title required
     * @return int new seat_id, or 0 on failure
     */
    public function _InsertSeat(array $row)
    {
        $cols = $this->_filterColumns($row, self::SEAT_COLUMNS);
        if ($cols === null || empty($cols['body_id']) || !isset($cols['title']) || $cols['title'] === '') {
            return 0;
        }
        $scope = $this->_bodyScope((int)$cols['body_id']);
        if ($scope === null || !$this->_scopeMatches($cols, $scope)) {
            return 0;
        }
        $cols['scope_type'] = $scope[0];
        $cols['scope_id']   = $scope[1];
        if (isset($cols['parent_seat_id']) && !$this->_parentInScope((int)$cols['parent_seat_id'], $scope)) {
            return 0;
        }

        if (!$this->_insert('org_seat', $cols)) {
            return 0;
        }
        return $this->_readBackInsert('org_seat', 'seat_id', $cols, array('body_id', 'title'));
    }

    /**
     * Update any subset of SEAT_COLUMNS. Nullable columns accept null (stored as NULL).
     *
     * @return bool true when the seat exists and the write succeeded
     */
    public function _UpdateSeat(int $id, array $fields)
    {
        $seat = $id > 0 ? $this->_GetSeat($id) : null;
        if ($seat === null) {
            return false;
        }
        $cols = $this->_filterColumns($fields, self::SEAT_COLUMNS);
        if ($cols === null) {
            return false;
        }
        if (isset($cols['title']) && $cols['title'] === '') {
            return false;
        }

        // Scope follows the (possibly new) body; an explicit mismatch is rejected.
        $bodyId = isset($cols['body_id']) ? (int)$cols['body_id'] : $seat['body_id'];
        $scope  = $this->_bodyScope($bodyId);
        if ($scope === null || !$this->_scopeMatches($cols, $scope)) {
            return false;
        }
        $moved = $bodyId !== $seat['body_id'] || $scope !== array($seat['scope_type'], $seat['scope_id']);
        if ($moved && $this->_SeatHasChildren($id)) {
            return false;   // children would be left behind in the old body/scope
        }
        if (isset($cols['body_id']) || isset($cols['scope_type']) || isset($cols['scope_id'])) {
            $cols['scope_type'] = $scope[0];
            $cols['scope_id']   = $scope[1];
        }

        $parentId = array_key_exists('parent_seat_id', $cols) ? $cols['parent_seat_id'] : $seat['parent_seat_id'];
        if ($parentId !== null && ($parentId === $id || !$this->_parentInScope((int)$parentId, $scope))) {
            return false;
        }
        return $this->_update('org_seat', 'seat_id', $id, $cols);
    }

    /**
     * Delete a seat (its holders cascade). Refused while it has child seats.
     *
     * @return bool true when the seat existed and is now gone
     */
    public function _DeleteSeat(int $id)
    {
        if ($id <= 0 || $this->_GetSeat($id) === null || $this->_SeatHasChildren($id)) {
            return false;
        }
        $this->db->Clear();
        $this->db->seat_id = $id;
        if (!$this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'org_seat WHERE seat_id = :seat_id')) {
            return false;
        }
        return $this->_GetSeat($id) === null;
    }

    /**
     * seat_id => parent_seat_id (0 = root) for EVERY seat, all scopes. Parents
     * are always same-scope, so one map serves every scope's tree walk. Used
     * by OrgManage to compute delegated rights per call.
     *
     * @return array<int,int>
     */
    public function _SeatParentMap()
    {
        $this->db->Clear();
        $out = array();
        foreach ($this->_eachRow($this->db->DataSet(
            'SELECT seat_id, parent_seat_id FROM ' . DB_PREFIX . 'org_seat ORDER BY seat_id ASC'
        )) as $r) {
            $out[(int)$r['seat_id']] = $r['parent_seat_id'] === null ? 0 : (int)$r['parent_seat_id'];
        }
        return $out;
    }

    /**
     * The seat and every seat beneath it, deepest first (each seat before its
     * parent), so deleting in this order never trips fk_org_seat_parent.
     *
     * @return int[] empty when the seat does not exist
     */
    public function _SubtreeDeepestFirst(int $id)
    {
        if ($id <= 0 || $this->_GetSeat($id) === null) {
            return array();
        }
        $kids = array();
        foreach ($this->_SeatParentMap() as $seat => $parent) {
            $kids[(int)$parent][] = (int)$seat;
        }
        $out = array();
        $seen = array();
        $walk = function ($sid) use (&$walk, &$out, &$seen, $kids) {
            if (isset($seen[$sid])) {
                return;   // cycle guard; parents are kept acyclic on write
            }
            $seen[$sid] = true;
            foreach ($kids[$sid] ?? array() as $child) {
                $walk($child);
            }
            $out[] = $sid;
        };
        $walk($id);
        return $out;
    }

    /**
     * Delete a seat and every seat beneath it (their holder rows cascade), in
     * one transaction: all of it goes, or none of it.
     *
     * @return bool true when the whole subtree is gone
     */
    public function _DeleteSubtree(int $id)
    {
        $ids = $this->_SubtreeDeepestFirst($id);
        if (empty($ids)) {
            return false;
        }
        $this->db->BeginTrans();
        foreach ($ids as $sid) {
            $this->db->Clear();
            $this->db->seat_id = $sid;
            if (!$this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'org_seat WHERE seat_id = :seat_id')) {
                $this->db->RollbackTrans();
                return false;
            }
        }
        $this->db->CommitTrans();
        return $this->_GetSeat($id) === null;
    }

    public function _SeatHasChildren(int $id)
    {
        if ($id <= 0) {
            return false;
        }
        $this->db->Clear();
        $this->db->seat_id = $id;
        return $this->_firstRow($this->db->DataSet(
            'SELECT seat_id FROM ' . DB_PREFIX . 'org_seat WHERE parent_seat_id = :seat_id LIMIT 1'
        )) !== null;
    }

    /* ------------------------------------------------------------------
     * Holders
     * ------------------------------------------------------------------ */

    /**
     * Holders of the given seats joined to ork_mundane (persona, given_name,
     * surname, restricted, email). Ordered by seat, start_date, holder_id.
     *
     * @param int[] $seatIds
     * @param bool  $currentOnly only current holders (see CURRENT_SQL: started, not ended)
     * @return array list of holder rows
     */
    public function _ListHolders(array $seatIds, bool $currentOnly)
    {
        $ids = $this->_intList($seatIds);
        if (empty($ids)) {
            return array();
        }
        $sql = 'SELECT h.holder_id, h.seat_id, h.mundane_id, h.start_date, h.end_date, h.contact_mode,'
            . ' h.photo_url, h.bio, m.persona, m.given_name, m.surname, m.restricted, m.email'
            . ' FROM ' . DB_PREFIX . 'org_holder h'
            . ' JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = h.mundane_id'
            . ' WHERE h.seat_id IN (' . implode(',', $ids) . ')'
            . ($currentOnly ? ' AND ' . self::CURRENT_SQL : '')
            . ' ORDER BY h.seat_id ASC, h.start_date ASC, h.holder_id ASC';
        $this->db->Clear();
        if ($currentOnly) {
            $this->_bindToday();
        }
        $out = array();
        foreach ($this->_eachRow($this->db->DataSet($sql)) as $r) {
            $out[] = array(
                'holder_id'    => (int)$r['holder_id'],
                'seat_id'      => (int)$r['seat_id'],
                'mundane_id'   => (int)$r['mundane_id'],
                'start_date'   => (string)$r['start_date'],
                'end_date'     => $r['end_date'] === null ? null : (string)$r['end_date'],
                'contact_mode' => (string)$r['contact_mode'],
                'photo_url'    => (string)$r['photo_url'],
                'bio'          => $r['bio'] === null ? null : (string)$r['bio'],
                'persona'      => (string)$r['persona'],
                'given_name'   => (string)$r['given_name'],
                'surname'      => (string)$r['surname'],
                'restricted'   => (int)$r['restricted'],
                'email'        => (string)$r['email'],
            );
        }
        return $out;
    }

    /**
     * One holder row (no player join).
     *
     * @return array|null holder_id, seat_id, mundane_id, start_date, end_date,
     *                    contact_mode, photo_url, bio; null when absent
     */
    public function _GetHolder(int $id)
    {
        if ($id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->holder_id = $id;
        $r = $this->_firstRow($this->db->DataSet(
            'SELECT holder_id, seat_id, mundane_id, start_date, end_date, contact_mode, photo_url, bio'
            . ' FROM ' . DB_PREFIX . 'org_holder WHERE holder_id = :holder_id LIMIT 1'
        ));
        if ($r === null) {
            return null;
        }
        return array(
            'holder_id'    => (int)$r['holder_id'],
            'seat_id'      => (int)$r['seat_id'],
            'mundane_id'   => (int)$r['mundane_id'],
            'start_date'   => (string)$r['start_date'],
            'end_date'     => $r['end_date'] === null ? null : (string)$r['end_date'],
            'contact_mode' => (string)$r['contact_mode'],
            'photo_url'    => (string)$r['photo_url'],
            'bio'          => $r['bio'] === null ? null : (string)$r['bio'],
        );
    }

    /**
     * @param array $row seat_id, mundane_id, start_date (Y-m-d) required;
     *                   end_date?, contact_mode?, photo_url?, bio?
     * @return int new holder_id, or 0 on failure
     */
    public function _InsertHolder(array $row)
    {
        $seatId    = isset($row['seat_id']) ? (int)$row['seat_id'] : 0;
        $mundaneId = isset($row['mundane_id']) ? (int)$row['mundane_id'] : 0;
        if ($seatId <= 0 || $mundaneId <= 0 || $this->_GetSeat($seatId) === null || !$this->_mundaneExists($mundaneId)) {
            return 0;
        }
        $rest = $this->_filterColumns($row, self::HOLDER_UPDATE_COLUMNS);
        if ($rest === null || !isset($rest['start_date'])) {
            return 0;
        }
        $cols = array_merge(array('seat_id' => $seatId, 'mundane_id' => $mundaneId), $rest);

        if (!$this->_insert('org_holder', $cols)) {
            return 0;
        }
        return $this->_readBackInsert('org_holder', 'holder_id', $cols, array('seat_id', 'mundane_id', 'start_date'));
    }

    /**
     * Update any subset of start_date, end_date (nullable), contact_mode, photo_url, bio (nullable).
     */
    public function _UpdateHolder(int $id, array $fields)
    {
        if ($id <= 0 || !$this->_holderExists($id)) {
            return false;
        }
        $cols = $this->_filterColumns($fields, self::HOLDER_UPDATE_COLUMNS);
        if ($cols === null) {
            return false;
        }
        return $this->_update('org_holder', 'holder_id', $id, $cols);
    }

    /** Set a holder's end_date (Y-m-d). */
    public function _EndHolder(int $id, string $endDate)
    {
        if (!self::IsDate($endDate)) {
            return false;
        }
        return $this->_UpdateHolder($id, array('end_date' => $endDate));
    }

    /**
     * Distinct seat ids the player currently holds.
     *
     * @return int[]
     */
    public function _CurrentSeatIdsForPlayer(int $mundaneId)
    {
        if ($mundaneId <= 0) {
            return array();
        }
        $this->db->Clear();
        $this->db->mundane_id = $mundaneId;
        $this->_bindToday();
        $out = array();
        foreach ($this->_eachRow($this->db->DataSet(
            'SELECT DISTINCT h.seat_id FROM ' . DB_PREFIX . 'org_holder h'
            . ' WHERE h.mundane_id = :mundane_id AND ' . self::CURRENT_SQL . ' ORDER BY h.seat_id ASC'
        )) as $r) {
            $out[] = (int)$r['seat_id'];
        }
        return $out;
    }

    /**
     * The player's current MANUAL seats with their body, in one query, for
     * the profile pill. Ordered by body sort/name, then seat sort/title.
     *
     * @return array list of ['seat_id','title','body_name','restricted']
     */
    public function _CurrentManualSeatsForPlayer(int $mundaneId)
    {
        if ($mundaneId <= 0) {
            return array();
        }
        $this->db->Clear();
        $this->db->mundane_id = $mundaneId;
        $this->_bindToday();
        $out = array();
        foreach ($this->_eachRow($this->db->DataSet(
            'SELECT s.seat_id, s.title, b.name AS body_name, b.slug AS body_slug, MAX(m.restricted) AS restricted'
            . ' FROM ' . DB_PREFIX . 'org_holder h'
            . ' JOIN ' . DB_PREFIX . 'org_seat s ON s.seat_id = h.seat_id'
            . ' JOIN ' . DB_PREFIX . 'org_body b ON b.body_id = s.body_id'
            . ' JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = h.mundane_id'
            . " WHERE h.mundane_id = :mundane_id AND s.holder_mode = 'manual' AND " . self::CURRENT_SQL
            . ' GROUP BY s.seat_id, s.title, s.sort, b.name, b.slug, b.sort, b.body_id'
            . ' ORDER BY b.sort ASC, b.name ASC, b.body_id ASC, s.sort ASC, s.title ASC, s.seat_id ASC'
        )) as $r) {
            $out[] = array(
                'seat_id'    => (int)$r['seat_id'],
                'title'      => (string)$r['title'],
                'body_name'  => (string)$r['body_name'],
                'body_slug'  => (string)$r['body_slug'],
                'restricted' => (int)$r['restricted'],
            );
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * Player merge
     * ------------------------------------------------------------------ */

    /**
     * Hand $fromId's seat terms and consent to $toId. Called by
     * Player::MergePlayer BEFORE it deletes the source ork_mundane row, whose
     * ON DELETE CASCADE would otherwise erase them. One transaction.
     *
     * Each source term is re-pointed to the destination unless the
     * destination already holds the SAME seat over overlapping dates (inclusive
     * ranges, null end = open). Then:
     *   - overlapping exactly one destination term: they are one term of one
     *     person, so that destination row is widened to cover both (earliest
     *     start, latest end, open if either is) and the source row is removed;
     *     the destination row's contact/photo/bio are kept ('merged').
     *   - overlapping several destination terms: widening would collide, so
     *     the source row is removed and reported ('dropped', with its dates).
     * Consent: the destination's row is kept when it has one; otherwise the
     * source's row moves over.
     *
     * Missing org tables (code deployed before the migration) mean there is
     * nothing to move and no cascade: reported ok with skipped=true.
     *
     * @return array{ok:bool, skipped?:bool, moved:int[], merged:array, dropped:array,
     *               consent:string, scopes:array}
     */
    public function _MergePlayer(int $fromId, int $toId)
    {
        $out = array('ok' => false, 'moved' => array(), 'merged' => array(), 'dropped' => array(), 'consent' => 'none', 'scopes' => array());
        if ($fromId <= 0 || $toId <= 0 || $fromId === $toId) {
            return $out;
        }
        if (!$this->_tableExists('org_holder') || !$this->_tableExists('org_consent')) {
            $out['ok'] = true;
            $out['skipped'] = true;
            return $out;
        }

        $this->db->BeginTrans();
        $ok = true;
        $scopes = array();
        foreach ($this->_holderRowsFor($fromId) as $src) {
            $seat = $this->_GetSeat($src['seat_id']);
            if ($seat !== null) {
                $scopes[$seat['scope_type'] . ':' . $seat['scope_id']] = array('type' => $seat['scope_type'], 'id' => $seat['scope_id']);
            }
            $hits = array();
            foreach ($this->_holderRowsFor($toId) as $dst) {
                if ($dst['seat_id'] === $src['seat_id'] && self::_termsOverlap($src, $dst)) {
                    $hits[] = $dst;
                }
            }
            if (empty($hits)) {
                $this->db->Clear();
                $this->db->to_id     = $toId;
                $this->db->holder_id = $src['holder_id'];
                $ok = $ok && $this->db->ExecuteChecked(
                    'UPDATE ' . DB_PREFIX . 'org_holder SET mundane_id = :to_id WHERE holder_id = :holder_id'
                );
                $out['moved'][] = $src['holder_id'];
                continue;
            }
            if (count($hits) === 1) {
                $dst   = $hits[0];
                $start = min($src['start_date'], $dst['start_date']);
                $end   = ($src['end_date'] === null || $dst['end_date'] === null) ? null : max($src['end_date'], $dst['end_date']);
                $ok    = $ok && $this->_update('org_holder', 'holder_id', $dst['holder_id'], array('start_date' => $start, 'end_date' => $end));
                $out['merged'][] = array(
                    'from_holder_id' => $src['holder_id'],
                    'into_holder_id' => $dst['holder_id'],
                    'seat_id'        => $src['seat_id'],
                    'from_term'      => array($src['start_date'], $src['end_date']),
                    'into_term'      => array($dst['start_date'], $dst['end_date']),
                    'new_term'       => array($start, $end),
                );
            } else {
                $out['dropped'][] = $src;
            }
            $this->db->Clear();
            $this->db->holder_id = $src['holder_id'];
            $ok = $ok && $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'org_holder WHERE holder_id = :holder_id');
        }

        if ($this->_consentRowExists($fromId)) {
            $consent = $this->_GetConsent(array($fromId, $toId));
            $keepTo  = $this->_consentRowExists($toId);
            $this->db->Clear();
            $this->db->from_id = $fromId;
            if ($keepTo) {
                $ok = $ok && $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'org_consent WHERE mundane_id = :from_id');
                $out['consent'] = 'kept_destination';
            } else {
                $this->db->to_id = $toId;
                $ok = $ok && $this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'org_consent SET mundane_id = :to_id WHERE mundane_id = :from_id');
                $out['consent'] = 'moved';
            }
            $out['consent_before'] = array('from' => $consent[$fromId], 'to' => $consent[$toId]);
        }

        if (!$ok) {
            $this->db->RollbackTrans();
            return array('ok' => false, 'moved' => array(), 'merged' => array(), 'dropped' => array(), 'consent' => 'none', 'scopes' => array());
        }
        $this->db->CommitTrans();
        // Verify: nothing of the source is left to cascade away.
        $out['ok'] = empty($this->_holderRowsFor($fromId)) && !$this->_consentRowExists($fromId);
        $out['scopes'] = array_values($scopes);
        return $out;
    }

    /* ------------------------------------------------------------------
     * Consent
     * ------------------------------------------------------------------ */

    /**
     * Consent for each requested player. Players with no row get both null (unset).
     *
     * @param int[] $mundaneIds
     * @return array mundane_id => ['name' => ?int, 'email' => ?int]
     */
    public function _GetConsent(array $mundaneIds)
    {
        $ids = $this->_intList($mundaneIds);
        $out = array();
        foreach ($ids as $id) {
            $out[$id] = array('name' => null, 'email' => null);
        }
        if (empty($ids)) {
            return $out;
        }
        $this->db->Clear();
        foreach ($this->_eachRow($this->db->DataSet(
            'SELECT mundane_id, name_consent, email_consent FROM ' . DB_PREFIX . 'org_consent'
            . ' WHERE mundane_id IN (' . implode(',', $ids) . ')'
        )) as $r) {
            $out[(int)$r['mundane_id']] = array(
                'name'  => $r['name_consent'] === null ? null : (int)$r['name_consent'],
                'email' => $r['email_consent'] === null ? null : (int)$r['email_consent'],
            );
        }
        return $out;
    }

    /**
     * Upsert a player's consent. Each value is null (unset), 0 or 1; null persists as NULL.
     */
    public function _SetConsent(int $mundaneId, ?int $name, ?int $email)
    {
        return $this->_SetConsentFields($mundaneId, array('name' => $name, 'email' => $email));
    }

    /**
     * Upsert only the consent columns given: $fields holds 'name' and/or
     * 'email' => null (unset), 0 or 1. A column not given is never written
     * (a new row leaves it NULL), so saving one choice can never overwrite the
     * other with a stale value. Unknown keys or an empty set are rejected.
     */
    public function _SetConsentFields(int $mundaneId, array $fields)
    {
        $cols = array('name' => 'name_consent', 'email' => 'email_consent');
        if ($mundaneId <= 0 || empty($fields) || array_diff_key($fields, $cols)) {
            return false;
        }
        foreach ($fields as $v) {
            if (!$this->_validConsent($v)) {
                return false;
            }
        }
        if (!$this->_mundaneExists($mundaneId)) {
            return false;
        }
        $this->db->Clear();
        $this->db->mundane_id = $mundaneId;
        $names = array('mundane_id');
        $binds = array(':mundane_id');
        $sets  = array();
        foreach ($fields as $k => $v) {
            $col = $cols[$k];
            $this->db->$col = $v;
            $names[] = $col;
            $binds[] = ':' . $col;
            $sets[]  = $col . ' = VALUES(' . $col . ')';
        }
        if (!$this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'org_consent (' . implode(', ', $names) . ')'
            . ' VALUES (' . implode(', ', $binds) . ')'
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $sets)
        )) {
            return false;
        }
        $got = $this->_GetConsent(array($mundaneId));
        foreach ($fields as $k => $v) {
            if (!isset($got[$mundaneId]) || $got[$mundaneId][$k] !== $v) {
                return false;
            }
        }
        return true;
    }

    /* ------------------------------------------------------------------
     * Kingdom monarchs (derived seats)
     * ------------------------------------------------------------------ */

    /**
     * Every active, non-principality kingdom mapped to its kingdom-level
     * Monarch (ork_officer role 'Monarch', park_id 0), or null when the
     * office has no player (no row, a row with mundane_id 0, or a row whose
     * player no longer exists). Ordered by kingdom name.
     *
     * ork_officer's UNIQUE (kingdom_id, park_id, role) means one Monarch row
     * per kingdom today; should that ever loosen, the NEWEST row decides
     * (officer_id DESC), matching KingdomProfile/Player/Report.
     *
     * @return array kingdom_id => ['mundane_id','persona','given_name','surname',
     *               'restricted','kingdom_id','kingdom_name'] | null
     */
    public function _ActiveKingdomMonarchs()
    {
        $this->db->Clear();
        $rows = $this->_eachRow($this->db->DataSet(
            'SELECT k.kingdom_id, k.name AS kingdom_name, m.mundane_id, m.persona, m.given_name, m.surname, m.restricted'
            . ' FROM ' . DB_PREFIX . 'kingdom k'
            . ' LEFT JOIN ' . DB_PREFIX . 'officer o'
            . "   ON o.kingdom_id = k.kingdom_id AND o.park_id = 0 AND o.role = 'Monarch'"
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = o.mundane_id AND o.mundane_id > 0'
            . " WHERE k.active = 'Active' AND k.parent_kingdom_id <= 0"
            . " AND k.name NOT LIKE '%Freeholds%'"   // the Freeholds have no Monarch
            . ' ORDER BY k.name ASC, k.kingdom_id ASC, o.officer_id DESC'
        ));
        $out = array();
        foreach ($rows as $r) {
            $kid = (int)$r['kingdom_id'];
            if (array_key_exists($kid, $out)) {
                continue;   // newest Monarch row decides, vacant or not
            }
            if ($r['mundane_id'] === null) {
                $out[$kid] = null;
                continue;
            }
            $out[$kid] = array(
                'mundane_id'   => (int)$r['mundane_id'],
                'persona'      => (string)$r['persona'],
                'given_name'   => (string)$r['given_name'],
                'surname'      => (string)$r['surname'],
                'restricted'   => (int)$r['restricted'],
                'kingdom_id'   => $kid,
                'kingdom_name' => (string)$r['kingdom_name'],
            );
        }
        return $out;
    }

    /**
     * Every active, non-principality kingdom that has a Monarch (the AICOM
     * membership set; the Freeholds of Amtgard have none), with
     * its name, ordered by name. Same predicate as _ActiveKingdomMonarchs().
     *
     * @return array<int,string> kingdom_id => name
     */
    public function _ActiveKingdoms()
    {
        $this->db->Clear();
        $out = array();
        foreach ($this->_eachRow($this->db->DataSet(
            'SELECT k.kingdom_id, k.name FROM ' . DB_PREFIX . 'kingdom k'
            . " WHERE k.active = 'Active' AND k.parent_kingdom_id <= 0"
            . " AND k.name NOT LIKE '%Freeholds%'"   // the Freeholds have no Monarch
            . ' ORDER BY k.name ASC, k.kingdom_id ASC'
        )) as $r) {
            $out[(int)$r['kingdom_id']] = (string)$r['name'];
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * Internals
     * ------------------------------------------------------------------ */

    /**
     * First row of a YapoDb result as an assoc array, or null. Driven off
     * Next(), never Size() (same idiom as CmsBase).
     */
    protected function _firstRow($r)
    {
        foreach ($this->_eachRow($r) as $row) {
            return $row;
        }
        return null;
    }

    /** Every row of a YapoDb result: the pre-fetched first row, then Next() until false. */
    protected function _eachRow($r)
    {
        $rows = array();
        if ($r === false || $r === null) {
            return $rows;
        }
        $first = $r->CurrentFieldSet();
        if (!empty($first)) {
            $rows[] = $first;
        }
        while ($r->Next()) {
            $row = $r->CurrentFieldSet();
            if (!empty($row)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /** @return array{0:string,1:int} normalized [scope_type, scope_id] */
    private function _scope(array $scope)
    {
        $type = isset($scope['type']) ? strtolower(trim((string)$scope['type'])) : 'global';
        if (!in_array($type, self::SCOPE_TYPES, true)) {
            $type = 'global';
        }
        $id = isset($scope['id']) ? (int)$scope['id'] : 0;
        return array($type, $type === 'global' ? 0 : $id);
    }

    /** @return int[] positive, unique ints */
    private function _intList(array $ids)
    {
        $out = array();
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $out[$id] = $id;
            }
        }
        return array_values($out);
    }

    /** Inclusive date ranges (end null = open-ended) intersect. */
    private static function _termsOverlap(array $a, array $b)
    {
        return ($b['end_date'] === null || $a['start_date'] <= $b['end_date'])
            && ($a['end_date'] === null || $b['start_date'] <= $a['end_date']);
    }

    /** @return array list of {holder_id, seat_id, start_date, end_date} for one player */
    private function _holderRowsFor(int $mundaneId)
    {
        $this->db->Clear();
        $this->db->mundane_id = $mundaneId;
        $out = array();
        foreach ($this->_eachRow($this->db->DataSet(
            'SELECT holder_id, seat_id, start_date, end_date FROM ' . DB_PREFIX . 'org_holder'
            . ' WHERE mundane_id = :mundane_id ORDER BY seat_id ASC, start_date ASC, holder_id ASC'
        )) as $r) {
            $out[] = array(
                'holder_id'  => (int)$r['holder_id'],
                'seat_id'    => (int)$r['seat_id'],
                'start_date' => (string)$r['start_date'],
                'end_date'   => $r['end_date'] === null ? null : (string)$r['end_date'],
            );
        }
        return $out;
    }

    private function _consentRowExists(int $mundaneId)
    {
        $this->db->Clear();
        $this->db->mundane_id = $mundaneId;
        return $this->_firstRow($this->db->DataSet(
            'SELECT mundane_id FROM ' . DB_PREFIX . 'org_consent WHERE mundane_id = :mundane_id LIMIT 1'
        )) !== null;
    }

    /** $table is a code literal (unprefixed), never caller input. */
    private function _tableExists($table)
    {
        $this->db->Clear();
        $this->db->tname = DB_PREFIX . $table;
        return $this->_firstRow($this->db->DataSet(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tname LIMIT 1'
        )) !== null;
    }

    /** Bind CURRENT_SQL's today parameters (call after Clear()). */
    private function _bindToday()
    {
        $today = self::Today();
        $this->db->org_today_s = $today;
        $this->db->org_today_e = $today;
    }

    private function _validConsent($v)
    {
        return $v === null || $v === 0 || $v === 1;
    }

    /**
     * Keep only whitelisted columns, coerced/validated by type.
     *
     * @return array|null column => value, or null when any present value is invalid
     */
    private function _filterColumns(array $in, array $spec)
    {
        $out = array();
        foreach ($spec as $col => $type) {
            if (!array_key_exists($col, $in)) {
                continue;
            }
            $v        = $in[$col];
            $nullable = $type[0] === '?';
            $base     = ltrim($type, '?');
            if ($v === null || ($nullable && $v === '')) {
                if (!$nullable) {
                    return null;
                }
                $out[$col] = null;
                continue;
            }
            switch ($base) {
                case 'int':
                    $out[$col] = (int)$v;
                    break;
                case 'bool':
                    $out[$col] = ((int)$v) ? 1 : 0;
                    break;
                case 'str':
                    $out[$col] = trim((string)$v);
                    break;
                case 'scope':
                    if (!in_array((string)$v, self::SCOPE_TYPES, true)) {
                        return null;
                    }
                    $out[$col] = (string)$v;
                    break;
                case 'mode':
                    if (!in_array((string)$v, self::HOLDER_MODES, true)) {
                        return null;
                    }
                    $out[$col] = (string)$v;
                    break;
                case 'contact':
                    if (!in_array((string)$v, self::CONTACT_MODES, true)) {
                        return null;
                    }
                    $out[$col] = (string)$v;
                    break;
                case 'date':
                    if (!self::IsDate($v)) {
                        return null;
                    }
                    $out[$col] = (string)$v;
                    break;
                default:
                    return null;
            }
        }
        // Global scope has no owner: scope_id is always 0 (as _scope() does).
        if (isset($out['scope_type']) && $out['scope_type'] === 'global') {
            $out['scope_id'] = 0;
        }
        return $out;
    }

    /** Bound INSERT of a validated column map (column names come from the whitelist). */
    private function _insert($table, array $cols)
    {
        $names = array_keys($cols);
        $this->db->Clear();
        foreach ($cols as $c => $v) {
            $this->db->$c = $v;
        }
        return (bool)$this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . $table . ' (`' . implode('`, `', $names) . '`)'
            . ' VALUES (:' . implode(', :', $names) . ')'
        );
    }

    /** Bound UPDATE of a validated column map; an empty map is a successful no-op. */
    private function _update($table, $pk, $id, array $cols)
    {
        if (empty($cols)) {
            return true;
        }
        $sets = array();
        $this->db->Clear();
        foreach ($cols as $c => $v) {
            $sets[] = '`' . $c . '` = :' . $c;
            $this->db->$c = $v;
        }
        $this->db->pk_id = (int)$id;
        return (bool)$this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . $table . ' SET ' . implode(', ', $sets) . ' WHERE ' . $pk . ' = :pk_id'
        );
    }

    /**
     * Confirm a just-inserted row and return its id. Org seats/holders have no
     * natural unique key, so: take GetLastInsertId() and verify that row matches
     * the identifying columns; if the id is 0 or does not match, fall back to the
     * newest row matching them.
     */
    private function _readBackInsert($table, $pk, array $cols, array $matchCols)
    {
        $where = array();
        $this->db->Clear();
        foreach ($matchCols as $c) {
            $where[] = '`' . $c . '` = :' . $c;
            $this->db->$c = $cols[$c];
        }
        $id = (int)$this->db->GetLastInsertId();
        $base = 'SELECT ' . $pk . ' AS id FROM ' . DB_PREFIX . $table . ' WHERE ' . implode(' AND ', $where);
        if ($id > 0) {
            $this->db->pk_id = $id;
            $row = $this->_firstRow($this->db->DataSet($base . ' AND ' . $pk . ' = :pk_id LIMIT 1'));
            if ($row !== null) {
                return (int)$row['id'];
            }
            $this->db->Clear();
            foreach ($matchCols as $c) {
                $this->db->$c = $cols[$c];
            }
        }
        $row = $this->_firstRow($this->db->DataSet($base . ' ORDER BY ' . $pk . ' DESC LIMIT 1'));
        return $row === null ? 0 : (int)$row['id'];
    }

    private function _bodyIdBySlug($type, $scopeId, $slug)
    {
        $this->db->Clear();
        $this->db->scope_type = $type;
        $this->db->scope_id   = (int)$scopeId;
        $this->db->slug       = (string)$slug;
        $row = $this->_firstRow($this->db->DataSet(
            'SELECT body_id FROM ' . DB_PREFIX . 'org_body'
            . ' WHERE scope_type = :scope_type AND scope_id = :scope_id AND slug = :slug LIMIT 1'
        ));
        return $row === null ? 0 : (int)$row['body_id'];
    }

    /** @return array{0:string,1:int}|null the body's [scope_type, scope_id], or null when absent */
    private function _bodyScope($id)
    {
        $id = (int)$id;
        if ($id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->body_id = $id;
        $row = $this->_firstRow($this->db->DataSet(
            'SELECT scope_type, scope_id FROM ' . DB_PREFIX . 'org_body WHERE body_id = :body_id LIMIT 1'
        ));
        return $row === null ? null : array((string)$row['scope_type'], (int)$row['scope_id']);
    }

    private function _bodyHasSeats($id)
    {
        $this->db->Clear();
        $this->db->body_id = (int)$id;
        return $this->_firstRow($this->db->DataSet(
            'SELECT seat_id FROM ' . DB_PREFIX . 'org_seat WHERE body_id = :body_id LIMIT 1'
        )) !== null;
    }

    /** Explicit scope_type/scope_id in a filtered column map, if present, must equal $scope. */
    private function _scopeMatches(array $cols, array $scope)
    {
        if (isset($cols['scope_type']) && $cols['scope_type'] !== $scope[0]) {
            return false;
        }
        if (isset($cols['scope_id']) && (int)$cols['scope_id'] !== $scope[1]) {
            return false;
        }
        return true;
    }

    /** The parent seat exists and lives in $scope (its body may differ). */
    private function _parentInScope($parentId, array $scope)
    {
        $parent = $this->_GetSeat((int)$parentId);
        return $parent !== null && array($parent['scope_type'], $parent['scope_id']) === $scope;
    }

    private function _holderExists($id)
    {
        return $this->_rowExists('org_holder', 'holder_id', $id);
    }

    private function _mundaneExists($id)
    {
        return $this->_rowExists('mundane', 'mundane_id', $id);
    }

    /** $table and $pk are code literals, never caller input. */
    private function _rowExists($table, $pk, $id)
    {
        $id = (int)$id;
        if ($id <= 0) {
            return false;
        }
        $this->db->Clear();
        $this->db->pk_id = $id;
        return $this->_firstRow($this->db->DataSet(
            'SELECT ' . $pk . ' FROM ' . DB_PREFIX . $table . ' WHERE ' . $pk . ' = :pk_id LIMIT 1'
        )) !== null;
    }

    private function _seatSelect()
    {
        return 'seat_id, body_id, parent_seat_id, scope_type, scope_id, title, sort, holder_mode,'
            . ' officer_role, officer_kingdom_id, can_edit_subtree, public_office, contact_email';
    }

    private function _bodyRow(array $r)
    {
        return array(
            'body_id'    => (int)$r['body_id'],
            'scope_type' => (string)$r['scope_type'],
            'scope_id'   => (int)$r['scope_id'],
            'name'       => (string)$r['name'],
            'slug'       => (string)$r['slug'],
            'sort'       => (int)$r['sort'],
        );
    }

    private function _seatRow(array $r)
    {
        return array(
            'seat_id'            => (int)$r['seat_id'],
            'body_id'            => (int)$r['body_id'],
            'parent_seat_id'     => $r['parent_seat_id'] === null ? null : (int)$r['parent_seat_id'],
            'scope_type'         => (string)$r['scope_type'],
            'scope_id'           => (int)$r['scope_id'],
            'title'              => (string)$r['title'],
            'sort'               => (int)$r['sort'],
            'holder_mode'        => (string)$r['holder_mode'],
            'officer_role'       => $r['officer_role'] === null ? null : (string)$r['officer_role'],
            'officer_kingdom_id' => $r['officer_kingdom_id'] === null ? null : (int)$r['officer_kingdom_id'],
            'can_edit_subtree'   => (int)$r['can_edit_subtree'],
            'public_office'      => (int)$r['public_office'],
            'contact_email'      => $r['contact_email'] === null ? null : (string)$r['contact_email'],
        );
    }
}
