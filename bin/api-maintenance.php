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
 * The daily run does four things: ApiAudit::purge_expired() (flushes any burst aggregates
 * left in memcached, then applies the 400-day retention and the 90-day IP truncation, overview
 * 6.6); ApiKey::expire_pending_requests() (revokes acting-key requests the owner did not answer
 * in 7 days, writes the key.request_expired audit row and tells the owner); ApiIdempotency::
 * purge_expired(); and ApiActorSession::purge_stale() (the crash backstop for actor sessions).
 *
 * The actor-session backstop also has its own hourly line (F-15 ruling); `--only=actor-sessions`
 * runs just that step:
 *
 *     # /etc/cron.d/ork-api-maintenance-hourly
 *     5 * * * * www-data /usr/bin/php /var/www/ORK3/bin/api-maintenance.php --only=actor-sessions >> /var/log/ork-api-maintenance.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once dirname(__DIR__) . '/startup.php';
require_once dirname(__DIR__) . '/orkservice/Api/autoload.php';

/** Runs the maintenance steps; returns the log line body (counts). $only: '' (all) or 'actor-sessions'. */
function api_maintenance_run(string $only = ''): string
{
    if ($only === 'actor-sessions') {
        return sprintf('actor sessions purged %d', (new ApiActorSession())->purge_stale());
    }
    $audit_deleted = (new ApiAudit())->purge_expired();
    $expired = (new ApiKey())->expire_pending_requests();
    $idem = (new ApiIdempotency())->purge_expired();
    $sessions = (new ApiActorSession())->purge_stale();
    return sprintf(
        'audit rows purged %d, pending key requests expired %d, idempotency rows purged %d, actor sessions purged %d',
        $audit_deleted,
        $expired,
        $idem,
        $sessions
    );
}

// Run only when executed as the script (tests include this file for api_maintenance_run()).
if (isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $only = '';
    foreach (array_slice($argv, 1) as $arg) {
        if (strpos($arg, '--only=') === 0) {
            $only = substr($arg, 7);
        }
    }
    if ($only !== '' && $only !== 'actor-sessions') {
        fwrite(STDERR, "api-maintenance: unknown --only value (use actor-sessions)\n");
        exit(2);
    }
    $start = microtime(true);
    $line = api_maintenance_run($only);
    fprintf(STDOUT, "[%s] api-maintenance: %s in %dms\n", gmdate('Y-m-d H:i:s') . ' UTC', $line, round((microtime(true) - $start) * 1000));
    exit(0);
}
