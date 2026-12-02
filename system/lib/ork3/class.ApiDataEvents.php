<?php

/**
 * Event queries for API v2 (orkservice/Api/src/V2/Resources/Events*Resource.php). New SQL for the Events family
 * lives here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an
 * underscore in their name, the constructor does no I/O, and there is no authorization logic.
 *
 * Drafts (P2-28): every LIST query here applies the one list predicate PUBLISHED below and nothing else (no
 * "manageable ids" parameter). Callers that need a viewer-dependent draft decision use
 * Ork\Api\V2\Support\EventVisibility, which asks the domain predicate (EventPlanning::IsDraftBlockedForViewer).
 */
class ApiDataEvents extends Ork3
{
    /**
     * The one list predicate for published events (P2-28b), for any query that aliases ork_event as `e`.
     * `status` is NOT NULL DEFAULT 'published' today; COALESCE keeps a NULL (pre-migration rows) published.
     * Other ApiData classes may concatenate this constant into their SQL (gate 5 accepts class constants).
     */
    public const PUBLISHED = "COALESCE(e.status, 'published') = 'published'";

    /** Columns every event list row carries (EventSummary plus what the handlers need). */
    private const SUMMARY_COLUMNS = 'e.event_id, e.name, e.kingdom_id, k.name AS kingdom_name, e.park_id, p.name AS park_name,'
        . ' e.unit_id, u.name AS unit_name, e.mundane_id, e.status, e.has_heraldry';

