<?php

/**
 * Roster and officer-report queries for API v2 (orkservice/Api/src/V2/Resources/Rosters*Resource.php). New SQL for
 * the Rosters family lives here, never in the API layer: bound parameters or (int) casts only (gate 5), public
 * methods have an underscore in their name, the constructor does no I/O. Every method is a read: none of them
 * writes, and none uses the ghettocache (results that differ by viewer tier are filtered by the Presenter, P2-34).
 *
 * Replaces, for the API:
 *   - Report::GetPlayerRoster, which runs a global suspension-sweep UPDATE on a read and builds its SQL from
 *     strings (P2-22). Expired suspensions are instead read as "not suspended" here; the sweep is a job (W-25).
 *   - Report::KingdomOfficerDirectory, which interpolates its kingdom id.
 */
class ApiDataRosters extends Ork3
{
    /** Hard cap on the officer directory (production: about 150 kingdom-seat rows, about 300 park rows at most). */
    public const MAX_DIRECTORY = 1000;

    /** The five offices in the order the website lists them. */
    private const ROLE_ORDER = "FIELD(o.role, 'Monarch', 'Regent', 'Prime Minister', 'Champion', 'GMR')";

    /** Excluded from the kingdom-level directory, as on the website (Report::KingdomOfficerDirectory). */
    private const FREEHOLDS = 'The Freeholds of Amtgard';

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * One page of a kingdom's or park's player roster, keyset-paginated on the player id (unique, and the second
     * column of the `kingdom_id` and `park_id` secondary indexes, so each page is a range read).
     *
     * Kingdom scope: players whose home kingdom is the kingdom or, when the kingdom counts its principalities in its
     * statistics, one of them (Kingdom::GetStatsKingdomIds, as the website roster). Park scope: players whose home
     * park is the park and whose home kingdom is the park's kingdom (as the website roster).
     *
     * Filters: `include_inactive` (default false: active players only), `include_legends` (default false: Legends are
     * not current players; true adds every Legend, active flag or not), `suspended` (null: all; true: only players under a current suspension; false: only
     * the others). A suspension whose end date has passed counts as lifted.
     *
     * Each row also carries `officer_roles`: the offices (Monarch, Regent, ...) the player holds in the roster's own
     * org: the kingdom seat (of any kingdom in the scope) for a kingdom roster, the park for a park roster.
     *
     * @param 'kingdom'|'park' $scope_type
     * @param array{include_inactive?:bool,include_legends?:bool,suspended?:?bool} $filters
     * @param array{id:int}|null $after the last player id of the previous page (from the cursor)
     * @return array{items: list<array<string,mixed>>, next: array{id:int}|null}
     */
    public function roster_page(string $scope_type, int $scope_id, array $filters, int $limit, ?array $after): array
    {
        $limit = max(1, min(200, $limit)); // defensive; the API validates `limit` against the shared Limit parameter
        if (!in_array($scope_type, ['kingdom', 'park'], true)) {
            throw new \InvalidArgumentException('roster_page: scope_type must be kingdom or park');
        }
        if ($after !== null && !is_int($after['id'] ?? null)) {
            throw new \InvalidArgumentException('roster_page: malformed position');
        }

        // Resolved before the bindings are set: the kingdom domain class shares the connection and clears it.
        $kingdomIds = $scope_type === 'kingdom' ? $this->statsKingdomIds($scope_id) : [];

        $this->db->Clear();
        $where = [];
        if ($scope_type === 'kingdom') {
            $where[] = 'm.kingdom_id IN (' . $this->bindList('k', $kingdomIds) . ')';
        } else {
            $this->db->pid = $scope_id;
            $where[] = 'm.park_id = :pid AND m.kingdom_id = p.kingdom_id';
        }
        // A Legend is inactive in production (conversion retires the account), so `include_legends` adds Legends
        // whatever their active flag, and only Legends: other retired players still need `include_inactive`.
        $inactive = !empty($filters['include_inactive']);
        $legends = !empty($filters['include_legends']);
        if (!$legends) {
            $where[] = 'm.is_legend = 0';
            if (!$inactive) {
                $where[] = 'm.active = 1';
            }
        } elseif (!$inactive) {
            $where[] = '(m.active = 1 OR m.is_legend = 1)';
        }
        $current = "(m.suspended = 1 AND (m.suspended_until IS NULL OR m.suspended_until = '0000-00-00' OR m.suspended_until >= CURDATE()))";
        if (($filters['suspended'] ?? null) === true) {
            $where[] = $current;
        } elseif (($filters['suspended'] ?? null) === false) {
            $where[] = 'NOT ' . $current;
        }
        if ($after !== null) {
            $this->db->aid = (int)$after['id'];
            $where[] = 'm.mundane_id > :aid';
        }

        $rs = $this->db->DataSet(
            'SELECT m.mundane_id, m.persona, m.given_name, m.surname, m.park_id, p.name AS park_name, m.kingdom_id,'
            . ' k.name AS kingdom_name, m.active, m.is_legend, m.penalty_box, m.waivered,'
            . ' ' . $current . ' AS suspended_now, m.suspended_until,'
            . ' (SELECT MAX(a2.date) FROM ' . DB_PREFIX . 'attendance a2 WHERE a2.mundane_id = m.mundane_id) AS last_sign_in'
            . ' FROM ' . DB_PREFIX . 'mundane m'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY m.mundane_id'
            . ' LIMIT ' . (int)($limit + 1)
        );
        $this->throwOnError($rs, 'roster_page');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = ['id' => (int)$rows[$limit - 1]['mundane_id']];
        }

