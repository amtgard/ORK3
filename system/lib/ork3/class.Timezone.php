<?php

/**
 * Works out the timezone of every kingdom, park, park day and event date from
 * what the ORK already stores, and saves it.
 *
 *   kingdom     its seat city
 *   park        its coordinates, else a state with a single timezone, else the kingdom
 *   event date  its site's coordinates, else its park, else its kingdom
 *   park day    only when held 1 km or more from the park: its site's coordinates.
 *               Every other park day stays NULL and uses the park's timezone.
 *
 * The save screens call afterPark(), afterParkDay(), afterEvent() and
 * afterEventDate(); bin/backfill-timezones.php does every row at once. Both go
 * through plan(), which decides and touches nothing, and write(), which saves.
 */
class Timezone extends Ork3
{
    /** A park day nearer than this to its park is at the park. */
    public const SAME_SITE_KM = 1.0;

    public const EVERY_KIND = array('kingdom', 'park', 'parkday', 'event');

    private const TABLES = array(
        'kingdom'  => array('kingdom', 'kingdom_id', true),
        'park'     => array('park', 'park_id', true),
        'parkday'  => array('parkday', 'parkday_id', false),
        'event'    => array('event_calendardetail', 'event_calendardetail_id', true),
    );

    /**
     * kingdom_id => [words its name must contain, timezone, source].
     * 'seat' rows are the seat cities in the Corpora's kingdom boundaries. The
     * 'manual' rows have no seat there and were chosen by hand.
     */
    public const KINGDOMS = array(
        1  => array('Wetlands', 'America/Chicago', 'seat'),                      // College Station, TX
        3  => array('Iron Mountains', 'America/Denver', 'seat'),                 // Denver, CO
        4  => array('Goldenvale', 'America/New_York', 'seat'),                   // Nashua, NH
        5  => array('Neverwinter', 'America/New_York', 'seat'),                  // Lake Worth, FL
        6  => array('Emerald Hills', 'America/Chicago', 'seat'),                 // Duncanville, TX
        7  => array('Burning Lands', 'America/Denver', 'seat'),                  // El Paso, TX
        8  => array('Freeholds', 'America/Chicago', 'manual'),                   // parks span 11 zones; most are Central
        10 => array('Rising Winds', 'America/Indiana/Indianapolis', 'seat'),     // Indianapolis, IN
        11 => array('Golden Plains', 'America/Chicago', 'seat'),                 // Lubbock, TX
        12 => array('Dragonspine', 'America/Denver', 'seat'),                    // Las Cruces, NM
        14 => array('Celestial Kingdom', 'America/Chicago', 'seat'),             // San Antonio, TX
        16 => array('Blackspire', 'America/Los_Angeles', 'seat'),                // Salem, OR
        17 => array('Crystal Groves', 'America/New_York', 'seat'),               // Hagerstown, MD
        18 => array('Desert Winds', 'America/Denver', 'seat'),                   // Salt Lake City, UT
        19 => array('Tal Dagore', 'America/Chicago', 'seat'),                    // Rolla, MO
        20 => array('Northern Lights', 'America/Los_Angeles', 'seat'),           // Redmond, WA
        21 => array('Westmarch', 'America/Los_Angeles', 'seat'),                 // Santa Clara, CA
        22 => array('Rivermoor', 'America/Chicago', 'seat'),                     // Omaha, NE
        24 => array('Winters Edge', 'America/New_York', 'seat'),                 // Knoxville, TN
        25 => array('Viridian Outlands', 'America/Los_Angeles', 'seat'),         // Kennewick, WA
        27 => array('Polaris', 'America/Chicago', 'seat'),                       // Eau Claire, WI
        31 => array('Nine Blades', 'America/Toronto', 'seat'),                   // Peterborough, ON
        34 => array('Golden City', 'America/Chicago', 'manual'),                 // both parks are Central
        36 => array('Northreach', 'America/Anchorage', 'seat'),                  // Anchorage, AK
        38 => array('13 Roads', 'America/Chicago', 'seat'),                      // Bloomington, IL
        39 => array('Crimson Sands', 'America/Phoenix', 'manual'),               // 3 of 5 parks
        40 => array('Painted Skies', 'America/Vancouver', 'manual'),             // all 4 parks are in BC
    );

