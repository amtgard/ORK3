<?php

/**
 * What changed on an event, when, and by whom.
 *
 * Changes are kept as danger_audit rows (entity 'Event'), so the ORK admin's audit
 * log shows them too; GetHistory reads them back for the people who run the event.
 * Only the fields that changed are stored, never the whole request.
 */
class EventHistory extends Ork3
{
    /** Longest text kept for one field (a description), in characters. */
    private const FIELD_MAX = 5000;

    /** Most encoded bytes of schedule items in one row: danger_audit's columns are TEXT (64 KB). */
    private const ITEMS_MAX_BYTES = 40000;

    private const PAGE_SIZE = 50;
    private const READ_CHUNK = 200;
    private const READ_CHUNKS_MAX = 10;

    /** The audit calls the history shows, and how each is described. */
    private const ACTIONS = [
        'Event::SetEvent' => 'Edited the event',
        'Event::CreateEventDetails' => 'Added this date',
        'Event::SetEventDetails' => 'Edited the details',
        'Event::DeleteEventDetail' => 'Deleted a date',
        'EventPlanning::SetEventStatus' => 'Changed who can see the event',
        'EventPlanning::SetOccurrenceStatus' => 'Changed whether the event is on',
        'EventPlanning::SetCalendarDetailFeesAndLinks' => 'Edited fees and links',
        'EventPlanning::SetCalendarDetailEventType' => 'Edited the event type',
        'EventSchedule::Add' => 'Added to the schedule',
        'EventSchedule::Update' => 'Edited the schedule',
        'EventSchedule::Remove' => 'Removed from the schedule',
        'EventSchedule::Batch' => 'Edited the schedule',
        'EventSchedule::Copy' => 'Copied a schedule in',
        'EventStaff::Add' => 'Added staff',
        'EventStaff::Update' => 'Edited staff',
        'EventStaff::Remove' => 'Removed staff',
    ];

    /** Stored field => label. A field that is not listed here is never shown. */
    private const LABELS = [
        'name' => 'Name',
        'kingdom_id' => 'Kingdom',
        'park_id' => 'Park',
        'mundane_id' => 'Owner',
        'unit_id' => 'Unit',
        'status' => 'Visibility',
        'occurrence_status' => 'Status',
        'status_note' => 'Note',
        'event_start' => 'Start',
        'event_end' => 'End',
        'event_type' => 'Type',
        'price' => 'Price',
        'description' => 'Description',
        'url' => 'Website',
        'url_name' => 'Website name',
        'address' => 'Address',
        'city' => 'City',
        'province' => 'State or province',
        'postal_code' => 'Postal code',
        'country' => 'Country',
        'map_url' => 'Map link',
        'map_url_name' => 'Map link text',
        'fees' => 'Fees',
        'links' => 'Links',
        'role_name' => 'Role',
        'can_manage' => 'Can manage',
        'can_attendance' => 'Can take attendance',
        'can_schedule' => 'Can edit the schedule',
        'can_feast' => 'Can edit the feast',
        'lead_categories' => 'Leads',
        'Title' => 'Title',
        'StartTime' => 'Start',
        'EndTime' => 'End',
        'Location' => 'Location',
        'Description' => 'Description',
        'Category' => 'Category',
        'SecondaryCategory' => 'Second category',
        'Menu' => 'Menu',
        'Cost' => 'Cost',
        'Dietary' => 'Dietary',
        'Allergens' => 'Allergens',
        'Leads' => 'Leads',
    ];

    private const OCCURRENCE_COLUMNS = [
        'event_start', 'event_end', 'event_type', 'price', 'description', 'url', 'url_name',
        'address', 'city', 'province', 'postal_code', 'country', 'map_url', 'map_url_name',
    ];

    private const EVENT_COLUMNS = ['name', 'kingdom_id', 'park_id', 'mundane_id', 'unit_id'];

