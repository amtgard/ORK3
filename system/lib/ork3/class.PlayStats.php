<?php

/**
 * Anonymous daily counts of park searches on play.amtgard.com
 * (db-migrations/2026-12-27-play-search-tally.sql).
 *
 * Record() is public: the play site calls it through the JSON service without a
 * token, so every value is checked against a fixed list or range. Summary() has
 * no $request parameter on purpose, which keeps it off the JSON service; the
 * report controller limits it to ORK admins.
 */
class PlayStats extends Ork3
{
    public const METHODS = array('geolocation', 'link', 'typed');
    public const FAILURES = array('no_results', 'place_not_found', 'location_denied', 'location_unavailable', 'error');
    public const CLICK_TYPES = array('park_page', 'kingdom_page', 'directions', 'map_pin');

    /** Most different empty areas kept per day, so the public call cannot fill the table. */
    private const MAX_AREAS_PER_DAY = 500;

    /** Most areas named per report view: each one is a Google request the reader waits for. */
    private const MAX_LOOKUPS = 25;

    /**
     * Count one thing that happened. The JSON service requires every key to be
     * sent (unused ones empty) and drops any key with an underscore in its name.
     *   step      started | success | clicked | one of FAILURES, with `method`
     *   step      park_click, with `click` and `park`
     *   latitude, longitude   only used with no_results
     */
    public function Record($request)
    {
        $step      = $request['step'] ?? '';
        $method    = $request['method'] ?? '';
        $clickType = $request['click'] ?? '';
        $parkId    = $request['park'] ?? '';
        $latitude  = $request['latitude'] ?? '';
        $longitude = $request['longitude'] ?? '';

        if ($step === 'park_click') {
            if (!in_array($clickType, self::CLICK_TYPES, true) || !is_numeric($parkId) || !valid_id((int)$parkId)) {
                return InvalidParameter('Unknown click.');
            }
            // INSERT ... SELECT so only parks that exist are counted.
            $this->db->Clear();
            $this->db->park_id = (int)$parkId;
            $this->db->click_type = $clickType;
            $this->db->Execute(
                "INSERT INTO " . DB_PREFIX . "play_click_tally (day, park_id, click_type, clicks)
                 SELECT CURDATE(), park_id, :click_type, 1 FROM " . DB_PREFIX . "park WHERE park_id = :park_id
                 ON DUPLICATE KEY UPDATE clicks = clicks + 1"
            );
            $this->db->Clear();
            return Success();
        }

        $steps = array_merge(array('started', 'success', 'clicked'), self::FAILURES);
        if (!in_array($step, $steps, true) || !in_array($method, self::METHODS, true)) {
            return InvalidParameter('Unknown search step.');
        }
        $this->db->Clear();
        $this->db->method = $method;
        $this->db->step = $step;
        $this->db->Execute(
            "INSERT INTO " . DB_PREFIX . "play_search_tally (day, method, step, searches)
             VALUES (CURDATE(), :method, :step, 1)
             ON DUPLICATE KEY UPDATE searches = searches + 1"
        );
        $this->db->Clear();

        if ($step === 'no_results' && is_numeric($latitude) && is_numeric($longitude)
            && abs((float)$latitude) <= 90 && abs((float)$longitude) <= 180) {
            $this->recordGap(round((float)$latitude, 1), round((float)$longitude, 1));
        }
        return Success();
    }

    private function recordGap(float $latitude, float $longitude): void
    {
        $table = DB_PREFIX . 'play_gap_tally';
        $r = $this->db->query("SELECT COUNT(*) AS c FROM {$table} WHERE day = CURDATE()");
        $full = $r !== false && $r->next() && (int)$r->c >= self::MAX_AREAS_PER_DAY;
        $where = sprintf('day = CURDATE() AND latitude = %.1F AND longitude = %.1F', $latitude, $longitude);
        if ($full) {
            $this->db->Execute("UPDATE {$table} SET searches = searches + 1 WHERE {$where}");
            return;
        }
        $this->db->Execute(sprintf(
            "INSERT INTO {$table} (day, latitude, longitude, searches) VALUES (CURDATE(), %.1F, %.1F, 1)
             ON DUPLICATE KEY UPDATE searches = searches + 1",
            $latitude,
            $longitude
        ));
    }

