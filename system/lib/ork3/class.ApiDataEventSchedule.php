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

    /**
     * EventPlanning::ApplyScheduleOps over the validated API changes (all or none, in one transaction). Keys sent (P3-12): Token, EventId,
     * EventCalendarDetailId, BatchToken, Ops: `add` {op, cid, item: the item keys of add_item}, `update` {op, cid, id, seen (only when the
     * change carries an `etag`), fields: only the keys the change sent}, `remove` {op, cid, id}. Answers the flat standard status with
     * `Results` (the domain's, including a stored replay) and, for a refused change, `FailedIndex`.
     *
     * @param list<array<string,mixed>> $ops each {op, client_ref, item | schedule_item_id [, changes, seen]}, times as 'Y-m-d H:i:s'
     */
    public function apply_ops(string $token, int $event_id, int $occurrence_id, array $ops, string $batch_token): array
    {
        // CL-P3B: the domain refuses (422) an update or remove of another occurrence's item but answers `gone` for an id that
        // does not exist, which told a caller which ids exist elsewhere. Such a change is taken out before the call and
        // answered `gone` in its place, exactly as a missing item; a refused change's index is mapped back to the request's.
        $foreign = $this->foreign_item_ids($occurrence_id, array_map(
            static fn (array $op): int => (int)($op['schedule_item_id'] ?? 0),
            array_values(array_filter($ops, static fn (array $op): bool => ($op['op'] ?? '') !== 'add'))
        ));
        $sent = [];
        $gone = [];
        foreach (array_values($ops) as $i => $op) {
            if (($op['op'] ?? '') !== 'add' && isset($foreign[(int)($op['schedule_item_id'] ?? 0)])) {
                $gone[$i] = ['op' => (string)$op['op'], 'cid' => (string)($op['client_ref'] ?? ''), 'id' => (int)$op['schedule_item_id'], 'schedule' => null, 'gone' => true];
            } else {
                $sent[] = $i;
            }
        }
        $r = $sent === []
            ? ['Status' => 0, 'Error' => '', 'Detail' => null, 'Results' => []]
            : $this->apply_domain_ops($token, $event_id, $occurrence_id, array_map(static fn (int $i): array => $ops[$i], $sent), $batch_token);
        if (isset($r['FailedIndex']) && (int)$r['FailedIndex'] >= 0) {
            $r['FailedIndex'] = $sent[(int)$r['FailedIndex']] ?? (int)$r['FailedIndex'];
        }
        if ($gone !== [] && (int)$r['Status'] === 0) {
            $domainResults = array_values((array)($r['Results'] ?? []));
            $merged = [];
            foreach (array_keys(array_values($ops)) as $i) {
                $merged[] = $gone[$i] ?? array_shift($domainResults);
            }
            $r['Results'] = $merged;
        }

        return $r;
    }

    /**
     * Of the given schedule item ids, those that exist on an occurrence OTHER than $occurrence_id (as array keys). One bound
     * IN list over the primary key.
     *
     * @param list<int> $ids
     * @return array<int,true>
     */
    private function foreign_item_ids(int $occurrence_id, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $this->db->Clear();
        $this->db->oid = $occurrence_id;
        $names = [];
        foreach ($ids as $n => $id) {
            $this->db->{'i' . (int)$n} = $id;
            $names[] = ':i' . (int)$n;
        }
        $rs = $this->db->DataSet(
            'SELECT event_schedule_id FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id IN (' . implode(', ', $names) . ')'
            . ' AND event_calendardetail_id <> :oid'
        );
        $out = [];
        foreach ($this->rows($rs, 'foreign_item_ids') as $row) {
            $out[(int)$row['event_schedule_id']] = true;
        }

        return $out;
    }

    /** @param list<array<string,mixed>> $ops @return array<string,mixed> */
    private function apply_domain_ops(string $token, int $event_id, int $occurrence_id, array $ops, string $batch_token): array
    {
        $domain = [];
        foreach ($ops as $op) {
            $one = ['op' => (string)$op['op'], 'cid' => (string)($op['client_ref'] ?? '')];
            if ($one['op'] === 'add') {
                $one['item'] = $this->item_keys((array)$op['item'] + ['category' => 'Other']);
            } else {
                $one['id'] = (int)$op['schedule_item_id'];
            }
            if ($one['op'] === 'update') {
                $one['fields'] = $this->change_keys((array)$op['changes']);
                if (isset($op['seen'])) {
                    $one['seen'] = (string)$op['seen'];
                }
            }
            $domain[] = $one;
        }

        return self::flat_standard((new EventPlanning())->ApplyScheduleOps([
            'Token' => $token, 'EventId' => $event_id, 'EventCalendarDetailId' => $occurrence_id, 'BatchToken' => $batch_token, 'Ops' => $domain,
        ]));
    }

    /**
     * EventPlanning::CopyScheduleInto. Keys sent: Token, EventId, EventCalendarDetailId, SourceDetailId, RequestToken. Answers the flat standard
     * status with `Schedule` (the copied items as they are now, ScheduleList row shape) and `SkippedFeast`.
     */
    public function copy_into(string $token, int $event_id, int $occurrence_id, int $source_occurrence_id, string $request_token): array
    {
        return self::flat_standard((new EventPlanning())->CopyScheduleInto([
            'Token' => $token, 'EventId' => $event_id, 'EventCalendarDetailId' => $occurrence_id,
            'SourceDetailId' => $source_occurrence_id, 'RequestToken' => $request_token,
        ]));
    }

    /**
     * The staff entry of a player on an occurrence (the newest when there are several), or 0. Served by the event_calendardetail_id index.
     */
    public function staff_id_for(int $occurrence_id, int $player_id): int
    {
        $this->db->Clear();
        $this->db->oid = $occurrence_id;
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT event_staff_id FROM ' . DB_PREFIX . 'event_staff WHERE event_calendardetail_id = :oid AND mundane_id = :pid'
            . ' ORDER BY event_staff_id DESC LIMIT 1'
        );
        $rows = $this->rows($rs, 'staff_id_for');

        return (int)($rows[0]['event_staff_id'] ?? 0);
    }

    /**
     * EventPlanning::AddEventStaff, then the DangerAudit row the website writes (P3-18), on success only. A player who already has an entry on the
     * occurrence is updated through that entry's id (the table has no unique key on the pair, so a plain add would duplicate them). Keys sent:
     * Token, EventId, EventCalendarDetailId, StaffId, MundaneId, RoleName, CanManage, CanAttendance, CanSchedule, CanFeast, LeadCategories (only
     * when `lead_categories` is given). Answers the flat standard status with `Staff`, `PriorState` (null for a new entry), `LeadsAdded`, `LeadsRemoved`.
     * The audit takes its actor from `$_SESSION['is_authorized_mundane_id']`, which the domain's IsAuthorized() has just set for the token.
     *
     * @param array<string,mixed> $in the validated body
     */
    public function add_staff(string $token, int $event_id, int $occurrence_id, array $in): array
    {
        $player = (int)$in['player_id'];
        $role = trim((string)$in['role']);
        $flags = [
            'CanManage' => !empty($in['can_manage']) ? 1 : 0, 'CanAttendance' => !empty($in['can_attendance']) ? 1 : 0,
            'CanSchedule' => !empty($in['can_schedule']) ? 1 : 0, 'CanFeast' => !empty($in['can_feast']) ? 1 : 0,
        ];
        $req = [
            'Token' => $token, 'EventId' => $event_id, 'EventCalendarDetailId' => $occurrence_id,
            'StaffId' => $this->staff_id_for($occurrence_id, $player), 'MundaneId' => $player, 'RoleName' => $role,
        ] + $flags;
        if (array_key_exists('lead_categories', $in)) {
            $req['LeadCategories'] = array_values(array_map('strval', (array)$in['lead_categories']));
        }
        $r = self::flat_standard((new EventPlanning())->AddEventStaff($req));
        if ($r['Status'] !== 0) {
            return $r;
        }
        $prior = $r['PriorState'] ?? null;
        $staff = (array)($r['Staff'] ?? []);
        (new Dangeraudit())->audit(
            $prior ? 'EventStaff::Update' : 'EventStaff::Add',
            [
                'EventId' => $event_id, 'DetailId' => $occurrence_id, 'MundaneId' => $player, 'RoleName' => $role,
                'CanManage' => $flags['CanManage'], 'CanAttendance' => $flags['CanAttendance'],
                'CanSchedule' => $flags['CanSchedule'], 'CanFeast' => $flags['CanFeast'],
            ],
            'Event',
            $event_id,
            $prior,
            [
                'event_staff_id' => (int)($staff['EventStaffId'] ?? 0), 'role_name' => $role,
                'can_manage' => $flags['CanManage'], 'can_attendance' => $flags['CanAttendance'],
                'can_schedule' => $flags['CanSchedule'], 'can_feast' => $flags['CanFeast'],
                'lead_categories' => $staff['LeadCategories'] ?? [],
            ]
        );

        return $r;
    }

    /**
     * EventPlanning::RemoveEventStaff, then the website's `EventStaff::Remove` DangerAudit row, only when the entry existed (PriorState non-null;
     * never twice). Keys sent: Token, EventId, EventCalendarDetailId, StaffId.
     */
    public function remove_staff(string $token, int $event_id, int $occurrence_id, int $staff_id): array
    {
        $r = self::flat_standard((new EventPlanning())->RemoveEventStaff([
            'Token' => $token, 'EventId' => $event_id, 'EventCalendarDetailId' => $occurrence_id, 'StaffId' => $staff_id,
        ]));
        if ($r['Status'] === 0 && !empty($r['PriorState'])) {
            (new Dangeraudit())->audit(
                'EventStaff::Remove',
                ['EventId' => $event_id, 'DetailId' => $occurrence_id, 'StaffId' => $staff_id],
                'Event',
                $event_id,
                $r['PriorState'],
                null
            );
        }

        return $r;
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
     * The domain keys of the properties a change SENT (a batch `update`'s `fields`), nothing else: null is the empty string, a null cost is empty.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    private function change_keys(array $changes): array
    {
        $out = [];
        if (array_key_exists('start', $changes)) {
            $out['StartTime'] = (string)$changes['start'];
        }
        if (array_key_exists('end', $changes)) {
            $out['EndTime'] = (string)$changes['end'];
        }
        foreach (self::TEXT_FIELDS as $field => $key) {
            if (array_key_exists($field, $changes)) {
                $out[$key] = (string)($changes[$field] ?? '');
            }
        }
        if (array_key_exists('cost', $changes)) {
            $out['Cost'] = is_numeric($changes['cost']) ? (string)$changes['cost'] : '';
        }
        if (array_key_exists('leads', $changes)) {
            $out['Leads'] = $this->item_keys(['leads' => $changes['leads']])['Leads'];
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