    /** What the picker offers first. The short names match timezone-labels.js. */
    public const COMMON = array(
        'America/New_York'    => 'Eastern (ET)',
        'America/Chicago'     => 'Central (CT)',
        'America/Denver'      => 'Mountain (MT)',
        'America/Phoenix'     => 'Arizona (MST)',
        'America/Los_Angeles' => 'Pacific (PT)',
        'America/Vancouver'   => 'British Columbia',
        'America/Anchorage'   => 'Alaska (AKT)',
        'Pacific/Honolulu'    => 'Hawaii (HST)',
        'America/Regina'      => 'Saskatchewan (CST)',
        'America/Halifax'     => 'Atlantic (AT)',
        'America/St_Johns'    => 'Newfoundland (NT)',
    );

    /** State or province => [full name, every timezone found in it]. */
    private const STATES = array(
        'AL' => array('Alabama', 'America/Chicago'),
        'AK' => array('Alaska', 'America/Anchorage', 'America/Adak'),
        'AZ' => array('Arizona', 'America/Phoenix', 'America/Denver'),
        'AR' => array('Arkansas', 'America/Chicago'),
        'CA' => array('California', 'America/Los_Angeles'),
        'CO' => array('Colorado', 'America/Denver'),
        'CT' => array('Connecticut', 'America/New_York'),
        'DE' => array('Delaware', 'America/New_York'),
        'DC' => array('District of Columbia', 'America/New_York'),
        'FL' => array('Florida', 'America/New_York', 'America/Chicago'),
        'GA' => array('Georgia', 'America/New_York'),
        'HI' => array('Hawaii', 'Pacific/Honolulu'),
        'ID' => array('Idaho', 'America/Boise', 'America/Los_Angeles'),
        'IL' => array('Illinois', 'America/Chicago'),
        'IN' => array('Indiana', 'America/Indiana/Indianapolis', 'America/Chicago'),
        'IA' => array('Iowa', 'America/Chicago'),
        'KS' => array('Kansas', 'America/Chicago', 'America/Denver'),
        'KY' => array('Kentucky', 'America/New_York', 'America/Chicago'),
        'LA' => array('Louisiana', 'America/Chicago'),
        'ME' => array('Maine', 'America/New_York'),
        'MD' => array('Maryland', 'America/New_York'),
        'MA' => array('Massachusetts', 'America/New_York'),
        'MI' => array('Michigan', 'America/Detroit', 'America/Chicago'),
        'MN' => array('Minnesota', 'America/Chicago'),
        'MS' => array('Mississippi', 'America/Chicago'),
        'MO' => array('Missouri', 'America/Chicago'),
        'MT' => array('Montana', 'America/Denver'),
        'NE' => array('Nebraska', 'America/Chicago', 'America/Denver'),
        'NV' => array('Nevada', 'America/Los_Angeles', 'America/Denver'),
        'NH' => array('New Hampshire', 'America/New_York'),
        'NJ' => array('New Jersey', 'America/New_York'),
        'NM' => array('New Mexico', 'America/Denver'),
        'NY' => array('New York', 'America/New_York'),
        'NC' => array('North Carolina', 'America/New_York'),
        'ND' => array('North Dakota', 'America/Chicago', 'America/Denver'),
        'OH' => array('Ohio', 'America/New_York'),
        'OK' => array('Oklahoma', 'America/Chicago'),
        'OR' => array('Oregon', 'America/Los_Angeles', 'America/Boise'),
        'PA' => array('Pennsylvania', 'America/New_York'),
        'RI' => array('Rhode Island', 'America/New_York'),
        'SC' => array('South Carolina', 'America/New_York'),
        'SD' => array('South Dakota', 'America/Chicago', 'America/Denver'),
        'TN' => array('Tennessee', 'America/New_York', 'America/Chicago'),
        'TX' => array('Texas', 'America/Chicago', 'America/Denver'),
        'UT' => array('Utah', 'America/Denver'),
        'VT' => array('Vermont', 'America/New_York'),
        'VA' => array('Virginia', 'America/New_York'),
        'WA' => array('Washington', 'America/Los_Angeles'),
        'WV' => array('West Virginia', 'America/New_York'),
        'WI' => array('Wisconsin', 'America/Chicago'),
        'WY' => array('Wyoming', 'America/Denver'),
        'AB' => array('Alberta', 'America/Edmonton'),
        'BC' => array('British Columbia', 'America/Vancouver', 'America/Edmonton', 'America/Creston'),
        'MB' => array('Manitoba', 'America/Winnipeg'),
        'NB' => array('New Brunswick', 'America/Moncton'),
        'NL' => array('Newfoundland and Labrador', 'America/St_Johns', 'America/Halifax'),
        'NS' => array('Nova Scotia', 'America/Halifax'),
        'ON' => array('Ontario', 'America/Toronto', 'America/Winnipeg', 'America/Atikokan'),
        'PE' => array('Prince Edward Island', 'America/Halifax'),
        'QC' => array('Quebec', 'America/Toronto', 'America/Halifax', 'America/Blanc-Sablon'),
        'SK' => array('Saskatchewan', 'America/Regina', 'America/Edmonton'),
    );

