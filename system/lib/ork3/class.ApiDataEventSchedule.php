<?php

/**
 * Event schedule and staff writes for API v2 (orkservice/Api/src/V2/Resources/EventSchedule*WriteResource.php, Phase 3 W-11).
 * New SQL for the schedule and staff writes lives here, never in the API layer: bound parameters or (int) casts only
 * (gate 5), public methods have an underscore in their name, the constructor does no I/O, and there is no authorization
 * logic: the route policy (`event.cap`) and the domain (EventPlanning) decide who may write.
 *
 * Every public method answers the FLAT standard status shape (`Status` int, `Error`, `Detail`, plus its payload): 0 ok,
 * -1 not found, 4 invalid, 5 not authorized, 1 failed. The event-planning domain answers FLAT on error and NESTED on
 * success (`AddEventSchedule`, `UpdateEventSchedule`, `AddEventStaff`) or NESTED both ways (`ApplyScheduleOps`,
 * `CopyScheduleInto`, `ListScheduleCopySources`): `flat_standard()` makes them one shape.
 */
class ApiDataEventSchedule extends Ork3
{
    /** Request field => [domain key, nullable text]. The text and meal columns of a schedule item. */
    private const TEXT_FIELDS = [
        'title' => 'Title', 'location' => 'Location', 'description' => 'Description', 'category' => 'Category',
        'secondary_category' => 'SecondaryCategory', 'menu' => 'Menu', 'dietary' => 'Dietary', 'allergens' => 'Allergens',
    ];

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * One schedule item of the occurrence with the columns an update merge needs, and its version (`modified`, to the second,
     * the item's etag); null when the id is unknown or on another occurrence. Served by the primary key.
     *
     * @return array<string,mixed>|null
     */
    public function item_row(int $occurrence_id, int $item_id): ?array
    {
        $this->db->Clear();
        $this->db->oid = $occurrence_id;
        $this->db->iid = $item_id;
        $rs = $this->db->DataSet(
            'SELECT event_schedule_id, title, start_time, end_time, location, description, category, secondary_category, menu, cost,'
            . ' dietary, allergens, DATE_FORMAT(modified, \'%Y-%m-%d %H:%i:%s\') AS modified'
            . ' FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id = :iid AND event_calendardetail_id = :oid'
        );
        $rows = $this->rows($rs, 'item_row');

        return $rows[0] ?? null;
    }

    /**
     * EventPlanning::AddEventSchedule: a new item, answered with the item as saved (`Schedule`, the ScheduleList row shape).
     * Keys sent (P3-12): Token, EventId, EventCalendarDetailId, Title, StartTime, EndTime, Location, Description, Category,
     * SecondaryCategory, Menu, Cost, Dietary, Allergens, Leads (only when `leads` is given). The meal keys are sent always and the
     * domain writes them only for a caller who may edit feast items (everyone else's are dropped, silently).
     *
     * @param array<string,mixed> $item the validated body, `start` and `end` already as 'Y-m-d H:i:s'
     */
    public function add_item(string $token, int $event_id, int $occurrence_id, array $item): array
    {
        $req = ['Token' => $token, 'EventId' => $event_id, 'EventCalendarDetailId' => $occurrence_id]
            + $this->item_keys($item + ['category' => 'Other']);

        return self::flat_standard((new EventPlanning())->AddEventSchedule($req));
    }

    /**
     * EventPlanning::UpdateEventSchedule over the stored item (P3-11): the stored row overlaid with the keys of $changes, written
     * with `Seen` = the version the caller holds, which the domain compares again under its row lock. A change made meanwhile
     * answers Status 4 with `Stale` => true (the caller maps it to 412), after a re-read proved the version moved.
     * Keys sent: Token, EventId, EventCalendarDetailId, ScheduleId, Seen, Title, StartTime, EndTime, Location, Description,
     * Category, SecondaryCategory, Menu, Cost, Dietary, Allergens, Leads (only when `leads` is in $changes).
     *
     * @param array<string,mixed> $changes the validated PATCH body, `start` and `end` already as 'Y-m-d H:i:s'
     */
    public function update_item(string $token, int $event_id, int $occurrence_id, int $item_id, array $changes, string $seen): array
    {
        $cur = $this->item_row($occurrence_id, $item_id);
        if ($cur === null) {
            return ['Status' => -1, 'Error' => '', 'Detail' => null];
        }
        $merged = [
            'title' => $cur['title'], 'start' => $cur['start_time'], 'end' => $cur['end_time'], 'location' => $cur['location'],
            'description' => $cur['description'], 'category' => $cur['category'], 'secondary_category' => $cur['secondary_category'],
            'menu' => $cur['menu'], 'cost' => $cur['cost'], 'dietary' => $cur['dietary'], 'allergens' => $cur['allergens'],
        ];
        foreach (array_keys($merged) as $field) {
            if (array_key_exists($field, $changes)) {
                $merged[$field] = $changes[$field];
            }
        }
        if (array_key_exists('leads', $changes)) {
            $merged['leads'] = $changes['leads'];
        }
        $req = ['Token' => $token, 'EventId' => $event_id, 'EventCalendarDetailId' => $occurrence_id, 'ScheduleId' => $item_id, 'Seen' => $seen]
            + $this->item_keys($merged);
        $r = self::flat_standard((new EventPlanning())->UpdateEventSchedule($req));
        if ($r['Status'] === 4) {
            $now = $this->item_row($occurrence_id, $item_id);
            if ($now !== null && (string)$now['modified'] !== $seen) {
                $r['Stale'] = true;
            }
        }

        return $r;
    }

    /**
     * EventPlanning::RemoveEventSchedule. Keys sent: Token, EventId, EventCalendarDetailId, ScheduleId. The domain takes no version, so
     * the resource has compared the item's version just before this call (P3-16); the race left is that one call wide.
     */
    public function remove_item(string $token, int $event_id, int $occurrence_id, int $item_id): array
    {
        return self::flat_standard((new EventPlanning())->RemoveEventSchedule([
            'Token' => $token, 'EventId' => $event_id, 'EventCalendarDetailId' => $occurrence_id, 'ScheduleId' => $item_id,
        ]));
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * The domain keys of one item, built key by key from the API properties (never forwarded). A property that is absent or null
     * is the empty string (the form's rule: the item is written whole); `leads` becomes `Leads` only when present.
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    private function item_keys(array $in): array
    {
        $out = ['StartTime' => (string)($in['start'] ?? ''), 'EndTime' => (string)($in['end'] ?? '')];
        foreach (self::TEXT_FIELDS as $field => $key) {
            $out[$key] = (string)($in[$field] ?? '');
        }
        $out['Cost'] = isset($in['cost']) && is_numeric($in['cost']) ? (string)$in['cost'] : '';
        if (array_key_exists('leads', $in)) {
            $out['Leads'] = array_map(
                static fn (array $l): array => ['MundaneId' => (int)$l['player_id'], 'Auto' => !empty($l['auto'])],
                array_values((array)$in['leads'])
            );
        }

        return $out;
    }

    /**
     * A domain answer as the flat standard shape: a nested one (`Status => ['Status' => int, ...]`, a success of this family or any
     * ApplyScheduleOps answer) has its status moved up and the rest of its payload kept; a flat one is kept as it is.
     *
     * @return array<string,mixed> with `Status` an int
     */
    public static function flat_standard($r): array
    {
        if (!is_array($r) || !isset($r['Status'])) {
            return ['Status' => 1, 'Error' => '', 'Detail' => null];
        }
        if (is_array($r['Status'])) {
            $s = $r['Status'];
            unset($r['Status']);

            return ['Status' => self::int_status($s['Status'] ?? 1), 'Error' => (string)($s['Error'] ?? ''), 'Detail' => $s['Detail'] ?? null] + $r;
        }

        return ['Status' => self::int_status($r['Status']), 'Error' => (string)($r['Error'] ?? ''), 'Detail' => $r['Detail'] ?? null] + $r;
    }

    private static function int_status($s): int
    {
        return is_numeric($s) ? (int)$s : 1;
    }

    /** Rows of a result set; a failed query (db->query never returns false) is an exception, never "no rows". */
    private function rows($rs, string $what): array
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataEventSchedule::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }

        return $rows;
    }
}
