<?php

/*************************************************************************
 * FinderStats — how the front door's park finder is being used.
 *
 * The finder (blocks/park_finder.tpl, FinderAjax/near) is the front door's
 * main action: a newcomer says where they are and is shown the parks nearby.
 * This keeps a per-day tally of those searches so the people running
 * recruitment can see whether it is used, how often it finds a park close by,
 * and WHERE people search from that has no park near them — the map of where
 * a new chapter would find players.
 *
 * Storage (ork_finder_search, db-migrations/2026-11-28-finder-search-tally.sql):
 * one counter row per (day, method, map cell, nearest-park band).
 *
 * PRIVACY: the only thing kept about a visitor is a map cell. Cell() snaps the
 * search point to a half-degree grid — cells roughly 35 miles across — before
 * anything is written. No account, no address, no precise point, and nothing
 * that links one search to another.
 *
 * BEST-EFFORT WRITE, like CmsView: Record() never fails the search it is
 * called from. A missing table (migration not applied) is skipped silently.
 *
 * LOAD-ORDER NOTE: 'FinderStats' sorts after 'CmsBase', whose row helpers
 * (_firstRow/_eachRow/_tableExists) it borrows.
 *************************************************************************/

class FinderStats extends CmsBase
{
    /** Grid size in degrees. Half a degree of latitude is about 35 miles. */
    public const CELL_DEGREES = 0.5;

    /** Beyond this many miles a park does not count as "near". */
    public const FAR_MILES = 100;

    private const TABLE = 'finder_search';

    /**
     * The map cell a point falls in, named by its south-west corner (always a
     * multiple of CELL_DEGREES, so it fits the table's one decimal place).
     *
     * @return array{lat:float,lng:float}
     */
    public static function Cell($lat, $lng)
    {
        $corner = function ($v) {
            return round(floor(((float)$v) / self::CELL_DEGREES) * self::CELL_DEGREES, 1);
        };
        return array('lat' => $corner($lat), 'lng' => $corner($lng));
    }

    /**
     * Which band the nearest park falls in.
     *
     * @param float|null $nearestMiles distance to the closest park, null when none was found
     * @return string '25' | '50' | '100' | 'none'
     */
    public static function Band($nearestMiles)
    {
        if ($nearestMiles === null || !is_numeric($nearestMiles) || (float)$nearestMiles > self::FAR_MILES) {
            return 'none';
        }
        $miles = (float)$nearestMiles;
        if ($miles <= 25) {
            return '25';
        }
        return $miles <= 50 ? '50' : '100';
    }