    // ---- deciding ---------------------------------------------------------

    /**
     * Decide a timezone for every row that needs one.
     *
     * By default only rows with no timezone are considered, so a second run does
     * nothing. Rows of the kinds named in $refresh are worked out again, unless a
     * person chose their timezone.
     *
     * @param list<string> $refresh any of EVERY_KIND
     * @return array{
     *   changes: array<string, array<int, array{0: ?string, 1: ?string}>>,
     *   sources: array<string, array<string, int>>,
     *   unresolved: list<array{0: string, 1: int, 2: string}>,
     *   rejected: list<array{0: string, 1: int, 2: string}>,
     *   skipped: list<string>
     * }
     */
    public function plan(array $kingdoms, array $parks, array $parkdays, array $events, array $refresh = array()): array
    {
        $plan = array(
            'changes'    => array('kingdom' => array(), 'park' => array(), 'parkday' => array(), 'event' => array()),
            'sources'    => array('kingdom' => array(), 'park' => array(), 'parkday' => array(), 'event' => array()),
            'unresolved' => array(),
            'rejected'   => array(),
            'skipped'    => array(),
        );

        // $found is [timezone, source] or null; returns the timezone the row ends up with.
        $settle = function (string $kind, int $id, array $row, callable $find) use (&$plan, $refresh): ?string {
            $zone   = $row['timezone'] ?? null;
            $source = $row['timezone_source'] ?? null;
            if ($source !== 'manual' && ($zone === null || in_array($kind, $refresh, true))) {
                $found = $find();
                // A park day moved back to its park goes back to using the park's.
                if ($found === null && ($kind !== 'parkday' || $zone === null)) {
                    $found = array($zone, $source);
                }
                [$newZone, $newSource] = $found ?? array(null, null);
                if ($newZone !== $zone || $newSource !== $source) {
                    $plan['changes'][$kind][$id] = array($newZone, $newSource);
                }
                [$zone, $source] = array($newZone, $newSource);
            }
            $key = $zone === null ? 'none' : (string)$source;
            $plan['sources'][$kind][$key] = ($plan['sources'][$kind][$key] ?? 0) + 1;
            if ($zone === null && $kind !== 'parkday') {
                $plan['unresolved'][] = array($kind, $id, (string)($row['name'] ?? ''));
            }
            return $zone;
        };
        $site = function (string $kind, int $id, array $row) use (&$plan): ?string {
            [$zone, $why] = self::siteTimezone($row, $kind === 'park');
            if ($why !== null) {
                $plan['rejected'][] = array($kind, $id, $why);
            }
            return $zone;
        };

        $kingdomZone = array();
        foreach ($kingdoms as $id => $row) {
            $kingdomZone[$id] = $settle('kingdom', $id, $row, function () use ($id, $row, &$plan) {
                $known = self::KINGDOMS[$id] ?? null;
                if ($known === null) {
                    return null;
                }
                if (stripos($row['name'], $known[0]) === false) {
                    $plan['skipped'][] = "kingdom $id is \"{$row['name']}\", expected \"{$known[0]}\"";
                    return null;
                }
                return array($known[1], $known[2]);
            });
        }

        $parkZone = array();
        foreach ($parks as $id => $row) {
            $parkZone[$id] = $settle('park', $id, $row, function () use ($id, $row, $site, $kingdomZone) {
                if (($zone = $site('park', $id, $row)) !== null) {
                    return array($zone, 'site');
                }
                $state = self::stateTimezones($row);
                if (count($state) === 1) {
                    return array($state[0], 'state');
                }
                $zone = $kingdomZone[$row['kingdom_id']] ?? null;
                return $zone === null ? null : array($zone, 'kingdom');
            });
        }

        foreach ($parkdays as $id => $row) {
            $settle('parkday', $id, $row, function () use ($id, $row, $site, $parks) {
                $here = self::coordinates($row);
                $park = self::coordinates($parks[$row['park_id']] ?? array());
                if ($here === null || ($park !== null && self::kilometres($here, $park) < self::SAME_SITE_KM)) {
                    return null;
                }
                $zone = $site('parkday', $id, $row);
                return $zone === null ? null : array($zone, 'site');
            });
        }

        foreach ($events as $id => $row) {
            $settle('event', $id, $row, function () use ($id, $row, $site, $parks, $parkZone, $kingdomZone) {
                if (($zone = $site('event', $id, $row)) !== null) {
                    return array($zone, 'site');
                }
                $park = $row['at_park_id'] ?: $row['park_id'];
                if (isset($parkZone[$park])) {
                    return array($parkZone[$park], 'park');
                }
                $zone = $kingdomZone[$row['kingdom_id'] ?: ($parks[$park]['kingdom_id'] ?? 0)] ?? null;
                return $zone === null ? null : array($zone, 'kingdom');
            });
        }
        return $plan;
    }

