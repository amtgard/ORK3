<?php

class Map extends Ork3
{
    public function __construct()
    {
        parent::__construct();
        $this->park = new yapo($this->db, DB_PREFIX . 'park');
    }

    public function Geocode($request)
    {
        return $this->_geocode_thunk(Common::Geocode($request['address'], $request['$city'], $request['$state'], $request['$postal_code']));

    }

    /**
     * A typed place ("Ottawa", "78701", "Austin, TX") to a point on the map, for
     * the front door's park finder. Public; no token.
     *
     * Two sources, cheapest first:
     *   1. Open-Meteo's place search, the service the ORK already takes its
     *      weather from: free, no key. Knows cities, "City, State" and many
     *      postal codes.
     *   2. Google geocoding, only when (1) finds nothing AND a key is configured:
     *      billed per lookup, but it knows what (1) does not, Canadian postal
     *      codes among them.
     * The text is bounded, an answer (or the lack of one) is cached under the
     * normalized text, and one address may ask for 30 uncached places an hour.
     *
     * @param array $request [ 'place' => string ]
     * @return array Status, plus Latitude, Longitude and Label when found
     */
    public function LocatePlace($request)
    {
        $place = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) ($request['place'] ?? '')));
        $place = trim(preg_replace('/\s+/', ' ', $place));
        if (strlen($place) < 2 || strlen($place) > 120) {
            return array('Status' => InvalidParameter('Enter a city, region or postal code.'));
        }

        // A Canadian postal code is answered from a table shipped with the code
        // (the free geocoder below does not know them): no outside request, so it
        // is neither rate-limited nor cached. Checked before the cache, which
        // may still hold "not found" for the same text from an earlier lookup.
        $postal = self::CanadianPostalArea($place);
        if ($postal !== null) {
            return array('Status' => Success()) + $postal;
        }

        $cache = isset(Ork3::$Lib->ghettocache) ? Ork3::$Lib->ghettocache : null;
        $key   = md5(strtolower($place));
        if ($cache !== null) {
            $hit = $cache->get(__CLASS__ . '.' . __FUNCTION__, $key, 7 * 86400);
            if (is_array($hit)) {
                return $hit;
            }
        }

        // Common's constructor is what creates the rate-limit table handle.
        new Common();
        if (!Common::RateLimit('finder-place', 30, '+1 hour')) {
            return array('Status' => InvalidParameter('Too many searches from here just now. Please try again later.'));
        }

        $found = $this->_place_from_open_meteo($place);
        if ($found === null && defined('GOOGLE_MAPS_ACCESS_API_KEY') && (string) GOOGLE_MAPS_ACCESS_API_KEY !== '') {
            $found = $this->_place_from_google($place);
        }

        if ($found === null) {
            $response = array('Status' => InvalidParameter('We could not find that place. Try a city and state or province.'));
        } else {
            $response = array('Status' => Success()) + $found;
        }
        if ($cache !== null) {
            // Re-arm the lifetime for this key: a miss is remembered for an hour only.
            $cache->get(__CLASS__ . '.' . __FUNCTION__, $key, $found === null ? 3600 : 7 * 86400);
            $cache->cache(__CLASS__ . '.' . __FUNCTION__, $key, $response);
        }
        return $response;
    }

    /**
     * A Canadian postal code ("K1S 4Z4", "k1s4z4", or just "K1S") to the centre
     * of its forward sortation area, the district its first three characters
     * name. That is a neighbourhood in a city and a wider area in the country:
     * close enough to answer "which parks are near me".
     *
     * @return array{Latitude: float, Longitude: float, Label: string}|null null
     *         when the text is not a Canadian postal code or the area is unknown
     */
    public static function CanadianPostalArea(string $place): ?array
    {
        // Canadian codes never use D, F, I, O, Q or U, and never start with W or Z.
        if (!preg_match('/^([ABCEGHJ-NPRSTVXY]\d[ABCEGHJ-NPRSTV-Z])(?:[ -]?\d[ABCEGHJ-NPRSTV-Z]\d)?$/i', trim($place), $m)) {
            return null;
        }
        $fsa  = strtoupper($m[1]);
        $file = __DIR__ . '/data/ca-postal-fsa.tsv';
        $fh   = is_readable($file) ? fopen($file, 'r') : false;
        if ($fh === false) {
            return null;
        }
        $found = null;
        while (($line = fgets($fh)) !== false) {
            if (strncmp($line, $fsa . "\t", 4) !== 0) {
                continue;
            }
            $cols = explode("\t", rtrim($line, "\r\n"));
            if (count($cols) >= 5 && is_numeric($cols[1]) && is_numeric($cols[2])) {
                $found = array(
                    'Latitude'  => (float) $cols[1],
                    'Longitude' => (float) $cols[2],
                    'Label'     => $cols[3] !== '' ? $cols[3] . ', ' . $cols[4] : $fsa . ', ' . $cols[4],
                );
            }
            break;
        }
        fclose($fh);
        return $found;
    }

    /** @return array{Latitude: float, Longitude: float, Label: string}|null */
    private function _place_from_open_meteo(string $place): ?array
    {
        $url = 'https://geocoding-api.open-meteo.com/v1/search?count=1&language=en&format=json&name=' . rawurlencode($place);
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        ));
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = ($code === 200 && is_string($body)) ? json_decode($body, true) : null;
        $top  = is_array($data) && isset($data['results'][0]) && is_array($data['results'][0]) ? $data['results'][0] : null;
        if ($top === null || !is_numeric($top['latitude'] ?? null) || !is_numeric($top['longitude'] ?? null)) {
            return null;
        }
        $label = implode(', ', array_filter(array(
            (string) ($top['name'] ?? ''), (string) ($top['admin1'] ?? ''), (string) ($top['country_code'] ?? ''),
        ), 'strlen'));
        return array('Latitude' => (float) $top['latitude'], 'Longitude' => (float) $top['longitude'], 'Label' => $label !== '' ? $label : $place);
    }

    /** @return array{Latitude: float, Longitude: float, Label: string}|null */
    private function _place_from_google(string $place): ?array
    {
        try {
            $found = Common::Geocode($place, '', '', '');
        } catch (\Throwable $e) {
            return null;
        }
        $geometry = is_array($found) && !empty($found['Location']) ? json_decode((string) $found['Location'], true) : null;
        $lat = $geometry['location']['lat'] ?? null;
        $lng = $geometry['location']['lng'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }
        return array('Latitude' => (float) $lat, 'Longitude' => (float) $lng, 'Label' => (string) ($found['Address'] ?? $place));
    }

    private function _geocode_thunk($geocode)
    {
        $geocode[ 'Geocode' ] = json_decode($geocode[ 'Geocode' ]);
        $geocode[ 'Location' ] = json_decode($geocode[ 'Location' ]);
        return $geocode;
    }

    public function GetParkLocations($request)
    {
        $key = Ork3::$Lib->ghettocache->key($request);
        if (($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, $key, 300)) !== false) {
            return $cache;
        }

        $this->park->clear();
        $this->park->active = 'Active';
        $locations = array();
        if (valid_id($request['KingdomId'])) {
            $this->park->kingdom_id = $request['KingdomId'];
        }
        $kingdoms = Ork3::$Lib->kingdom->GetKingdoms(array());
        if ($this->park->find()) {
            do {
                $locations[] = array(
                        'Location' => $this->park->location,
                        'ParkId' => $this->park->park_id,
                        'Directions' => $this->park->directions,
                        'Description' => $this->park->description,
                        'HasHeraldry' => $this->park->has_heraldry,
                        'Name' => $this->park->name,
                        'KingdomId' => $this->park->kingdom_id,
                        'KingdomName' => $kingdoms['Kingdoms'][$this->park->kingdom_id]['KingdomName'],
                        'KingdomColor' => $kingdoms['Kingdoms'][$this->park->kingdom_id]['KingdomColor'],
                        'ParentKingdomId' => (int)($kingdoms['Kingdoms'][$this->park->kingdom_id]['ParentKingdomId'] ?? 0),
                        'City' => $this->park->city,
                        'Province' => $this->park->province,
                    );
            } while ($this->park->next());
        }
        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, $key, array('Parks' => $locations));
    }

    /**
     * Park rows for a PUBLIC map of one kingdom, ready to json_encode.
     *
     * Owns the decisions a caller would otherwise have to re-make for itself:
     *  - which parks are plottable (an Active park whose stored Location blob
     *    yields numeric coordinates — the geocoded point, or the bounding
     *    box's northeast corner when geocoding only matched a region);
     *  - how officer-authored Directions/Description are sanitized, which is
     *    CmsSanitizer's call, not the caller's;
     *  - where a park's heraldry image lives.
     * Text that public callers inject as markup is escaped here too, so the
     * array can be embedded verbatim.
     *
     * @param array $request { KingdomId: int }
     * @return array { Parks: array of { name, lat, lng, id, color, city, province, heraldry, dir, desc } }
     */
    public function GetPublicParkMapLocations($request)
    {
        $parks  = array();
        $source = $this->GetParkLocations(array('KingdomId' => isset($request['KingdomId']) ? (int)$request['KingdomId'] : 0));
        foreach ((array)($source['Parks'] ?? array()) as $details) {
            $parkId = (int)($details['ParkId'] ?? 0);
            if ($parkId <= 0) {
                continue;
            }
            $point = self::_map_point($details['Location'] ?? '');
            if ($point === null) {
                continue;
            }
            $heraldry = '';
            if (!empty($details['HasHeraldry']) && isset(Ork3::$Lib->heraldry)) {
                $h = Ork3::$Lib->heraldry->GetHeraldryUrl(array('Type' => 'Park', 'Id' => $parkId));
                if (is_array($h) && !empty($h['Url'])) {
                    $heraldry = (string)$h['Url'];
                }
            }
            $parks[] = array(
                'name'     => htmlspecialchars(ucwords((string)($details['Name'] ?? '')), ENT_QUOTES),
                'lat'      => $point['lat'],
                'lng'      => $point['lng'],
                'id'       => $parkId,
                'color'    => ltrim((string)($details['KingdomColor'] ?? '718096'), '#'),
                'city'     => htmlspecialchars(trim((string)($details['City'] ?? ''))),
                'province' => htmlspecialchars(trim((string)($details['Province'] ?? ''))),
                'heraldry' => $heraldry,
                'dir'      => CmsSanitizer::SafeMarkdown($details['Directions'] ?? ''),
                'desc'     => CmsSanitizer::SafeMarkdown($details['Description'] ?? ''),
            );
        }
        return array('Parks' => $parks);
    }

    /**
     * The plottable coordinate inside a park's stored Location blob, or null
     * when the park has none — the eligibility test for the public map.
     */
    private static function _map_point($locationJson)
    {
        $loc = @json_decode(stripslashes((string)$locationJson));
        if (!$loc) {
            return null;
        }
        $point = isset($loc->location) ? $loc->location
            : (isset($loc->bounds->northeast) ? $loc->bounds->northeast : null);
        if (!$point || !isset($point->lat, $point->lng)
            || !is_numeric($point->lat) || !is_numeric($point->lng)) {
            return null;
        }
        return array('lat' => (float)$point->lat, 'lng' => (float)$point->lng);
    }
}