    private const SUMMARY_JOINS = ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = e.kingdom_id AND e.kingdom_id > 0'
        . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = e.park_id AND e.park_id > 0'
        . ' LEFT JOIN ' . DB_PREFIX . 'unit u ON u.unit_id = e.unit_id AND e.unit_id > 0';

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * One page of PUBLISHED events, newest first (event_id DESC), keyset-paginated.
     *
     * Filters (all optional, combined with AND): `q` (name contains, LIKE with the wildcards escaped), `kingdom_id`,
     * `park_id`, `unit_id`, and a window `from`/`to` (Y-m-d, inclusive) matching events that have at least one
     * occurrence starting in it. Served by the primary key (and the kingdom_id / park_id / unit_id indexes, which
     * InnoDB extends with the primary key); the window is an EXISTS over idx_eventcd_event_start (event_id, event_start).
     *
     * @param array{q?:?string,kingdom_id?:?int,park_id?:?int,unit_id?:?int,from?:?string,to?:?string} $filters
     * @param array{id:int}|null $after position of the last row of the previous page
     * @return array{items: list<array<string,mixed>>, next: array{id:int}|null}
     */
    public function event_page(array $filters, int $limit, ?array $after): array
    {
        $limit = max(1, min(200, $limit));
        if ($after !== null && !is_int($after['id'] ?? null)) {
            throw new \InvalidArgumentException('event_page: malformed position');
        }
        foreach (['from', 'to'] as $d) {
            if (isset($filters[$d]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters[$d]) !== 1) {
                throw new \InvalidArgumentException("event_page: malformed $d");
            }
        }

        $this->db->Clear();
        $where = [self::PUBLISHED];
        if (isset($filters['q']) && $filters['q'] !== '') {
            $this->db->q = '%' . self::likeEscape((string)$filters['q']) . '%';
            $where[] = 'e.name LIKE :q';
        }
        if (!empty($filters['kingdom_id'])) {
            $this->db->kid = (int)$filters['kingdom_id'];
            $where[] = 'e.kingdom_id = :kid';
        }
        if (!empty($filters['park_id'])) {
            $this->db->pid = (int)$filters['park_id'];
            $where[] = 'e.park_id = :pid';
        }
        if (!empty($filters['unit_id'])) {
            $this->db->uid = (int)$filters['unit_id'];
            $where[] = 'e.unit_id = :uid';
        }
        if (isset($filters['from']) || isset($filters['to'])) {
            $window = [];
            if (isset($filters['from'])) {
                $this->db->wfrom = $filters['from'] . ' 00:00:00';
                $window[] = 'cd.event_start >= :wfrom';
            }
            if (isset($filters['to'])) {
                $this->db->wto = $filters['to'] . ' 23:59:59';
                $window[] = 'cd.event_start <= :wto';
            }
            $where[] = 'EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'event_calendardetail cd WHERE cd.event_id = e.event_id AND '
                . implode(' AND ', $window) . ')';
        }
        if ($after !== null) {
            $this->db->aid = (int)$after['id'];
            $where[] = 'e.event_id < :aid';
        }
        $rs = $this->db->DataSet(
            'SELECT ' . self::SUMMARY_COLUMNS . ' FROM ' . DB_PREFIX . 'event e' . self::SUMMARY_JOINS
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY e.event_id DESC LIMIT ' . (int)($limit + 1)
        );
        $rows = $this->rows($rs, 'event_page');

        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = ['id' => (int)$rows[$limit - 1]['event_id']];
        }
        return ['items' => $rows, 'next' => $next];
    }

    /**
     * Events by id, ANY status (the caller decides visibility through EventVisibility), keyed by event id.
     * Unknown ids are absent. At most 200 ids.
     *
     * @param list<int> $event_ids
     * @return array<int,array<string,mixed>>
     */
    public function event_rows(array $event_ids): array
    {
        $ids = [];
        foreach (array_unique(array_map('intval', $event_ids)) as $id) {
            if ($id > 0) {
                $ids[] = (int)$id;
            }
        }
        if ($ids === [] || count($ids) > 200) {
            return [];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ' . self::SUMMARY_COLUMNS . ' FROM ' . DB_PREFIX . 'event e' . self::SUMMARY_JOINS
            . ' WHERE e.event_id IN (' . implode(',', $ids) . ')'
        );
        $out = [];
        foreach ($this->rows($rs, 'event_rows') as $r) {
            $out[(int)$r['event_id']] = $r;
        }
        return $out;
    }

    /**
     * Up to $batch of a kingdom's events as templates (the tournament and copy pickers), by name then id, ANY status,
     * starting strictly after the event $after_id in that order: the handler drops the drafts the viewer may not see row
     * by row (P2-28c) and keeps reading batches until a page is full. The position is only an event id; its sort key
     * (name, event_id) is re-read here, so a cursor never has to carry a name. An anchor that no longer exists ends the
     * listing. Replaces Event::GetEventTemplatesForKingdom, which returns every event of the kingdom in one list (8,145
     * rows for the largest kingdom in the production copy, P2-33). Served by the kingdom_id index plus a filesort.
     *
     * @return list<array<string,mixed>>
     */
    public function template_rows(int $kingdom_id, int $batch, ?int $after_id): array
    {
        $batch = max(1, min(500, $batch));
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        if ($after_id !== null) {
            $this->db->a1 = $after_id;
            $this->db->a2 = $after_id;
            $this->db->a3 = $after_id;
        }
        $rs = $this->db->DataSet(
            'SELECT ' . self::SUMMARY_COLUMNS . ' FROM ' . DB_PREFIX . 'event e' . self::SUMMARY_JOINS
            . ' WHERE e.kingdom_id = :kid'
            . ($after_id !== null
                ? ' AND (e.name > (SELECT x1.name FROM ' . DB_PREFIX . 'event x1 WHERE x1.event_id = :a1)'
                . ' OR (e.name = (SELECT x2.name FROM ' . DB_PREFIX . 'event x2 WHERE x2.event_id = :a2) AND e.event_id > :a3))'
                : '')
            . ' ORDER BY e.name ASC, e.event_id ASC LIMIT ' . (int)$batch
        );
        return $this->rows($rs, 'template_rows');
    }

    /**
     * A player's own staff flags on an event: on one occurrence when $occurrence_id > 0, otherwise OR-ed over every
     * occurrence of the event. Input for EventPlanning::IsDraftBlockedForViewer's `StaffCaps` (the same four flags
     * GetOccurrencePageData reads for the website); this method decides nothing.
     *
     * @return array{CanManage:bool,CanAttendance:bool,CanSchedule:bool,CanFeast:bool}
     */
    public function staff_caps(int $event_id, int $occurrence_id, int $player_id): array
    {
        $caps = ['CanManage' => false, 'CanAttendance' => false, 'CanSchedule' => false, 'CanFeast' => false];
        if ($event_id <= 0 || $player_id <= 0) {
            return $caps;
        }
        $this->db->Clear();
        $this->db->eid = $event_id;
        $this->db->mid = $player_id;
        if ($occurrence_id > 0) {
            $this->db->oid = $occurrence_id;
        }
        $rs = $this->db->DataSet(
            'SELECT MAX(s.can_manage) AS m, MAX(s.can_attendance) AS a, MAX(s.can_schedule) AS s, MAX(s.can_feast) AS f'
            . ' FROM ' . DB_PREFIX . 'event_staff s'
            . ' JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_calendardetail_id = s.event_calendardetail_id'
            . ' WHERE cd.event_id = :eid AND s.mundane_id = :mid'
            . ($occurrence_id > 0 ? ' AND s.event_calendardetail_id = :oid' : '')
        );
        $rows = $this->rows($rs, 'staff_caps');
        $r = $rows[0] ?? [];
        return [
            'CanManage' => (int)($r['m'] ?? 0) === 1,
            'CanAttendance' => (int)($r['a'] ?? 0) === 1,
            'CanSchedule' => (int)($r['s'] ?? 0) === 1,
            'CanFeast' => (int)($r['f'] ?? 0) === 1,
        ];
    }

    /**
     * The event of each occurrence id, ANY status, keyed by occurrence id (unknown ids are absent). At most 200 ids.
     * Served by the primary keys.
     *
     * @param list<int> $occurrence_ids
     * @return array<int,array{event_id:int,status:string}>
     */
    public function occurrence_events(array $occurrence_ids): array
    {
        $ids = [];
        foreach (array_unique(array_map('intval', $occurrence_ids)) as $id) {
            if ($id > 0) {
                $ids[] = (int)$id;
            }
        }
        if ($ids === [] || count($ids) > 200) {
            return [];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT cd.event_calendardetail_id, cd.event_id, e.status FROM ' . DB_PREFIX . 'event_calendardetail cd'
            . ' JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id'
            . ' WHERE cd.event_calendardetail_id IN (' . implode(',', $ids) . ')'
        );
        $out = [];
        foreach ($this->rows($rs, 'occurrence_events') as $r) {
            $out[(int)$r['event_calendardetail_id']] = ['event_id' => (int)$r['event_id'], 'status' => (string)$r['status']];
        }
        return $out;
    }

    /**
     * Past PUBLISHED events of a park (when $park_id > 0) or of a kingdom's own kingdom-level events (no park) that a
     * new event can be copied from: the 25 whose latest past occurrence is newest, optionally narrowed by a name
     * fragment. The bound replacement for EventPlanning::ListCopySourceEvents, which hand-escapes `Query` into its SQL
     * (P2-30); same scope rule, same ordering, same cap.
     *
     * @return list<array{event_id:int,name:string,last_start:string,last_end:string,occ_count:int}>
     */
    public function copy_sources(int $kingdom_id, int $park_id, ?string $q): array
    {
        $this->db->Clear();
        if ($park_id > 0) {
            $this->db->pid = $park_id;
            $scope = 'e.park_id = :pid';
        } else {
            $this->db->kid = $kingdom_id;
            $scope = 'e.kingdom_id = :kid AND (e.park_id IS NULL OR e.park_id = 0)';
        }
        $name = '';
        if ($q !== null && trim($q) !== '') {
            $this->db->q = '%' . self::likeEscape(trim($q)) . '%';
            $name = ' AND e.name LIKE :q';
        }
        $rs = $this->db->DataSet(
            'SELECT e.event_id, e.name, MAX(cd.event_start) AS last_start, MAX(cd.event_end) AS last_end,'
            . ' COUNT(cd.event_calendardetail_id) AS occ_count'
            . ' FROM ' . DB_PREFIX . 'event e'
            . ' JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_id = e.event_id AND cd.event_start < NOW()'
            . ' WHERE ' . $scope . ' AND ' . self::PUBLISHED . $name
            . ' GROUP BY e.event_id, e.name'
            . ' ORDER BY last_start DESC, e.event_id DESC LIMIT 25'
        );
        return $this->rows($rs, 'copy_sources');
    }

    /** How many occurrences (dated rows) an event has, of any date. Served by idx_eventcd_event_start. */
    public function occurrence_count(int $event_id): int
    {
        $this->db->Clear();
        $this->db->eid = $event_id;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = :eid');
        $rows = $this->rows($rs, 'occurrence_count');

        return (int)($rows[0]['n'] ?? 0);
    }

    /** `\`, `%` and `_` are literal in a LIKE pattern built from caller text (the value itself is bound). */
    private static function likeEscape(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }

    /** Rows of a result set; a failed query (db->query never returns false) is an exception, never "no rows". */
    private function rows($rs, string $what): array
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataEvents::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }
}