    private const ITEM_FIELDS = [
        'Title', 'StartTime', 'EndTime', 'Location', 'Description', 'Category',
        'SecondaryCategory', 'Menu', 'Cost', 'Dietary', 'Allergens',
    ];

    /** The occurrence's editable fields as stored, for Record's before and after. */
    public function OccurrenceSnapshot(int $detailId): array
    {
        return $this->snapshot('event_calendardetail', 'event_calendardetail_id', $detailId, self::OCCURRENCE_COLUMNS);
    }

    public function EventSnapshot(int $eventId): array
    {
        return $this->snapshot('event', 'event_id', $eventId, self::EVENT_COLUMNS);
    }

    /** @return array{fees: list<string>, links: list<string>} */
    public function FeesAndLinksSnapshot(int $detailId): array
    {
        $out = ['fees' => [], 'links' => []];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT admission_type, cost FROM ' . DB_PREFIX . 'event_fees
             WHERE event_calendardetail_id = ' . $detailId . ' ORDER BY sort_order, event_fees_id'
        );
        while ($rs && $rs->Next()) {
            $out['fees'][] = trim((string) $rs->admission_type . ' ' . number_format((float) $rs->cost, 2));
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT title, url FROM ' . DB_PREFIX . 'event_links
             WHERE event_calendardetail_id = ' . $detailId . ' ORDER BY sort_order, event_links_id'
        );
        while ($rs && $rs->Next()) {
            $out['links'][] = trim((string) $rs->title . ' ' . (string) $rs->url);
        }

