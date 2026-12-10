<?php

/**
 * Bound-parameter queries for the attendance report routes of API v2 (orkservice/Api/src/V2/Resources/ReportsAttendance*.php).
 * R-12 owns this class (P2-20); R-13 owns class.ApiDataReports.php.
 *
 * Each method replaces a legacy Report method that cannot be called as it is:
 *  - event_attendance replaces Report::EventAttendanceReport, which lists draft events (P2-28);
 *  - draft_event_ids lets a route drop the rows of draft events from a report whose domain method has no such filter.
 *
 * Every id is bound; no caller text reaches the SQL string. No auth logic lives here. Public methods have an underscore
 * in their name (the JSON service exposes every other public method).
 */
class ApiDataReportsAttendance extends Ork3
{
    /** Most rows event_attendance returns (the legacy report's own limit). */
    public const EVENT_ROWS = 1000;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * The occurrences of the PUBLISHED events of a kingdom (when $kingdom_id > 0) or of a park, newest first, with
     * the sign-ins and RSVPs each has. At most EVENT_ROWS rows.
     *
     * @return list<array<string,mixed>> event_id, event_name, has_heraldry, park_id, park_name, park_abbr,
     *         event_calendardetail_id, event_start, event_end, price, city, province, attendance_count, rsvp_count
     */
    public function event_attendance(int $kingdom_id, int $park_id): array
    {
        $p = [];
        $by_kingdom = $kingdom_id > 0;
        $p['scope_id'] = $by_kingdom ? $kingdom_id : $park_id;
        $sql = 'SELECT e.event_id, e.name AS event_name, e.has_heraldry, p.park_id, p.name AS park_name, p.abbreviation AS park_abbr,'
            . ' cd.event_calendardetail_id, cd.event_start, cd.event_end, cd.price, cd.city, cd.province,'
            . ' (SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance a WHERE a.event_calendardetail_id = cd.event_calendardetail_id) AS attendance_count,'
            . ' (SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_rsvp r WHERE r.event_calendardetail_id = cd.event_calendardetail_id) AS rsvp_count'
            . ' FROM ' . DB_PREFIX . 'event e'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = e.park_id'
            . ' JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_id = e.event_id'
            . ' WHERE ' . \ApiDataEvents::PUBLISHED . ($by_kingdom ? ' AND e.kingdom_id = :scope_id' : ' AND e.park_id = :scope_id')
            . ' ORDER BY cd.event_start DESC, cd.event_calendardetail_id DESC LIMIT ' . (int)self::EVENT_ROWS;
        return $this->rows($sql, 'event_attendance', $p);
    }

    /**
     * Which of the given event ids are not published (drafts). An unknown id is not listed.
     *
     * @param list<int> $event_ids
     * @return list<int>
     */
    public function draft_event_ids(array $event_ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $event_ids), static fn (int $v): bool => $v > 0)));
        if ($ids === []) {
            return [];
        }
        $p = [];
        $marks = [];
        foreach ($ids as $i => $id) {
            $p['i' . $i] = $id;
            $marks[] = ':i' . (int)$i;
        }
        $sql = 'SELECT e.event_id FROM ' . DB_PREFIX . 'event e WHERE e.event_id IN (' . implode(',', $marks) . ') AND NOT (' . \ApiDataEvents::PUBLISHED . ')';
        return array_map(static fn (array $r): int => (int)$r['event_id'], $this->rows($sql, 'draft_event_ids', $p));
    }

    /**
     * @param array<string,mixed> $params named binds
     * @return list<array<string,mixed>>
     */
    private function rows(string $sql, string $what, array $params): array
    {
        $this->db->Clear();
        foreach ($params as $name => $value) {
            $this->db->{(string)$name} = $value;
        }
        $rs = $this->db->DataSet($sql);
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataReportsAttendance::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }
}