    /**
     * The timezone at a row's own coordinates: [timezone, null], or [null, why] when
     * its coordinates cannot be trusted, or [null, null] when it has none.
     *
     * Coordinates with no address are left over from one that was removed. An event
     * is then at its park, so they are not used. A park has nothing nearer to fall
     * back on, so $isPark trusts its last known place.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function siteTimezone(array $row, bool $isPark = false): array
    {
        $at = self::coordinates($row);
        if ($at === null) {
            return array(null, null);
        }
        // Older forms demanded an address, so people typed "1". Google put those in
        // Alabama and Santo Domingo.
        $typed = trim(implode(' ', array($row['address'] ?? '', $row['city'] ?? '', $row['province'] ?? '', $row['country'] ?? '')));
        if (!preg_match('/\p{L}/u', $typed) && !($isPark && $typed === '')) {
            return array(null, "no real address (\"$typed\")");
        }
        $zone = TimezoneLookup::at($at[0], $at[1]);
        if ($zone === null) {
            return array(null, sprintf('no timezone at %.4f, %.4f', $at[0], $at[1]));
        }
        $expected = self::stateTimezones($row);
        foreach ($expected as $candidate) {
            if (self::sameClock($zone, $candidate)) {
                return array($zone, null);
            }
        }
        return $expected
            ? array(null, "coordinates are in $zone but the address says \"{$row['province']}\"")
            : array($zone, null);
    }

    /** [lat, lng] from the columns, else from the saved Google geometry, else null. */
    public static function coordinates(array $row): ?array
    {
        $lat = (float)($row['latitude'] ?? 0);
        $lng = (float)($row['longitude'] ?? 0);
        if ($lat == 0.0 || $lng == 0.0) {
            $raw  = (string)($row['geometry'] ?? '');
            // Some rows were stored with their quotes and line breaks still escaped.
            $json = json_decode($raw, true) ?? json_decode(strtr($raw, array('\\n' => "\n", '\\"' => '"')), true);
            $geo  = $json['results'][0]['geometry'] ?? $json;
            $lat  = (float)($geo['location']['lat'] ?? 0);
            $lng  = (float)($geo['location']['lng'] ?? 0);
        }
        return $lat == 0.0 || $lng == 0.0 ? null : array($lat, $lng);
    }

    /** Every timezone found in the row's state or province; empty when it is not one we know. */
    private static function stateTimezones(array $row): array
    {
        $country = strtoupper(trim((string)($row['country'] ?? '')));
        if (!in_array($country, array('', 'US', 'USA', 'U.S.', 'U.S.A.', 'UNITED STATES', 'UNITED STATES OF AMERICA', 'CA', 'CAN', 'CANADA'), true)) {
            return array();
        }
        $state = strtoupper(trim((string)($row['province'] ?? '')));
        foreach (self::STATES as $code => $info) {
            if ($state === $code || $state === strtoupper($info[0])) {
                return array_slice($info, 1);
            }
        }
        return array();
    }

    /** Do two timezones read the same in winter and in summer? */
    private static function sameClock(string $a, string $b): bool
    {
        foreach (array('2025-01-15 12:00', '2025-07-15 12:00') as $when) {
            $utc = new DateTimeImmutable($when, new DateTimeZone('UTC'));
            if ((new DateTimeZone($a))->getOffset($utc) !== (new DateTimeZone($b))->getOffset($utc)) {
                return false;
            }
        }
        return true;
    }

    private static function kilometres(array $a, array $b): float
    {
        $h = sin(deg2rad($b[0] - $a[0]) / 2) ** 2
            + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin(deg2rad($b[1] - $a[1]) / 2) ** 2;
        return 12742 * asin(min(1.0, sqrt($h)));
    }

    // ---- after a save -----------------------------------------------------

    /**
     * A park was created, moved or given to another kingdom: its timezone, its park
     * days' and those of its event dates that have not ended. Past dates keep theirs.
     *
     * Here and below, $choice is what the picker sent: a timezone someone chose, ''
     * for automatic, or null when it was not shown and nothing was chosen.
     */
    public function afterPark(int $park_id, ?string $choice = null): void
    {
        $this->choose('park', $park_id, $choice);
        $this->assign(
            array('park', 'parkday', 'event'),
            "park_id = $park_id",
            "park_id = $park_id",
            self::NOT_OVER . " AND IF(d.at_park_id > 0, d.at_park_id, e.park_id) = $park_id"
        );
    }

