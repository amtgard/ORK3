<?php

/**
 * Event queries for API v2 (orkservice/Api/src/V2/Resources/Events*Resource.php). New SQL for the Events family
 * lives here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an
 * underscore in their name, the constructor does no I/O, and there is no authorization logic.
 *
 * Drafts: every LIST query here applies the one list predicate PUBLISHED below and nothing else (no
 * "manageable ids" parameter). Callers that need a viewer-dependent draft decision use
 * Ork\Api\V2\Support\EventVisibility, which asks the domain predicate (EventPlanning::IsDraftBlockedForViewer).
 */
class ApiDataEvents extends Ork3
{
    /**
     * The one list predicate for published events, for any query that aliases ork_event as `e`.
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
     * starting strictly after the event $after_id (0: at the start) in that order and then past $skip more rows: the handler drops the drafts the viewer may not see row
     * by row and keeps reading batches until a page is full. The position is only an event id; its sort key
     * (name, event_id) is re-read here, so a cursor never has to carry a name. An anchor that no longer exists ends the
     * listing. Replaces Event::GetEventTemplatesForKingdom, which returns every event of the kingdom in one list (8,145
     * rows for the largest kingdom in the production copy). Served by the kingdom_id index plus a filesort.
     *
     * @return list<array<string,mixed>>
     */
    public function template_rows(int $kingdom_id, int $batch, int $after_id = 0, int $skip = 0): array
    {
        $batch = max(1, min(500, $batch));
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        if ($after_id > 0) {
            $this->db->a1 = $after_id;
            $this->db->a2 = $after_id;
            $this->db->a3 = $after_id;
        }
        $rs = $this->db->DataSet(
            'SELECT ' . self::SUMMARY_COLUMNS . ' FROM ' . DB_PREFIX . 'event e' . self::SUMMARY_JOINS
            . ' WHERE e.kingdom_id = :kid'
            . ($after_id > 0
                ? ' AND (e.name > (SELECT x1.name FROM ' . DB_PREFIX . 'event x1 WHERE x1.event_id = :a1)'
                . ' OR (e.name = (SELECT x2.name FROM ' . DB_PREFIX . 'event x2 WHERE x2.event_id = :a2) AND e.event_id > :a3))'
                : '')
            . ' ORDER BY e.name ASC, e.event_id ASC LIMIT ' . (int)$batch . ' OFFSET ' . (int)$skip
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
     * fragment. The bound replacement for EventPlanning::ListCopySourceEvents, which hand-escapes `Query` into its SQL; same scope rule, same ordering, same cap.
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

    /** How many occurrences (dated rows) an event has, of any date. Served by the event_id index (covering). */
    public function occurrence_count(int $event_id): int
    {
        $this->db->Clear();
        $this->db->eid = $event_id;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = :eid');
        $rows = $this->rows($rs, 'occurrence_count');

        return (int)($rows[0]['n'] ?? 0);
    }

    /**
     * One occurrence with every column an update merge needs (event_type included), any status of its event; null when
     * the id is unknown. Served by the primary key. Only the caller's policy decides who may see it.
     *
     * @return array<string,mixed>|null
     */
    public function occurrence_row(int $occurrence_id): ?array
    {
        $this->db->Clear();
        $this->db->oid = $occurrence_id;
        $rs = $this->db->DataSet(
            'SELECT event_calendardetail_id, event_id, at_park_id, price, event_start, event_end, description, url, url_name,'
            . ' address, city, province, postal_code, country, map_url, map_url_name, event_type'
            . ' FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = :oid'
        );
        $rows = $this->rows($rs, 'occurrence_row');

        return $rows[0] ?? null;
    }

    /**
     * The stored event type of each occurrence (the domain reads do not return it), keyed by occurrence id; occurrences
     * without one map to null. At most 1000 ids, integers only. Served by the primary key.
     *
     * @param list<int> $occurrence_ids
     * @return array<int,string|null>
     */
    public function occurrence_types(array $occurrence_ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', array_slice($occurrence_ids, 0, 1000)), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        // one bound placeholder per id (no string-built list)
        $this->db->Clear();
        $names = [];
        foreach ($ids as $n => $id) {
            $this->db->{'o' . (int)$n} = $id;
            $names[] = ':o' . (int)$n;
        }
        $rs = $this->db->DataSet(
            'SELECT event_calendardetail_id, event_type FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id IN (' . implode(', ', $names) . ')'
        );
        $out = [];
        foreach ($this->rows($rs, 'occurrence_types') as $r) {
            $out[(int)$r['event_calendardetail_id']] = ($r['event_type'] ?? '') === '' ? null : (string)$r['event_type'];
        }

        return $out;
    }

    /**
     * What blocks deleting an occurrence: RSVPs and attendance rows against it. Two index lookups
     * (event_rsvp.detail_mundane, attendance.event_calendardetail_id).
     *
     * @return array{rsvps:int,attendance:int}
     */
    public function occurrence_dependents(int $occurrence_id): array
    {
        $this->db->Clear();
        $this->db->r1 = $occurrence_id;
        $this->db->a1 = $occurrence_id;
        $rs = $this->db->DataSet(
            'SELECT (SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_rsvp WHERE event_calendardetail_id = :r1) AS rsvps,'
            . ' (SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance WHERE event_calendardetail_id = :a1) AS attendance'
        );
        $rows = $this->rows($rs, 'occurrence_dependents');

        return ['rsvps' => (int)($rows[0]['rsvps'] ?? 0), 'attendance' => (int)($rows[0]['attendance'] ?? 0)];
    }

    /**
     * Event::CreateEventDetails through a wrapper, then the occurrence's fees and links (EventPlanning::
     * SetCalendarDetailFeesAndLinks, lists through array_values() and capped at 20 each: the array keys are concatenated into
     * the domain's SQL). Returns the domain's FLAT status with the new id as Detail on success. The domain always calls the
     * geocoder, whatever the address, so its result is never relied on here. A save the database dropped (id 0) is an
     * internal error, never success. When the fees or links cannot be saved the occurrence is removed again, so a retry never
     * leaves two.
     *
     * @param array<string,mixed> $request the domain's CreateEventDetails request
     * @param list<array{admission_type:string,cost:float|int}>|null $fees
     * @param list<array{title:string,url:string,icon?:string}>|null $links
     */
    public function create_occurrence(array $request, ?array $fees, ?array $links): array
    {
        $event_id = (int)$request['EventId'];
        $current = $this->current_occurrences($event_id);
        $event = new Event();
        $r = $event->CreateEventDetails($request);
        if (self::status_of($r) !== 0) {
            return self::flat_status($r);
        }
        $id = (int)($r['Detail'] ?? 0);
        if ($id < 1) {
            return ['Status' => 1, 'Error' => 'The occurrence could not be saved.', 'Detail' => 'The save was dropped by the database.'];
        }
        if ($fees !== null || $links !== null) {
            $sync = $this->sync_fees_links((string)$request['Token'], $event_id, $id, $fees ?? [], $links ?? []);
            if ($sync['Status'] !== 0) {
                $this->remove_new_occurrence($event_id, $id, $current);
                return $sync;
            }
        }

        return Success($id);
    }

    /** @return list<int> the event's occurrences flagged current */
    private function current_occurrences(int $event_id): array
    {
        $this->db->Clear();
        $this->db->eid = $event_id;
        $rs = $this->db->DataSet('SELECT event_calendardetail_id AS id FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = :eid AND current <> 0');
        return array_map(static fn (array $r): int => (int)$r['id'], $this->rows($rs, 'current_occurrences'));
    }

    /** Undoes CreateEventDetails for an occurrence nobody has been told about. @param list<int> $current the ids that were current before it */
    private function remove_new_occurrence(int $event_id, int $occurrence_id, array $current): void
    {
        $deletes = [
            'DELETE FROM ' . DB_PREFIX . 'event_fees WHERE event_calendardetail_id = :oid',
            'DELETE FROM ' . DB_PREFIX . 'event_links WHERE event_calendardetail_id = :oid',
            'DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = :oid',
        ];
        foreach ($deletes as $sql) {
            $this->db->Clear();
            $this->db->oid = $occurrence_id;
            if (!$this->db->ExecuteChecked($sql)) {
                throw new \RuntimeException('ApiDataEvents::remove_new_occurrence failed');
            }
        }
        foreach ($current as $id) {
            $this->db->Clear();
            $this->db->oid = $id;
            $this->db->now = date('Y-m-d H:i:s');
            $this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'event_calendardetail SET current = 1, modified = :now WHERE event_calendardetail_id = :oid');
        }
        Ork3::$Lib->ghettocache->bust_event_search($event_id);
    }

    /**
     * The merge behind PATCH /events/{event_id}/occurrences/{occurrence_id}. Event::SetEventDetails overwrites
     * every field and blanks the address block when it is empty, so the stored row is read first and the sent keys are laid over
     * it; the domain is then called once. `fees` and `links`, when sent, go through SetCalendarDetailFeesAndLinks (which replaces
     * both lists, so the one not sent is re-read and passed back); `event_type` goes through SetCalendarDetailEventType (which
     * validates it). Never sent to the domain: `Current` (its own route, always 0 here) and the `Heraldry*` keys (always '').
     * The three domain calls are separate writes: a later one that fails leaves the earlier ones in place (stated in the route's
     * description). Returns the FLAT standard status; -1 when the occurrence is not this event's.
     *
     * @param array<string,mixed> $changes the sent properties by their API names: price, description, url, url_name, address,
     *        city, province, postal_code, country, map_url, map_url_name (null or string), event_type (string|null), start and
     *        end (already 'Y-m-d H:i:s'), fees and links (lists)
     */
    public function update_occurrence(string $token, int $event_id, int $occurrence_id, array $changes): array
    {
        $cur = $this->occurrence_row($occurrence_id);
        if ($cur === null || (int)$cur['event_id'] !== $event_id) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $text = static function (string $key, string $column) use ($changes, $cur): string {
            return array_key_exists($key, $changes) ? (string)($changes[$key] ?? '') : (string)($cur[$column] ?? '');
        };
        $req = [
            'Token' => $token,
            'EventId' => $event_id,
            'EventCalendarDetailId' => $occurrence_id,
            'Price' => array_key_exists('price', $changes) ? (float)$changes['price'] : (float)$cur['price'],
            'EventStart' => (string)($changes['start'] ?? $cur['event_start']),
            'EventEnd' => (string)($changes['end'] ?? $cur['event_end']),
            'Description' => $text('description', 'description'),
            'Url' => $text('url', 'url'),
            'UrlName' => $text('url_name', 'url_name'),
            'Address' => $text('address', 'address'),
            'City' => $text('city', 'city'),
            'Province' => $text('province', 'province'),
            'PostalCode' => $text('postal_code', 'postal_code'),
            'Country' => $text('country', 'country'),
            'MapUrl' => $text('map_url', 'map_url'),
            'MapUrlName' => $text('map_url_name', 'map_url_name'),
            'EventType' => $cur['event_type'], // the domain writes whatever is sent (NULL when absent): keep the stored value
            'Current' => 0,
            'Heraldry' => '',
            'HeraldryMimeType' => '',
            'HeraldryUrl' => '',
        ];
        $event = new Event();
        $r = $event->SetEventDetails($req);
        if (self::status_of($r) !== 0) {
            return self::flat_status($r);
        }
        if ($req['Country'] !== '' && trim($req['Address'] . $req['City'] . $req['Province'] . $req['PostalCode']) === '') {
            // The domain blanks the country with an empty address; a country alone is a location here.
            $this->db->Clear();
            $this->db->country = $req['Country'];
            $this->db->oid = $occurrence_id;
            $this->db->now = date('Y-m-d H:i:s');
            if (!$this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'event_calendardetail SET country = :country, modified = :now WHERE event_calendardetail_id = :oid')) {
                return ProcessingError('The country could not be saved.');
            }
        }
        if (array_key_exists('fees', $changes) || array_key_exists('links', $changes)) {
            $sync = $this->sync_fees_links(
                $token,
                $event_id,
                $occurrence_id,
                array_key_exists('fees', $changes) ? $changes['fees'] : $this->occurrence_fees($occurrence_id),
                array_key_exists('links', $changes) ? $changes['links'] : $this->occurrence_links($occurrence_id)
            );
            if ($sync['Status'] !== 0) {
                return $sync;
            }
        }
        if (array_key_exists('event_type', $changes)) {
            $planning = new EventPlanning();
            $t = $planning->SetCalendarDetailEventType([
                'Token' => $token,
                'EventId' => $event_id,
                'EventCalendarDetailId' => $occurrence_id,
                'EventType' => (string)($changes['event_type'] ?? ''),
            ]);
            if (self::status_of($t) !== 0) {
                return self::flat_status($t);
            }
        }

        return Success();
    }

