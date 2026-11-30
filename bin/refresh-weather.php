#!/usr/bin/env php
<?php

/**
 * Refreshes stored park weather (ork_park_weather) and warms event-venue
 * forecasts. This is the ONLY thing that fetches forecasts: pages read what is
 * stored and never call Open-Meteo themselves. Without this job on a schedule,
 * park and event pages show no weather.
 *
 * Run it from cron every 30 minutes:
 *
 *     # /etc/cron.d/ork-weather
 *     0,30 * * * * root /usr/local/bin/ork-refresh-weather.sh >> /var/log/ork-weather.log 2>&1
 *
 *   ('0,30' rather than the star-slash-30 shorthand, which would close this
 *   doc-comment block.)
 *
 * Each run refreshes only the parks that are due: hourly for a park that meets
 * today, every 3 hours for tomorrow, every 6 hours for 2-4 days out, twice a
 * day otherwise (Weather::refresh_interval_minutes). Up to 150 parks a run.
 */

require_once dirname(__DIR__) . '/startup.php';

$start = microtime(true);
$count = Ork3::$Lib->weather->refresh_due_parks();
$park_ms = round((microtime(true) - $start) * 1000);
$park_note = Ork3::$Lib->weather->last_http_status === 429 ? ' [RATE LIMITED]' : '';

$ev_start = microtime(true);
$ev_count = Ork3::$Lib->weather->warm_event_venue_coords(14);
$ev_ms = round((microtime(true) - $ev_start) * 1000);
$ev_note = Ork3::$Lib->weather->last_http_status === 429 ? ' [RATE LIMITED]' : '';

fprintf(
    STDOUT,
    "[%s] refreshed %d parks in %dms%s; warmed %d event venues in %dms%s\n",
    date('Y-m-d H:i:s'),
    $count,
    $park_ms,
    $park_note,
    $ev_count,
    $ev_ms,
    $ev_note
);
// A run with nothing due is a normal run, not a failure.
exit(0);
