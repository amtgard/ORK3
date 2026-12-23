<?php

/**
 * Park weather cache backed by Open-Meteo (https://open-meteo.com/).
 *
 * Strategy:
 *   - One row per park in ork_park_weather.
 *   - refresh_due_parks() is the ONLY thing that fetches park weather. Cron
 *     runs it every 30 minutes (bin/refresh-weather.php). It refreshes the
 *     parks whose stored weather is older than their schedule allows: hourly
 *     for a park that meets today, every 90 minutes for every other active
 *     park (see refresh_interval_minutes).
 *   - for_park($id) / for_parks() read the stored row and never fetch. A page
 *     load used to refresh stale parks inline, 30 at a time, oldest first, and
 *     a park page asks for its weather several times: one visitor could wait
 *     through eight Open-Meteo round trips before the page rendered.
 *
 * Attribution: Open-Meteo licenses data under CC-BY 4.0. Templates rendering
 * weather data must include a link to https://open-meteo.com/ next to the
 * displayed values (see the small "ⓘ" attribution link in the UI partials).
 */
class Weather extends Ork3
{
    // Considered "active" if any signin happened in the past N days
    public const ACTIVE_DAYS = 60;

    // Last HTTP status from any Open-Meteo call — lets callers distinguish
    // rate-limit failures (429) from "nothing to do" (no HTTP call made).
    public $last_http_status = 0;

    // Age (minutes) after which the weather PAGE greys out a dormant park's
    // row, and the default freshness of a venue forecast. Park rows are
    // refreshed on the REFRESH_MIN_* schedule below.
    public const STALE_MIN = 90;

    // Refresh schedule: how old a park's stored weather may get before cron
    // fetches it again. A park with an in-person park day or an event today is
    // refreshed hourly ("am I going today?"); every other active park every 90
    // minutes, which keeps its current conditions on the page: with cron every
    // 30 minutes a row is at most about 115 minutes old, inside
    // CURRENT_MAX_AGE_MIN.
    //
    // The schedule was once stretched to 3, 6 and 12 hours for parks meeting
    // later. That hid current conditions on most park pages most of the day
    // and saved requests we had room for: about 275 parks at these intervals
    // is roughly 4,700 locations a day against Open-Meteo's 10,000.
    public const REFRESH_MIN_TODAY = 60;   // meets today
    public const REFRESH_MIN_OTHER = 90;   // every other active park
    // Only "today" changes the schedule, so that is as far as it looks.
    public const SCHEDULE_LOOKAHEAD_DAYS = 0;
    // Cron fires every 30 minutes, never exactly on the minute; without slack a
    // row fetched at :00:05 would miss the :00:02 run an hour later.
    public const REFRESH_SLACK_MIN = 5;

    // Stored weather older than this is not shown at all (a missed day of cron
    // runs, or a park that went dormant).
    public const SERVE_MAX_AGE_MIN = 1560; // 26 hours
    // "Right now" readings (temperature, sky, wind) older than this are blanked
    // on read; the day-by-day forecast in the same row is still good.
    public const CURRENT_MAX_AGE_MIN = 120;

    // Open-Meteo endpoints (no API key required)
    public const URL_FORECAST = 'https://api.open-meteo.com/v1/forecast';
    public const URL_ARCHIVE  = 'https://archive-api.open-meteo.com/v1/archive';

    // Open-Meteo's archive (ERA5) has roughly a 5-day lag — dates closer than
    // this to today don't have archive data yet. We refuse to query for them.
    public const ARCHIVE_LAG_DAYS = 5;

    // Past weather is immutable, but memcached caps TTL at 30 days before
    // it interprets the value as a Unix timestamp. 30 days is fine: cold
    // re-fetches cost essentially nothing and the API is unlimited at our
    // scale (a few thousand calls/year).
    public const ARCHIVE_TTL_SEC = 2592000; // 30 days

    // Past-weather lookups are the one fetch a visitor can still cause: any
    // park, any date back to 1940, no sign-in. Each new park-and-date is one
    // Open-Meteo call against the same daily allowance (10,000 locations) the
    // forecast refresh lives on, so a crawler walking old attendance dates
    // could leave every park's forecast stale. Past this many fetches in a UTC
    // day, further lookups answer "unavailable" until the day rolls over.
    // Normal use is under 100 a day.
    public const ARCHIVE_DAILY_LIMIT = 1500;

    // Per-cron-run chunk sizes. Open-Meteo bills each coord in a batch as a
    // separate credit, so an unlimited batch (all ~280 parks) plus the venue
    // warm in one cron run blows the per-minute budget AND, on 429, leaves
    // every row stale so the next cron retries the entire batch. Chunking
    // caps per-cycle damage and lets the next cron take a smaller bite even
    // after a rate-limit period.
    // Parks: 150 per run covers the weekend peak, when nearly every park meets
    // today or tomorrow (about 280 parks an hour at the hourly rate, two runs an
    // hour). Sent CHUNK_PARKS coordinates per request.
    public const BATCH_LIMIT_PARKS  = 150;
    public const CHUNK_PARKS        = 50;
    public const BATCH_LIMIT_VENUES = 20;

    /**
     * The stored weather row for a park, or null when there is none worth
     * showing. Never fetches: cron keeps the rows fresh (refresh_due_parks).
     * "Right now" fields are null once they are too old to call current.
     */
    public function for_park($park_id)
    {
        $park_id = (int)$park_id;
        if ($park_id <= 0) {
            return null;
        }
        return self::presentable_row($this->read_row($park_id));
    }

    /**
     * What a stored row may show at time $now: null when it is older than
     * SERVE_MAX_AGE_MIN, otherwise the row, with its current-conditions fields
     * blanked once they are older than CURRENT_MAX_AGE_MIN.
     */
    public static function presentable_row($row, ?int $now = null)
    {
        if (!is_array($row) || empty($row['fetched_at'])) {
            return null;
        }
        $fetched = strtotime((string)$row['fetched_at']);
        if ($fetched === false) {
            return null;
        }
        $age_min = (($now ?? time()) - $fetched) / 60;
        if ($age_min > self::SERVE_MAX_AGE_MIN) {
            return null;
        }
        if ($age_min > self::CURRENT_MAX_AGE_MIN) {
            foreach (array('current_temp_f', 'current_code', 'current_is_day', 'current_wind_mph') as $f) {
                $row[$f] = null;
            }
        }
        return $row;
    }

    /**
     * Minutes a park's stored weather may age before cron refreshes it, given
     * how many days until the park next meets (0 or less = today or already
     * under way; null or more = not today).
     */
    public static function refresh_interval_minutes(?int $days_until): int
    {
        if ($days_until !== null && $days_until <= 0) {
            return self::REFRESH_MIN_TODAY;
        }
        return self::REFRESH_MIN_OTHER;
    }

    /** True when a row fetched at $fetched_at (or never) is due under its schedule. */
    public static function refresh_is_due($fetched_at, ?int $days_until, ?int $now = null): bool
    {
        $fetched = $fetched_at ? strtotime((string)$fetched_at) : false;
        if ($fetched === false) {
            return true;
        }
        $age_min = (($now ?? time()) - $fetched) / 60;
        return $age_min >= self::refresh_interval_minutes($days_until) - self::REFRESH_SLACK_MIN;
    }

    /**
     * May a stored weather row still be shown for a park?
     *
     * A row older than STALE_MIN at a park with no attendance in the last
     * ACTIVE_DAYS is a leftover: cron stopped refreshing the park when it went
     * dormant, but its last fetch still holds up to two weeks of forecast.
     * Every reader that puts a park on the weather page (the map and list,
     * the headline rundown, the event count) applies this one rule, so a
     * dormant park cannot be "not tracked" in one place and "the worst
     * forecast" in another.
     */
    public static function row_is_servable($row, bool $park_active, ?int $now = null): bool
    {
        if (!$row || empty($row['fetched_at'])) {
            return false;
        }
        if ($park_active) {
            return true;
        }
        $fetched = strtotime((string)$row['fetched_at']);
        if ($fetched === false) {
            return false;
        }
        return $fetched >= ($now ?? time()) - self::STALE_MIN * 60;
    }