        return $out;
    }

    /**
     * Records the fields that differ between $prior and $post; nothing when none do.
     * Never throws: a change that is already saved must not fail over its history.
     */
    public function Record(string $call, int $actorId, int $eventId, int $detailId, array $prior, array $post): void
    {
        $before = [];
        $after = [];
        foreach (array_keys($prior + $post) as $key) {
            $a = $prior[$key] ?? null;
            $b = $post[$key] ?? null;
            if ($this->comparable($a) === $this->comparable($b)) {
                continue;
            }
            $before[$key] = $this->clip($a);
            $after[$key] = $this->clip($b);
        }
        if ($before === [] && $after === []) {
            return;
        }
        $this->write($call, $actorId, $eventId, $detailId, $before, $after);
    }

    /**
     * Records changes to schedule items, split over several rows when they are too
     * large for one.
     *
     * @param list<array{id: int, before: ?array, after: ?array}> $changes rows in the fetchScheduleList shape
     */
    public function RecordSchedule(string $call, int $actorId, int $eventId, int $detailId, array $changes): void
    {
        $before = [];
        $after = [];
        $bytes = 0;
        foreach ($changes as $change) {
            [$a, $b] = $this->itemDiff((int) $change['id'], $change['before'] ?? null, $change['after'] ?? null);
            if ($a === null && $b === null) {
                continue;
            }
            $size = strlen((string) json_encode([$a, $b]));
            if ($bytes > 0 && $bytes + $size > self::ITEMS_MAX_BYTES) {
                $this->write($call, $actorId, $eventId, $detailId, ['items' => $before], ['items' => $after]);
                $before = [];
                $after = [];
                $bytes = 0;
            }
            if ($a !== null) {
                $before[] = $a;
            }
            if ($b !== null) {
                $after[] = $b;
            }
            $bytes += $size;
        }
        if ($bytes > 0) {
            $this->write($call, $actorId, $eventId, $detailId, ['items' => $before], ['items' => $after]);
        }
    }

    /**
     * The changes to one occurrence and to its event as a whole, newest first, for
     * someone who may manage that occurrence. Changes to the event's other occurrences
     * are left out: managing one date gives no view of another's.
     *
     * @return array{Status: array, Entries?: list<array<string, mixed>>, NextBefore?: int}
     */
    public function GetHistory(array $request): array
    {
        $actorId = (int) Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $eventId = (int) ($request['EventId'] ?? 0);
        $detailId = (int) ($request['EventCalendarDetailId'] ?? 0);
        $before = max(0, (int) ($request['Before'] ?? 0));
        if ($actorId <= 0) {
            return ['Status' => BadToken()];
        }
        $planning = new EventPlanning();
        $belongs = $planning->AssertDetailBelongsToEvent(['EventId' => $eventId, 'EventCalendarDetailId' => $detailId]);
        if (empty($belongs['Belongs'])) {
            return ['Status' => InvalidParameter('Invalid parameters.')];
        }
        if (!$planning->CanManageEventDetail($actorId, $eventId, $detailId, 'manage')) {
            return ['Status' => NoAuthorization()];
        }

        $calls = "'" . implode("','", array_keys(self::ACTIONS)) . "'";
        $rows = [];
        $next = 0;
        for ($i = 0; $i < self::READ_CHUNKS_MAX; $i++) {
            $this->db->Clear();
            $rs = $this->db->DataSet(
                'SELECT da.danger_audit_id, da.method_call, da.parameters, da.prior_state, da.post_state,
                        da.by_whom_id, da.modified_at, m.persona
                 FROM ' . DB_PREFIX . 'danger_audit da
                 LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = da.by_whom_id
                 WHERE da.entity_id = ' . $eventId . " AND da.entity = 'Event' AND da.method_call IN (" . $calls . ')'
                . ($before > 0 ? ' AND da.danger_audit_id < ' . $before : '') . '
                 ORDER BY da.danger_audit_id DESC LIMIT ' . self::READ_CHUNK
            );
            $read = 0;
            while ($rs && $rs->Next()) {
                $read++;
                $before = (int) $rs->danger_audit_id;
                $params = json_decode((string) $rs->parameters, true) ?: [];
                $rowDetail = (int) ($params['EventCalendarDetailId'] ?? $params['DetailId'] ?? 0);
                if ($rowDetail > 0 && $rowDetail !== $detailId) {
                    continue;
                }
                $rows[] = [
                    'id' => $before,
                    'call' => (string) $rs->method_call,
                    'params' => $params,
                    'prior' => json_decode((string) $rs->prior_state, true) ?: [],
                    'post' => json_decode((string) $rs->post_state, true) ?: [],
                    'by_id' => (int) $rs->by_whom_id,
                    'by' => (string) ($rs->persona ?? ''),
                    'at' => (string) $rs->modified_at,
                ];
                if (count($rows) >= self::PAGE_SIZE) {
                    $next = $before;
                    break 2;
                }
            }
            if ($read < self::READ_CHUNK) {
                break;
            }
            // The last chunk allowed was full: say there is more rather than end early.
            $next = $i === self::READ_CHUNKS_MAX - 1 ? $before : 0;
        }

        $names = $this->namesFor($rows);
        $entries = [];
        foreach ($rows as $row) {
            $entries[] = $this->entry($row, $names);
        }

        return ['Status' => Success(), 'Entries' => $entries, 'NextBefore' => $next];
    }

    private function snapshot(string $table, string $idColumn, int $id, array $columns): array
    {
        $this->db->Clear();
        $row = $this->db->DataSet(
            'SELECT ' . implode(', ', $columns) . ' FROM ' . DB_PREFIX . $table
            . ' WHERE ' . $idColumn . ' = ' . $id . ' LIMIT 1'
        );
        if (!$row || !$row->Next()) {
            return [];
        }
        $out = [];
        foreach ($columns as $column) {
            $out[$column] = $row->$column === null ? '' : (string) $row->$column;
        }

        return $out;
    }

    private function write(string $call, int $actorId, int $eventId, int $detailId, array $before, array $after): void
    {
        $params = ['EventId' => $eventId, 'by_whom_id' => $actorId];
        if ($detailId > 0) {
            $params['EventCalendarDetailId'] = $detailId;
        }
        try {
            Ork3::$Lib->dangeraudit->audit($call, $params, 'Event', $eventId, $before, $after);
        } catch (\Throwable $e) {
            logtrace('EventHistory: could not record ' . $call, $e->getMessage());
        }
    }

    /** Unset, null and '' are one value, and text compares without its line-ending style. */
    private function comparable(mixed $value): string
    {
        if (is_array($value)) {
            return (string) json_encode($value);
        }

        return str_replace("\r\n", "\n", (string) ($value ?? ''));
    }

    private function clip(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => $this->clip($v), array_slice($value, 0, 100));
        }

        return is_string($value) && mb_strlen($value) > self::FIELD_MAX
            ? mb_substr($value, 0, self::FIELD_MAX) . '…'
            : $value;
    }

    /**
     * One schedule item's before and after: whole for an add or a remove, and only the
     * changed fields (with the title, to name it) for an edit.
     *
     * @return array{0: ?array, 1: ?array}
     */
    private function itemDiff(int $id, ?array $before, ?array $after): array
    {
        $a = $before === null ? null : $this->itemFields($before);
        $b = $after === null ? null : $this->itemFields($after);
        if ($a !== null && $b !== null) {
            foreach (array_keys($a) as $key) {
                if ($this->comparable($a[$key]) === $this->comparable($b[$key])) {
                    unset($a[$key], $b[$key]);
                }
            }
            if ($a === []) {
                return [null, null];
            }
            $a += ['Title' => (string) ($before['Title'] ?? '')];
            $b += ['Title' => (string) ($after['Title'] ?? '')];
        }

        return [$a === null ? null : ['id' => $id] + $a, $b === null ? null : ['id' => $id] + $b];
    }

    private function itemFields(array $row): array
    {
        $out = [];
        foreach (self::ITEM_FIELDS as $field) {
            $value = $row[$field] ?? '';
            // An item's text can be far longer than its history needs: enough to tell what changed.
            $out[$field] = is_string($value) && mb_strlen($value) > 500 ? mb_substr($value, 0, 500) . '…' : $value;
        }
        $out['Leads'] = array_values(array_map(
            static fn ($lead) => (string) ($lead['Persona'] ?? ''),
            is_array($row['Leads'] ?? null) ? $row['Leads'] : []
        ));

        return $out;
    }

    /** The personas, parks, kingdoms and units the rows name by id. */
    private function namesFor(array $rows): array
    {
        $ids = ['mundane_id' => [], 'park_id' => [], 'kingdom_id' => [], 'unit_id' => []];
        foreach ($rows as $row) {
            $ids['mundane_id'][] = (int) ($row['params']['MundaneId'] ?? 0);
            foreach ([$row['prior'], $row['post']] as $state) {
                foreach ($ids as $key => $_) {
                    if (is_scalar($state[$key] ?? null)) {
                        $ids[$key][] = (int) $state[$key];
                    }
                }
            }
        }
        $names = [];
        foreach ($ids as $key => $list) {
            $names[$key] = [];
            $list = array_values(array_unique(array_filter($list, static fn ($id) => $id > 0)));
            if ($list === []) {
                continue;
            }
            $table = substr($key, 0, -3);
            $this->db->Clear();
            $rs = $this->db->DataSet(
                'SELECT ' . $key . ' AS id, ' . ($table === 'mundane' ? 'persona' : 'name') . ' AS label
                 FROM ' . DB_PREFIX . $table . ' WHERE ' . $key . ' IN (' . implode(',', $list) . ')'
            );
            while ($rs && $rs->Next()) {
                $names[$key][(int) $rs->id] = (string) $rs->label;
            }
        }

        return $names;
    }

    private function entry(array $row, array $names): array
    {
        $title = self::ACTIONS[$row['call']];
        $changes = [];
        if (isset($row['prior']['items']) || isset($row['post']['items'])) {
            $changes = $this->itemChanges($row['prior']['items'] ?? [], $row['post']['items'] ?? []);
        } else {
            $prior = $row['prior'];
            $post = $row['post'];
            if (str_starts_with($row['call'], 'EventStaff::')) {
                $playerId = (int) ($row['params']['MundaneId'] ?? $prior['mundane_id'] ?? 0);
                $player = $names['mundane_id'][$playerId] ?? '';
                $title .= $player !== '' ? ': ' . $player : '';
                unset($prior['mundane_id'], $post['mundane_id']);
                if ($row['call'] !== 'EventStaff::Update') {
                    // A whole staff row: the rights it does not have say nothing.
                    $prior = array_filter($prior);
                    $post = array_filter($post);
                }
            } elseif ($row['call'] === 'Event::DeleteEventDetail') {
                $prior = array_intersect_key($prior, ['event_start' => 1, 'event_end' => 1]);
            }
            foreach (self::LABELS as $key => $label) {
                $from = $this->show($key, $prior[$key] ?? null, $names);
                $to = $this->show($key, $post[$key] ?? null, $names);
                if ($from !== $to) {
                    $changes[] = ['label' => $label, 'from' => $from, 'to' => $to];
                }
            }
        }
        $ts = strtotime($row['at']);

        return [
            'Id' => $row['id'],
            'At' => $row['at'],
            'AtLabel' => $ts ? date('M j, Y g:i A', $ts) : '',
            'ById' => $row['by_id'],
            'By' => $row['by'],
            'Title' => $title,
            'Changes' => $changes,
        ];
    }

    /** @return list<array{label: string, from: string, to: string}> */
    private function itemChanges(array $before, array $after): array
    {
        $before = array_column($before, null, 'id');
        $after = array_column($after, null, 'id');
        $changes = [];
        foreach (array_keys($before + $after) as $id) {
            $a = $before[$id] ?? null;
            $b = $after[$id] ?? null;
            $name = (string) ($b['Title'] ?? $a['Title'] ?? '');
            if ($a === null || $b === null) {
                $when = $this->itemWhen($a ?? $b);
                $changes[] = [
                    'label' => $name,
                    'from' => $a === null ? '' : $when,
                    'to' => $b === null ? '' : $when,
                ];
                continue;
            }
            foreach ([...self::ITEM_FIELDS, 'Leads'] as $key) {
                $from = $this->show($key, $a[$key] ?? null, []);
                $to = $this->show($key, $b[$key] ?? null, []);
                if ($from !== $to) {
                    $changes[] = ['label' => $name . ': ' . self::LABELS[$key], 'from' => $from, 'to' => $to];
                }
            }
        }

        return $changes;
    }

    private function itemWhen(array $item): string
    {
        $start = strtotime((string) ($item['StartTime'] ?? ''));
        $end = strtotime((string) ($item['EndTime'] ?? ''));

        return ($start ? date('M j, g:i A', $start) : 'No time') . ($end ? ' – ' . date('g:i A', $end) : '');
    }

    private function show(string $key, mixed $value, array $names): string
    {
        if (is_array($value)) {
            return implode(', ', array_filter(array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $value), 'strlen'));
        }
        if ($value === null || $value === '') {
            return '';
        }
        if (in_array($key, ['event_start', 'event_end', 'StartTime', 'EndTime'], true)) {
            $ts = strtotime((string) $value);

            return $ts !== false && $ts > 0 ? date('M j, Y g:i A', $ts) : '';
        }
        if (str_starts_with($key, 'can_')) {
            return (int) $value === 1 ? 'Yes' : 'No';
        }
        if (isset($names[$key])) {
            return (int) $value > 0 ? ($names[$key][(int) $value] ?? '#' . (int) $value) : '';
        }
        if ($key === 'status' || $key === 'occurrence_status') {
            return ucfirst((string) $value);
        }

        return mb_strlen((string) $value) > 300 ? mb_substr((string) $value, 0, 300) . '…' : (string) $value;
    }
}