    /**
     * Makes one occurrence the event's only current one, with the authority rule of Event::SetCurrent (create authority over the
     * event). Event::SetCurrent itself cannot be called: it ends with `if (!$this->detail->save())`, and Yapo::save() always
     * returns null on an update, so it rolls its own change back and answers ProcessingError every time. Coordinator ruling: keep this wrapper and do not edit the
     * domain; the broken SetCurrent (and the website's dropped "current" checkbox, which calls it from SetEventDetails) is on the website bug
     * list for a separate upstream fix, after which this could call it again. This
     * does what it was written to do in one atomic statement, then reads the result back. Returns the FLAT standard status
     * (0 ok, 2 bad token, 5 not authorized, -1 when the occurrence is not this event's, 1 when the change did not stick).
     */
    public function set_current(string $token, int $event_id, int $occurrence_id): array
    {
        $actor = (int)Ork3::$Lib->authorization->IsAuthorized($token);
        if ($actor <= 0) {
            return BadToken();
        }
        $cur = $this->occurrence_row($occurrence_id);
        if ($cur === null || (int)$cur['event_id'] !== $event_id) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        if (!Ork3::$Lib->authorization->HasAuthority($actor, AUTH_EVENT, $event_id, AUTH_CREATE)) {
            return NoAuthorization();
        }
        $this->db->Clear();
        $this->db->eid = $event_id;
        $this->db->oid = $occurrence_id;
        $this->db->oid2 = $occurrence_id;
        $this->db->now = date('Y-m-d H:i:s');
        // `modified` in PHP's zone, as every domain write leaves it; ON UPDATE would stamp the database's (UTC).
        if (!$this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . 'event_calendardetail SET modified = IF(current = IF(event_calendardetail_id = :oid, 1, 0), modified, :now),'
            . ' current = IF(event_calendardetail_id = :oid2, 1, 0) WHERE event_id = :eid'
        )) {
            return ProcessingError('Failed to set current detail.');
        }
        $this->db->Clear();
        $this->db->oid = $occurrence_id;
        $rs = $this->db->DataSet('SELECT current FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = :oid');
        $rows = $this->rows($rs, 'set_current');
        if ((int)($rows[0]['current'] ?? 0) !== 1) {
            return ProcessingError('Failed to set current detail.');
        }
        Ork3::$Lib->ghettocache->bust_event_search($event_id);