    public function afterParkDay(int $parkday_id, ?string $choice = null): void
    {
        $this->choose('parkday', $parkday_id, $choice);
        $this->assign(array('parkday'), '0', "parkday_id = $parkday_id", '0');
    }

    /** An event changed host: its dates that have not ended. */
    public function afterEvent(int $event_id): void
    {
        $this->assign(array('event'), '0', '0', self::NOT_OVER . " AND d.event_id = $event_id");
    }

    public function afterEventDate(int $event_calendardetail_id, ?string $choice = null): void
    {
        $this->choose('event', $event_calendardetail_id, $choice);
        $this->assign(array('event'), '0', '0', "d.event_calendardetail_id = $event_calendardetail_id");
    }

    /**
     * A kingdom's timezone was chosen: also that of the parks and coming event dates
     * that have nothing nearer to go by.
     */
    public function afterKingdom(int $kingdom_id, ?string $choice): void
    {
        if ($choice === null) {
            return;
        }
        $this->choose('kingdom', $kingdom_id, $choice);
        $this->assign(
            array('kingdom', 'park', 'event'),
            "kingdom_id = $kingdom_id",
            '0',
            self::NOT_OVER . " AND e.kingdom_id = $kingdom_id",
            $kingdom_id
        );
    }

    /** False when a request carries a timezone that does not exist. */
    public static function acceptable(array $request): bool
    {
        $choice = $request['Timezone'] ?? '';
        return $choice === '' || in_array($choice, DateTimeZone::listIdentifiers(), true);
    }

    /** Keep someone's choice, or with '' let go of the last one. */
    private function choose(string $kind, int $id, ?string $choice): void
    {
        if ($choice === null || !self::acceptable(array('Timezone' => $choice))) {
            return;
        }
        [$table, $key, $hasModified] = self::TABLES[$kind];
        $set = $choice === ''
            ? "timezone = NULL, timezone_source = NULL"
            : 'timezone = ' . self::literal($choice) . ", timezone_source = 'manual'";
        try {
            $this->db->Clear();
            $ok = $this->db->ExecuteChecked(
                'UPDATE ' . DB_PREFIX . "$table SET $set" . ($hasModified ? ', modified = modified' : '')
                . " WHERE $key = $id" . ($choice === '' ? " AND timezone_source = 'manual'" : '')
            );
            if (!$ok) {
                throw new RuntimeException("Could not save the chosen timezone to $table");
            }
        } catch (Throwable $e) {
            error_log('Timezone not saved: ' . $e->getMessage());
        }
    }

    /**
     * Work out and save these kinds only; the other rows are read to fall back on.
     * The conditions hold ids, which the callers above take as ints. A failure is
     * logged and not shown: the save it follows has already worked. Every kingdom is
     * read, so $kingdom_id names the one that may change.
     */
    private function assign(array $kinds, string $parkWhere, string $parkdayWhere, string $eventWhere, int $kingdom_id = 0): void
    {
        try {
            $plan = $this->plan(...array_merge($this->read($parkWhere, $parkdayWhere, $eventWhere), array($kinds)));
            $plan['changes'] = array_intersect_key($plan['changes'], array_flip($kinds));
            $plan['changes']['kingdom'] = array_intersect_key($plan['changes']['kingdom'] ?? array(), array($kingdom_id => true));
            $this->write($plan);
        } catch (Throwable $e) {
            error_log('Timezone not saved: ' . $e->getMessage());
        }
    }

    // ---- for display ------------------------------------------------------

    /**
     * What the picker shows for a row: the timezone someone chose, or '', and the
     * name of the one in use otherwise, or ''.
     *
     * @return array{chosen: string, automatic: string}
     */
    public function pickerState(string $kind, int $id): array
    {
        [$table, $key] = self::TABLES[$kind];
        $chosen = $this->chosen($kind, array($id))[$id] ?? '';
        $inUse  = $id > 0 && $chosen === '' ? match ($kind) {
            'event'   => $this->forEventDate($id),
            'parkday' => $this->forParkDays(array($id))[$id] ?? null,
            default   => $this->zones("SELECT 1 AS id, timezone AS zone FROM {p}$table WHERE $key = $id")[1] ?? null,
        } : null;
        return array('chosen' => $chosen, 'automatic' => $inUse === null ? '' : self::name($inUse));
    }

