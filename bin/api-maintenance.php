#!/usr/bin/env php
<?php

/**
 * Daily maintenance for the v2 API. CLI only.
 *
 * Host cron line (the repository has no shared job runner; F-25's runbook
 * schedules this):
 *
 *     # /etc/cron.d/ork-api-maintenance
 *     15 3 * * * www-data /usr/bin/php /var/www/ORK3/bin/api-maintenance.php >> /var/log/ork-api-maintenance.log 2>&1
 *
 * Today it runs ApiAudit::purge_expired(), which first flushes any burst
 * aggregates left in memcached, then applies the 400-day retention and the
 * 90-day IP truncation (overview 6.6). The orchestrator adds the idempotency
 * purge, stale actor-session purge and pending-key-request expiry here when
 * those classes land.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once dirname(__DIR__) . '/startup.php';

$start = microtime(true);
$audit_deleted = (new ApiAudit())->purge_expired();

fprintf(
    STDOUT,
    "[%s] api-maintenance: audit rows purged %d in %dms\n",
    gmdate('Y-m-d H:i:s') . ' UTC',
    $audit_deleted,
    round((microtime(true) - $start) * 1000)
);
exit(0);
