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

    /** DataSet never returns false: a failed query shows only in the SQLSTATE of the result. */
    private function failIfError($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataWeather::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