    /** @return array<int, string> id => the timezone someone chose, for the rows that have one */
    public function chosen(string $kind, array $ids): array
    {
        [$table, $key] = self::TABLES[$kind];
        $ids = implode(',', array_map('intval', $ids)) ?: '0';
        return $this->zones("SELECT $key AS id, timezone AS zone FROM {p}$table WHERE $key IN ($ids) AND timezone_source = 'manual'");
    }

    /**
     * "PT" on a date, where a page's own labels cannot reach. Same names as timezone-labels.js:
     * a place that never changes its clock keeps its exact code (Phoenix is MST), and one
     * outside North America gets its offset (Berlin is GMT+1). '' without a real date.
     */
    public static function short(?string $timezone, string $at): string
    {
        if (!$timezone || $at === '' || str_starts_with($at, '0000')) {
            return '';
        }
        $on   = fn (string $when) => new DateTime($when, new DateTimeZone($timezone));
        $year = substr($at, 0, 4);
        $code = $on($at)->format('T');
        if ($on($at)->getOffset() >= 0 || !preg_match('/^(AK|H|[ACEMP])[SD]T$/', $code)) {
            return 'GMT' . preg_replace(array('/^[+]00:00$/', '/^([+-])0/', '/:00$/'), array('', '$1', ''), $on($at)->format('P'));
        }
        return $on("$year-01-15")->getOffset() === $on("$year-07-15")->getOffset() ? $code : substr($code, 0, -2) . 'T';
    }

    /** "Eastern (ET)" for anywhere on that clock all year, else the city. */
    public static function name(string $timezone): string
    {
        $clock = fn (string $zone) => array_map(
            fn ($day) => (new DateTime(date('Y') . $day, new DateTimeZone($zone)))->getOffset(),
            array('-01-15', '-07-15')
        );
        if (isset(self::COMMON[$timezone])) {
            return self::COMMON[$timezone];
        }
        foreach (self::COMMON as $common => $name) {
            if ($clock($common) === $clock($timezone)) {
                return $name;
            }
        }
        return str_replace('_', ' ', basename($timezone));
    }

    /** An event date's timezone, or null when unknown. */
    public function forEventDate(int $event_calendardetail_id): ?string
    {
        return $this->forEventDates(array($event_calendardetail_id))[$event_calendardetail_id] ?? null;
    }