        return Success();
    }

    /**
     * Event::DeleteEvent plus the clean-up the domain leaves out: it deletes only the event row, so the grants held on the event
     * (`ork_authorization.event_id`) stayed behind, could not be revoked through the API (their event is gone, 404) and kept
     * blocking merges and credential cover. Both happen in ONE transaction opened at READ
     * COMMITTED (the domain opens none of its own; the level is the wave 3B pattern for wrapping domain statements), and one DangerAudit row per
     * removed grant is written as RemoveAuthorization writes it, so a refusal
     * or a failed statement leaves every grant in place. The domain refuses an event with occurrences, and staff rows hang off
     * occurrences, so none remain to delete. Returns the domain's flat result.
     *
     * @param string $token the caller's session token
     */
    public function delete_event(string $token, int $event_id): array
    {
        if (!$this->db->InTrans()) {
            $this->db->Clear();
            if (!$this->db->ExecuteChecked('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')) {
                return ProcessingError('The event could not be deleted.');
            }
        }
        $this->db->BeginTrans();
        try {
            $r = (new Event())->DeleteEvent(['Token' => $token, 'EventId' => $event_id]);
            if (self::status_of($r) !== 0) {
                $this->db->RollbackTrans();

                return self::flat_status($r);
            }
            $this->db->Clear();
            $this->db->eid = $event_id;
            $rs = $this->db->DataSet('SELECT authorization_id, mundane_id, park_id, kingdom_id, event_id, unit_id, role FROM ' . DB_PREFIX . 'authorization WHERE event_id = :eid');
            $grants = $this->rows($rs, 'delete_event');
            $this->db->Clear();
            $this->db->eid = $event_id;
            if (!$this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'authorization WHERE event_id = :eid')) {
                $this->db->RollbackTrans();

                return ProcessingError('The event could not be deleted.');
            }
            // One audit row per removed grant, the shape Authorization::RemoveAuthorization writes (anchored to the grantee).
            foreach ($grants as $g) {
                $prior = [
                    'authorization_id' => (int)$g['authorization_id'], 'mundane_id' => (int)$g['mundane_id'], 'park_id' => (int)$g['park_id'],
                    'kingdom_id' => (int)$g['kingdom_id'], 'event_id' => (int)$g['event_id'], 'unit_id' => (int)$g['unit_id'], 'role' => $g['role'],
                ];
                Ork3::$Lib->dangeraudit->audit('Authorization::RemoveAuthorization', ['AuthorizationId' => $prior['authorization_id']], 'Player', $prior['mundane_id'], $prior, null);
            }
        } catch (\Throwable $e) {
            while ($this->db->InTrans() && $this->db->RollbackTrans()) {
            }
            error_log('ApiDataEvents::delete_event rolled back: ' . $e->getMessage());

            return ProcessingError('The event could not be deleted.');
        }
        if (!$this->db->CommitTrans()) {
            return ProcessingError('The event could not be deleted.');
        }

        return Success();
    }

    /** Fees of an occurrence in display order, in the shape sync_fees_links takes. @return list<array{admission_type:string,cost:float}> */
    private function occurrence_fees(int $occurrence_id): array
    {
        $this->db->Clear();
        $this->db->oid = $occurrence_id;
        $rs = $this->db->DataSet(
            'SELECT admission_type, cost FROM ' . DB_PREFIX . 'event_fees WHERE event_calendardetail_id = :oid ORDER BY sort_order, event_fees_id'
        );

        return array_map(
            static fn (array $r): array => ['admission_type' => (string)$r['admission_type'], 'cost' => (float)$r['cost']],
            $this->rows($rs, 'occurrence_fees')
        );
    }

    /** Links of an occurrence in display order. @return list<array{title:string,url:string,icon:string}> */
    private function occurrence_links(int $occurrence_id): array
    {
        $this->db->Clear();
        $this->db->oid = $occurrence_id;
        $rs = $this->db->DataSet(
            'SELECT title, url, icon FROM ' . DB_PREFIX . 'event_links WHERE event_calendardetail_id = :oid ORDER BY sort_order, event_links_id'
        );

        return array_map(
            static fn (array $r): array => ['title' => (string)$r['title'], 'url' => (string)$r['url'], 'icon' => (string)$r['icon']],
            $this->rows($rs, 'occurrence_links')
        );
    }

    /**
     * EventPlanning::SetCalendarDetailFeesAndLinks with both lists (it replaces both). Lists are re-keyed with array_values()
     * and cut to 20 entries (the keys are concatenated into the domain's SQL). FLAT status; an unsynced list is an internal error.
     *
     * @param list<array<string,mixed>> $fees
     * @param list<array<string,mixed>> $links
     */
    private function sync_fees_links(string $token, int $event_id, int $occurrence_id, array $fees, array $links): array
    {
        $domainFees = [];
        foreach (array_slice(array_values($fees), 0, 20) as $f) {
            $domainFees[] = ['AdmissionType' => (string)$f['admission_type'], 'Cost' => (float)$f['cost']];
        }
        $domainLinks = [];
        foreach (array_slice(array_values($links), 0, 20) as $l) {
            $domainLinks[] = ['Title' => (string)$l['title'], 'Url' => (string)$l['url'], 'Icon' => (string)($l['icon'] ?? 'fas fa-link')];
        }
        $planning = new EventPlanning();
        $r = $planning->SetCalendarDetailFeesAndLinks([
            'Token' => $token,
            'EventId' => $event_id,
            'EventCalendarDetailId' => $occurrence_id,
            'Fees' => $domainFees,
            'Links' => $domainLinks,
        ]);
        if (self::status_of($r) !== 0) {
            return self::flat_status($r);
        }
        // The domain's own FeesOk and LinksOk are always true: Execute() does not report a failed statement.
        $this->db->Clear();
        $this->db->f1 = $occurrence_id;
        $this->db->l1 = $occurrence_id;
        $rs = $this->db->DataSet(
            'SELECT (SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_fees WHERE event_calendardetail_id = :f1) AS fees,'
            . ' (SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_links WHERE event_calendardetail_id = :l1) AS links'
        );
        $saved = $this->rows($rs, 'sync_fees_links')[0] ?? [];
        if ((int)($saved['fees'] ?? -1) !== count($domainFees) || (int)($saved['links'] ?? -1) !== count($domainLinks)) {
            return ['Status' => 1, 'Error' => 'The fees or links could not be saved.', 'Detail' => null];
        }

        return Success();
    }

    /**
     * Records one sign-in at an occurrence as the website's "add attendance" does: the controller
     * (`EventAjax::add_attendance`) and `Model_Attendance::add_attendance` replicated here, because the domain
     * `Attendance::AddAttendance` has neither rule.
     *  - The "not yet open" window: sign-ins open 24 hours before the occurrence starts. The occurrence's start is a wall-clock
     *    time read in the configured PHP zone, exactly as the controller reads it (`strtotime`); only "now" comes from the
     *    DATABASE clock (`UNIX_TIMESTAMP()`, an absolute instant, so the database's UTC zone does not matter). A refusal answers
     *    `['Status' => 4, 'NotOpen' => true, 'Detail' => <the website's wording>]`.
     *  - `ParkId` is the occurrence's `at_park_id` (0 when none), `ReactivateInactive` is true, `Date` is today while the
     *    occurrence is running, otherwise its first day (`Event::DefaultAttendanceDate`).
     * Domain request keys sent: Token, AttendanceId (0), EventId (0), EventCalendarDetailId, ParkId, KingdomId (0), MundaneId,
     * ClassId, Date, Credits, Persona (''), Note (''), Online, ReactivateInactive (true). The domain re-checks the caller's authority
     * (event edit, or staff with the attendance flag). Returns the FLAT standard status (the new attendance id in `Detail`); -1 when
     * the occurrence is not this event's; 3 when the identical sign-in already exists (re-read after the domain's InvalidParameter);
     * 1 for any other domain refusal of the validated input.
     */
    public function add_occurrence_attendance(string $token, int $event_id, int $occurrence_id, int $player_id, int $class_id, float $credits, bool $online): array
    {
        $cur = $this->occurrence_row($occurrence_id);
        if ($cur === null || (int)$cur['event_id'] !== $event_id) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $startTs = $cur['event_start'] ? (int)strtotime((string)$cur['event_start']) : 0;
        if ($startTs > 0) {
            $this->db->Clear();
            $now = (int)($this->rows($this->db->DataSet('SELECT UNIX_TIMESTAMP() AS now_ts'), 'add_occurrence_attendance')[0]['now_ts'] ?? 0);
            if ($now > 0 && $now < $startTs - 86400) {
                return [
                    'Status' => 4,
                    'Error' => 'Sign-ins are not open',
                    'Detail' => 'Sign-ins for this event can be processed starting on ' . date('D, M j, Y \\a\\t g:i A T', $startTs - 86400) . '.',
                    'NotOpen' => true,
                ];
            }
        }
        $atPark = (int)($cur['at_park_id'] ?? 0);
        $date = Event::DefaultAttendanceDate($cur['event_start'], $cur['event_end']);
        $r = $this->domain_add_attendance([
            'Token' => $token,
            'AttendanceId' => 0,
            'EventId' => 0,
            'EventCalendarDetailId' => $occurrence_id,
            'ParkId' => $atPark > 0 ? $atPark : 0,
            'KingdomId' => 0,
            'MundaneId' => $player_id,
            'ClassId' => $class_id,
            'Date' => $date,
            'Credits' => $credits,
            'Persona' => '',
            'Note' => '',
            'Online' => $online ? 1 : 0,
            'ReactivateInactive' => true,
        ]);
        $flat = self::flat_status($r) + ['Detail' => null];
        if ((int)$flat['Status'] !== 4) {
            return $flat;
        }
        // The domain says InvalidParameter both for the row's unique key and for anything else it refuses. Every input
        // was validated before the call, so only the duplicate, proven by re-reading it, is a conflict; anything else is a failure.
        if ((new ApiDataAttendance())->sign_in_exists('occurrence_id', $occurrence_id, $player_id, $class_id, $date)) {
            return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'This sign-in is already recorded.'];
        }
        error_log('ApiDataEvents::add_occurrence_attendance: the domain refused a validated sign-in: ' . (string)($flat['Detail'] ?? $flat['Error'] ?? ''));

        return ['Status' => 1, 'Error' => 'The sign-in could not be recorded.', 'Detail' => null];
    }

    /** `Attendance::AddAttendance`; protected so a test can make the domain refuse. @param array<string,mixed> $request */
    protected function domain_add_attendance(array $request): array
    {
        $r = (new Attendance())->AddAttendance($request);

        return is_array($r) ? $r : ['Status' => 1, 'Error' => '', 'Detail' => null];
    }

    /**
     * `EventPlanning::ReconcilePastAttendance`: moves an occurrence's past-dated sign-ins to a new, non-current occurrence.
     * The domain has no transaction, compares "past" with the PHP date (a legacy path this wrapper cannot change) and calls the
     * geocoder through CreateEventDetails when the occurrence has an address; the route requires an Idempotency-Key.
     * Its answers are mixed: a refusal is flat, "nothing to reconcile" nests a flat status under `Status`, and success nests
     * `Success()` too, so the status is normalised here. Request keys sent: Token, EventId, EventCalendarDetailId. Returns the
     * FLAT standard status, with the new occurrence id as `Detail` on success.
     */
    public function reconcile_past_attendance(string $token, int $event_id, int $occurrence_id): array
    {
        $r = (new EventPlanning())->ReconcilePastAttendance([
            'Token' => $token,
            'EventId' => $event_id,
            'EventCalendarDetailId' => $occurrence_id,
        ]);
        if (self::status_of($r) !== 0) {
            $inner = is_array($r) && is_array($r['Status'] ?? null) ? $r['Status'] : $r;
            return self::flat_status($inner);
        }
        $new = (int)($r['NewEventCalendarDetailId'] ?? 0);

        return $new > 0 ? Success($new) : ['Status' => 1, 'Error' => 'The reconciliation did not report the new occurrence.', 'Detail' => null];
    }

    /** The integer status of a domain answer, flat (`Status => int`) or nested (`Status => ['Status' => int]`); 1 when unreadable. */
    private static function status_of($r): int
    {
        if (!is_array($r)) {
            return 1;
        }
        $s = $r['Status'] ?? 1;
        if (is_array($s)) {
            $s = $s['Status'] ?? 1;
        }

        return is_numeric($s) ? (int)$s : 1;
    }

    /** A domain failure as the flat standard shape (the domain's own when it is flat already). */
    private static function flat_status($r): array
    {
        if (is_array($r) && isset($r['Status']) && !is_array($r['Status'])) {
            return $r;
        }

        return ['Status' => self::status_of($r), 'Error' => '', 'Detail' => null];
    }

    /** `\`, `%` and `_` are literal in a LIKE pattern built from caller text (the value itself is bound). */
    private static function likeEscape(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }

    /** Rows of a result set; a failed query (db->query never returns false) is an exception, never "no rows". */
    private function rows($rs, string $what): array
    {
        return ApiDb::rows_of($rs, 'ApiDataEvents::' . $what);
    }
}
