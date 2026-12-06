#!/usr/bin/env php
<?php

/**
 * Clears suspensions whose end date has passed (API v2 W-25.2). CLI only.
 *
 * The website's roster read ran this sweep (Player::_ClearSuspensions) on every load; the v2 roster is a pure read, so the
 * sweep runs here instead. It only touches players whose `suspended_until` is before today, and a second run finds nothing.
 *
 *     # /etc/cron.d/ork-clear-expired-suspensions
 *     10 0 * * * www-data /usr/bin/php /var/www/ORK3/bin/clear-expired-suspensions.php >> /var/log/ork-clear-expired-suspensions.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

if (empty($_SERVER['HTTP_HOST'])) {
    $_SERVER['HTTP_HOST'] = (string) (getenv('HTTP_HOST') ?: 'localhost');
}

require_once dirname(__DIR__) . '/startup.php';

$r = (new ApiDataJobs())->run_clear_expired_suspensions();
if ($r === null) {
    fprintf(STDOUT, "[%s] another run holds the lock; nothing done\n", date('Y-m-d H:i:s'));
    exit(0);
}
fprintf(STDOUT, "[%s] cleared=%d\n", date('Y-m-d H:i:s'), $r['cleared']);
exit(0);
