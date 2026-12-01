<?php

/**
 * Weather queries for API v2 (orkservice/Api/src/V2/Resources/WeatherResource.php). New SQL for the Weather,
 * Era Phoenice and Live family lives here, never in the API layer: bound parameters or (int) casts only (gate 5),
 * public methods have an underscore in their name, the constructor does no I/O. Nothing here calls an upstream
 * weather service or writes a row.
 */
class ApiDataWeather extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Calendar-detail (occurrence) ids of PUBLISHED events that are under way or start within the next $days days.
     * `Weather::upcoming_events_with_forecast` has no draft filter, so the handler keeps only the rows of its answer
     * whose occurrence id is in this list (P2-28 list predicate: COALESCE(status, 'published') = 'published').
     * The window is the one the domain method uses: the start day is on or before today + $days and the end day
     * (the start day when there is no end) is today or later. Served by event_calendardetail's event_id index; the
     * window is a handful of rows.
     *
     * @return list<int>
     */
    public function upcoming_published_events(int $days): array
    {
        $days = max(0, min(366, $days));
        $this->db->Clear();
        $this->db->today = date('Y-m-d');
        $this->db->cutoff = date('Y-m-d', time() + $days * 86400);
        $rs = $this->db->DataSet(
            'SELECT cd.event_calendardetail_id'
            . ' FROM ' . DB_PREFIX . 'event e'
            . ' JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_id = e.event_id'
            . " WHERE COALESCE(e.status, 'published') = 'published'"
            . ' AND DATE(cd.event_start) <= :cutoff'
            . ' AND DATE(COALESCE(cd.event_end, cd.event_start)) >= :today'
        );
        $this->failIfError($rs, 'upcoming_published_events');
        $ids = [];
        while ($rs && $rs->Next()) {
            $ids[] = (int)$rs->event_calendardetail_id;
        }
        return $ids;
    }

    /**
     * One park's cached forecast for a day, read straight from `ork_park_weather` (P2-23). It never calls
     * `Weather::for_park`, `forecast_for_date` or `badges_for_date`: those refresh every active park inline (an
     * upstream request and an upsert) when the row is over 90 minutes old. Here an old row is served as it is, as the
     * cron's last word, unless the park is dormant (no sign-in in the last ACTIVE_DAYS days), where it counts as no
     * forecast exactly as the website treats it. The forecast and badge arithmetic is the domain's own pure static
     * code (`Weather::forecast_from_row`, `Weather::safety_badges`).
     *
     * @return array{forecast: array<string,mixed>|null, badges: list<array<string,string>>} forecast null and badges
     *         empty when the park has no row, is dormant with a stale row, or the date is outside the cached week
     */
    public function park_forecast_cached(int $park_id, string $date): array
    {
        $none = ['forecast' => null, 'badges' => []];
        if ($park_id < 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return $none;
        }
        $this->db->Clear();
        $this->db->pid = $park_id;
        $rs = $this->db->DataSet('SELECT fetched_at, forecast_json FROM ' . DB_PREFIX . 'park_weather WHERE park_id = :pid');
        $this->failIfError($rs, 'park_forecast_cached');
        if (!$rs || !$rs->Next()) {
            return $none;
        }
        $row = ['fetched_at' => (string)$rs->fetched_at, 'forecast_json' => (string)$rs->forecast_json];
        if (strtotime($row['fetched_at']) < time() - Weather::STALE_MIN * 60 && !$this->park_is_active($park_id)) {
            return $none;
        }
        $forecast = Weather::forecast_from_row($row, $date);
        if ($forecast === null) {
            return $none;
        }
        $wx = json_decode($row['forecast_json'], true);
        return ['forecast' => $forecast, 'badges' => Weather::safety_badges($forecast, $wx['daily'] ?? null, $date)];
    }

    /**
     * Peeks the archive cache the way `Weather::archive_for_coords` keys it (a second copy of that key, P2-23: the
     * test that a Weather fetch makes this peek hit pins the two together): coordinates to four decimals, then the
     * date, under the call name `Weather.archive_for_coords`. Never fetches, never writes.
     *
     * @return array{hit: bool, value: array<string,mixed>|null} hit false on a miss; a hit may hold null (an empty answer is cached too)
     */
    public function archive_cache_peek(float $lat2, float $lng2, string $date): array
    {
        $cache = Ork3::$Lib->ghettocache;
        $key = $cache->key([number_format($lat2, 4, '.', ''), number_format($lng2, 4, '.', ''), $date]);
        $v = $cache->get('Weather.archive_for_coords', $key, Weather::ARCHIVE_TTL_SEC);
        return $v === false ? ['hit' => false, 'value' => null] : ['hit' => true, 'value' => is_array($v) ? $v : null];
    }

    /** The cached archive answer for those coordinates and date, or null on a miss (or an empty cached answer). */
    public function archive_cached(float $lat2, float $lng2, string $date): ?array
    {
        return $this->archive_cache_peek($lat2, $lng2, $date)['value'];
    }

    /** Same test the domain applies to a stale row: any sign-in at the park in the last Weather::ACTIVE_DAYS days. */
    private function park_is_active(int $park_id): bool
    {
        $this->db->Clear();
        $this->db->pid = $park_id;
        $this->db->since = date('Y-m-d', time() - Weather::ACTIVE_DAYS * 86400);
        $rs = $this->db->DataSet('SELECT 1 AS active FROM ' . DB_PREFIX . 'attendance WHERE park_id = :pid AND date >= :since LIMIT 1');
        $this->failIfError($rs, 'park_is_active');
        return $rs && $rs->Next();
    }

    /** DataSet never returns false: a failed query shows only in the SQLSTATE of the result. */
    private function failIfError($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataWeather::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