        $roles = $this->officeRoles(array_map(static fn (array $r): int => (int)$r['mundane_id'], $rows), $scope_type, $scope_id, $kingdomIds);
        foreach ($rows as &$r) {
            $r['officer_roles'] = $roles[(int)$r['mundane_id']] ?? [];
        }
        unset($r);

        return ['items' => $rows, 'next' => $next];
    }

    /**
     * The officer directory: every held office (a vacant one is not listed), with the holder's persona, real names
     * and email (the API shows those three to admins only). Without a kingdom: the kingdom-seat officers of every
     * active top-level kingdom except the Freeholds, by kingdom name. With a kingdom: the officers of each active
     * park of that kingdom and, when it counts them in its statistics, of its principalities, the kingdom's own
     * parks first, then by kingdom name and park name. Offices in the website order. Capped at MAX_DIRECTORY rows.
     *
     * @return list<array<string,mixed>> org_type ('kingdom'|'park'), kingdom_id, kingdom_name, park_id, park_name,
     *         role (domain office name), mundane_id, persona, given_name, surname, email
     */
    public function officer_directory(?int $kingdom_id): array
    {
        $select = 'SELECT o.role, m.mundane_id, m.persona, m.given_name, m.surname, m.email,';
        $officer = ' JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = o.mundane_id';
        if ($kingdom_id === null) {
            $this->db->Clear();
            $this->db->fh = self::FREEHOLDS;
            $rs = $this->db->DataSet(
                $select . " 'kingdom' AS org_type, k.kingdom_id, k.name AS kingdom_name, NULL AS park_id, NULL AS park_name"
                . ' FROM ' . DB_PREFIX . 'kingdom k'
                . ' JOIN ' . DB_PREFIX . 'officer o ON o.kingdom_id = k.kingdom_id AND o.park_id = 0 AND o.mundane_id > 0'
                . $officer
                . " WHERE k.parent_kingdom_id = 0 AND k.active = 'Active' AND k.name <> :fh"
                . ' ORDER BY k.name, k.kingdom_id, ' . self::ROLE_ORDER
                . ' LIMIT ' . (int)self::MAX_DIRECTORY
            );
        } else {
            $kingdomIds = $this->statsKingdomIds($kingdom_id);
            $this->db->Clear();
            $this->db->own = $kingdom_id;
            $rs = $this->db->DataSet(
                $select . " 'park' AS org_type, k.kingdom_id, k.name AS kingdom_name, p.park_id, p.name AS park_name"
                . ' FROM ' . DB_PREFIX . 'park p'
                . ' JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id'
                . ' JOIN ' . DB_PREFIX . 'officer o ON o.park_id = p.park_id AND o.mundane_id > 0'
                . $officer
                . ' WHERE p.kingdom_id IN (' . $this->bindList('k', $kingdomIds) . ") AND p.active = 'Active'"
                . ' ORDER BY (p.kingdom_id = :own) DESC, k.name, p.name, p.park_id, ' . self::ROLE_ORDER
                . ' LIMIT ' . (int)self::MAX_DIRECTORY
            );
        }
        $this->throwOnError($rs, 'officer_directory');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }

    /**
     * One page of the player-status reconciliation report, keyset-paginated on the player id. Replaces
     * Report::GetPlayerStatusReconciliation, whose ghettocache key drops the parameter names, so a park and a kingdom
     * with the same id share one cached answer for 120 s (P2-22), and which returns both lists unbounded.
     *
     * Categories (the legacy method's two lists, same rules):
     *   - `inactive_with_attendance`: inactive players with at least one sign-in in the last 6 months; carries the
     *     latest of those sign-ins and how many distinct days they cover.
     *   - `active_without_attendance`: active players with no sign-in in the last 24 months who joined their park
     *     more than 24 months ago (or have no join date); carries the latest sign-in ever and the join date.
     * Both skip Legends, suspended players and players without a persona.
     *
     * Scope: a park (home park) or a kingdom (home kingdom and, when it counts them in its statistics, its
     * principalities).
     *
     * @param 'kingdom'|'park' $scope_type
     * @param 'inactive_with_attendance'|'active_without_attendance' $category
     * @param array{id:int}|null $after
     * @return array{items: list<array<string,mixed>>, next: array{id:int}|null}
     */
    public function status_reconciliation_page(string $scope_type, int $scope_id, string $category, int $limit, ?array $after): array
    {
        $limit = max(1, min(200, $limit));
        if (!in_array($scope_type, ['kingdom', 'park'], true) || !in_array($category, ['inactive_with_attendance', 'active_without_attendance'], true)) {
            throw new \InvalidArgumentException('status_reconciliation_page: bad scope_type or category');
        }
        if ($after !== null && !is_int($after['id'] ?? null)) {
            throw new \InvalidArgumentException('status_reconciliation_page: malformed position');
        }
        $kingdomIds = $scope_type === 'kingdom' ? $this->statsKingdomIds($scope_id) : [];

        $this->db->Clear();
        $where = ['m.is_legend = 0', 'm.suspended = 0', 'm.persona IS NOT NULL', "m.persona <> ''"];
        if ($scope_type === 'kingdom') {
            $where[] = 'm.kingdom_id IN (' . $this->bindList('k', $kingdomIds) . ')';
        } else {
            $this->db->pid = $scope_id;
            $where[] = 'm.park_id = :pid';
        }
        if ($category === 'inactive_with_attendance') {
            $where[] = 'm.active = 0';
            $where[] = 'EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'attendance ax WHERE ax.mundane_id = m.mundane_id AND ax.date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH))';
            $extra = '(SELECT MAX(a1.date) FROM ' . DB_PREFIX . 'attendance a1 WHERE a1.mundane_id = m.mundane_id AND a1.date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)) AS last_sign_in,'
                . ' (SELECT COUNT(DISTINCT a2.date) FROM ' . DB_PREFIX . 'attendance a2 WHERE a2.mundane_id = m.mundane_id AND a2.date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)) AS sign_in_count,'
                . ' NULL AS member_since';
        } else {
            $where[] = 'm.active = 1';
            $where[] = '(m.park_member_since IS NULL OR m.park_member_since < DATE_SUB(CURDATE(), INTERVAL 24 MONTH))';
            $where[] = 'NOT EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'attendance ax WHERE ax.mundane_id = m.mundane_id AND ax.date >= DATE_SUB(CURDATE(), INTERVAL 24 MONTH))';
            $extra = '(SELECT MAX(a1.date) FROM ' . DB_PREFIX . 'attendance a1 WHERE a1.mundane_id = m.mundane_id) AS last_sign_in,'
                . ' NULL AS sign_in_count, m.park_member_since AS member_since';
        }
        if ($after !== null) {
            $this->db->aid = (int)$after['id'];
            $where[] = 'm.mundane_id > :aid';
        }

        $rs = $this->db->DataSet(
            'SELECT m.mundane_id, m.persona, m.given_name, m.surname, m.park_id, p.name AS park_name, m.kingdom_id, k.name AS kingdom_name, '
            . $extra
            . ' FROM ' . DB_PREFIX . 'mundane m'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY m.mundane_id'
            . ' LIMIT ' . (int)($limit + 1)
        );
        $this->throwOnError($rs, 'status_reconciliation_page');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = ['id' => (int)$rows[$limit - 1]['mundane_id']];
        }
        return ['items' => $rows, 'next' => $next];
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * Offices held by each of $ids in the roster's own org.
     *
     * @param list<int> $ids
     * @param list<int> $kingdomIds
     * @return array<int,list<string>> player id => domain office names, website order
     */
    private function officeRoles(array $ids, string $scope_type, int $scope_id, array $kingdomIds): array
    {
        if ($ids === []) {
            return [];
        }
        $this->db->Clear();
        $marks = $this->bindList('m', $ids);
        if ($scope_type === 'kingdom') {
            $org = 'o.park_id = 0 AND o.kingdom_id IN (' . $this->bindList('k', $kingdomIds) . ')';
        } else {
            $this->db->pid = $scope_id;
            $org = 'o.park_id = :pid';
        }
        $rs = $this->db->DataSet(
            'SELECT o.mundane_id, o.role FROM ' . DB_PREFIX . 'officer o'
            . ' WHERE o.mundane_id IN (' . $marks . ') AND ' . $org
            . ' ORDER BY o.mundane_id, ' . self::ROLE_ORDER
        );
        $this->throwOnError($rs, 'officeRoles');
        $out = [];
        while ($rs && $rs->Next()) {
            $row = $rs->CurrentFieldSet();
            $role = (string)$row['role'];
            $pid = (int)$row['mundane_id'];
            if (!in_array($role, $out[$pid] ?? [], true)) {
                $out[$pid][] = $role;
            }
        }
        return $out;
    }

    /** @return list<int> the kingdom and, when it counts them in its statistics, its principalities */
    private function statsKingdomIds(int $kingdom_id): array
    {
        $ids = array_values(array_unique(array_map('intval', (array)Ork3::$Lib->kingdom->GetStatsKingdomIds($kingdom_id))));
        return $ids === [] ? [$kingdom_id] : $ids;
    }

    /**
     * Binds each integer as :<prefix><n> on the current statement and returns the placeholder list.
     *
     * @param list<int> $values
     */
    private function bindList(string $prefix, array $values): string
    {
        $marks = [];
        foreach (array_values($values) as $n => $v) {
            $this->db->{$prefix . (int)$n} = (int)$v;
            $marks[] = ':' . $prefix . (int)$n;
        }
        return $marks === [] ? 'NULL' : implode(',', $marks);
    }

    private function throwOnError($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataRosters::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
