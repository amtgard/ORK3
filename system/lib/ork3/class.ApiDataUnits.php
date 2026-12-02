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

    /** How many players have a roster row (active or retired) in both units: the rows a merge would collide on. */
    public function shared_member_count(int $unit_a, int $unit_b): int
    {
        $this->db->Clear();
        $this->db->ua = $unit_a;
        $this->db->ub = $unit_b;
        $rs = $this->db->DataSet(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'unit_mundane a JOIN ' . DB_PREFIX . 'unit_mundane b ON b.mundane_id = a.mundane_id'
            . ' WHERE a.unit_id = :ua AND b.unit_id = :ub'
        );
        $this->throwOnError($rs, 'shared_member_count');
        return $rs && $rs->Next() ? (int)$rs->n : 0;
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
