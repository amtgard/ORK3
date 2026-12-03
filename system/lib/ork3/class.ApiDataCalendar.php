<?php

/**
 * Calendar queries for API v2 (orkservice/Api/src/V2/Resources/CalendarResource.php and CalendarIcsResource.php).
 * New SQL for the Calendar family lives here, never in the API layer: bound parameters or (int) casts only
 * (gate 5), public methods have an underscore in their name, the constructor does no I/O.
 *
 * Draft rule (P2-28): every list here uses the one predicate COALESCE(e.status,'published') = 'published',
 * with no "manageable ids" parameter.
 */
class ApiDataCalendar extends Ork3
{
    /** Most entries one range answer holds; a window holding more is reported as truncated. */
    public const RANGE_CAP = 2000;

    /** Most events one ICS feed holds. */
    public const ICS_CAP = 2000;

    public function __construct()
    {
        parent::__construct();
    }

    /** The kingdom's name, or null when there is no such kingdom. */
    public function kingdom_name(int $kingdom_id): ?string
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $rs = $this->db->DataSet('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :kid');
        $this->assertOk($rs, 'kingdom_name');
        return ($rs && $rs->Next()) ? (string)$rs->name : null;
    }

    /**
     * The kingdom and, when it counts its principalities in its statistics, its principalities: the same family
     * the website calendar uses.
     *
     * @return list<int>
     */
    public function family_ids(int $kingdom_id): array
    {
        $ids = array_map('intval', Ork3::$Lib->kingdom->GetStatsKingdomIds($kingdom_id));
        return $ids === [] ? [$kingdom_id] : $ids;
    }

    /**
     * Published event occurrences and publicly visible calendar items that start in [$from, $to), merged and
     * ordered by start. Calendar items flagged officer-only or locals-only are never returned here: this result is
     * shared by every caller. $from and $to are 'Y-m-d' dates ($to exclusive).
     *
     * @return array{entries: list<array<string,mixed>>, truncated: bool}
     */
    public function range_entries(string $from, string $to, ?int $kingdom_id, ?int $park_id): array
    {
        foreach ([$from, $to] as $d) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1) {
                throw new \InvalidArgumentException('range_entries: malformed date');
            }
        }
        $cap = self::RANGE_CAP;
        // No kingdom filter: one pass with kingdom id 0 and the "all" switch on. Otherwise one pass per family member.
        $kids = $kingdom_id === null ? [0] : $this->family_ids($kingdom_id);
        $allKingdoms = $kingdom_id === null ? 1 : 0;
        $allParks = $park_id === null ? 1 : 0;
        $entries = [];
        foreach ($kids as $kid) {
            $this->db->Clear();
            $this->db->f = $from;
            $this->db->t = $to;
            $this->db->allk = $allKingdoms;
            $this->db->kid = (int)$kid;
            $this->db->allp = $allParks;
            $this->db->pid = (int)($park_id ?? 0);
            $rs = $this->db->DataSet(
                'SELECT e.event_id, e.name, e.kingdom_id, e.park_id, cd.event_calendardetail_id, cd.event_start, cd.event_end'
                . ' FROM ' . DB_PREFIX . 'event e'
                . ' JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_id = e.event_id'
                . ' WHERE ' . \ApiDataEvents::PUBLISHED
                . ' AND cd.event_start >= :f AND cd.event_start < :t'
                . ' AND (:allk = 1 OR e.kingdom_id = :kid) AND (:allp = 1 OR e.park_id = :pid)'
                . ' ORDER BY cd.event_start, cd.event_calendardetail_id'
                . ' LIMIT ' . (int)($cap + 1)
            );
            $this->assertOk($rs, 'range_entries events');
            while ($rs && $rs->Next()) {
                $entries[] = [
                    'kind' => 'event',
                    'event_id' => (int)$rs->event_id,
                    'occurrence_id' => (int)$rs->event_calendardetail_id,
                    'calendar_item_id' => 0,
                    'title' => (string)$rs->name,
                    'start' => (string)$rs->event_start,
                    'end' => (string)$rs->event_end,
                    'all_day' => false,
                    'kingdom_id' => (int)$rs->kingdom_id,
                    'park_id' => (int)$rs->park_id,
                    'color' => '',
                ];
            }

            $this->db->Clear();
            $this->db->f = $from;
            $this->db->t = $to;
            $this->db->allk = $allKingdoms;
            $this->db->kid = (int)$kid;
            $this->db->allp = $allParks;
            $this->db->pid = (int)($park_id ?? 0);
            $rs = $this->db->DataSet(
                'SELECT ci.calendar_item_id, ci.name, ci.all_day, ci.event_start, ci.event_end, ci.kingdom_id, ci.park_id, ci.color'
                . ' FROM ' . DB_PREFIX . 'calendar_item ci'
                . ' WHERE ci.is_officer_only = 0 AND ci.is_locals_only = 0'
                . ' AND ci.event_start < :t AND ci.event_end >= :f'
                . ' AND (:allk = 1 OR ci.kingdom_id = :kid) AND (:allp = 1 OR ci.park_id = :pid)'
                . ' ORDER BY ci.event_start, ci.calendar_item_id'
                . ' LIMIT ' . (int)($cap + 1)
            );
            $this->assertOk($rs, 'range_entries items');
            while ($rs && $rs->Next()) {
                $entries[] = [
                    'kind' => 'calendar_item',
                    'event_id' => 0,
                    'occurrence_id' => 0,
                    'calendar_item_id' => (int)$rs->calendar_item_id,
                    'title' => (string)$rs->name,
                    'start' => (string)$rs->event_start,
                    'end' => (string)$rs->event_end,
                    'all_day' => (int)$rs->all_day === 1,
                    'kingdom_id' => (int)$rs->kingdom_id,
                    'park_id' => (int)$rs->park_id,
                    'color' => (string)$rs->color,
                ];
            }
        }

        usort($entries, static fn (array $a, array $b): int => [$a['start'], $a['kind'], $a['occurrence_id'], $a['calendar_item_id']]
            <=> [$b['start'], $b['kind'], $b['occurrence_id'], $b['calendar_item_id']]);
        $truncated = count($entries) > $cap;
        return ['entries' => array_slice($entries, 0, $cap), 'truncated' => $truncated];
    }

    /**
     * What the kingdom feed's event entries lack: the occurrence's end, and its event's kingdom and park.
     *
     * @param list<int> $occurrence_ids
     * @return array<int,array{event_end:string,kingdom_id:int,park_id:int}> keyed by occurrence id
     */
    public function occurrence_details(array $occurrence_ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $occurrence_ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $list = implode(',', $ids); // integers only, by the intval mapping above
        $this->db->Clear();
        // sql-gate: ok - $list is a comma list of integers built by intval() three lines above
        $rs = $this->db->DataSet(
            'SELECT cd.event_calendardetail_id, cd.event_end, e.kingdom_id, e.park_id'
            . ' FROM ' . DB_PREFIX . 'event_calendardetail cd JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id'
            . ' WHERE cd.event_calendardetail_id IN (' . $list . ')'
        );
        $this->assertOk($rs, 'occurrence_details');
        $out = [];
        while ($rs && $rs->Next()) {
            $out[(int)$rs->event_calendardetail_id] = [
                'event_end' => (string)$rs->event_end,
                'kingdom_id' => (int)$rs->kingdom_id,
                'park_id' => (int)$rs->park_id,
            ];
        }
        return $out;
    }

    /**
     * Cheap fingerprint of the published ICS set: the newest modification and the row count, so that a deletion
     * (count falls) and an edit (modified rises) both change it. The window is the one published_events_for_ics uses.
     *
     * @return array{max_modified: string, count: int}
     */
    public function ics_fingerprint(int $kingdom_id): array
    {
        $count = 0;
        $max = '';
        foreach ($this->family_ids($kingdom_id) as $kid) {
            $this->db->Clear();
            $this->db->kid = (int)$kid;
            $rs = $this->db->DataSet(
                'SELECT COUNT(*) AS n, MAX(GREATEST(e.modified, cd.modified)) AS m'
                . ' FROM ' . DB_PREFIX . 'event e'
                . ' JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_id = e.event_id'
                . ' AND cd.event_start >= CURDATE() AND cd.event_start <= DATE_ADD(NOW(), INTERVAL 12 MONTH)'
                . ' WHERE ' . \ApiDataEvents::PUBLISHED . ' AND e.kingdom_id = :kid'
            );
            $this->assertOk($rs, 'ics_fingerprint');
            if ($rs && $rs->Next()) {
                $count += (int)$rs->n;
                $max = max($max, (string)$rs->m);
            }
        }
        return ['max_modified' => $max, 'count' => $count];
    }

    /**
     * Published event occurrences of the kingdom (and its counted principalities) starting from today and within
     * twelve months, soonest first: the window of the website's calendar subscription.
     *
     * @return list<array<string,mixed>>
     */
    public function published_events_for_ics(int $kingdom_id): array
    {
        $rows = [];
        foreach ($this->family_ids($kingdom_id) as $kid) {
            $this->db->Clear();
            $this->db->kid = (int)$kid;
            $rs = $this->db->DataSet(
                'SELECT e.event_id, e.name, p.name AS park_name, GREATEST(e.modified, cd.modified) AS modified,'
                . ' cd.event_calendardetail_id, cd.event_start, cd.event_end, cd.description, cd.url,'
                . ' cd.address, cd.city, cd.province, cd.postal_code, cd.country'
                . ' FROM ' . DB_PREFIX . 'event e'
                . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = e.park_id'
                . ' JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_id = e.event_id'
                . ' AND cd.event_start >= CURDATE() AND cd.event_start <= DATE_ADD(NOW(), INTERVAL 12 MONTH)'
                . ' WHERE ' . \ApiDataEvents::PUBLISHED . ' AND e.kingdom_id = :kid'
                . ' ORDER BY cd.event_start ASC, cd.event_calendardetail_id ASC LIMIT ' . (int)self::ICS_CAP
            );
            $this->assertOk($rs, 'published_events_for_ics');
            while ($rs && $rs->Next()) {
                $rows[] = $rs->CurrentFieldSet();
            }
        }
        usort($rows, static fn (array $a, array $b): int => [(string)$a['event_start'], (int)$a['event_calendardetail_id']]
            <=> [(string)$b['event_start'], (int)$b['event_calendardetail_id']]);
        return array_slice($rows, 0, self::ICS_CAP);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Writes (W-13). Each returns the standard FLAT status [Status, Error, Detail]: 0 success, -1 not found (the wrapper's
    // own check, because the domain answers "invalid parameter" for an unknown item), 4 invalid, 5 not authorised.
    // ---------------------------------------------------------------------------------------------------------

    /**
     * The stored item as the domain's update call takes it (name, description, all_day, event_start, event_end, is_officer_only,
     * is_locals_only, color), read through a bound query; null for an unknown item.
     *
     * @return array<string,mixed>|null
     */
    public function item_row(int $item_id): ?array
    {
        $this->db->Clear();
        $this->db->iid = $item_id;
        $rs = $this->db->DataSet(
            'SELECT name, description, all_day, event_start, event_end, is_officer_only, is_locals_only, color FROM '
            . DB_PREFIX . 'calendar_item WHERE calendar_item_id = :iid'
        );
        $this->assertOk($rs, 'item_row');
        return ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
    }

    /**
     * Creates an item through CalendarItem::CreateCalendarItem. $f holds `park_id` and `kingdom_id` (the wrapper's caller derived the
     * kingdom from the park, so the pair is consistent; a kingdom item has `park_id` 0), `name`, `description`, `all_day`, `start`,
     * `end`, `is_officer_only`, `is_locals_only` and `color`. The new id is in `Detail` on success.
     *
     * @param array<string,mixed> $f
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function create_item(string $token, array $f): array
    {
        $allDay = ($f['all_day'] ?? false) === true;
        $order = self::order_error($allDay, (string)$f['start'], (string)$f['end']);
        if ($order !== null) {
            return ['Status' => 4, 'Error' => $order, 'Detail' => null];
        }
        $r = (new CalendarItem())->CreateCalendarItem([
            'Token' => $token,
            'KingdomId' => (int)($f['kingdom_id'] ?? 0),
            'ParkId' => (int)($f['park_id'] ?? 0),
            'Name' => (string)$f['name'],
            'Description' => (string)($f['description'] ?? ''),
            'AllDay' => $allDay ? 1 : 0,
            'EventStart' => (string)$f['start'],
            'EventEnd' => (string)$f['end'],
            'IsOfficerOnly' => ($f['is_officer_only'] ?? false) === true ? 1 : 0,
            'IsLocalsOnly' => ($f['is_locals_only'] ?? false) === true ? 1 : 0,
            'Color' => (string)($f['color'] ?? ''),
        ]);
        return self::flat($r);
    }

    /**
     * PATCH over CalendarItem::UpdateCalendarItem (P3-11), which blanks every absent key: reads the row, overlays only the keys in
     * $changes (`name`, `description` (null clears it), `all_day`, `start`, `end`, `is_officer_only`, `is_locals_only`, `color`) and
     * calls the domain once with the actor's token. The item's park and kingdom never change. Unknown item: Status -1. An end before
     * the merged start is Status 4. Without If-Match the read-merge-write race is accepted.
     *
     * @param array<string,mixed> $changes
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function update_item(string $token, int $item_id, array $changes): array
    {
        $row = $this->item_row($item_id);
        if ($row === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $has = static fn (string $k): bool => array_key_exists($k, $changes);
        $allDay = $has('all_day') ? $changes['all_day'] === true : (int)$row['all_day'] === 1;
        $start = $has('start') ? (string)$changes['start'] : (string)$row['event_start'];
        $end = $has('end') ? (string)$changes['end'] : (string)$row['event_end'];
        $order = self::order_error($allDay, $start, $end);
        if ($order !== null) {
            return ['Status' => 4, 'Error' => $order, 'Detail' => null];
        }
        $r = (new CalendarItem())->UpdateCalendarItem([
            'Token' => $token,
            'CalendarItemId' => $item_id,
            'Name' => $has('name') ? (string)$changes['name'] : (string)$row['name'],
            'Description' => $has('description') ? (string)($changes['description'] ?? '') : (string)($row['description'] ?? ''),
            'AllDay' => $allDay ? 1 : 0,
            'EventStart' => $start,
            'EventEnd' => $end,
            'IsOfficerOnly' => $has('is_officer_only') ? ($changes['is_officer_only'] === true ? 1 : 0) : (int)$row['is_officer_only'],
            'IsLocalsOnly' => $has('is_locals_only') ? ($changes['is_locals_only'] === true ? 1 : 0) : (int)$row['is_locals_only'],
            'Color' => $has('color') ? (string)$changes['color'] : (string)$row['color'],
        ]);
        return self::flat($r);
    }

    /** CalendarItem::DeleteCalendarItem. Unknown item: Status -1 (the domain would say "invalid parameter"). */
    public function delete_item(string $token, int $item_id): array
    {
        if ($this->item_row($item_id) === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        return self::flat((new CalendarItem())->DeleteCalendarItem(['Token' => $token, 'CalendarItemId' => $item_id]));
    }

    /** The domain silently clamps an end before the start; the API refuses it. All-day items compare their dates only. */
    private static function order_error(bool $allDay, string $start, string $end): ?string
    {
        $norm = static function (string $v) use ($allDay): string {
            $v = str_replace('T', ' ', trim($v));
            if ($allDay) {
                return substr($v, 0, 10);
            }
            return strlen($v) === 16 ? $v . ':00' : substr($v, 0, 19);
        };
        return $norm($end) < $norm($start) ? 'The end is before the start.' : null;
    }

    /** @return array{Status:int,Error:string,Detail:mixed} */
    private static function flat($r): array
    {
        return [
            'Status' => (int)($r['Status'] ?? 1),
            'Error' => (string)($r['Error'] ?? ''),
            'Detail' => $r['Detail'] ?? null,
        ];
    }

    /** A DataSet call never returns false: a failed query is visible only in its SQLSTATE (and would read as "no rows"). */
    private function assertOk($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataCalendar::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