    /** @return array<int, string> event_calendardetail_id => timezone, without the unknown ones */
    public function forEventDates(array $event_calendardetail_ids): array
    {
        $ids = implode(',', array_map('intval', $event_calendardetail_ids));
        return $ids === '' ? array() : $this->zones('SELECT d.event_calendardetail_id AS id, COALESCE(d.timezone, a.timezone, p.timezone, k.timezone) AS zone
            FROM {p}event_calendardetail d
            LEFT JOIN {p}event e ON e.event_id = d.event_id
            LEFT JOIN {p}park a ON a.park_id = d.at_park_id
            LEFT JOIN {p}park p ON p.park_id = e.park_id
            LEFT JOIN {p}kingdom k ON k.kingdom_id = e.kingdom_id
            WHERE d.event_calendardetail_id IN (' . $ids . ')');
    }

    /**
     * Give each row its event date's Timezone, null when unknown.
     *
     * @param string $key holds the event_calendardetail_id
     */
    public function addToEvents(array $rows, string $key = 'EventCalendarDetailId'): array
    {
        $zones = $this->forEventDates(array_filter(array_column($rows, $key)));
        foreach ($rows as &$row) {
            $row['Timezone'] = $zones[(int) $row[$key]] ?? null;
        }
        return $rows;
    }

    /** @return array<int, string> parkday_id => timezone, without the unknown ones */
    public function forParkDays(array $parkday_ids): array
    {
        $ids = implode(',', array_map('intval', $parkday_ids));
        return $ids === '' ? array() : $this->zones("SELECT d.parkday_id AS id, COALESCE(d.timezone, p.timezone, k.timezone) AS zone
            FROM {p}parkday d
            JOIN {p}park p ON p.park_id = d.park_id
            LEFT JOIN {p}kingdom k ON k.kingdom_id = p.kingdom_id
            WHERE d.parkday_id IN ($ids)");
    }

    /** @return array<int, string> kingdom_id => timezone, without the unknown ones */
    public function forKingdoms(): array
    {
        return $this->zones('SELECT kingdom_id AS id, timezone AS zone FROM {p}kingdom');
    }

    /** The park's timezone, or the kingdom's when there is no park. */
    public function forHost(int $kingdom_id, int $park_id): ?string
    {
        return $this->zones("SELECT 1 AS id, COALESCE(p.timezone, k.timezone) AS zone
            FROM {p}kingdom k LEFT JOIN {p}park p ON p.park_id = $park_id
            WHERE k.kingdom_id = $kingdom_id")[1] ?? null;
    }

    /** A player's home park's timezone. */
    public function forPlayer(int $mundane_id): ?string
    {
        return $this->zones("SELECT 1 AS id, COALESCE(p.timezone, k.timezone) AS zone
            FROM {p}mundane m
            JOIN {p}park p ON p.park_id = m.park_id
            LEFT JOIN {p}kingdom k ON k.kingdom_id = p.kingdom_id
            WHERE m.mundane_id = $mundane_id")[1] ?? null;
    }

    /** The moment a place's wall time happens. Without a timezone, the server's is used. */
    public static function instant(string $wall, ?string $timezone): int
    {
        try {
            return (new DateTime($wall, $timezone ? new DateTimeZone($timezone) : null))->getTimestamp();
        } catch (Exception $e) {
            return (int) strtotime($wall);
        }
    }

    // ---- "today" -----------------------------------------------------------

    /** Tests set this to the moment they want it to be. */
    public static ?int $now = null;

    /**
     * The date and time in a timezone right now, as 'Y-m-d H:i:s': event times are stored
     * that way, so the two compare as text. Without a timezone, the server's.
     */
    public static function wall(?string $timezone): string
    {
        $now = self::$now ?? time();
        try {
            return (new DateTime("@$now"))->setTimezone(new DateTimeZone($timezone ?: date_default_timezone_get()))->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return date('Y-m-d H:i:s', $now);
        }
    }

    /** The date in a timezone right now. Without one, the server's. */
    public static function today(?string $timezone): string
    {
        return substr(self::wall($timezone), 0, 10);
    }

    /** Today at a park, or in a kingdom when there is no park. */
    public function todayFor(int $park_id, int $kingdom_id = 0): string
    {
        return self::today($this->forPlace($park_id, $kingdom_id));
    }

    /** The park's timezone, else its kingdom's, else the given kingdom's. */
    public function forPlace(int $park_id, int $kingdom_id = 0): ?string
    {
        return $this->zones("SELECT 1 AS id, COALESCE(
                (SELECT COALESCE(p.timezone, k.timezone) FROM {p}park p LEFT JOIN {p}kingdom k ON k.kingdom_id = p.kingdom_id WHERE p.park_id = $park_id),
                (SELECT timezone FROM {p}kingdom WHERE kingdom_id = $kingdom_id)) AS zone")[1] ?? null;
    }

    /** Today in a player's home kingdom, which decides their dues and tests. */
    public function todayForMember(int $mundane_id): string
    {
        return self::today($this->forMember($mundane_id));
    }

    /** The timezone of a player's home kingdom. */
    public function forMember(int $mundane_id): ?string
    {
        return $this->zones("SELECT 1 AS id, k.timezone AS zone
            FROM {p}mundane m JOIN {p}kingdom k ON k.kingdom_id = m.kingdom_id
            WHERE m.mundane_id = $mundane_id")[1] ?? null;
    }

    /**
     * A moment the database stamped with NOW() or CURRENT_TIMESTAMP, which are UTC, as
     * 'Y-m-d H:i:s' in a timezone. Without one, the server's. Not for columns PHP fills in.
     */
    public static function fromUtc(?string $stamp, ?string $timezone): string
    {
        if (!$stamp || str_starts_with($stamp, '0000')) {
            return '';
        }
        return (new DateTime('@' . self::instant($stamp, 'UTC')))
            ->setTimezone(new DateTimeZone($timezone ?: date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    /**
     * Today in each row's own kingdom, as SQL to use in place of CURDATE().
     *
     * @param string $column holds the kingdom id, such as "d.kingdom_id"
     */
    public function todaySql(string $column): string
    {
        $usual = self::today(null);
        $when  = '';
        $dates = array();
        foreach ($this->forKingdoms() as $kingdom_id => $zone) {
            $dates[self::today($zone)][] = (int) $kingdom_id;
        }
        unset($dates[$usual]);
        foreach ($dates as $date => $ids) {
            $when .= " WHEN $column IN (" . implode(',', $ids) . ") THEN '$date'";
        }
        return $when === '' ? "'$usual'" : "(CASE$when ELSE '$usual' END)";
    }

    /**
     * The time right now where each event is, as SQL to compare its times with.
     *
     * @param string $column holds the event date's timezone, such as "cd.timezone"
     */
    public function nowSql(string $column): string
    {
        $usual = self::wall(null);
        $times = array();
        foreach ($this->zones('SELECT MIN(event_calendardetail_id) AS id, timezone AS zone FROM {p}event_calendardetail GROUP BY timezone') as $zone) {
            $times[self::wall($zone)][] = "'" . addslashes($zone) . "'";
        }
        unset($times[$usual]);
        $when = '';
        foreach ($times as $time => $zones) {
            $when .= " WHEN $column IN (" . implode(',', $zones) . ") THEN '$time'";
        }
        return $when === '' ? "'$usual'" : "(CASE$when ELSE '$usual' END)";
    }

    /** A page must not fail for want of a label, so a failure is logged and nothing is known. */
    private function zones(string $sql): array
    {
        try {
            return array_filter(array_column($this->rows('id', str_replace('{p}', DB_PREFIX, $sql)), 'zone', 'id'));
        } catch (Throwable $e) {
            error_log('Timezone not read: ' . $e->getMessage());
            return array();
        }
    }

    // ---- database ---------------------------------------------------------

    /** A day's grace, because the database clock is UTC. */
    private const NOT_OVER = 'd.event_end >= NOW() - INTERVAL 1 DAY';

    /**
     * Everything plan() needs, in the order it takes it. Given conditions, only the
     * matching rows, plus the parks and kingdoms they fall back on.
     */
    public function read(string $parkWhere = '1', string $parkdayWhere = '1', string $eventWhere = '1'): array
    {
        $p = DB_PREFIX;
        $place = 'address, city, province, latitude, longitude, ' . self::geometry() . ', timezone, timezone_source';
        $events = $this->rows('event_calendardetail_id', "SELECT d.event_calendardetail_id, d.event_id, d.at_park_id, d.country,
                d.address, d.city, d.province, d.latitude, d.longitude, " . self::geometry('d.') . ",
                d.timezone, d.timezone_source, e.park_id, e.kingdom_id, e.name
            FROM {$p}event_calendardetail d LEFT JOIN {$p}event e ON e.event_id = d.event_id
            WHERE $eventWhere");
        $days = $this->rows('parkday_id', "SELECT parkday_id, park_id, $place FROM {$p}parkday WHERE $parkdayWhere");
        if ($parkWhere !== '1') {
            $ids = array_merge(array_column($events, 'park_id'), array_column($events, 'at_park_id'), array_column($days, 'park_id'), array(0));
            $parkWhere = "($parkWhere) OR park_id IN (" . implode(',', array_unique(array_map('intval', $ids))) . ')';
        }
        $parks = $this->rows('park_id', "SELECT park_id, kingdom_id, name, $place FROM {$p}park WHERE $parkWhere");
        return array(
            $this->rows('kingdom_id', "SELECT kingdom_id, name, timezone, timezone_source FROM {$p}kingdom"),
            $parks,
            $days,
            $events,
        );
    }

    /** Only the saved Google answer that holds coordinates; most rows need neither. */
    private static function geometry(string $t = ''): string
    {
        return "IF({$t}location LIKE '%lat%', {$t}location, IF({$t}google_geocode LIKE '%lat%', {$t}google_geocode, '')) AS geometry";
    }

    private function rows(string $key, string $sql): array
    {
        $this->db->Clear();
        $rs  = $this->db->DataSet($sql);
        $out = array();
        while ($rs->Next()) {
            $row = $rs->CurrentFieldSet();
            $out[(int)$row[$key]] = $row;
        }
        return $out;
    }

    /**
     * Save a plan. A timezone someone chose in the meantime is left alone, and
     * `modified` keeps its value: these rows were not edited.
     *
     * @throws RuntimeException when a statement fails; run again to finish.
     */
    public function write(array $plan): void
    {
        foreach ($plan['changes'] as $kind => $changes) {
            [$table, $key, $hasModified] = self::TABLES[$kind];
            $groups = array();
            foreach ($changes as $id => $change) {
                $groups[json_encode($change)][] = (int)$id;
            }
            foreach ($groups as $change => $ids) {
                [$zone, $source] = json_decode($change, true);
                foreach (array_chunk($ids, 500) as $chunk) {
                    $this->db->Clear();
                    $ok = $this->db->ExecuteChecked(
                        'UPDATE ' . DB_PREFIX . $table
                        . ' SET timezone = ' . self::literal($zone) . ', timezone_source = ' . self::literal($source)
                        . ($hasModified ? ', modified = modified' : '')
                        . " WHERE $key IN (" . implode(',', $chunk) . ')'
                        . " AND (timezone_source IS NULL OR timezone_source <> 'manual')"
                    );
                    if (!$ok) {
                        throw new RuntimeException("Could not save timezones to $table");
                    }
                }
            }
        }
    }

    private static function literal(?string $value): string
    {
        return $value === null ? 'NULL' : "'" . mysql_real_escape_string($value) . "'";
    }
}
