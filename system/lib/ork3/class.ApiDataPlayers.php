<?php

/**
 * Player queries for API v2 (orkservice/Api/src/V2/Resources/PlayersResource.php). New SQL for the Players family
 * lives here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an
 * underscore in their name, the constructor does no I/O.
 */
class ApiDataPlayers extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * One page of a player's attendance, newest first, keyset-paginated on (date DESC, attendance_id DESC).
     *
     * A keyset (not OFFSET) page is stable when rows are inserted between two page requests: the next page starts
     * strictly after the last row the client saw, so no row is repeated or skipped. Served by the index
     * idx_sor_mundane_date (mundane_id, date), which InnoDB extends with the primary key.
     *
     * Park and kingdom fall back to the event's own park and kingdom for an event sign-in that carries none
     * (the same rule as Player::AttendanceForPlayer, which the website's attendance tab uses).
     *
     * @param array{date:string,id:int}|null $after position of the last row of the previous page (from the cursor)
     * @return array{rows: list<array<string,mixed>>, next: array{date:string,id:int}|null} at most $limit rows;
     *         `next` is the position to continue from, null on the last page
     */
    public function attendance_page(int $player_id, int $limit, ?array $after): array
    {
        $limit = max(1, min(200, $limit)); // defensive; the API validates `limit` against the shared Limit parameter (1..200)
        if ($after !== null && (!isset($after['date'], $after['id']) || preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$after['date']) !== 1)) {
            throw new \InvalidArgumentException('attendance_page: malformed position');
        }

        $this->db->Clear();
        $this->db->pid = $player_id;
        if ($after !== null) {
            $this->db->d1 = (string)$after['date'];
            $this->db->d2 = (string)$after['date'];
            $this->db->aid = (int)$after['id'];
        }
        $rs = $this->db->DataSet(
            'SELECT a.attendance_id, a.date, a.class_id, a.credits, a.flavor, a.note, a.online, a.by_whom_id, a.entry_method,'
            . ' a.event_id, a.event_calendardetail_id,'
            . ' COALESCE(NULLIF(a.park_id, 0), e.park_id, 0) AS park_id, COALESCE(p.name, ep.name) AS park_name,'
            . ' COALESCE(NULLIF(a.kingdom_id, 0), e.kingdom_id, 0) AS kingdom_id, COALESCE(k.name, ek.name) AS kingdom_name,'
            . ' e.name AS event_name, c.name AS class_name, bw.persona AS entered_by'
            . ' FROM ' . DB_PREFIX . 'attendance a'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = a.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = a.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'class c ON c.class_id = a.class_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = a.event_id AND a.event_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'park ep ON ep.park_id = e.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom ek ON ek.kingdom_id = e.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane bw ON bw.mundane_id = a.by_whom_id AND a.by_whom_id > 0'
            . ' WHERE a.mundane_id = :pid'
            . ($after !== null ? ' AND (a.date < :d1 OR (a.date = :d2 AND a.attendance_id < :aid))' : '')
            . ' ORDER BY a.date DESC, a.attendance_id DESC'
            . ' LIMIT ' . (int)($limit + 1)
        );
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataPlayers::attendance_page failed: SQLSTATE ' . $err[1]);
        }

        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $last = $rows[$limit - 1];
            $next = ['date' => (string)$last['date'], 'id' => (int)$last['attendance_id']];
        }
        return ['rows' => $rows, 'next' => $next];
    }
}