    /**
     * Which of these parks have attendance in the last ACTIVE_DAYS:
     * park_id => true. One query for the whole set.
     */
    private function active_park_set(array $park_ids): array
    {
        $ids_sql = implode(',', array_map('intval', $park_ids));
        $out = array();
        if ($ids_sql === '') {
            return $out;
        }
        $cutoff = date('Y-m-d', time() - self::ACTIVE_DAYS * 86400);
        $ar = $this->db->query("SELECT DISTINCT park_id FROM " . DB_PREFIX . "attendance
			WHERE park_id IN ($ids_sql) AND date >= '$cutoff'");
        if ($ar && $ar->size() > 0) {
            while ($ar->next()) {
                $out[(int)$ar->park_id] = true;
            }
        }
        return $out;
    }

    /**
     * Days until each park next meets, for parks meeting within
     * SCHEDULE_LOOKAHEAD_DAYS: park_id => 0 (today) .. SCHEDULE_LOOKAHEAD_DAYS.
     * A meeting is an in-person park day or an event held at / hosted by the
     * park. Parks with nothing that soon are absent.
     */
    public function days_until_next_meeting(): array
    {
        $out = array();
        $today_ts = strtotime(date('Y-m-d'));
        for ($d = 0; $d <= self::SCHEDULE_LOOKAHEAD_DAYS; $d++) {
            foreach ($this->parks_playing_on(date('Y-m-d', $today_ts + $d * 86400)) as $pid) {
                if (!isset($out[$pid])) {
                    $out[$pid] = $d;
                }
            }
        }
        $today  = date('Y-m-d', $today_ts);
        $cutoff = date('Y-m-d', $today_ts + self::SCHEDULE_LOOKAHEAD_DAYS * 86400);
        $rs = $this->db->query("SELECT IF(cd.at_park_id > 0, cd.at_park_id, e.park_id) AS park_id,
				MIN(GREATEST(DATEDIFF(DATE(cd.event_start), '$today'), 0)) AS days_until
			FROM " . DB_PREFIX . "event_calendardetail cd
			JOIN " . DB_PREFIX . "event e ON e.event_id = cd.event_id
			WHERE DATE(cd.event_start) <= '$cutoff'
			  AND DATE(COALESCE(cd.event_end, cd.event_start)) >= '$today'
			  AND IF(cd.at_park_id > 0, cd.at_park_id, e.park_id) > 0
			GROUP BY 1");
        if ($rs && $rs->size() > 0) {
            while ($rs->next()) {
                $pid = (int)$rs->park_id;
                $d   = (int)$rs->days_until;
                if (!isset($out[$pid]) || $d < $out[$pid]) {
                    $out[$pid] = $d;
                }
            }
        }
        return $out;
    }

    /**
     * Pull a single day's forecast out of the cached forecast_json for a
     * park. Returns null if the date is outside the 7-day window we cached,
     * or if the park has no weather row at all.
     *
     * Returned shape: ['date'=>'YYYY-MM-DD','code'=>int,'hi_f'=>float,'lo_f'=>float,'precip_pct'=>int]
     */
    public function forecast_for_date($park_id, $date)
    {
        $row = $this->for_park($park_id);
        return self::forecast_from_row($row, $date);
    }

    /**
     * Decode a pre-fetched park_weather row into a single-day forecast array.
     * Used to avoid the N+1 of forecast_for_date() when iterating many parks —
     * callers do one read_rows() then ask this helper per-park.
     */
    public static function forecast_from_row($row, $date)
    {
        if (!$row || empty($row['forecast_json'])) {
            return null;
        }
        $wx = json_decode($row['forecast_json'], true);
        if (!is_array($wx) || empty($wx['daily']['time'])) {
            return null;
        }
        $idx = array_search($date, $wx['daily']['time'], true);
        if ($idx === false) {
            return null;
        }
        return array(
            'date'         => $date,
            'code'         => isset($wx['daily']['weather_code'][$idx]) ? (int)$wx['daily']['weather_code'][$idx] : null,
            'hi_f'         => isset($wx['daily']['temperature_2m_max'][$idx]) ? (float)$wx['daily']['temperature_2m_max'][$idx] : null,
            'lo_f'         => isset($wx['daily']['temperature_2m_min'][$idx]) ? (float)$wx['daily']['temperature_2m_min'][$idx] : null,
            'app_hi_f'     => isset($wx['daily']['apparent_temperature_max'][$idx]) ? (float)$wx['daily']['apparent_temperature_max'][$idx] : null,
            'app_lo_f'     => isset($wx['daily']['apparent_temperature_min'][$idx]) ? (float)$wx['daily']['apparent_temperature_min'][$idx] : null,
            'uv_max'       => isset($wx['daily']['uv_index_max'][$idx]) ? (float)$wx['daily']['uv_index_max'][$idx] : null,
            'gusts_max'    => isset($wx['daily']['wind_gusts_10m_max'][$idx]) ? (float)$wx['daily']['wind_gusts_10m_max'][$idx] : null,
            'precip_pct'   => isset($wx['daily']['precipitation_probability_max'][$idx]) ? (int)$wx['daily']['precipitation_probability_max'][$idx] : null,
        );
    }

    /**
     * Derive safety badges for a single forecast row.
     *
     * Two tiers:
     *  - WARNINGS (absolute, universal): things that are biologically dangerous
     *    no matter where you live — heat stroke territory, frostbite territory,
     *    lightning, severe wind, extreme UV. Same thresholds for Texas as
     *    Ottawa as Florida.
     *  - CAUTIONS (relative): "this day is notably hotter/colder/windier than
     *    the surrounding week here." Solves the Texas-vs-Ottawa problem
     *    without per-park config — a steady-cold Ottawa Sunday is normal and
     *    flagless; a cold snap below the local week's average lights up.
     *
     * @param array      $f         Single-day forecast (from forecast_for_date)
     * @param array|null $allDaily  Optional: the 'daily' block from forecast_json
     *                              for week-relative comparisons. Without it,
     *                              only the absolute warnings fire.
     * @param string|null $forDate  Optional: the date string for $f (skips it
     *                              when computing the week's average so we're
     *                              comparing today against the other days).
     */
    public static function safety_badges($f, $allDaily = null, $forDate = null)
    {
        $out = array();
        $code = isset($f['code']) ? (int)$f['code'] : null;
        $ah   = isset($f['app_hi_f']) ? (float)$f['app_hi_f'] : null;
        $al   = isset($f['app_lo_f']) ? (float)$f['app_lo_f'] : null;
        $uv   = isset($f['uv_max']) ? (float)$f['uv_max'] : null;
        $g    = isset($f['gusts_max']) ? (float)$f['gusts_max'] : null;

        // ---- WARNINGS — absolute, biologically dangerous everywhere ----
        if ($ah !== null && $ah >= 103) {
            $out[] = array('icon' => '🥵','label' => 'Extreme heat',   'severity' => 'warning');
        }
        if ($al !== null && $al <=   0) {
            $out[] = array('icon' => '🥶','label' => 'Frostbite risk', 'severity' => 'warning');
        }
        if ($code !== null && $code >= 95 && $code <= 99) {
            $out[] = array('icon' => '⛈️','label' => 'Thunderstorms',  'severity' => 'warning');
        }
        if ($g  !== null && $g  >= 40) {
            $out[] = array('icon' => '💨','label' => 'Severe wind',    'severity' => 'warning');
        }
        if ($uv !== null && $uv >= 10) {
            $out[] = array('icon' => '🌞','label' => 'Very high UV',   'severity' => 'warning');
        }

        // ---- CAUTIONS — relative to the local 7-day forecast ----
        if (is_array($allDaily) && !empty($allDaily['time'])) {
            $idxToday = $forDate !== null ? array_search($forDate, $allDaily['time'], true) : false;
            $peers = array_keys($allDaily['time']);
            if ($idxToday !== false) {
                $peers = array_values(array_diff($peers, array($idxToday)));
            }
            $avg = function ($key) use ($allDaily, $peers) {
                $vals = array();
                foreach ($peers as $i) {
                    if (isset($allDaily[$key][$i]) && is_numeric($allDaily[$key][$i])) {
                        $vals[] = (float)$allDaily[$key][$i];
                    }
                }
                return $vals ? array_sum($vals) / count($vals) : null;
            };
            $avgHi  = $avg('apparent_temperature_max');
            $avgGus = $avg('wind_gusts_10m_max');
            // Combine a *relative* deviation with an *absolute* floor so the
            // caution only fires when the day is BOTH unusual for the week AND
            // objectively notable. Use apparent HIGH for both warm/cool — park
            // days happen during daytime, so the overnight low isn't the
            // signal that matters.
            if ($ah !== null && $avgHi  !== null && ($ah - $avgHi) >=  10 && $ah >= 75) {
                $out[] = array('icon' => '🔥','label' => 'Warm day','severity' => 'caution');
            }
            if ($ah !== null && $avgHi  !== null && ($avgHi - $ah) >=  10 && $ah <= 60) {
                $out[] = array('icon' => '❄️','label' => 'Cool day','severity' => 'caution');
            }
            if ($g  !== null && $avgGus !== null && ($g  - $avgGus) >= 15) {
                $out[] = array('icon' => '💨','label' => 'Windy day','severity' => 'caution');
            }
        }
        return $out;
    }

    /**
     * Forecast for an arbitrary lat/lng. Used by callers whose location isn't
     * a park (e.g., kingdom-level events with their own venue coords). Cached
     * in GhettoCache for 30 minutes — matches the cron refresh cadence for
     * the park-based forecast cache, so coord-based one-offs stay roughly as
     * fresh as the park ones. Returns the same shape as forecast_for_date.
     */
    public function forecast_for_coords($lat, $lng, $date, $fetch_if_missing = true, $max_age_min = self::STALE_MIN)
    {
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        $lat = number_format((float)$lat, 4, '.', '');
        $lng = number_format((float)$lng, 4, '.', '');

        $key = Ork3::$Lib->ghettocache->key(array($lat, $lng));
        // The entry lives for SERVE_MAX_AGE_MIN and carries the time it was
        // fetched. A caller that may fetch refreshes it once it is older than
        // $max_age_min (the venue warm-up passes a longer age for events that
        // are days away); a caller that may not fetch reads whatever is stored.
        $cached = Ork3::$Lib->ghettocache->get(__CLASS__ . '.forecast_for_coords', $key, self::SERVE_MAX_AGE_MIN * 60);
        if (is_array($cached) && $fetch_if_missing) {
            $age_min = (time() - (int)($cached['_fetched'] ?? 0)) / 60;
            if ($age_min >= (int)$max_age_min - self::REFRESH_SLACK_MIN) {
                $stale_copy = $cached;
                $cached = false;
            }
        }
        if ($cached === false) {
            // Caller opted out of synchronous HTTP — return null and let the
            // cron-driven warm-up fill the cache for next time. Keeps hot
            // page-render paths from blocking on Open-Meteo.
            if (!$fetch_if_missing) {
                return null;
            }
            $url = self::URL_FORECAST . '?latitude=' . $lat . '&longitude=' . $lng
                . '&daily=temperature_2m_max,temperature_2m_min,apparent_temperature_max,apparent_temperature_min,'
                    . 'precipitation_probability_max,weather_code,uv_index_max,wind_gusts_10m_max'
                . '&temperature_unit=fahrenheit&wind_speed_unit=mph&precipitation_unit=inch&timezone=auto&forecast_days=14';
            $json = $this->http_get($url);
            $fresh = ($json === false) ? null : @json_decode($json, true);
            if (is_array($fresh)) {
                $fresh['_fetched'] = time();
                Ork3::$Lib->ghettocache->cache(__CLASS__ . '.forecast_for_coords', $key, $fresh);
                $cached = $fresh;
            } elseif (isset($stale_copy)) {
                // The refresh failed; an older forecast beats none.
                $cached = $stale_copy;
            } else {
                return null;
            }
        }
        if (empty($cached['daily']['time'])) {
            return null;
        }
        $idx = array_search($date, $cached['daily']['time'], true);
        if ($idx === false) {
            return null;
        }
        return array(
            'date'         => $date,
            'code'         => isset($cached['daily']['weather_code'][$idx]) ? (int)$cached['daily']['weather_code'][$idx] : null,
            'hi_f'         => isset($cached['daily']['temperature_2m_max'][$idx]) ? (float)$cached['daily']['temperature_2m_max'][$idx] : null,
            'lo_f'         => isset($cached['daily']['temperature_2m_min'][$idx]) ? (float)$cached['daily']['temperature_2m_min'][$idx] : null,
            'app_hi_f'     => isset($cached['daily']['apparent_temperature_max'][$idx]) ? (float)$cached['daily']['apparent_temperature_max'][$idx] : null,
            'app_lo_f'     => isset($cached['daily']['apparent_temperature_min'][$idx]) ? (float)$cached['daily']['apparent_temperature_min'][$idx] : null,
            'uv_max'       => isset($cached['daily']['uv_index_max'][$idx]) ? (float)$cached['daily']['uv_index_max'][$idx] : null,
            'gusts_max'    => isset($cached['daily']['wind_gusts_10m_max'][$idx]) ? (float)$cached['daily']['wind_gusts_10m_max'][$idx] : null,
            'precip_pct'   => isset($cached['daily']['precipitation_probability_max'][$idx]) ? (int)$cached['daily']['precipitation_probability_max'][$idx] : null,
        );
    }

    /**
     * Historic weather for a past date at a park. No DB row; just GhettoCache.
     *
     *  - Refuses dates inside the ARCHIVE_LAG_DAYS window (Open-Meteo's
     *    ERA5 reanalysis isn't published until ~5 days after the fact).
     *  - Refuses future dates (use forecast_for_date for those).
     *  - Refuses bad input — invalid date or non-existent park.
     *  - Cached for ARCHIVE_TTL_SEC (30 days) — past weather is immutable,
     *    re-fetch cost is negligible.
     *
     * Returns the same shape as forecast_for_date() plus null fields where
     * the archive endpoint doesn't expose data (e.g., precip_pct — that's
     * a forecast concept, not an archive one; we substitute precip_inches).
     */
    public function archive_for_date($park_id, $date)
    {
        $coords = $this->coords_for_park($park_id);
        if ($coords === null) {
            return null;
        }
        return $this->archive_for_coords($coords[0], $coords[1], $date);
    }

    /**
     * Coord-based variant. Used when a caller has lat/lng directly (e.g., an
     * event venue that isn't a park). Same caching, same shape as
     * archive_for_date.
     */
    public function archive_for_coords($lat, $lng, $date)
    {
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        if ($date >= date('Y-m-d', time() - self::ARCHIVE_LAG_DAYS * 86400)) {
            return null;
        }
        if ($date < '1940-01-01') {
            return null;
        }

        // Round coords to 4 decimal places (~11m precision) for cache hit rate;
        // raw values would key cache uniquely per micro-jitter.
        $lat = number_format((float)$lat, 4, '.', '');
        $lng = number_format((float)$lng, 4, '.', '');

        $key = Ork3::$Lib->ghettocache->key(array($lat, $lng, $date));
        $cached = Ork3::$Lib->ghettocache->get(__CLASS__ . '.archive_for_coords', $key, self::ARCHIVE_TTL_SEC);
        if ($cached !== false) {
            return $cached;
        }

        if (!$this->archive_budget_take()) {
            // Not cached: the same lookup works again once the day rolls over.
            $this->wx_stats_bump('archive_capped');
            return null;
        }

        $url = self::URL_ARCHIVE . '?latitude=' . $lat . '&longitude=' . $lng
            . '&start_date=' . $date . '&end_date=' . $date
            . '&daily=temperature_2m_max,temperature_2m_min,apparent_temperature_max,apparent_temperature_min,'
                . 'precipitation_sum,weather_code,wind_gusts_10m_max'
            . '&temperature_unit=fahrenheit&wind_speed_unit=mph&precipitation_unit=inch&timezone=auto';

        $json = $this->http_get($url);
        if ($json === false) {
            return null;
        }  // do NOT cache a transient failure
        $d = @json_decode($json, true);
        if (!is_array($d) || empty($d['daily']['time'])) {
            return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.archive_for_coords', $key, null);
        }

        $result = array(
            'date'           => $date,
            'code'           => isset($d['daily']['weather_code'][0]) ? (int)$d['daily']['weather_code'][0] : null,
            'hi_f'           => isset($d['daily']['temperature_2m_max'][0]) ? (float)$d['daily']['temperature_2m_max'][0] : null,
            'lo_f'           => isset($d['daily']['temperature_2m_min'][0]) ? (float)$d['daily']['temperature_2m_min'][0] : null,
            'app_hi_f'       => isset($d['daily']['apparent_temperature_max'][0]) ? (float)$d['daily']['apparent_temperature_max'][0] : null,
            'app_lo_f'       => isset($d['daily']['apparent_temperature_min'][0]) ? (float)$d['daily']['apparent_temperature_min'][0] : null,
            'precip_inches'  => isset($d['daily']['precipitation_sum'][0]) ? (float)$d['daily']['precipitation_sum'][0] : null,
            'gusts_max'      => isset($d['daily']['wind_gusts_10m_max'][0]) ? (float)$d['daily']['wind_gusts_10m_max'][0] : null,
        );
        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.archive_for_coords', $key, $result);
    }

    public function GetArchiveForPark($request)
    {
        $parkId = (int)($request['ParkId'] ?? 0);
        $date = (string)($request['Date'] ?? '');
        if (!valid_id($parkId)) {
            return InvalidParameter('Invalid park ID');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return InvalidParameter('Invalid date');
        }

        return Success(['Weather' => $this->archive_for_date($parkId, $date)]);
    }

    public function GetArchiveForCoords($request)
    {
        $lat = $request['Lat'] ?? null;
        $lng = $request['Lng'] ?? null;
        $date = (string)($request['Date'] ?? '');
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return InvalidParameter('Invalid coordinates');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return InvalidParameter('Invalid date');
        }

        return Success(['Weather' => $this->archive_for_coords((float)$lat, (float)$lng, $date)]);
    }

    /**
     * Convenience: look up a park's forecast for a date AND its 7-day daily
     * block in one call, return the badges for that date with week-relative
     * cautions enabled. Returns [] if no data.
     */
    public function badges_for_date($park_id, $date)
    {
        $row = $this->for_park($park_id);
        if (!$row || empty($row['forecast_json'])) {
            return array();
        }
        $wx = json_decode($row['forecast_json'], true);
        if (!is_array($wx) || empty($wx['daily']['time'])) {
            return array();
        }
        $f = $this->forecast_for_date($park_id, $date);
        if (!$f) {
            return array();
        }
        return self::safety_badges($f, $wx['daily'], $date);
    }

    /**
     * Batch variant of for_park(): one query for a list of park IDs, keyed by
     * park_id. Never fetches. Parks with no presentable row are absent.
     */
    public function for_parks(array $park_ids)
    {
        $ids = array_filter(array_map('intval', $park_ids), function ($i) {
            return $i > 0;
        });
        if (empty($ids)) {
            return array();
        }
        $out = array();
        foreach ($this->read_rows($ids) as $pid => $row) {
            $row = self::presentable_row($row);
            if ($row !== null) {
                $out[$pid] = $row;
            }
        }
        return $out;
    }

    /**
     * The stored forecast rows for these parks, exactly as they sit in the
     * table: no age check at all (for_park() / for_parks() drop rows that are
     * too old to show and blank stale current conditions). The half-hourly
     * cron keeps the rows fresh. The caller decides how old is too old
     * ('fetched_at' is on each row).
     *
     * @param int[] $park_ids
     * @return array<int, array<string, mixed>> park id => row
     */
    public function stored_for_parks(array $park_ids)
    {
        $ids = array_values(array_filter(array_map('intval', $park_ids), function ($i) {
            return $i > 0;
        }));
        return empty($ids) ? array() : $this->read_rows($ids);
    }

    /**
     * Resolve a park's coordinates with fallback: prefer the scalar lat/lng
     * columns, then parse the `location` blob (Google geocode response, same
     * source the park map uses). A surprising number of high-traffic parks
     * have populated `location` but zero scalars — this read-time fallback
     * brings them into the weather feature without backfilling.
     *
     * Note: the `location` column is stored backslash-escaped (e.g.
     * `{\"bounds\":{...}}`) so SQL JSON_VALUE returns NULL. We do the
     * parsing in PHP after stripslashes() to recover the real JSON.
     *
     * Returns [lat, lng] or null if no usable coords.
     */
    public function coords_for_park($park_id)
    {
        $park_id = (int)$park_id;
        if ($park_id <= 0) {
            return null;
        }
        $rs = $this->db->query("SELECT latitude, longitude, location FROM " . DB_PREFIX . "park WHERE park_id = $park_id LIMIT 1");
        if (!$rs || $rs->size() === 0) {
            return null;
        }
        $rs->next();
        $lat = (float)$rs->latitude;
        $lng = (float)$rs->longitude;
        if ($lat != 0.0 && $lng != 0.0) {
            return array($lat, $lng);
        }
        return $this->parse_location_blob($rs->location);
    }

    /**
     * Event occurrence coordinates when set on event_calendardetail (R-18).
     *
     * @return array{0: float, 1: float}|null
     */
    public function coords_for_calendar_detail(int $detailId): ?array
    {
        $detailId = (int) $detailId;
        if ($detailId <= 0) {
            return null;
        }
        $rs = $this->db->query(
            'SELECT latitude, longitude FROM ' . DB_PREFIX . 'event_calendardetail
             WHERE event_calendardetail_id = ' . $detailId . ' LIMIT 1'
        );
        if (!$rs || $rs->size() === 0 || !$rs->next()) {
            return null;
        }
        $lat = (float) $rs->latitude;
        $lng = (float) $rs->longitude;
        if ($lat === 0.0 || $lng === 0.0) {
            return null;
        }

        return [$lat, $lng];
    }

    /**
     * Park IDs that have an in-person park day on the given date.
     * Evaluates all three recurrence flavors (weekly, week-of-month, monthly).
     * Excludes online-marked entries — only in-field play counts.
     */
    public function parks_playing_on($date)
    {
        $ts        = strtotime($date);
        if ($ts === false) {
            return array();
        }
        $dow_name  = date('l', $ts);          // e.g., "Sunday" — matches ork_parkday.week_day enum
        $dom       = (int)date('j', $ts);     // day-of-month for monthly recurrence
        $ymd       = date('Y-m-d', $ts);
        $wom       = (int)ceil($dom / 7);     // 1..5 — which Nth-weekday of the month today is

        // Filter retired/inactive parks at the source — they may still have
        // parkday rows from when they were active, but we don't want them on
        // the weather page (map markers, play list, rundown counts).
        $sql = "SELECT DISTINCT pd.park_id FROM " . DB_PREFIX . "parkday pd
			JOIN " . DB_PREFIX . "park p ON p.park_id = pd.park_id
			WHERE pd.online = 0 AND p.active = 'Active' AND (
			(pd.recurrence = 'weekly'        AND pd.week_day = '$dow_name') OR
			(pd.recurrence = 'week-of-month' AND pd.week_day = '$dow_name' AND pd.week_of_month = $wom) OR
			(pd.recurrence = 'monthly'       AND pd.month_day = $dom) OR
			(pd.recurrence = 'every-x-weeks' AND pd.week_day = '$dow_name' AND pd.week_interval > 0 AND '$ymd' >= pd.start_date AND MOD(DATEDIFF('$ymd', pd.start_date), pd.week_interval * 7) = 0)
		)";
        $rs = $this->db->query($sql);
        $out = array();
        if ($rs && $rs->size() > 0) {
            while ($rs->next()) {
                $out[] = (int)$rs->park_id;
            }
        }
        return $out;
    }

    /**
     * Build the structured data the Weather-page rundown renders from.
     * Returns a single associative array with:
     *   - badge_counts:    [label => count]   total parks flagged per badge type today
     *   - badge_kingdoms:  [label => [kingdom_name => count]]   distribution
     *   - standout_park:   ['park_id','name','kingdom','flags' => [...]]  worst-hit park
     *   - total_parks:     int                covered active parks
     *   - event_count:     int                events scheduled in next 7 days
     *   - event_concerning:int                events whose start day has a warning
     *   - date:            'YYYY-MM-DD'
     *
     * No external calls — reads ork_park_weather + ork_event.
     */
    /**
     * Public-facing freshness sentence for the /Weather page header.
     *
     * Returns a bucketed phrase based on the MEDIAN fetched_at across active
     * parks. Median (vs MIN) is robust to a handful of coord-less parks or
     * rows that haven't been refreshed yet — most park rows have to drift
     * before the message changes. Returns '' if there's no data at all.
     */
    public function freshness_phrase()
    {
        $rs = $this->db->query("SELECT pw.fetched_at FROM " . DB_PREFIX . "park_weather pw
			JOIN " . DB_PREFIX . "park p ON p.park_id = pw.park_id
			WHERE p.active = 'Active'
			ORDER BY pw.fetched_at");
        if (!$rs || $rs->size() === 0) {
            return '';
        }
        $ts = array();
        while ($rs->next()) {
            $t = strtotime($rs->fetched_at);
            if ($t !== false) {
                $ts[] = $t;
            }
        }
        if (empty($ts)) {
            return '';
        }
        $n = count($ts);
        $median = ($n % 2 === 1) ? $ts[intdiv($n, 2)] : ($ts[$n / 2 - 1] + $ts[$n / 2]) / 2;
        $age = time() - (int)$median;
        if ($age <  3600) {
            return 'Forecasts updated within the last hour.';
        }
        if ($age <  3 * 3600) {
            return 'Forecasts updated within the last few hours.';
        }
        if ($age <  6 * 3600) {
            return 'Forecasts may be a few hours old.';
        }
        return 'Some forecasts may be out of date.';
    }

    public function daily_summary($date)
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }

        // Scope the rundown to parks with an in-person park day on $date.
        // The whole point of the Rundown is to answer "where will weather
        // matter today" — a 113°F forecast at a park with no scheduled play
        // is not decision-relevant for anyone reading.
        $playing_ids = $this->parks_playing_on($date);
        if (empty($playing_ids)) {
            return array(
                'date' => $date, 'total_parks' => 0,
                'badge_counts' => array(), 'badge_kingdoms' => array(),
                'standout_park' => null, 'event_count' => 0, 'event_concerning' => 0,
                'no_play_today' => true,
            );
        }
        $ids_sql = implode(',', array_map('intval', $playing_ids));
        $rs = $this->db->query("SELECT pw.park_id, pw.fetched_at, pw.forecast_json, p.name AS park_name, k.name AS kingdom_name
			FROM " . DB_PREFIX . "park_weather pw
			JOIN " . DB_PREFIX . "park p ON p.park_id = pw.park_id
			LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
			WHERE pw.park_id IN ($ids_sql)");
        // Same servability rule as the map and list (play_for_date): a park
        // that went dormant keeps its last fetch for up to two weeks, and
        // without this it was still counted here as "playing today" with a
        // forecast while the map said "weather not tracked".
        $active_set = $this->active_park_set($playing_ids);
        $now = time();

        $out = array(
            'date'              => $date,
            'badge_counts'      => array(),
            'badge_kingdoms'    => array(),
            'standout_park'     => null,
            'total_parks'       => 0,
            'event_count'       => 0,
            'event_concerning'  => 0,
        );
        $standoutScore    = -1;
        $standoutFlagCnt  = -1;
        // Severity score for "worst-hit" picking — picks the park with the
        // nastiest single warning, breaks ties by total flag count. Prior
        // version used a bare `> $standoutScore` compare with no tiebreaker
        // AND the driver query has no ORDER BY, so InnoDB was returning
        // rows in park_id order — the lowest park_id (Mordengaard, id 1)
        // won every tie by default, showing up as "worst" far more often
        // than the actual weather warranted.
        $severity = array(
            'Extreme heat'    => 100,
            'Frostbite risk'  => 100,
            'Thunderstorms'   =>  80,
            'Severe wind'     =>  60,
            'Very high UV'    =>  40,
            'Warm day'        =>  10,
            'Cool day'        =>  10,
            'Windy day'       =>   5,
        );

        if ($rs && $rs->size() > 0) {
            while ($rs->next()) {
                $out['total_parks']++;
                if (empty($rs->forecast_json)) {
                    continue;
                }
                $pid = (int)$rs->park_id;
                if (!self::row_is_servable(array('fetched_at' => $rs->fetched_at), !empty($active_set[$pid]), $now)) {
                    continue;
                }
                $wx = json_decode($rs->forecast_json, true);
                if (!is_array($wx) || empty($wx['daily']['time'])) {
                    continue;
                }
                $idx = array_search($date, $wx['daily']['time'], true);
                if ($idx === false) {
                    continue;
                }
                $f = array(
                    'code'         => isset($wx['daily']['weather_code'][$idx]) ? (int)$wx['daily']['weather_code'][$idx] : null,
                    'hi_f'         => isset($wx['daily']['temperature_2m_max'][$idx]) ? (float)$wx['daily']['temperature_2m_max'][$idx] : null,
                    'app_hi_f'     => isset($wx['daily']['apparent_temperature_max'][$idx]) ? (float)$wx['daily']['apparent_temperature_max'][$idx] : null,
                    'app_lo_f'     => isset($wx['daily']['apparent_temperature_min'][$idx]) ? (float)$wx['daily']['apparent_temperature_min'][$idx] : null,
                    'uv_max'       => isset($wx['daily']['uv_index_max'][$idx]) ? (float)$wx['daily']['uv_index_max'][$idx] : null,
                    'gusts_max'    => isset($wx['daily']['wind_gusts_10m_max'][$idx]) ? (float)$wx['daily']['wind_gusts_10m_max'][$idx] : null,
                );
                // Compute warning-tier badges only (skip relative cautions for the rundown — they're noisy in aggregate).
                $badges = self::safety_badges($f, null, $date);
                $badges = array_filter($badges, function ($b) {
                    return $b['severity'] === 'warning';
                });
                if (empty($badges)) {
                    continue;
                }

                $score = 0;
                $labels = array();
                foreach ($badges as $b) {
                    $lbl = $b['label'];
                    $labels[] = $lbl;
                    $score   += isset($severity[$lbl]) ? $severity[$lbl] : 0;
                    $out['badge_counts'][$lbl] = ($out['badge_counts'][$lbl] ?? 0) + 1;
                    if (!empty($rs->kingdom_name)) {
                        $k = $rs->kingdom_name;
                        $out['badge_kingdoms'][$lbl][$k] = ($out['badge_kingdoms'][$lbl][$k] ?? 0) + 1;
                    }
                }
                $flagCnt = count(array_unique($labels));
                if ($score > $standoutScore
                    || ($score === $standoutScore && $flagCnt > $standoutFlagCnt)) {
                    $standoutScore   = $score;
                    $standoutFlagCnt = $flagCnt;
                    $out['standout_park'] = array(
                        'park_id' => (int)$rs->park_id,
                        'name'    => $rs->park_name,
                        'kingdom' => $rs->kingdom_name,
                        'flags'   => array_values(array_unique($labels)),
                        'app_hi_f' => $f['app_hi_f'],
                    );
                }
            }
        }

        // Event counts. Concerning = event's start day forecast carries any warning badge.
        // Two-pass: buffer rows, batch-read host-park weather, then judge.
        // (Original code did forecast_for_date per event → N+1 SQL plus a real
        // risk of triggering refresh_all_active_parks() synchronously.)
        $cutoff = date('Y-m-d', time() + 7 * 86400);
        $today  = date('Y-m-d');
        $er = $this->db->query("SELECT e.event_id, e.park_id, cd.event_start, cd.event_calendardetail_id
			FROM " . DB_PREFIX . "event e
			JOIN " . DB_PREFIX . "event_calendardetail cd ON cd.event_id = e.event_id
			WHERE DATE(cd.event_start) <= '$cutoff'
			  AND DATE(COALESCE(cd.event_end, cd.event_start)) >= '$today'");
        $ev_buf = array();
        $ev_park_ids = array();
        if ($er && $er->size() > 0) {
            while ($er->next()) {
                $out['event_count']++;
                $ev_buf[] = array(
                    'park_id'     => (int)$er->park_id,
                    'event_start' => $er->event_start,
                );
                if ((int)$er->park_id > 0) {
                    $ev_park_ids[(int)$er->park_id] = true;
                }
            }
        }
        $ev_weather = !empty($ev_park_ids) ? $this->read_rows(array_keys($ev_park_ids)) : array();
        $ev_active  = $this->active_park_set(array_keys($ev_park_ids));
        foreach ($ev_buf as $ev) {
            $d = substr($ev['event_start'], 0, 10);
            $evRow = $ev_weather[$ev['park_id']] ?? null;
            if (!self::row_is_servable($evRow, !empty($ev_active[$ev['park_id']]), $now)) {
                continue;
            }
            $evFC = self::forecast_from_row($evRow, $d);
            if (!$evFC) {
                continue;
            }
            $bs = self::safety_badges($evFC, null, $d);
            foreach ($bs as $b) {
                if ($b['severity'] === 'warning') {
                    $out['event_concerning']++;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Parks playing in-person on a given date, each enriched with that day's
     * forecast + badges. Sorted by severity (worst weather first) so users
     * see the biggest concerns at the top of the list.
     */
    public function play_for_date($date)
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }
        $ids = $this->parks_playing_on($date);
        if (empty($ids)) {
            return array();
        }
        $ids_sql = implode(',', array_map('intval', $ids));

        // Pull schedule + park metadata for the playing set
        $ts = strtotime($date);
        $dow_name = date('l', $ts);
        $dom = (int)date('j', $ts);
        $ymd = date('Y-m-d', $ts);
        $wom = (int)ceil($dom / 7);

        $rs = $this->db->query("SELECT pd.park_id, pd.parkday_id, pd.purpose, pd.time, pd.description,
		         p.name AS park_name, p.latitude, p.longitude, p.location, k.name AS kingdom_name
			FROM " . DB_PREFIX . "parkday pd
			JOIN " . DB_PREFIX . "park p ON p.park_id = pd.park_id
			LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
			WHERE pd.online = 0 AND p.active = 'Active' AND pd.park_id IN ($ids_sql)
			  AND (
				(pd.recurrence = 'weekly'        AND pd.week_day = '$dow_name') OR
				(pd.recurrence = 'week-of-month' AND pd.week_day = '$dow_name' AND pd.week_of_month = $wom) OR
				(pd.recurrence = 'monthly'       AND pd.month_day = $dom) OR
				(pd.recurrence = 'every-x-weeks' AND pd.week_day = '$dow_name' AND pd.week_interval > 0 AND '$ymd' >= pd.start_date AND MOD(DATEDIFF('$ymd', pd.start_date), pd.week_interval * 7) = 0)
			  )
			ORDER BY p.name");
        $by_park = array();
        $park_coords = array();
        if ($rs && $rs->size() > 0) {
            while ($rs->next()) {
                $pid = (int)$rs->park_id;
                $purpose_labels = array(
                    'park-day'         => 'Park Day',
                    'fighter-practice' => 'Fighter Practice',
                    'arts-day'         => 'A&S Day',
                    'other'            => 'Other',
                );
                $by_park[$pid][] = array(
                    'parkday_id'  => (int)$rs->parkday_id,
                    'park_name'   => $rs->park_name,
                    'kingdom'     => $rs->kingdom_name,
                    'purpose'     => $purpose_labels[$rs->purpose] ?? ucfirst($rs->purpose),
                    'time'        => $rs->time,
                    'description' => $rs->description,
                );
                if (!isset($park_coords[$pid])) {
                    $lat = (float)$rs->latitude;
                    $lng = (float)$rs->longitude;
                    if ($lat != 0.0 && $lng != 0.0) {
                        $park_coords[$pid] = array($lat, $lng);
                    } else {
                        $park_coords[$pid] = $this->parse_location_blob($rs->location);
                    }
                }
            }
        }

        // Severity scoring — same scale used in daily_summary's standout pick
        $severity = array(
            'Extreme heat'    => 100,
            'Frostbite risk'  => 100,
            'Thunderstorms'   =>  80,
            'Severe wind'     =>  60,
            'Very high UV'    =>  40,
            'Warm day'        =>  10,
            'Cool day'        =>  10,
            'Windy day'       =>   5,
        );

        // Bulk-classify which parks are "active" (recent attendance) so we can
        // label gray markers / unavailable rows with a reason. One query for the
        // whole playing set instead of N is_active_park() calls.
        $active_set = $this->active_park_set(array_keys($by_park));

        // Batch-read every park's weather row in ONE query — replaces the N+1
        // where each forecast_for_date() did its own SELECT. The cron is the
        // source of truth; we don't lazy-refresh from this hot path.
        $weather_rows = !empty($by_park) ? $this->read_rows(array_keys($by_park)) : array();
        $now = time();

        $out = array();
        foreach ($by_park as $pid => $schedules) {
            $first = $schedules[0];
            // A stale row at a now-dormant park is "no forecast": see row_is_servable().
            $row = $weather_rows[$pid] ?? null;
            if (!self::row_is_servable($row, !empty($active_set[$pid]), $now)) {
                $row = null;
            }
            $fc     = self::forecast_from_row($row, $date);
            $badges = $fc ? self::safety_badges($fc, null, $date) : array();
            $score  = 0;
            foreach ($badges as $b) {
                $score += $severity[$b['label']] ?? 0;
            }
            $coords = $park_coords[$pid] ?? null;

            // Reason classification for missing forecasts — surfaced in the UI
            // so users understand "why no forecast?" without us having to make
            // a support ticket out of it.
            if ($fc) {
                $status = 'ok';
            } elseif ($coords === null) {
                $status = 'no_coords';
            } elseif (empty($active_set[$pid])) {
                $status = 'dormant';
            } else {
                $status = 'unavailable';
            }

            $out[] = array(
                'park_id'         => $pid,
                'park_name'       => $first['park_name'],
                'kingdom_name'    => $first['kingdom'],
                'lat'             => $coords ? $coords[0] : null,
                'lng'             => $coords ? $coords[1] : null,
                'schedules'       => $schedules,
                'forecast'        => $fc,
                'forecast_status' => $status,
                'badges'          => $badges,
                '_score'          => $score,
            );
        }
        usort($out, function ($a, $b) {
            if ($a['_score'] !== $b['_score']) {
                return $b['_score'] - $a['_score'];
            }
            return strcmp($a['park_name'], $b['park_name']);
        });
        return $out;
    }

    /**
     * Upcoming events in the next $days, each enriched with the start-day
     * forecast (or null if outside the cache window). Sorted by start date.
     */
    public function upcoming_events_with_forecast($days = 7)
    {
        $today  = date('Y-m-d');
        $cutoff = date('Y-m-d', time() + (int)$days * 86400);
        $rs = $this->db->query("SELECT e.event_id, e.name AS event_name, e.park_id, e.kingdom_id,
		         cd.event_start, cd.event_end, cd.event_calendardetail_id, cd.at_park_id,
		         cd.latitude AS ev_lat, cd.longitude AS ev_lng,
		         p.name AS park_name, p.latitude AS p_lat, p.longitude AS p_lng, p.location AS p_loc,
		         k.name AS kingdom_name
			FROM " . DB_PREFIX . "event e
			JOIN " . DB_PREFIX . "event_calendardetail cd ON cd.event_id = e.event_id
			LEFT JOIN " . DB_PREFIX . "park p ON p.park_id = e.park_id
			LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = e.kingdom_id
			WHERE DATE(cd.event_start) <= '$cutoff'
			  AND DATE(COALESCE(cd.event_end, cd.event_start)) >= '$today'
			ORDER BY cd.event_start ASC");
        $out = array();
        // Two-pass: buffer rows, collect park_ids that need a forecast, do ONE
        // read_rows() for all of them, then build the output. Saves N+1 SELECTs.
        $buf = array();
        $park_ids_needed = array();
        if ($rs && $rs->size() > 0) {
            while ($rs->next()) {
                $row = array(
                    'event_id'                => (int)$rs->event_id,
                    'event_name'              => $rs->event_name,
                    'park_id'                 => (int)$rs->park_id,
                    'at_park_id'              => (int)$rs->at_park_id,
                    'event_calendardetail_id' => (int)$rs->event_calendardetail_id,
                    'event_start'             => $rs->event_start,
                    'event_end'               => $rs->event_end,
                    'ev_lat'                  => (float)$rs->ev_lat,
                    'ev_lng'                  => (float)$rs->ev_lng,
                    'p_lat'                   => (float)$rs->p_lat,
                    'p_lng'                   => (float)$rs->p_lng,
                    'p_loc'                   => $rs->p_loc,
                    'park_name'               => $rs->park_name,
                    'kingdom_name'            => $rs->kingdom_name,
                );
                $pid = $row['at_park_id'] ?: $row['park_id'];
                if ($pid > 0) {
                    $park_ids_needed[$pid] = true;
                }
                $buf[] = $row;
            }
        }
        $park_weather_rows = !empty($park_ids_needed)
            ? $this->read_rows(array_keys($park_ids_needed))
            : array();
        $_todayD = date('Y-m-d');
        foreach ($buf as $rs) {
            $rs = (object)$rs;
            $d = substr($rs->event_start, 0, 10);
            // In-progress multi-day event: its start day is in the past and has
            // no forecast row (cache covers today→+14), but it's happening now —
            // clamp the forecast lookup to today so it still shows weather.
            $_endD = $rs->event_end ? substr($rs->event_end, 0, 10) : $d;
            if ($d < $_todayD && $_endD >= $_todayD) {
                $d = $_todayD;
            }
            // Coord priority for forecast:
            //   1. event_calendardetail's own coords IF already cached (no HTTP)
            //   2. host/owning park (cron-warmed, always cheap)
            //   3. event_calendardetail's own coords WITH HTTP fallback —
            //      last resort, only if no park forecast available. Cron
            //      can later warm this; we accept slightly stale data
            //      rather than block 19 HTTP roundtrips per page render.
            $fc = null;
            $evLat = (float)$rs->ev_lat;
            $evLng = (float)$rs->ev_lng;
            if ($evLat != 0.0 && $evLng != 0.0) {
                $fc = $this->forecast_for_coords($evLat, $evLng, $d, /*fetch_if_missing*/ false);
            }
            $pid = (int)$rs->at_park_id ?: (int)$rs->park_id;
            if (!$fc && $pid > 0) {
                $fc = self::forecast_from_row($park_weather_rows[$pid] ?? null, $d);
            }
            // Note: we never synchronously fetch from page render — even
            // for event-only venues. warm_event_venue_coords() (run by
            // the cron) keeps those coord caches populated. If the cron
            // hasn't run yet for a new event, the row just shows
            // "forecast unavailable" until next refresh.
            // Coords for map-jump (same priority as the forecast lookup):
            // 1. event_calendardetail's own coords, 2. at_park, 3. owning park
            $lat = null;
            $lng = null;
            if ($evLat != 0.0 && $evLng != 0.0) {
                $lat = $evLat;
                $lng = $evLng;
            } elseif ((int)$rs->at_park_id > 0) {
                $c = $this->coords_for_park((int)$rs->at_park_id);
                if ($c) {
                    $lat = $c[0];
                    $lng = $c[1];
                }
            }
            if ($lat === null) {
                $plat = (float)$rs->p_lat;
                $plng = (float)$rs->p_lng;
                if ($plat != 0.0 && $plng != 0.0) {
                    $lat = $plat;
                    $lng = $plng;
                } else {
                    $c = $this->parse_location_blob($rs->p_loc);
                    if ($c) {
                        $lat = $c[0];
                        $lng = $c[1];
                    }
                }
            }
            $badges = $fc ? self::safety_badges($fc, null, $d) : array();
            $out[] = array(
                'event_id'                => (int)$rs->event_id,
                'name'                    => $rs->event_name,
                'park_id'                 => $pid,
                'park_name'               => $rs->park_name,
                'kingdom_name'            => $rs->kingdom_name,
                'lat'                     => $lat,
                'lng'                     => $lng,
                'event_start'             => $rs->event_start,
                'event_end'               => $rs->event_end,
                'event_calendardetail_id' => (int)$rs->event_calendardetail_id,
                'forecast'                => $fc,
                'badges'                  => $badges,
            );
        }
        return $out;
    }

    /**
     * Severity signal for each date in $dates — used to render warning dots on
     * the date-strip pills. Returns ['YYYY-MM-DD' => 'warning'|'ok'|'none'].
     * 'none' = no parks playing; 'ok' = parks playing but no flags.
     *
     * Costs 7 parkday queries + 1 batch read_rows for all parks across all dates.
     */
    public function strip_severities(array $dates)
    {
        $per_date = array();
        $all_ids  = array();
        foreach ($dates as $date) {
            $ids = $this->parks_playing_on($date);
            $per_date[$date] = $ids;
            foreach ($ids as $id) {
                $all_ids[$id] = true;
            }
        }
        $rows = !empty($all_ids) ? $this->read_rows(array_keys($all_ids)) : array();
        $out = array();
        foreach ($dates as $date) {
            $ids = $per_date[$date] ?? array();
            if (empty($ids)) {
                $out[$date] = 'none';
                continue;
            }
            $max = 'ok';
            foreach ($ids as $pid) {
                $fc = self::forecast_from_row($rows[$pid] ?? null, $date);
                if (!$fc) {
                    continue;
                }
                foreach (self::safety_badges($fc, null, $date) as $b) {
                    if ($b['severity'] === 'warning') {
                        $max = 'warning';
                        break 2;
                    }
                    $max = 'caution';
                }
            }
            $out[$date] = $max;
        }
        return $out;
    }

    /**
     * Convert "The Kingdom of X" / "The Empire of X" etc. to a short form
     * suitable for the rundown narrative — see the design notes in
     * follow_ups.md. Excludes "Freeholds of Amtgard" entirely (scatter, not
     * a region).
     */
    public static function short_kingdom($name)
    {
        if (!$name) {
            return '';
        }
        if (stripos($name, 'Freeholds') !== false) {
            return '';
        }  // not a region
        // "The Celestial Kingdom" — special case (no "X of Y" structure)
        if (preg_match('/^The (.+ Kingdom)$/i', $name, $m)) {
            return 'the ' . $m[1];
        }
        // Strip leading "The " then any rank-of[-the] prefix
        $n = preg_replace('/^The /i', '', $name);
        $n = preg_replace('/^(Kingdom|Empire|Principality) of /i', '', $n);
        return $n;
    }

    private function parse_location_blob($loc)
    {
        if (!$loc) {
            return null;
        }
        $d = @json_decode($loc, true);
        if (!is_array($d)) {
            $d = @json_decode(stripslashes($loc), true);
        }
        if (!is_array($d)) {
            return null;
        }
        $lat = $d['location']['lat'] ?? null;
        $lng = $d['location']['lng'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }
        $lat = (float)$lat;
        $lng = (float)$lng;
        if ($lat == 0.0 || $lng == 0.0) {
            return null;
        }
        return array($lat, $lng);
    }

    /**
     * Cheap boolean version of coords_for_park() for template eligibility checks.
     */
    public function park_has_coords($park_id)
    {
        return $this->coords_for_park($park_id) !== null;
    }

    /**
     * Bulk refresh: one HTTP call to Open-Meteo for every active park's
     * coords, then upsert each park's row. Safe to call from cron OR from a
     * lazy fallback (callers shouldn't notice the difference beyond latency).
     *
     * Returns the number of parks refreshed, or 0 on any failure.
     */
    /** Old name, kept for callers outside this class. */
    public function refresh_all_active_parks()
    {
        return $this->refresh_due_parks();
    }

    /**
     * Fetch weather for the active parks whose stored row is due under the
     * refresh schedule (refresh_interval_minutes), soonest-meeting parks first,
     * at most BATCH_LIMIT_PARKS per call. Called by cron; nothing on a page
     * render path calls this. Returns the number of park rows written.
     */
    public function refresh_due_parks()
    {
        $parks = $this->active_parks_with_coords();
        if (empty($parks)) {
            return 0;
        }

        $existing = $this->read_rows(array_column($parks, 'park_id'));
        $meeting  = $this->days_until_next_meeting();
        $now_ts   = time();
        $due = array();
        foreach ($parks as $p) {
            $pid  = $p['park_id'];
            $days = $meeting[$pid] ?? null;
            $at   = $existing[$pid]['fetched_at'] ?? null;
            if (self::refresh_is_due($at, $days, $now_ts)) {
                $p['_interval'] = self::refresh_interval_minutes($days);
                $p['_fetched']  = $at ?? '0';
                $due[] = $p;
            }
        }
        if (empty($due)) {
            return 0;
        }

        // Soonest-meeting parks first, oldest row first within a schedule, so a
        // run that cannot take everything (after an outage or a rate limit, when
        // every row is due at once) spends its budget where freshness matters.
        usort($due, function ($a, $b) {
            return ($a['_interval'] <=> $b['_interval']) ?: strcmp($a['_fetched'], $b['_fetched']);
        });
        $due = array_slice($due, 0, self::BATCH_LIMIT_PARKS);

        $updated = 0;
        foreach (array_chunk($due, self::CHUNK_PARKS) as $chunk) {
            $wrote = $this->fetch_and_store_parks($chunk);
            if ($wrote === null) {
                // Request failed or was refused; the rest stay due for next run.
                break;
            }
            $updated += $wrote;
        }
        return $updated;
    }

    /**
     * One Open-Meteo request for these parks, stored row by row. Returns the
     * number of rows written, or null when the request failed.
     */
    private function fetch_and_store_parks(array $parks)
    {
        $lats = array();
        $lngs = array();
        foreach ($parks as $p) {
            $lats[] = number_format((float)$p['latitude'], 4, '.', '');
            $lngs[] = number_format((float)$p['longitude'], 4, '.', '');
        }

        $url = self::URL_FORECAST . '?'
            . 'latitude='  . implode(',', $lats) . '&'
            . 'longitude=' . implode(',', $lngs) . '&'
            . 'current=temperature_2m,apparent_temperature,weather_code,is_day,wind_speed_10m&'
            . 'daily=temperature_2m_max,temperature_2m_min,apparent_temperature_max,apparent_temperature_min,'
                . 'precipitation_probability_max,weather_code,uv_index_max,wind_gusts_10m_max&'
            . 'temperature_unit=fahrenheit&wind_speed_unit=mph&precipitation_unit=inch&'
            . 'timezone=auto&forecast_days=14';

        $json = $this->http_get($url);
        if ($json === false) {
            return null;
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return null;
        }

        // Open-Meteo returns either a single object (one coord) or an array of
        // objects (multi-coord). Normalize to array.
        $results = isset($decoded[0]) ? $decoded : array($decoded);
        if (count($results) !== count($parks)) {
            // Mismatched response — refuse to write partial rows.
            return null;
        }

        $now = date('Y-m-d H:i:s');
        $updated = 0;
        foreach ($parks as $i => $p) {
            $wx = $results[$i] ?? null;
            if (!is_array($wx)) {
                continue;
            }

            $current = $wx['current'] ?? array();
            $daily   = $wx['daily']   ?? array();

            $today_high = isset($daily['temperature_2m_max'][0]) ? (float)$daily['temperature_2m_max'][0] : null;
            $today_low  = isset($daily['temperature_2m_min'][0]) ? (float)$daily['temperature_2m_min'][0] : null;
            $today_pp   = isset($daily['precipitation_probability_max'][0]) ? (int)$daily['precipitation_probability_max'][0] : null;

            $cur_temp = isset($current['temperature_2m']) ? (float)$current['temperature_2m'] : null;
            $cur_code = isset($current['weather_code']) ? (int)$current['weather_code'] : null;
            $cur_day  = isset($current['is_day']) ? (int)(bool)$current['is_day'] : null;
            $cur_wind = isset($current['wind_speed_10m']) ? (float)$current['wind_speed_10m'] : null;

            $this->upsert_row($p['park_id'], $now, array(
                'current_temp_f'   => $cur_temp,
                'current_code'     => $cur_code,
                'current_is_day'   => $cur_day,
                'current_wind_mph' => $cur_wind,
                'today_high_f'     => $today_high,
                'today_low_f'      => $today_low,
                'today_precip_pct' => $today_pp,
                'forecast_json'    => json_encode($wx),
            ));
            $updated++;
        }
        return $updated;
    }

    /**
     * Warm the coord-based forecast cache for upcoming-event venues whose
     * cd.latitude/longitude is set. Without this, the /Weather page's events
     * list pays a synchronous Open-Meteo call per event with its own coords
     * (typically ~250ms each) on every cold-cache request. Called by the cron
     * alongside refresh_all_active_parks().
     *
     * Returns the number of venues warmed.
     */
    public function warm_event_venue_coords($days = 14)
    {
        $today  = date('Y-m-d');
        $cutoff = date('Y-m-d', time() + (int)$days * 86400);
        // Warm any event that OVERLAPS [today, today+days], not just those that
        // start in-window. A multi-day event that started in the past but is
        // still running needs its venue cached too — otherwise its live-mode
        // forecast (rendered with fetch_if_missing=false) finds nothing.
        // Soonest events first: they get the per-run fetch budget, and the same
        // refresh schedule as parks (hourly on the day, every 90 minutes otherwise).
        $rs = $this->db->query("SELECT cd.latitude, cd.longitude,
				MIN(GREATEST(DATEDIFF(DATE(cd.event_start), '$today'), 0)) AS days_until
			FROM " . DB_PREFIX . "event_calendardetail cd
			WHERE cd.latitude IS NOT NULL AND cd.longitude IS NOT NULL
			  AND cd.latitude != 0 AND cd.longitude != 0
			  AND DATE(cd.event_start) <= '$cutoff'
			  AND DATE(COALESCE(cd.event_end, cd.event_start)) >= '$today'
			GROUP BY cd.latitude, cd.longitude
			ORDER BY days_until");
        $warmed = 0;
        $http_calls = 0;
        if ($rs && $rs->size() > 0) {
            while ($rs->next()) {
                $lat = (float)$rs->latitude;
                $lng = (float)$rs->longitude;
                if ($lat == 0.0 || $lng == 0.0) {
                    continue;
                }
                // Cap HTTP fetches per cron run. Cache hits stay free; once
                // we've spent BATCH_LIMIT_VENUES misses, pass fetch=false so
                // remaining venues only count if already cached. Bail on 429
                // — no point grinding through the rest of the list.
                $fetch  = $http_calls < self::BATCH_LIMIT_VENUES;
                $before = $this->last_http_status;
                $max_age = self::refresh_interval_minutes((int)$rs->days_until);
                $got     = $this->forecast_for_coords($lat, $lng, $today, $fetch, $max_age);
                if ($this->last_http_status !== $before) {
                    $http_calls++;
                    if ($this->last_http_status === 429) {
                        break;
                    }
                }
                if ($got !== null) {
                    $warmed++;
                }
            }
        }
        return $warmed;
    }

    // ---- internals --------------------------------------------------------

    private function active_parks_with_coords()
    {
        $cutoff = date('Y-m-d', time() - self::ACTIVE_DAYS * 86400);
        // Pull all active parks with recent attendance, resolve coords in PHP
        // (scalar first, then the location-JSON blob — same source the park
        // map uses). Done in PHP because the blob is stored backslash-escaped
        // so SQL JSON_VALUE returns NULL on it.
        $sql = "SELECT p.park_id, p.latitude, p.longitude, p.location
		        FROM " . DB_PREFIX . "park p
		        WHERE p.active = 'Active'
		          AND EXISTS (
		              SELECT 1 FROM " . DB_PREFIX . "attendance a
		              WHERE a.park_id = p.park_id AND a.date >= '$cutoff'
		          )
		        ORDER BY p.park_id";
        $rs = $this->db->query($sql);
        $out = array();
        if ($rs && $rs->size() > 0) {
            while ($rs->next()) {
                $lat = (float)$rs->latitude;
                $lng = (float)$rs->longitude;
                if ($lat == 0.0 || $lng == 0.0) {
                    $parsed = $this->parse_location_blob($rs->location);
                    if ($parsed === null) {
                        continue;
                    }
                    list($lat, $lng) = $parsed;
                }
                $out[] = array(
                    'park_id'   => (int)$rs->park_id,
                    'latitude'  => $lat,
                    'longitude' => $lng,
                );
            }
        }
        return $out;
    }

    private function read_row($park_id)
    {
        $rows = $this->read_rows(array((int)$park_id));
        return $rows[(int)$park_id] ?? null;
    }

    private function read_rows(array $park_ids)
    {
        $ids_sql = implode(',', array_map('intval', $park_ids));
        if ($ids_sql === '') {
            return array();
        }
        $rs = $this->db->query("SELECT * FROM " . DB_PREFIX . "park_weather WHERE park_id IN ($ids_sql)");
        $out = array();
        if ($rs && $rs->size() > 0) {
            while ($rs->next()) {
                $out[(int)$rs->park_id] = array(
                    'park_id'          => (int)$rs->park_id,
                    'fetched_at'       => $rs->fetched_at,
                    'current_temp_f'   => $rs->current_temp_f   !== null ? (float)$rs->current_temp_f : null,
                    'current_code'     => $rs->current_code     !== null ? (int)$rs->current_code : null,
                    'current_is_day'   => $rs->current_is_day   !== null ? (int)$rs->current_is_day : null,
                    'current_wind_mph' => $rs->current_wind_mph !== null ? (float)$rs->current_wind_mph : null,
                    'today_high_f'     => $rs->today_high_f     !== null ? (float)$rs->today_high_f : null,
                    'today_low_f'      => $rs->today_low_f      !== null ? (float)$rs->today_low_f : null,
                    'today_precip_pct' => $rs->today_precip_pct !== null ? (int)$rs->today_precip_pct : null,
                    'forecast_json'    => $rs->forecast_json,
                );
            }
        }
        return $out;
    }

    private function upsert_row($park_id, $fetched_at, $fields)
    {
        $sets = array();
        $cols = array('park_id', 'fetched_at');
        $vals = array((int)$park_id, "'" . mysql_real_escape_string($fetched_at) . "'");
        foreach ($fields as $col => $val) {
            $cols[] = $col;
            if ($val === null) {
                $vals[] = 'NULL';
                $sets[] = "`$col` = NULL";
            } elseif (is_string($val)) {
                $esc = "'" . mysql_real_escape_string($val) . "'";
                $vals[] = $esc;
                $sets[] = "`$col` = $esc";
            } else {
                $vals[] = $val;
                $sets[] = "`$col` = $val";
            }
        }
        $sets[] = "`fetched_at` = '" . mysql_real_escape_string($fetched_at) . "'";
        $sql = "INSERT INTO " . DB_PREFIX . "park_weather (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', $vals) . ") "
             . "ON DUPLICATE KEY UPDATE " . implode(', ', $sets);
        $this->db->query($sql);
    }

    /**
     * Bump one or more counters in today's stats bucket. Used by http_get to
     * track outcomes (attempt/success/429/blocked/error) so the admin server
     * health panel can show what Open-Meteo activity has looked like. Cheap:
     * one memcache read + write per counted event. 7-day TTL gives ~3 days
     * of trend visibility in the UI before buckets evict.
     */
    /**
     * Count one past-weather fetch against today's allowance (UTC day) and say
     * whether it may go ahead. The count is an atomic memcached counter, so
     * simultaneous lookups cannot both take the last slot.
     */
    private function archive_budget_take(): bool
    {
        $mc  = Ork3::$Lib->ghettocache->memcache;
        $key = Ork3::$Lib->ghettocache->prefix . '.' . __CLASS__ . '.archive_budget.' . gmdate('Y-m-d');
        $mc->add($key, 0, 2 * 86400);
        return self::archive_budget_allows($mc->increment($key));
    }

    /**
     * $count is today's fetch count including this one, or false when the
     * cache server could not be reached. With no counter there is no cache
     * either; the lookup is allowed rather than switching the feature off.
     */
    public static function archive_budget_allows($count): bool
    {
        return $count === false || (int)$count <= self::ARCHIVE_DAILY_LIMIT;
    }

    private function wx_stats_bump($keys)
    {
        $day     = gmdate('Y-m-d');
        $current = Ork3::$Lib->ghettocache->get(__CLASS__ . '.stats', $day, 7 * 86400);
        if (!is_array($current)) {
            $current = array();
        }
        foreach ((array)$keys as $k) {
            $current[$k] = (int)($current[$k] ?? 0) + 1;
        }
        Ork3::$Lib->ghettocache->cache(__CLASS__ . '.stats', $day, $current);
    }

    /**
     * Read API-call counters for the last $days UTC days, plus the cooldown
     * state if active. Returns a structured array for the admin UI. Read-only.
     */
    public function api_stats($days = 3)
    {
        $out = array();
        for ($i = 0; $i < (int)$days; $i++) {
            $d = gmdate('Y-m-d', time() - $i * 86400);
            $s = Ork3::$Lib->ghettocache->get(__CLASS__ . '.stats', $d, 7 * 86400);
            if (!is_array($s)) {
                $s = array();
            }
            $out[] = array(
                'date'                 => $d,
                'attempt'              => (int)($s['attempt']           ?? 0),
                'success'              => (int)($s['success']           ?? 0),
                'rate_limited'         => (int)($s['rate_limited']      ?? 0),
                'error'                => (int)($s['error']             ?? 0),
                'blocked'              => (int)($s['blocked']           ?? 0),
                'attempt_forecast'     => (int)($s['attempt_forecast']  ?? 0),
                'attempt_archive'      => (int)($s['attempt_archive']   ?? 0),
                'blocked_forecast'     => (int)($s['blocked_forecast']  ?? 0),
                'blocked_archive'      => (int)($s['blocked_archive']   ?? 0),
            );
        }
        $cooldown_ts     = Ork3::$Lib->ghettocache->get(__CLASS__ . '.cooldown_429', 'global', 1800);
        $cooldown_err_ts = Ork3::$Lib->ghettocache->get(__CLASS__ . '.cooldown_err', 'global', 300);
        $error_streak    = (int)Ork3::$Lib->ghettocache->get(__CLASS__ . '.error_streak', 'global', 60);

        // Pull memcached server's own clock so we can tell clock skew from a
        // stuck (non-evicting) key. If 'remaining' is negative AND the key
        // is still present, that's a memcache TTL anomaly worth flagging.
        $mc_time = null;
        if (Ork3::$Lib->ghettocache->memcache instanceof Memcached) {
            $stats = @Ork3::$Lib->ghettocache->memcache->getStats();
            if (is_array($stats) && !empty($stats)) {
                $first = reset($stats);
                if (!empty($first['time'])) {
                    $mc_time = (int)$first['time'];
                }
            }
        }
        $now             = time();
        $clears_unix     = $cooldown_ts ? (int)$cooldown_ts + 1800 : null;
        $remaining_srv   = $clears_unix !== null ? $clears_unix - $now : null;
        $remaining_mc    = ($clears_unix !== null && $mc_time !== null) ? $clears_unix - $mc_time : null;
        $skew_seconds    = $mc_time !== null ? $mc_time - $now : null;

        $err_clears_unix = $cooldown_err_ts ? (int)$cooldown_err_ts + 300 : null;
        return array(
            'days'                => $out,
            'cooldown_set_at'     => $cooldown_ts ? date('Y-m-d H:i:s', (int)$cooldown_ts) : null,
            'cooldown_clears_at'  => $clears_unix ? date('Y-m-d H:i:s', $clears_unix) : null,
            'cooldown_present'    => $cooldown_ts !== false,
            'cooldown_err_set_at'    => $cooldown_err_ts ? date('Y-m-d H:i:s', (int)$cooldown_err_ts) : null,
            'cooldown_err_clears_at' => $err_clears_unix ? date('Y-m-d H:i:s', $err_clears_unix) : null,
            'cooldown_err_present'   => $cooldown_err_ts !== false,
            'error_streak'           => $error_streak,
            'remaining_seconds_server'   => $remaining_srv,
            'remaining_seconds_memcache' => $remaining_mc,
            'server_time'         => date('Y-m-d H:i:s', $now),
            'memcache_time'       => $mc_time !== null ? date('Y-m-d H:i:s', $mc_time) : null,
            'clock_skew_seconds'  => $skew_seconds,
        );
    }

    private function http_get($url)
    {
        $endpoint = (strpos($url, 'archive-api') !== false) ? 'archive' : 'forecast';

        // 429 cooldown — bail before opening a socket if a recent call hit
        // Open-Meteo's rate limit. Without this gate, every park page load
        // triggers a synchronous refresh that 429s, blocking page render for
        // hundreds of ms AND racing the cron's careful chunked batches. Set
        // in this method on 429; auto-expires after 30 min (one cron cycle).
        $cooldown = Ork3::$Lib->ghettocache->get(__CLASS__ . '.cooldown_429', 'global', 1800);
        if ($cooldown !== false) {
            $this->last_http_status = 429;
            $this->wx_stats_bump(array('blocked', 'blocked_' . $endpoint));
            return false;
        }

        // Error-cascade cooldown — bail when a recent burst of non-429 errors
        // (5xx, connect timeout, DNS, TLS) tripped the streak. Without this,
        // every page load hits a dead upstream synchronously, blocking on the
        // 5s connect + 30s read timeout and pinning FPM workers. On 2026-07-03
        // an Open-Meteo forecast outage 03:44–06:25 UTC generated 2826 errors
        // in a single day for exactly this reason. Shorter TTL than the 429
        // cooldown so we probe again quickly once upstream is likely back.
        $err_cooldown = Ork3::$Lib->ghettocache->get(__CLASS__ . '.cooldown_err', 'global', 300);
        if ($err_cooldown !== false) {
            $this->last_http_status = 0;
            $this->wx_stats_bump(array('blocked', 'blocked_' . $endpoint));
            return false;
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_USERAGENT, 'ORK3 weather refresh (https://ork.amtgard.com)');
            $this->wx_stats_bump(array('attempt', 'attempt_' . $endpoint));
            $body = curl_exec($ch);
            $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $this->last_http_status = $http;
            if ($http === 200) {
                $this->wx_stats_bump('success');
                // Any success clears the error streak — one good call means
                // upstream is healthy again, no reason to keep counting.
                Ork3::$Lib->ghettocache->bust(__CLASS__ . '.error_streak', 'global');
            } elseif ($http === 429) {
                $this->wx_stats_bump('rate_limited');
                Ork3::$Lib->ghettocache->cache(__CLASS__ . '.cooldown_429', 'global', time());
            } else {
                $this->wx_stats_bump('error');
                // Track consecutive non-200/non-429 errors. Three in a rolling
                // 60s window trips a 5-min cooldown — long enough to spare us
                // from the cascade, short enough to recover quickly once the
                // upstream comes back.
                $streak  = (int)Ork3::$Lib->ghettocache->get(__CLASS__ . '.error_streak', 'global', 60);
                $streak += 1;
                Ork3::$Lib->ghettocache->cache(__CLASS__ . '.error_streak', 'global', $streak);
                if ($streak >= 3) {
                    Ork3::$Lib->ghettocache->get(__CLASS__ . '.cooldown_err', 'global', 300);
                    Ork3::$Lib->ghettocache->cache(__CLASS__ . '.cooldown_err', 'global', time());
                }
            }
            if ($http !== 200) {
                return false;
            }
            return $body;
        }
        return @file_get_contents($url);
    }

    /**
     * @return array{total_active: int, fresh: int, aging: int, stale_row: int}|array{Status: mixed, Error?: mixed, Detail?: mixed}
     */
    public function GetFreshnessBuckets($Token = null): array
    {
        $admin = new Administration();

        return $admin->GetServerHealthWeatherSummary($Token);
    }

    public function GetPreviousFetchedAt(): ?string
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT MAX(fetched_at) AS prev FROM ' . DB_PREFIX . 'park_weather');
        if ($rs && $rs->Size() > 0 && $rs->Next()) {
            return $rs->prev ?: null;
        }

        return null;
    }

    /**
     * @return array{count: int, elapsed_ms: int, previous_fetched_at: ?string, previous_age_min: ?int}
     */
    public function AdminRefreshWithPrior(): array
    {
        $prev = $this->GetPreviousFetchedAt();
        $prevAgeMin = $prev ? (int) round((time() - strtotime($prev)) / 60) : null;
        $start = microtime(true);
        $count = $this->refresh_all_active_parks();
        $elapsedMs = (int) round((microtime(true) - $start) * 1000);

        return [
            'count' => $count,
            'elapsed_ms' => $elapsedMs,
            'previous_fetched_at' => $prev,
            'previous_age_min' => $prevAgeMin,
        ];
    }
}
