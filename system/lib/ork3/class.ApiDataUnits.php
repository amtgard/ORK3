<?php

/**
 * Unit queries for API v2 (orkservice/Api/src/V2/Resources/UnitsResource.php). New SQL for the Units family lives
 * here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an underscore
 * in their name, the constructor does no I/O. The read methods serve the Phase 2 routes; the write helpers (Phase 3
 * W-09) are the bound readers a write needs for its checks and read-backs, and `update_unit`, the read-merge-write
 * around the full-replace `Unit::SetUnit` (P3-11).
 */
class ApiDataUnits extends Ork3
{
    /** Hard cap on one member list. The largest unit in the production copy has 331 rows (retired included). */
    public const MAX_MEMBERS = 1000;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * One page of active units, keyset-paginated on (name, unit_id). Replaces SearchService::Unit, which builds a
     * LIKE from the raw term and aliases a long query to its three-letter prefix in its cache.
     *
     * A unit has no home of its own: the kingdom and park filters keep units with at least one ACTIVE member whose
     * home kingdom (principalities included, as the Unit Summary report does through GetStatsKingdomIds) or home
     * park matches. Served by the `name` index (name, unit_id) for the walk; the filters probe ix_um_mundane's
     * sibling unique key (unit_id, mundane_id) per candidate.
     *
     * @param array{name:string,id:int}|null $after position of the last row of the previous page (from the cursor)
     * @return array{items: list<array<string,mixed>>, next: array{name:string,id:int}|null}
     */
    public function unit_page(?string $q, ?int $kingdom_id, ?int $park_id, int $limit, ?array $after): array
    {
        $limit = max(1, min(200, $limit)); // defensive; the API validates `limit` against the shared Limit parameter
        if ($after !== null && (!isset($after['name'], $after['id']) || !is_string($after['name']))) {
            throw new \InvalidArgumentException('unit_page: malformed position');
        }

        // Resolved before the bindings are set: the kingdom domain class shares the connection and clears it.
        $kingdomIds = [];
        if ($kingdom_id !== null && $kingdom_id > 0) {
            $kingdomIds = array_values(array_unique(array_map('intval', Ork3::$Lib->kingdom->GetStatsKingdomIds($kingdom_id))));
            if ($kingdomIds === []) {
                $kingdomIds = [$kingdom_id];
            }
        }

        $this->db->Clear();
        $where = ["u.active = 'Active'"];
        if ($q !== null && $q !== '') {
            // Escape the LIKE wildcards of the term, then bind it: the term never reaches the SQL text.
            $this->db->q = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = 'u.name LIKE :q';
        }
        if ($kingdomIds !== []) {
            $marks = [];
            foreach (array_keys($kingdomIds) as $n) {
                $this->db->{'k' . (int)$n} = (int)$kingdomIds[$n];
                $marks[] = ':k' . (int)$n;
            }
            $where[] = 'EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'unit_mundane fk JOIN ' . DB_PREFIX . 'mundane fm ON fm.mundane_id = fk.mundane_id'
                . " WHERE fk.unit_id = u.unit_id AND fk.active = 'Active' AND fm.kingdom_id IN (" . implode(',', $marks) . '))';
        }
        if ($park_id !== null && $park_id > 0) {
            $this->db->pid = $park_id;
            $where[] = 'EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'unit_mundane fp JOIN ' . DB_PREFIX . 'mundane pm ON pm.mundane_id = fp.mundane_id'
                . " WHERE fp.unit_id = u.unit_id AND fp.active = 'Active' AND pm.park_id = :pid)";
        }
        if ($after !== null) {
            $this->db->an1 = (string)$after['name'];
            $this->db->an2 = (string)$after['name'];
            $this->db->aid = (int)$after['id'];
            $where[] = '(u.name > :an1 OR (u.name = :an2 AND u.unit_id > :aid))';
        }

        $rs = $this->db->DataSet(
            'SELECT u.unit_id, u.name, u.type, u.has_heraldry, u.url, u.active'
            . ' FROM ' . DB_PREFIX . 'unit u'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY u.name, u.unit_id'
            . ' LIMIT ' . (int)($limit + 1)
        );
        $this->throwOnError($rs, 'unit_page');

        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $last = $rows[$limit - 1];
            $next = ['name' => (string)$last['name'], 'id' => (int)$last['unit_id']];
        }
        return ['items' => $rows, 'next' => $next];
    }

    /**
     * Active members of a unit with the person fields the PlayerSummary schema needs, ordered by persona then id
     * (the order of the website's unit roster). There is no other unit-member reader: GetPlayerRoster(AUTH_UNIT)
     * can write and returns names. Legends stay on the list, flagged (a unit roster is a record of who belonged).
     * Capped at MAX_MEMBERS rows.
     *
     * @return list<array<string,mixed>>|null null when the unit does not exist
     */
    public function member_list(int $unit_id): ?array
    {
        $this->db->Clear();
        $this->db->uid = $unit_id;
        $rs = $this->db->DataSet('SELECT unit_id FROM ' . DB_PREFIX . 'unit WHERE unit_id = :uid');
        $this->throwOnError($rs, 'member_list');
        if (!$rs || !$rs->Next()) {
            return null;
        }

        $this->db->Clear();
        $this->db->uid = $unit_id;
        $rs = $this->db->DataSet(
            'SELECT um.unit_mundane_id, um.role, um.title, m.mundane_id, m.persona, m.park_id, p.name AS park_name,'
            . ' m.kingdom_id, k.name AS kingdom_name, m.active, m.suspended, m.penalty_box, m.is_legend'
            . ' FROM ' . DB_PREFIX . 'unit_mundane um'
            . ' JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = um.mundane_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id'
            . " WHERE um.unit_id = :uid AND um.active = 'Active'"
            . ' ORDER BY m.persona, m.mundane_id'
            . ' LIMIT ' . (int)self::MAX_MEMBERS
        );
        $this->throwOnError($rs, 'member_list');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }

    /**
     * For each existing unit among $ids (at most 25): how many distinct members signed in during the last year.
     * Same figure as SearchService::GetUnitActivityCounts (which v2 does not call), but a unit with none reads 0
     * and an unknown id is absent.
     *
     * @param list<int> $ids
     * @return array<int,int> unit id => active member count, ascending by id
     */
    public function unit_activity_counts(array $ids): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0))), 0, 25);
        if ($ids === []) {
            return [];
        }
        $this->db->Clear();
        $marks = [];
        foreach (array_keys($ids) as $n) {
            $this->db->{'i' . (int)$n} = (int)$ids[$n];
            $marks[] = ':i' . (int)$n;
        }
        $rs = $this->db->DataSet(
            'SELECT u.unit_id, COUNT(DISTINCT a.mundane_id) AS active_count'
            . ' FROM ' . DB_PREFIX . 'unit u'
            . ' LEFT JOIN ' . DB_PREFIX . 'unit_mundane um ON um.unit_id = u.unit_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'attendance a ON a.mundane_id = um.mundane_id AND a.date >= DATE_SUB(CURDATE(), INTERVAL 1 YEAR)'
            . ' WHERE u.unit_id IN (' . implode(',', $marks) . ')'
            . ' GROUP BY u.unit_id ORDER BY u.unit_id'
        );
        $this->throwOnError($rs, 'unit_activity_counts');
        $out = [];
        while ($rs && $rs->Next()) {
            $out[(int)$rs->unit_id] = (int)$rs->active_count;
        }
        return $out;
    }

    /**
     * One membership row in the shape `member_list` returns (active or not), or null when there is no such membership.
     *
     * @return array<string,mixed>|null
     */
    public function member_row(int $unit_mundane_id): ?array
    {
        $this->db->Clear();
        $this->db->umid = $unit_mundane_id;
        $rs = $this->db->DataSet(
            'SELECT um.unit_mundane_id, um.unit_id, um.role, um.title, um.active AS member_active, m.mundane_id, m.persona, m.park_id,'
            . ' p.name AS park_name, m.kingdom_id, k.name AS kingdom_name, m.active, m.suspended, m.penalty_box, m.is_legend'
            . ' FROM ' . DB_PREFIX . 'unit_mundane um'
            . ' JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = um.mundane_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id'
            . ' WHERE um.unit_mundane_id = :umid'
        );
        $this->throwOnError($rs, 'member_row');
        return $rs && $rs->Next() ? $rs->CurrentFieldSet() : null;
    }

    /** @return array{name:string,description:string,history:string,url:string}|null */
    public function unit_row(int $unit_id): ?array
    {
        $this->db->Clear();
        $this->db->uid = $unit_id;
        $rs = $this->db->DataSet('SELECT name, description, history, url FROM ' . DB_PREFIX . 'unit WHERE unit_id = :uid');
        $this->throwOnError($rs, 'unit_row');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return ['name' => (string)$rs->name, 'description' => (string)$rs->description, 'history' => (string)$rs->history, 'url' => (string)$rs->url];
    }

    /**
     * `Unit::SetUnit` replaces name, description, history and url whatever is sent (an absent key blanks it), so a PATCH
     * reads the row, overlays the keys it was sent (`description`, `history` and `url` accept null, which clears them)
     * and calls the domain once with all four. `Heraldry` is always '' (the heraldry is its own route). Returns the
     * domain's flat status, or -1 when the unit does not exist.
     *
     * @param array<string,mixed> $changes the PATCH body: any of name, description, history, url
     * @return array<string,mixed>
     */
    public function update_unit(int $unit_id, array $changes, string $token): array
    {
        $cur = $this->unit_row($unit_id);
        if ($cur === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $merged = $cur;
        foreach (['name', 'description', 'history', 'url'] as $field) {
            if (array_key_exists($field, $changes)) {
                $merged[$field] = (string)($changes[$field] ?? '');
            }
        }
        $unit = new Unit();
        $r = $unit->SetUnit([
            'Token' => $token,
            'UnitId' => $unit_id,
            'Name' => $merged['name'],
            'Description' => $merged['description'],
            'History' => $merged['history'],
            'Url' => $merged['url'],
            'Heraldry' => '',
        ]);
        return is_array($r) ? $r : ProcessingError('The unit could not be saved.');
    }

    /** The unit id of the player's company when it is an existing, active Company; 0 otherwise. `CreateUnit` overwrites it. */
    public function active_company_of(int $mundane_id): int
    {
        $this->db->Clear();
        $this->db->mid = $mundane_id;
        $rs = $this->db->DataSet(
            'SELECT u.unit_id FROM ' . DB_PREFIX . 'mundane m JOIN ' . DB_PREFIX . 'unit u ON u.unit_id = m.company_id'
            . " WHERE m.mundane_id = :mid AND u.type = 'Company' AND u.active = 'Active'"
        );
        $this->throwOnError($rs, 'active_company_of');
        return $rs && $rs->Next() ? (int)$rs->unit_id : 0;
    }

    /** The state of the player's membership in a unit, 'Active' or 'Retired'; null when they were never a member. */
    public function member_state(int $unit_id, int $mundane_id): ?string
    {
        $this->db->Clear();
        $this->db->uid = $unit_id;
        $this->db->mid = $mundane_id;
        $rs = $this->db->DataSet('SELECT active FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_id = :uid AND mundane_id = :mid');
        $this->throwOnError($rs, 'member_state');
        return $rs && $rs->Next() ? (string)$rs->active : null;
    }

    /** How many players hold a manager grant (an `authorization` row) on the unit. */
    public function unit_manager_count(int $unit_id): int
    {
        $this->db->Clear();
        $this->db->uid = $unit_id;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'authorization WHERE unit_id = :uid');
        $this->throwOnError($rs, 'unit_manager_count');
        return $rs && $rs->Next() ? (int)$rs->n : 0;
    }

    /** How many active members the unit has. */
    public function active_member_count(int $unit_id): int
    {
        $this->db->Clear();
        $this->db->uid = $unit_id;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . "unit_mundane WHERE unit_id = :uid AND active = 'Active'");
        $this->throwOnError($rs, 'active_member_count');
        return $rs && $rs->Next() ? (int)$rs->n : 0;
    }

    /**
     * `Unit::RetireMember` plus the clean-up the domain leaves out: it deletes only the FIRST unit grant of the player, so a
     * player holding more than one (a merge moves every source grant over) kept a live grant after being retired. Inside one
     * transaction (READ COMMITTED, see `begin_read_committed`) every remaining unit grant of that player on that unit is
     * deleted too. Returns the domain's flat result.
     *
     * @param array<string,mixed> $request Token, UnitMundaneId, UnitId
     * @return array<string,mixed>
     */
    public function retire_member(array $request, int $unit_id, int $mundane_id): array
    {
        return $this->member_then_strip('RetireMember', $request, $unit_id, $mundane_id);
    }

    /** `Unit::RemoveMember` with the same clean-up as `retire_member`. @return array<string,mixed> */
    public function remove_member(array $request, int $unit_id, int $mundane_id): array
    {
        return $this->member_then_strip('RemoveMember', $request, $unit_id, $mundane_id);
    }

    /**
     * One PATCH of a membership as one unit of work (READ COMMITTED transaction, see `begin_read_committed`): optionally
     * retire the member first (`Unit::RetireMember` plus every remaining unit grant of the player, as `retire_member`), then
     * store the role and title (`Unit::SetMember`, which overwrites role, title and state, so the merged values and the
     * resulting state are sent). Retiring goes first so a refusal (a Legend's membership stays) leaves the role and title
     * untouched; a refusal of the second step also undoes the first. Returns the first non-zero domain result, else the
     * last one.
     *
     * @param array<string,mixed> $row the membership as `member_row` reads it (unit_mundane_id, unit_id, mundane_id, role, title, member_active)
     * @param array{retire?:bool,role?:string,title?:?string} $changes
     * @return array<string,mixed>
     */
    public function update_member(array $row, array $changes, string $token): array
    {
        $memberId = (int)$row['unit_mundane_id'];
        $unitId = (int)$row['unit_id'];
        $mundaneId = (int)$row['mundane_id'];
        $state = (string)$row['member_active'];
        $retire = !empty($changes['retire']) && $state === 'Active';
        $edits = array_key_exists('role', $changes) || array_key_exists('title', $changes);
        $r = ['Status' => 0, 'Error' => '', 'Detail' => ''];

        $this->begin_read_committed();
        try {
            if ($retire) {
                $r = (new Unit())->RetireMember(['Token' => $token, 'UnitMundaneId' => $memberId, 'UnitId' => $unitId]);
                if (!is_array($r) || (int)($r['Status'] ?? 1) !== 0) {
                    $this->db->RollbackTrans();
                    return is_array($r) ? $r : ProcessingError('The member could not be changed.');
                }
                $this->exec('DELETE FROM ' . DB_PREFIX . 'authorization WHERE unit_id = :uid AND mundane_id = :mid', ['uid' => $unitId, 'mid' => $mundaneId]);
                $state = 'Retired';
            }
            if ($edits) {
                $r = $this->set_member([
                    'Token' => $token,
                    'UnitMundaneId' => $memberId,
                    'Role' => (string)($changes['role'] ?? $row['role']),
                    'Title' => array_key_exists('title', $changes) ? (string)($changes['title'] ?? '') : (string)$row['title'],
                    'Active' => $state,
                ]);
                if (!is_array($r) || (int)($r['Status'] ?? 1) !== 0) {
                    $this->db->RollbackTrans();
                    return is_array($r) ? $r : ProcessingError('The member could not be changed.');
                }
            }
        } catch (\Throwable $e) {
            $this->rollback_all();
            return ['Status' => 1, 'Error' => 'SetMember failed', 'Detail' => 'The change was rolled back.'];
        }
        if (!$this->db->CommitTrans()) {
            return ['Status' => 1, 'Error' => 'SetMember failed', 'Detail' => 'The change was rolled back.'];
        }
        return $r;
    }

    /** `Unit::SetMember`. A seam so a test can make the second step fail. @param array<string,mixed> $request @return mixed */
    protected function set_member(array $request): mixed
    {
        return (new Unit())->SetMember($request);
    }

    /**
     * Merges unit $from into unit $into (`Unit::MergeUnits`, which deletes $from), resolving what the domain cannot: a player
     * on both rosters would collide on the unique (unit, player) key and roll the merge back. For each such player the
     * destination row is kept, becomes Active when either row was, and the source row is deleted. After the domain moves the
     * grants, a player who held a grant on both units is left with one (`dedupe_unit_grants`). Returns the domain's flat result.
     *
     * All of it is ONE transaction (`begin_read_committed`): the roster resolution, the domain's statements (its own
     * Begin/Commit nest inside, and its Rollback marks the outer transaction failed) and the de-duplication. A refusal, a
     * failed statement or an exception anywhere rolls every step back, except the domain's `participant` update: that legacy
     * tournament table is MyISAM and ignores transactions.
     *
     * @return array<string,mixed>
     */
    public function merge_units(int $from, int $into, string $token): array
    {
        $this->begin_read_committed();
        try {
            $shared = $this->shared_rows($from, $into);
            foreach ($shared as $row) {
                if ($row['src_active'] === 'Active' && $row['dest_active'] !== 'Active') {
                    $this->exec('UPDATE ' . DB_PREFIX . "unit_mundane SET active = 'Active' WHERE unit_mundane_id = :id", ['id' => $row['dest_id']]);
                }
                $this->exec('DELETE FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_mundane_id = :id', ['id' => $row['src_id']]);
            }
            $r = (new Unit())->MergeUnits(['Token' => $token, 'FromUnitId' => $from, 'ToUnitId' => $into]);
            if (!is_array($r) || (int)($r['Status'] ?? 1) !== 0) {
                $this->db->RollbackTrans();
                return is_array($r) ? $r : ProcessingError('The units could not be merged.');
            }
            $this->dedupe_unit_grants($into);
        } catch (\Throwable $e) {
            $this->rollback_all();
            error_log('ApiDataUnits::merge_units rolled back: ' . $e->getMessage());
            return ['Status' => 1, 'Error' => 'MergeUnits failed', 'Detail' => 'The merge was rolled back.'];
        }
        if (!$this->db->CommitTrans()) {
            return ['Status' => 1, 'Error' => 'MergeUnits failed', 'Detail' => 'The merge was rolled back.'];
        }
        // The domain busts the unit-summary cache of the members it moved; the shared players' source rows were deleted first.
        foreach ($shared as $row) {
            $ck = Ork3::$Lib->ghettocache->key(['MundaneId' => $row['mundane_id'], 'IncludeCompanies' => 1, 'IncludeHouseHolds' => 1, 'IncludeEvents' => 1, 'ActiveOnly' => 1, 'Lightweight' => 1]);
            Ork3::$Lib->ghettocache->bust('Report.UnitSummary', $ck);
        }
        return $r;
    }

    /**
     * Leaves each player one unit grant on $into: the strongest role (admin over create over edit), the lowest id among equals.
     * A merge moves every source grant over, so a player who held a grant on both units has two. Runs inside the merge's
     * transaction; a failed statement throws and the whole merge rolls back. Protected so a test can make it fail.
     */
    protected function dedupe_unit_grants(int $into): void
    {
        $rank = static fn (string $t): string => "CASE $t.role WHEN 'admin' THEN 3 WHEN 'create' THEN 2 WHEN 'edit' THEN 1 ELSE 0 END";
        $this->exec(
            'DELETE a FROM ' . DB_PREFIX . 'authorization a JOIN ' . DB_PREFIX . 'authorization b'
            . ' ON b.mundane_id = a.mundane_id AND b.unit_id = a.unit_id AND b.authorization_id <> a.authorization_id'
            . ' AND (' . $rank('b') . ' > ' . $rank('a') . ' OR (' . $rank('b') . ' = ' . $rank('a') . ' AND b.authorization_id < a.authorization_id))'
            . ' WHERE a.unit_id = :into',
            ['into' => $into]
        );
    }

    /**
     * Opens a transaction at READ COMMITTED, for that transaction only (`SET TRANSACTION` without SESSION applies to the next
     * transaction and nothing after it, so the connection is back at the session default once it ends), the way
     * `EventPlanning` opens its schedule batches. Under the server's REPEATABLE READ with MariaDB's `innodb_snapshot_isolation`
     * the domain's whole-table statements (`update mundane set company_id = ... where company_id = ...`) fail with 1020
     * "Record has changed since last read" once another writer committed after the snapshot; READ COMMITTED has no
     * transaction-wide snapshot. The SET is issued immediately before the BEGIN: an autocommit statement between them would
     * use it up. Inside a caller's transaction the level cannot change, and the caller's transaction is joined (nested).
     */
    private function begin_read_committed(): void
    {
        if (!$this->db->InTrans()) {
            $this->db->Clear();
            if (!$this->db->ExecuteChecked('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')) {
                throw new \RuntimeException('ApiDataUnits could not set the isolation level');
            }
        }
        $this->db->BeginTrans();
    }

    /**
     * Players with a roster row in both units: the source row (all columns) and the destination row's id and state.
     *
     * @return list<array{mundane_id:int,src_id:int,src_role:string,src_title:string,src_active:string,dest_id:int,dest_active:string}>
     */
    private function shared_rows(int $from, int $into): array
    {
        $this->db->Clear();
        $this->db->ua = $from;
        $this->db->ub = $into;
        $rs = $this->db->DataSet(
            'SELECT a.mundane_id, a.unit_mundane_id AS src_id, a.role AS src_role, a.title AS src_title, a.active AS src_active,'
            . ' b.unit_mundane_id AS dest_id, b.active AS dest_active'
            . ' FROM ' . DB_PREFIX . 'unit_mundane a JOIN ' . DB_PREFIX . 'unit_mundane b ON b.mundane_id = a.mundane_id'
            . ' WHERE a.unit_id = :ua AND b.unit_id = :ub'
        );
        $this->throwOnError($rs, 'shared_rows');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = [
                'mundane_id' => (int)$rs->mundane_id, 'src_id' => (int)$rs->src_id, 'src_role' => (string)$rs->src_role,
                'src_title' => (string)$rs->src_title, 'src_active' => (string)$rs->src_active,
                'dest_id' => (int)$rs->dest_id, 'dest_active' => (string)$rs->dest_active,
            ];
        }
        return $rows;
    }

    /**
     * Unwinds every open level after an exception: one escaping from inside the domain's own Begin (it catches `Exception`
     * only) leaves the nesting one deeper than ours, and a single RollbackTrans would only mark the transaction failed.
     */
    private function rollback_all(): void
    {
        while ($this->db->InTrans() && $this->db->RollbackTrans()) {
        }
    }

    /** @param array<string,mixed> $request @return array<string,mixed> */
    private function member_then_strip(string $method, array $request, int $unit_id, int $mundane_id): array
    {
        $this->begin_read_committed();
        try {
            $r = (new Unit())->$method($request);
            if (!is_array($r) || (int)($r['Status'] ?? 1) !== 0) {
                $this->db->RollbackTrans();
                return is_array($r) ? $r : ProcessingError('The member could not be changed.');
            }
            $this->exec('DELETE FROM ' . DB_PREFIX . 'authorization WHERE unit_id = :uid AND mundane_id = :mid', ['uid' => $unit_id, 'mid' => $mundane_id]);
        } catch (\Throwable $e) {
            $this->rollback_all();
            return ['Status' => 1, 'Error' => $method . ' failed', 'Detail' => 'The change was rolled back.'];
        }
        if (!$this->db->CommitTrans()) {
            return ['Status' => 1, 'Error' => $method . ' failed', 'Detail' => 'The change was rolled back.'];
        }
        return $r;
    }

    /** One bound write; a failed statement throws. @param array<string,int|string> $params */
    private function exec(string $sql, array $params): void
    {
        $this->db->Clear();
        foreach ($params as $k => $v) {
            $this->db->$k = is_int($v) ? $v : (string)$v;
        }
        if (!$this->db->ExecuteChecked($sql)) {
            throw new \RuntimeException('ApiDataUnits write failed');
        }
    }

    /** db->DataSet() never returns false: a failed statement is only visible in its SQLSTATE. */
    private function throwOnError($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataUnits::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