    /** Everything Reports/play_amtgard shows, for the last $days days including today. */
    public function Summary($days = 30)
    {
        $days  = max(1, min(366, (int)$days));
        $since = 'day > DATE_SUB(CURDATE(), INTERVAL ' . $days . ' DAY)';
        $this->db->Clear();

        $empty   = array_fill_keys(array_merge(array('started', 'success', 'clicked'), self::FAILURES), 0);
        $methods = array_fill_keys(self::METHODS, $empty);
        $daily   = array();
        $r = $this->db->query("SELECT day, method, step, searches FROM " . DB_PREFIX . "play_search_tally WHERE {$since} ORDER BY day");
        while ($r !== false && $r->next()) {
            if (!isset($methods[$r->method][$r->step])) {
                continue;
            }
            $methods[$r->method][$r->step] += (int)$r->searches;
            $daily[$r->day] = $daily[$r->day] ?? $empty;
            $daily[$r->day][$r->step] += (int)$r->searches;
        }
        $total = $empty;
        foreach ($methods as $counts) {
            foreach ($counts as $step => $n) {
                $total[$step] += $n;
            }
        }

        $parks = array();
        $r = $this->db->query(
            "SELECT t.park_id, p.name AS park_name, k.name AS kingdom_name, t.click_type, SUM(t.clicks) AS clicks
               FROM " . DB_PREFIX . "play_click_tally t
               JOIN " . DB_PREFIX . "park p ON p.park_id = t.park_id
               LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
              WHERE t.{$since}
              GROUP BY t.park_id, p.name, k.name, t.click_type"
        );
        while ($r !== false && $r->next()) {
            $id = (int)$r->park_id;
            $parks[$id] = $parks[$id] ?? array('ParkId' => $id, 'ParkName' => $r->park_name, 'KingdomName' => $r->kingdom_name, 'Total' => 0)
                + array_fill_keys(self::CLICK_TYPES, 0);
            $parks[$id][$r->click_type] = (int)$r->clicks;
            $parks[$id]['Total'] += (int)$r->clicks;
        }
        usort($parks, fn ($a, $b) => $b['Total'] <=> $a['Total']);

        return array(
            'Days'    => $days,
            'Total'   => self::Outcomes($total),
            'Methods' => array_map(array(self::class, 'Outcomes'), $methods),
            'Daily'   => array_map(array(self::class, 'Outcomes'), $daily),
            'Parks'   => $parks,
            'Gaps'    => $this->gaps($since),
        );
    }

    /**
     * Add the derived counts: `failed` (search ended without parks), `no_click`
     * (parks shown, none opened) and `left_early` (no ending was ever recorded,
     * e.g. the location prompt was ignored).
     */
    public static function Outcomes(array $counts): array
    {
        $failed = 0;
        foreach (self::FAILURES as $step) {
            $failed += $counts[$step];
        }
        // A search can end after midnight, so a single day may not balance.
        return $counts + array(
            'failed'     => $failed,
            'no_click'   => max(0, $counts['success'] - $counts['clicked']),
            'left_early' => max(0, $counts['started'] - $counts['success'] - $failed),
        );
    }

    private function gaps(string $since): array
    {
        $gaps = array();
        $r = $this->db->query(
            "SELECT g.latitude, g.longitude, SUM(g.searches) AS searches, a.city, a.province, a.postal_code
               FROM " . DB_PREFIX . "play_gap_tally g
               LEFT JOIN " . DB_PREFIX . "play_area a ON a.latitude = g.latitude AND a.longitude = g.longitude
              WHERE g.{$since}
              GROUP BY g.latitude, g.longitude, a.city, a.province, a.postal_code
              ORDER BY searches DESC, g.latitude, g.longitude LIMIT 100"
        );
        while ($r !== false && $r->next()) {
            $gaps[] = array('Latitude' => (float)$r->latitude, 'Longitude' => (float)$r->longitude, 'Searches' => (int)$r->searches,
                'City' => $r->city, 'Province' => (string)$r->province, 'PostalCode' => (string)$r->postal_code,
                'ParkId' => 0, 'ParkName' => '', 'Miles' => null);
        }
        if (count($gaps) === 0) {
            return $gaps;
        }
        $gaps = $this->namePlaces($gaps);
        // The nearest active park tells a reader roughly where the area is.
        $r = $this->db->query("SELECT park_id, name, latitude, longitude FROM " . DB_PREFIX . "park WHERE active = 'Active' AND latitude <> 0 AND longitude <> 0");
        while ($r !== false && $r->next()) {
            foreach ($gaps as &$gap) {
                $miles = self::Miles($gap['Latitude'], $gap['Longitude'], (float)$r->latitude, (float)$r->longitude);
                if ($gap['Miles'] === null || $miles < $gap['Miles']) {
                    $gap['Miles']    = $miles;
                    $gap['ParkId']   = (int)$r->park_id;
                    $gap['ParkName'] = $r->name;
                }
            }
            unset($gap);
        }
        return $gaps;
    }

