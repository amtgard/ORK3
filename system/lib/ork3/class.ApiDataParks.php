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
     * by name then id and capped at $limit. Replaces SearchService::Park, whose cache key collided between names
     * sharing a two-letter prefix and which had no cap. Retired parks are included (the row carries `active`).
     *
     * LIKE wildcards in $q are escaped, so a `%` or `_` in the text matches itself.
     *
     * @return list<array{park_id:int,name:string,abbreviation:string,kingdom_id:int,kingdom_name:?string,active:string}>
     */
    public function park_search(?string $q, ?int $kingdom_id, ?int $exclude_kingdom_id, int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $where = [];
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
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY p.name, p.park_id'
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

    /** A failed query never returns false (db->query() contract): read the SQLSTATE and throw. */
    private function assertOk($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataParks::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
