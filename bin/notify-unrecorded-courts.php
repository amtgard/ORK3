#!/usr/bin/env php
<?php

/**
 * Daily court reminder (API v2 W-25.2). CLI only.
 *
 * Sends the "court has not been recorded" and "grants marked but never finalized" notifications that the website's court
 * list used to send on page load, for every kingdom and park that has an open court. The domain sends at most one notice per
 * court and recipient per day, so running this more than once a day (or alongside the website) sends nothing twice. The
 * website keeps its own page-load reminder until Phase 6 or retirement; this job is additive.
 *
 * Host cron line (the repository has no shared job runner; F-25's runbook schedules each job). HTTP_HOST must be the public
 * site host: the job refuses to run without it, because the links it stores are built from it.
 *
 *     # /etc/cron.d/ork-notify-unrecorded-courts
 *     30 7 * * * www-data HTTP_HOST=ork.amtgard.com /usr/bin/php /var/www/ORK3/bin/notify-unrecorded-courts.php >> /var/log/ork-notify-unrecorded-courts.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

// Notification links are stored verbatim and built from HTTP_HOST, so a default of `localhost` would send recorders to a dead
// link. Refuse to run without the real site host.
$host = trim((string) (getenv('HTTP_HOST') ?: ($_SERVER['HTTP_HOST'] ?? '')));
if ($host === '' || stripos($host, 'localhost') === 0) {
    fwrite(STDERR, "REFUSING: HTTP_HOST is not set to the site host (e.g. HTTP_HOST=ork.amtgard.com). Notification links are built from it.\n");
    exit(1);
}
$_SERVER['HTTP_HOST'] = $host;

require_once dirname(__DIR__) . '/startup.php';

// Notification links are built from UIR, which only the web entry point defines.
if (!defined('UIR')) {
    define('UIR', HTTP_UI_REMOTE . 'index.php?Route=');
}

$r = (new ApiDataJobs())->run_court_reminders();
if ($r === null) {
    fprintf(STDOUT, "[%s] another run holds the lock; nothing done\n", date('Y-m-d H:i:s'));
    exit(0);
}
fprintf(STDOUT, "[%s] scopes=%d sent=%d failed=%d\n", date('Y-m-d H:i:s'), $r['scopes'], $r['sent'], $r['failed']);
exit($r['failed'] > 0 ? 1 : 0);