    /**
     * Look up areas that have no saved name yet, busiest first, then join areas
     * that turn out to be the same place. An area still unnamed has City null.
     */
    private function namePlaces(array $gaps): array
    {
        $lookups = 0;
        $places  = array();
        foreach ($gaps as $gap) {
            if ($gap['City'] === null && $lookups < self::MAX_LOOKUPS) {
                $lookups++;
                $place = self::PlaceFromGeocode($this->reverseGeocode($gap['Latitude'], $gap['Longitude']));
                if ($place === null) {
                    // Google is refusing or unreachable; try again on the next view.
                    $lookups = self::MAX_LOOKUPS;
                } else {
                    $this->savePlace($gap['Latitude'], $gap['Longitude'], $place);
                    $gap = $place + $gap;
                }
            }
            $named = (string)$gap['City'] . $gap['Province'] . $gap['PostalCode'] !== '';
            $key   = $named
                ? "{$gap['City']}|{$gap['Province']}|{$gap['PostalCode']}"
                : "{$gap['Latitude']},{$gap['Longitude']}";
            if (isset($places[$key])) {
                $places[$key]['Searches'] += $gap['Searches'];
            } else {
                $places[$key] = $gap;
            }
        }
        $places = array_values($places);
        usort($places, fn ($a, $b) => $b['Searches'] <=> $a['Searches']);
        return $places;
    }

    /** Google's raw reply for a point, or '' when there was none. */
    protected function reverseGeocode(float $latitude, float $longitude): string
    {
        $details = Common::Geocode('', '', '', '', sprintf('%.1F,%.1F', $latitude, $longitude));
        return is_array($details) ? (string)($details['Geocode'] ?? '') : '';
    }

    private function savePlace(float $latitude, float $longitude, array $place): void
    {
        $this->db->Clear();
        $this->db->city = mb_substr($place['City'], 0, 100);
        $this->db->province = mb_substr($place['Province'], 0, 100);
        $this->db->postal_code = mb_substr($place['PostalCode'], 0, 20);
        $this->db->Execute(sprintf(
            "INSERT IGNORE INTO " . DB_PREFIX . "play_area (latitude, longitude, city, province, postal_code)
             VALUES (%.1F, %.1F, :city, :province, :postal_code)",
            $latitude,
            $longitude
        ));
        $this->db->Clear();
    }

    /**
     * City, state/province and postal code from a Google reverse-geocode reply.
     * Null when Google did not answer the question. The best match is often a
     * road with no city, so every match is searched, and a county stands in
     * where there is no city at all.
     */
    public static function PlaceFromGeocode(string $json): ?array
    {
        $reply = json_decode($json, true);
        if (!in_array($reply['status'] ?? '', array('OK', 'ZERO_RESULTS'), true)) {
            return null;
        }
        $found = array();
        foreach ($reply['results'] ?? array() as $result) {
            foreach ($result['address_components'] ?? array() as $part) {
                foreach ($part['types'] ?? array() as $type) {
                    $found[$type] = $found[$type] ?? (string)$part['long_name'];
                }
            }
        }
        $city = '';
        foreach (array('locality', 'postal_town', 'administrative_area_level_3', 'administrative_area_level_2') as $type) {
            if (isset($found[$type])) {
                $city = $found[$type];
                break;
            }
        }
        return array(
            'City'       => $city,
            'Province'   => $found['administrative_area_level_1'] ?? '',
            'PostalCode' => $found['postal_code'] ?? '',
        );
    }

    private static function Miles(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;
        return 3959 * 2 * asin(min(1.0, sqrt($a)));
    }
}
