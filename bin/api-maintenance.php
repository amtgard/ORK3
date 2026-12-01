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

/**
 * Runs the maintenance steps, each in its own try/catch. $only: '' (all) or 'actor-sessions'.
 *
 * @param array<string,callable>|null $steps test seam: label => step, replacing the defaults
 * @return array{line:string,failed:int} the log line body and the number of failed steps
 */
function api_maintenance_run(string $only = '', ?array $steps = null): array
{
    $steps ??= $only === 'actor-sessions'
        ? ['actor sessions purged' => fn () => (new ApiActorSession())->purge_stale()]
        : [
            'audit rows purged' => fn () => (new ApiAudit())->purge_expired(),
            'pending key requests expired' => fn () => (new ApiKey())->expire_pending_requests(),
            'idempotency rows purged' => fn () => (new ApiIdempotency())->purge_expired(),
            'actor sessions purged' => fn () => (new ApiActorSession())->purge_stale(),
        ];
    $parts = [];
    $failed = 0;
    foreach ($steps as $label => $step) {
        // One failing step must not block the others.
        try {
            $parts[] = $label . ' ' . (int)$step();
        } catch (\Throwable $e) {
            $failed++;
            $parts[] = $label . ' FAILED (' . get_class($e) . ': ' . $e->getMessage() . ')';
        }
    }
    return ['line' => implode(', ', $parts), 'failed' => $failed];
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
    $run = api_maintenance_run($only);
    fprintf(STDOUT, "[%s] api-maintenance: %s in %dms\n", gmdate('Y-m-d H:i:s') . ' UTC', $run['line'], round((microtime(true) - $start) * 1000));
    exit($run['failed'] > 0 ? 1 : 0);
}