    /**
     * Count one finder search. Crawlers and non-GET requests are not counted
     * (the same policy as page views).
     *
     * @param string     $method       'locate' (the browser's location) | 'typed' (a place name)
     * @param float      $lat          where the search was centred
     * @param float      $lng
     * @param float|null $nearestMiles distance to the closest park found, or null
     * @return void
     */
    public function Record($method, $lat, $lng, $nearestMiles)
    {
        global $DB;

        try {
            if (!CmsView::IsCountableView(array())) {
                return;
            }
            if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180) {
                return;
            }
            if (!$this->_tableExists(DB_PREFIX . self::TABLE)) {
                return;
            }
            $cell = self::Cell($lat, $lng);

            $DB->Clear();
            // PHP's date, not CURDATE(): PHP runs on Central time and MySQL on UTC.
            $DB->day      = date('Y-m-d');
            $DB->method   = ($method === 'typed') ? 'typed' : 'locate';
            $DB->cell_lat = $cell['lat'];
            $DB->cell_lng = $cell['lng'];
            $DB->nearest  = self::Band($nearestMiles);
            $DB->Execute(
                'INSERT INTO ' . DB_PREFIX . self::TABLE
                . ' (`day`, method, cell_lat, cell_lng, nearest, searches)'
                . ' VALUES (:day, :method, :cell_lat, :cell_lng, :nearest, 1)'
                . ' ON DUPLICATE KEY UPDATE searches = searches + 1'
            );
        } catch (\Throwable $e) {
            // Counting must never break a search.
        }
    }

    /**
     * The tally for the last $days days.
     *
     * @param int $days  window, 1..365
     * @param int $limit how many "nobody nearby" cells to return
     * @return array{Installed:bool,Days:int,Total:int,ByMethod:array<string,int>,
     *               ByBand:array<string,int>,Unserved:array<int,array>}
     *         Unserved rows: Lat, Lng (the cell's centre), Searches, NearestPark,
     *         NearestKingdom, NearestMiles (null when no park has coordinates).
     */
    public function Summary($days = 30, $limit = 25)
    {
        global $DB;

        $days  = max(1, min(365, (int)$days));
        $limit = max(1, min(100, (int)$limit));
        $out   = array(
            'Installed' => false,
            'Days'      => $days,
            'Total'     => 0,
            'ByMethod'  => array('locate' => 0, 'typed' => 0),
            'ByBand'    => array('25' => 0, '50' => 0, '100' => 0, 'none' => 0),
            'Unserved'  => array(),
        );

        try {
            if (!$this->_tableExists(DB_PREFIX . self::TABLE)) {
                return $out;
            }
            $out['Installed'] = true;
            $since = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));

            $DB->Clear();
            $DB->since = $since;
            $rows = $this->_eachRow($DB->DataSet(
                'SELECT method, nearest, SUM(searches) AS n FROM ' . DB_PREFIX . self::TABLE
                . ' WHERE `day` >= :since GROUP BY method, nearest'
            ));
            foreach ($rows as $row) {
                $n = (int)$row['n'];
                $out['Total'] += $n;
                $out['ByMethod'][(string)$row['method']] = ($out['ByMethod'][(string)$row['method']] ?? 0) + $n;
                $out['ByBand'][(string)$row['nearest']]  = ($out['ByBand'][(string)$row['nearest']] ?? 0) + $n;
            }

            $DB->Clear();
            $DB->since = $since;
            $cells = $this->_eachRow($DB->DataSet(
                'SELECT cell_lat, cell_lng, SUM(searches) AS n FROM ' . DB_PREFIX . self::TABLE
                . " WHERE `day` >= :since AND nearest = 'none'"
                . ' GROUP BY cell_lat, cell_lng ORDER BY n DESC, cell_lat, cell_lng LIMIT ' . $limit
            ));
            foreach ($cells as $cell) {
                $lat = (float)$cell['cell_lat'] + self::CELL_DEGREES / 2;
                $lng = (float)$cell['cell_lng'] + self::CELL_DEGREES / 2;
                $near = $this->_nearestPark($lat, $lng);
                $out['Unserved'][] = array(
                    'Lat'            => $lat,
                    'Lng'            => $lng,
                    'Searches'       => (int)$cell['n'],
                    'NearestPark'    => $near === null ? '' : (string)$near['name'],
                    'NearestKingdom' => $near === null ? '' : (string)$near['kingdom_name'],
                    'NearestMiles'   => $near === null ? null : (int)round((float)$near['distance_mi']),
                );
            }
        } catch (\Throwable $e) {
            // Report what was gathered.
        }

        return $out;
    }

    /** The closest active park to a point, at any distance, or null. */
    private function _nearestPark($lat, $lng)
    {
        global $DB;

        // Floats produced here, never request text. LEAST() keeps ACOS in its domain.
        $latSql = sprintf('%.4F', (float)$lat);
        $lngSql = sprintf('%.4F', (float)$lng);
        $DB->Clear();
        return $this->_firstRow($DB->DataSet(
            'SELECT p.name, k.name AS kingdom_name,'
            . " 3959 * ACOS(LEAST(1, COS(RADIANS($latSql)) * COS(RADIANS(p.latitude))"
            . " * COS(RADIANS(p.longitude) - RADIANS($lngSql))"
            . " + SIN(RADIANS($latSql)) * SIN(RADIANS(p.latitude)))) AS distance_mi"
            . ' FROM ' . DB_PREFIX . 'park p'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id'
            . " WHERE p.active = 'Active' AND p.latitude <> 0 AND p.longitude <> 0"
            . ' ORDER BY distance_mi ASC LIMIT 1'
        ));
    }
}
