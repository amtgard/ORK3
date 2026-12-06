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
 * The daily run does five things: ApiAudit::purge_expired() (flushes any burst aggregates
 * left in memcached, then applies the 400-day retention and the 90-day IP truncation, overview
 * 6.6); ApiKey::expire_pending_requests() (revokes acting-key requests the owner did not answer
 * in 7 days, writes the key.request_expired audit row and tells the owner); ApiIdempotency::
 * purge_expired(); the respondent purge below; and ApiActorSession::purge_stale() (the crash
 * backstop for actor sessions).
 *
 * Two steps also have their own hourly lines. The actor-session backstop (F-15 ruling),
 * `--only=actor-sessions`; and the respondent purge (CL-P3C), `--only=respondent-idempotency`:
 * the idempotency records of the survey-answering operations (routes flagged
 * `x-ork-audit: respondent`, read from the compiled route table; the flagged reads keep no
 * records, so they purge nothing) older than the kernel's
 * RESPONDENT_RETENTION_SECONDS (ten minutes). Run hourly, a record lives up to about an hour (it
 * holds no body, key, player or survey; only its time). It may run every 10 minutes to tighten
 * that; it is cheap (ix_created).
 *
 *     # /etc/cron.d/ork-api-maintenance-hourly
 *     5 * * * * www-data /usr/bin/php /var/www/ORK3/bin/api-maintenance.php --only=actor-sessions >> /var/log/ork-api-maintenance.log 2>&1
 *     7 * * * * www-data /usr/bin/php /var/www/ORK3/bin/api-maintenance.php --only=respondent-idempotency >> /var/log/ork-api-maintenance.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once dirname(__DIR__) . '/startup.php';
require_once dirname(__DIR__) . '/orkservice/Api/autoload.php';

/** The values `--only=` accepts. */
const API_MAINTENANCE_ONLY = ['actor-sessions', 'respondent-idempotency'];

/**
 * The operation ids of the routes flagged `x-ork-audit: respondent` (compiled to `audit => 'respondent'`).
 *
 * @param array|null $routes test seam: a route table in the shape of orkservice/Api/generated/routes.v2.php
 * @return list<string>
 */
function api_maintenance_respondent_operations(?array $routes = null): array
{
    $routes ??= require dirname(__DIR__) . '/orkservice/Api/generated/routes.v2.php';
    $ops = [];
    foreach ($routes['ops'] ?? [] as $op) {
        if (($op['audit'] ?? null) === 'respondent' && is_string($op['id'] ?? null)) {
            $ops[] = $op['id'];
        }
    }
    return array_values(array_unique($ops));
}

/** Purges the respondent operations' idempotency records older than the kernel's retention; returns the number removed. */
function api_maintenance_purge_respondent_idempotency(): int
{
    $store = new ApiIdempotency();
    $n = 0;
    foreach (api_maintenance_respondent_operations() as $op) {
        $n += $store->purge_operation($op, \Ork\Api\Kernel\Middleware\Idempotency::RESPONDENT_RETENTION_SECONDS);
    }
    return $n;
}

/**
 * Runs the maintenance steps, each in its own try/catch. $only: '' (all) or one of API_MAINTENANCE_ONLY.
 *
 * @param array<string,callable>|null $steps test seam: label => step, replacing the defaults
 * @return array{line:string,failed:int} the log line body and the number of failed steps
 */
function api_maintenance_run(string $only = '', ?array $steps = null): array
{
    $respondent = ['respondent idempotency rows purged' => fn () => api_maintenance_purge_respondent_idempotency()];
    $steps ??= match ($only) {
        'actor-sessions' => ['actor sessions purged' => fn () => (new ApiActorSession())->purge_stale()],
        'respondent-idempotency' => $respondent,
        default => [
            'audit rows purged' => fn () => (new ApiAudit())->purge_expired(),
            'pending key requests expired' => fn () => (new ApiKey())->expire_pending_requests(),
            'idempotency rows purged' => fn () => (new ApiIdempotency())->purge_expired(),
        ] + $respondent + [
            'actor sessions purged' => fn () => (new ApiActorSession())->purge_stale(),
        ],
    };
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
    if ($only !== '' && !in_array($only, API_MAINTENANCE_ONLY, true)) {
        fwrite(STDERR, "api-maintenance: unknown --only value (use " . implode(' or ', API_MAINTENANCE_ONLY) . ")\n");
        exit(2);
    }
    $start = microtime(true);
    $run = api_maintenance_run($only);
    fprintf(STDOUT, "[%s] api-maintenance: %s in %dms\n", gmdate('Y-m-d H:i:s') . ' UTC', $run['line'], round((microtime(true) - $start) * 1000));
    exit($run['failed'] > 0 ? 1 : 0);
}
