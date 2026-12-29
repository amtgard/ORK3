<?php

/**
 * Park queries for API v2 (orkservice/Api/src/V2/Resources/ParksResource.php). New SQL for the Parks family lives
 * here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an underscore
 * in their name, the constructor does no I/O.
 */
class ApiDataParks extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Parks whose name contains $q (case-insensitive), optionally of one kingdom or outside one kingdom, ordered
     * by name then id (with $by_title, the highest park title first) and capped at $limit. Replaces SearchService::Park,
     * whose cache key collided between names sharing a two-letter prefix and which had no cap. Retired parks are
     * included only with $include_inactive (the row carries `active`).
     *
     * LIKE wildcards in $q are escaped, so a `%` or `_` in the text matches itself.
     *
     * @return list<array{park_id:int,name:string,abbreviation:string,kingdom_id:int,kingdom_name:?string,active:string}>
     */
    public function park_search(?string $q, ?int $kingdom_id, ?int $exclude_kingdom_id, bool $include_inactive, bool $by_title, int $limit): array
    {
        $where = [];
        if (!$include_inactive) {
            $where[] = "p.active = 'Active'";
        }
        $this->db->Clear();
        if ($q !== null && $q !== '') {
            $this->db->q = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = 'p.name LIKE :q';
        }
        if ($kingdom_id !== null) {
            $this->db->kid = $kingdom_id;
            $where[] = 'p.kingdom_id = :kid';
        }
        if ($exclude_kingdom_id !== null) {
            $this->db->xkid = $exclude_kingdom_id;
            $where[] = 'p.kingdom_id <> :xkid';
        }
        $rs = $this->db->DataSet(
            'SELECT p.park_id, p.name, p.abbreviation, p.kingdom_id, p.active, k.name AS kingdom_name'
            . ' FROM ' . DB_PREFIX . 'park p'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'parktitle pt ON pt.parktitle_id = p.parktitle_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ($by_title ? ' ORDER BY pt.class DESC, p.name, p.park_id' : ' ORDER BY p.name, p.park_id')
            . ' LIMIT ' . (int)$limit
        );
        $this->assertOk($rs, 'park_search');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = [
                'park_id' => (int)$rs->park_id,
                'name' => (string)$rs->name,
                'abbreviation' => (string)$rs->abbreviation,
                'kingdom_id' => (int)$rs->kingdom_id,
                'kingdom_name' => $rs->kingdom_name === null ? null : (string)$rs->kingdom_name,
                'active' => (string)$rs->active,
            ];
        }
        return $rows;
    }

    /**
     * Upcoming park days within $distance_km of a point, between two dates (both inclusive), nearest date first
     * and then nearest park. Replaces Park::PlayAmtgard, which concatenates every argument into its SQL and
     * ignores the recurrence rule (it treats every park day as weekly).
     *
     * The distance is the great-circle (haversine) distance in kilometres from the point to the park day's own
     * coordinates (an alternate location carries its own; otherwise the park's). Active parks only; a park or day
     * with no coordinates (0, 0) is not "near" anything. The dates come from the canonical recurrence rules
     * (ork_parkday_next_occurrences), the same as the website's park pages.
     *
     * Reads ork_parkday (primary key) joined to ork_park (primary key): both tables hold a few hundred rows, so the
     * query is a bounded scan filtered by a latitude band; the latitude band is applied in SQL before the haversine.
     *
     * @return list<array{park_day_id:int,park_id:int,park_name:string,kingdom_id:int,kingdom_name:?string,date:string,time:string,purpose:string,description:string,online:bool,recurrence:string,distance_km:float}>
     */
    public function nearby_park_days(float $lat, float $lng, float $distance_km, string $from, string $to, int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $fromTs = strtotime($from);
        $toTs = strtotime($to);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1 || $fromTs === false || $toTs === false || $toTs < $fromTs) {
            throw new \InvalidArgumentException('nearby_park_days: bad date range');
        }
        $days = (int)round(($toTs - $fromTs) / 86400) + 1;
        $band = $distance_km / 111.0 + 0.01; // one degree of latitude is about 111 km

        $this->db->Clear();
        $this->db->lat1 = $lat;
        $this->db->lat2 = $lat;
        $this->db->lng = $lng;
        $this->db->latlo = $lat - $band;
        $this->db->lathi = $lat + $band;
        $this->db->dist = $distance_km;
        $rs = $this->db->DataSet(
            'SELECT * FROM ('
            . 'SELECT d.parkday_id, d.park_id, d.recurrence, d.week_of_month, d.week_day, d.month_day, d.start_date, d.week_interval,'
            . ' d.time, d.purpose, d.description, d.online, p.name AS park_name, p.kingdom_id, k.name AS kingdom_name,'
            . ' (6371 * ACOS(LEAST(1, GREATEST(-1, COS(RADIANS(:lat1)) * COS(RADIANS(x.latitude)) * COS(RADIANS(x.longitude) - RADIANS(:lng))'
            . ' + SIN(RADIANS(:lat2)) * SIN(RADIANS(x.latitude)))))) AS distance_km'
            . ' FROM (SELECT sd.parkday_id,'
            . ' CASE WHEN sd.latitude = 0 AND sd.longitude = 0 THEN sp.latitude ELSE sd.latitude END AS latitude,'
            . ' CASE WHEN sd.latitude = 0 AND sd.longitude = 0 THEN sp.longitude ELSE sd.longitude END AS longitude'
            . ' FROM ' . DB_PREFIX . 'parkday sd JOIN ' . DB_PREFIX . 'park sp ON sp.park_id = sd.park_id) x'
            . ' JOIN ' . DB_PREFIX . 'parkday d ON d.parkday_id = x.parkday_id'
            . ' JOIN ' . DB_PREFIX . 'park p ON p.park_id = d.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id'
            . " WHERE p.active = 'Active' AND (x.latitude <> 0 OR x.longitude <> 0) AND x.latitude BETWEEN :latlo AND :lathi"
            . ') near WHERE distance_km <= :dist'
        );
        $this->assertOk($rs, 'nearby_park_days');

        $hits = [];
        while ($rs && $rs->Next()) {
            $pd = [
                'Recurrence' => (string)$rs->recurrence, 'WeekDay' => (string)$rs->week_day, 'WeekOfMonth' => (int)$rs->week_of_month,
                'MonthDay' => (int)$rs->month_day, 'StartDate' => (string)$rs->start_date, 'WeekInterval' => (int)$rs->week_interval,
            ];
            foreach (ork_parkday_next_occurrences($pd, $from, $days, $days) as $date) {
                if ($date > $to) {
                    break;
                }
                $hits[] = [
                    'park_day_id' => (int)$rs->parkday_id,
                    'park_id' => (int)$rs->park_id,
                    'park_name' => (string)$rs->park_name,
                    'kingdom_id' => (int)$rs->kingdom_id,
                    'kingdom_name' => $rs->kingdom_name === null ? null : (string)$rs->kingdom_name,
                    'date' => $date,
                    'time' => (string)$rs->time,
                    'purpose' => (string)$rs->purpose,
                    'description' => (string)$rs->description,
                    'online' => (int)$rs->online === 1,
                    'recurrence' => (string)$rs->recurrence,
                    'distance_km' => round((float)$rs->distance_km, 1),
                ];
            }
        }
        usort($hits, static fn (array $a, array $b): int => [$a['date'], $a['distance_km'], $a['park_day_id']] <=> [$b['date'], $b['distance_km'], $b['park_day_id']]);

        return array_slice($hits, 0, $limit);
    }

    /**
     * The kingdom a park title belongs to, null when there is no such title. Used to prove a title id in a write body
     * belongs to the park's kingdom (CreatePark and SetParkDetails do not check it themselves).
     */
    public function park_title_kingdom(int $park_title_id): ?int
    {
        $this->db->Clear();
        $this->db->tid = $park_title_id;
        $rs = $this->db->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'parktitle WHERE parktitle_id = :tid');
        $this->assertOk($rs, 'park_title_kingdom');

        return ($rs && $rs->Next()) ? (int)$rs->kingdom_id : null;
    }

    /** A park's name, abbreviation and kingdom straight from the table, null when there is no such park. @return array{name:string,abbreviation:string,kingdom_id:int}|null */
    public function park_identity(int $park_id): ?array
    {
        $this->db->Clear();
        $this->db->pid = $park_id;
        $rs = $this->db->DataSet('SELECT name, abbreviation, kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = :pid');
        $this->assertOk($rs, 'park_identity');

        return ($rs && $rs->Next())
            ? ['name' => (string)$rs->name, 'abbreviation' => (string)$rs->abbreviation, 'kingdom_id' => (int)$rs->kingdom_id]
            : null;
    }

    /** Whether another park of the kingdom already has this exact name (park names are unique per kingdom). */
    public function park_name_taken(int $kingdom_id, string $name, int $exclude_park_id): bool
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $this->db->pname = $name;
        $this->db->xid = $exclude_park_id;
        $rs = $this->db->DataSet('SELECT park_id FROM ' . DB_PREFIX . 'park WHERE kingdom_id = :kid AND name = :pname AND park_id <> :xid LIMIT 1');
        $this->assertOk($rs, 'park_name_taken');

        return (bool)($rs && $rs->Next());
    }

    /** Number of players whose home park is this park (served by the mundane park_id index). */
    public function park_player_count(int $park_id): int
    {
        $this->db->Clear();
        $this->db->pid = $park_id;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'mundane WHERE park_id = :pid');
        $this->assertOk($rs, 'park_player_count');

        return ($rs && $rs->Next()) ? (int)$rs->n : 0;
    }

    /**
     * Park::TransferPark through a wrapper: ids are cast to int, a destination that already has a park of
     * the same name is refused before anything moves (the table's unique key would drop the save silently while the
     * players and officers still moved), and the result is read back, because the domain answers Success when the park
     * did not change. Returns the domain's FLAT status: 0 ok, 3 conflict, anything else as the domain gave it.
     *
     * @param array{Token:string,ParkId:int,KingdomId:int,Abbreviation:string} $request
     */
    public function transfer_park(array $request): array
    {
        $park_id = (int)$request['ParkId'];
        $kingdom_id = (int)$request['KingdomId'];
        $before = $this->park_identity($park_id);
        if ($before === null) {
            return InvalidParameter('There is no such park.');
        }
        if ($this->park_name_taken($kingdom_id, $before['name'], $park_id)) {
            return ProcessingError('The destination kingdom already has a park with this name.');
        }
        $park = new Park();
        $r = $park->TransferPark([
            'Token' => (string)$request['Token'],
            'ParkId' => $park_id,
            'KingdomId' => $kingdom_id,
            'Abbreviation' => (string)($request['Abbreviation'] ?? ''),
        ]);
        if (!is_array($r) || (int)($r['Status'] ?? 1) !== 0) {
            return is_array($r) ? $r : ProcessingError('The park could not be transferred.');
        }
        $after = $this->park_identity($park_id);
        if ($after === null || $after['kingdom_id'] !== $kingdom_id) {
            return ProcessingError('The park was not moved.');
        }

        return $r;
    }

    /**
     * The park day that already holds the table's unique key (park, weekday, month day, purpose, description), other than
     * $exclude_id; null when the key is free. The key is the table's own, so this is the exact condition under which the
     * domain's save is dropped silently. Enum values are the domain's (`None`, `Monday`, `park-day`, ...).
     */
    public function park_day_conflict(int $park_id, string $week_day, int $month_day, string $purpose, string $description, int $exclude_id): ?int
    {
        $this->db->Clear();
        $this->db->pid = $park_id;
        $this->db->wd = $week_day;
        $this->db->md = $month_day;
        $this->db->pur = $purpose;
        $this->db->descr = $description;
        $this->db->xid = $exclude_id;
        $rs = $this->db->DataSet(
            'SELECT parkday_id FROM ' . DB_PREFIX . 'parkday WHERE park_id = :pid AND week_day = :wd AND month_day = :md'
            . ' AND purpose = :pur AND description = :descr AND parkday_id <> :xid LIMIT 1'
        );
        $this->assertOk($rs, 'park_day_conflict');

        return ($rs && $rs->Next()) ? (int)$rs->parkday_id : null;
    }

    /** Whether the park day still exists. */
    public function park_day_exists(int $park_day_id): bool
    {
        $this->db->Clear();
        $this->db->did = $park_day_id;
        $rs = $this->db->DataSet('SELECT parkday_id FROM ' . DB_PREFIX . 'parkday WHERE parkday_id = :did');
        $this->assertOk($rs, 'park_day_exists');

        return (bool)($rs && $rs->Next());
    }

    /**
     * Park::AddParkDay through a wrapper: the domain answers null on success, so the new id is read back by the
     * row's unique values among the rows inserted after the call began. Returns the domain's FLAT status, with the new id
     * as Detail on success; 3 (conflict) when a concurrent request took the table's unique key first, and 1 (internal) when the save was dropped.
     *
     * @param array<string,mixed> $request the domain's AddParkDay request
     */
    public function add_park_day(array $request): array
    {
        $floor = $this->park_day_ceiling();
        $park = new Park();
        $r = $park->AddParkDay($request);
        if (is_array($r) && isset($r['Status'])) {
            return $r; // NoAuthorization()
        }
        $week_day = (string)($request['WeekDay'] ?? 'None');
        if (($request['Recurrence'] ?? '') === 'every-x-weeks' && !empty($request['StartDate'])) {
            $week_day = date('l', strtotime(substr((string)$request['StartDate'], 0, 10)));
        }
        $this->db->Clear();
        $this->db->pid = (int)$request['ParkId'];
        $this->db->afterid = $floor;
        $this->db->wd = $week_day;
        $this->db->md = (int)($request['MonthDay'] ?? 0);
        $this->db->pur = (string)$request['Purpose'];
        $this->db->descr = (string)($request['Description'] ?? '');
        $rs = $this->db->DataSet(
            'SELECT parkday_id FROM ' . DB_PREFIX . 'parkday WHERE park_id = :pid AND parkday_id > :afterid AND week_day = :wd'
            . ' AND month_day = :md AND purpose = :pur AND description = :descr ORDER BY parkday_id DESC LIMIT 1'
        );
        $this->assertOk($rs, 'add_park_day');
        if ($rs && $rs->Next()) {
            return Success((int)$rs->parkday_id);
        }

        // No row appeared. Either a concurrent request took the unique key first (a conflict) or the save was dropped
        // without a word: an alternate location whose address lookup returned nothing leaves the new row's coordinates
        // NULL, which the NOT NULL columns refuse. The second is not the caller's doing, so it is an internal error.
        if ($this->park_day_conflict((int)$request['ParkId'], $week_day, (int)($request['MonthDay'] ?? 0), (string)$request['Purpose'], (string)($request['Description'] ?? ''), 0) !== null) {
            return ProcessingError('A park day with the same weekday, month day, purpose and description already exists.');
        }

        return ['Status' => 1, 'Error' => 'The park day could not be saved.', 'Detail' => 'The save was dropped by the database; an alternate location needs a working address lookup.'];
    }

    /**
     * Park::RemoveParkDay through a wrapper: the domain answers 403 for a day that does not exist (its existence
     * test is misparenthesised), so a refusal for a day that is gone is reported as -1 (not found). The caller's policy has
     * already proved the day existed, so this only covers a delete that raced another.
     */
    public function remove_park_day(array $request): array
    {
        $park = new Park();
        $r = $park->RemoveParkDay($request);
        if (is_array($r) && (int)($r['Status'] ?? 0) !== 0 && !$this->park_day_exists((int)$request['ParkDayId'])) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }

        return is_array($r) ? $r : ProcessingError('The park day could not be removed.');
    }

    /** One officer seat of a park: its holder (0 when vacant). Null when the park has no such seat. @return array{officer_id:int,mundane_id:int}|null */
    public function park_officer_seat(int $park_id, string $role): ?array
    {
        $this->db->Clear();
        $this->db->pid = $park_id;
        $this->db->role = $role;
        $rs = $this->db->DataSet('SELECT officer_id, mundane_id FROM ' . DB_PREFIX . 'officer WHERE park_id = :pid AND role = :role AND kingdom_id > 0 LIMIT 1');
        $this->assertOk($rs, 'park_officer_seat');

        return ($rs && $rs->Next()) ? ['officer_id' => (int)$rs->officer_id, 'mundane_id' => (int)$rs->mundane_id] : null;
    }

    /**
     * Park::SetOfficer through a wrapper: the domain answers `[]` on success and does nothing, silently, when the
     * park has no such seat or the seat's grant row is missing, so the seat is read before and after. Returns a FLAT
     * status: 0 on success; 3 (conflict) when the seat does not exist or could not be filled; 5 as the domain gave it.
     * KingdomId is never sent: the domain derives it from the park.
     *
     * @param array{Token:string,ParkId:int,MundaneId:int,Role:string} $request
     */
    public function set_park_officer(array $request): array
    {
        $park_id = (int)$request['ParkId'];
        $role = (string)$request['Role'];
        $player = (int)$request['MundaneId'];
        if ($this->park_officer_seat($park_id, $role) === null) {
            return ProcessingError('This park has no ' . $role . ' seat.');
        }
        $park = new Park();
        $r = $park->SetOfficer(['Token' => (string)$request['Token'], 'ParkId' => $park_id, 'MundaneId' => $player, 'Role' => $role]);
        if (is_array($r) && isset($r['Status']) && (int)$r['Status'] !== 0) {
            return $r;
        }
        $seat = $this->park_officer_seat($park_id, $role);
        if ($seat === null || $seat['mundane_id'] !== $player) {
            return ProcessingError('The ' . $role . ' seat could not be filled.');
        }

        return Success();
    }

    /**
     * Park::VacateOfficer through a wrapper: `[]` on success. A seat that is already vacant, or does not exist,
     * is a success (the park has no holder of that office either way). Returns a FLAT status.
     *
     * @param array{Token:string,ParkId:int,Role:string} $request
     */
    public function vacate_park_officer(array $request): array
    {
        $park = new Park();
        $r = $park->VacateOfficer(['Token' => (string)$request['Token'], 'ParkId' => (int)$request['ParkId'], 'Role' => (string)$request['Role']]);
        if (is_array($r) && isset($r['Status']) && (int)$r['Status'] !== 0) {
            return $r;
        }

        return Success();
    }

    /** The highest park day id (0 for an empty table): the position an AddParkDay read-back starts after. */
    private function park_day_ceiling(): int
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT COALESCE(MAX(parkday_id), 0) AS top FROM ' . DB_PREFIX . 'parkday');
        $this->assertOk($rs, 'park_day_ceiling');

        return ($rs && $rs->Next()) ? (int)$rs->top : 0;
    }

    /** A failed query never returns false (db->query() contract): read the SQLSTATE and throw. */
    private function assertOk($rs, string $what): void
    {
        ApiDb::assert_ok($rs, 'ApiDataParks::' . $what);
    }
}
