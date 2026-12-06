#!/usr/bin/env php
<?php

/**
 * Daily maintenance for the v2 API. CLI only.
 *
 * Host cron line (the repository has no shared job runner; F-25's runbook
 * schedules this). HTTP_HOST must be the public site host, as for every bin/ job: the site config builds
 * its URL constants from it, and the owner notice of an expired acting-key request links to the owner page
 * through them (without it the CLI also logs "Undefined array key HTTP_HOST" warnings):
 *
 *     # /etc/cron.d/ork-api-maintenance
 *     15 3 * * * www-data HTTP_HOST=ork.amtgard.com /usr/bin/php /var/www/ORK3/bin/api-maintenance.php >> /var/log/ork-api-maintenance.log 2>&1
 *
 * The daily run does six things: ApiAudit::purge_expired() (flushes any burst aggregates
 * left in memcached, then applies the 400-day retention and the 90-day IP truncation, overview
 * 6.6); ApiKey::expire_pending_requests() (revokes acting-key requests the owner did not answer
 * in 7 days, writes the key.request_expired audit row and tells the owner); ApiIdempotency::
 * purge_expired(); the respondent purge below; ApiActorSession::purge_stale() (the crash
 * backstop for actor sessions); and the database clock check (CL-P3D, Phase 3 gate F-5), two steps:
 * every "today" rule of the API reads the database clock as UTC, so the first fails when NOW() is
 * more than a minute off UTC_TIMESTAMP(); PHP writes times (an `expires_at`) that the database
 * compares with NOW(), so the second fails when the database's UNIX_TIMESTAMP() is more than a
 * minute off PHP's time() (host skew). Run it alone after a deploy or a database move, and treat
 * it as a deploy gate (a non-zero exit stops the deploy), not a log line:
 *
 *     php bin/api-maintenance.php --only=db-clock
 *
 * Any failed step makes the run exit 1 and writes one `api-maintenance: <step> FAILED (...)` line
 * to the PHP error log (stderr in the CLI, so the cron line's 2>&1 keeps it), so a log alert can
 * find it. PHP itself runs on America/Chicago (config) while the database is UTC: a domain rule
 * comparing a PHP date() string with NOW() is hours off by design (RT-36); this check does not
 * flag that, only a database that is not UTC or a host clock that drifted.
 *
 * Nothing checks the clock at boot: a per-request query would cost every call, and a failing
 * check there could only refuse requests.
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
 *     5 * * * * www-data HTTP_HOST=ork.amtgard.com /usr/bin/php /var/www/ORK3/bin/api-maintenance.php --only=actor-sessions >> /var/log/ork-api-maintenance.log 2>&1
 *     7 * * * * www-data HTTP_HOST=ork.amtgard.com /usr/bin/php /var/www/ORK3/bin/api-maintenance.php --only=respondent-idempotency >> /var/log/ork-api-maintenance.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once dirname(__DIR__) . '/startup.php';
require_once dirname(__DIR__) . '/orkservice/Api/autoload.php';

/** The values `--only=` accepts. */
const API_MAINTENANCE_ONLY = ['actor-sessions', 'respondent-idempotency', 'db-clock'];

/** Largest gap, in seconds, between the database's NOW() and UTC that still counts as a UTC clock. */
const API_MAINTENANCE_DB_CLOCK_TOLERANCE = 60;

/**
 * CL-P3D: every "today" rule of API v2 (no award dated after today, court finalize, the cluster cap) reads the DATABASE
 * clock and assumes it is UTC (ApiDataAwards::db_today). Returns the offset in seconds (about 0 for a UTC clock); throws when the
 * database's NOW() is more than a minute away from UTC, so the step fails and the run exits 1.
 *
 * @param callable|null $offset test seam: fn(): int seconds, replacing ApiDataAwards::db_clock_offset_seconds()
 */
function api_maintenance_check_db_clock(?callable $offset = null): int
{
    $seconds = $offset !== null ? (int)$offset() : (new ApiDataAwards())->db_clock_offset_seconds();
    if (abs($seconds) > API_MAINTENANCE_DB_CLOCK_TOLERANCE) {
        throw new \RuntimeException('the database clock is ' . $seconds . ' seconds off UTC; API v2 date rules need a UTC database (time_zone)');
    }
    return $seconds;
}

/**
 * Phase 3 gate F-5: the database host's clock (UNIX_TIMESTAMP(), independent of time_zone) against PHP's time(). Returns the
 * skew in seconds (database minus PHP); throws when it is more than API_MAINTENANCE_DB_CLOCK_TOLERANCE, so the step fails.
 *
 * @param callable|null $dbUnix test seam: fn(): int, replacing ApiDataAwards::db_unix_time()
 * @param callable|null $phpNow test seam: fn(): int, replacing time()
 */
function api_maintenance_check_db_host_skew(?callable $dbUnix = null, ?callable $phpNow = null): int
{
    $db = $dbUnix !== null ? (int)$dbUnix() : (new ApiDataAwards())->db_unix_time();
    $php = $phpNow !== null ? (int)$phpNow() : time();
    $skew = $db - $php;
    if (abs($skew) > API_MAINTENANCE_DB_CLOCK_TOLERANCE) {
        throw new \RuntimeException('the database host clock is ' . $skew . ' seconds off the PHP host clock; API v2 expiry times need the two to agree (NTP)');
    }
    return $skew;
}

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
    $clock = [
        'database clock offset seconds' => fn () => api_maintenance_check_db_clock(),
        'database host skew seconds' => fn () => api_maintenance_check_db_host_skew(),
    ];
    $steps ??= match ($only) {
        'actor-sessions' => ['actor sessions purged' => fn () => (new ApiActorSession())->purge_stale()],
        'respondent-idempotency' => $respondent,
        'db-clock' => $clock,
        default => [
            'audit rows purged' => fn () => (new ApiAudit())->purge_expired(),
            'pending key requests expired' => fn () => (new ApiKey())->expire_pending_requests(),
            'idempotency rows purged' => fn () => (new ApiIdempotency())->purge_expired(),
        ] + $respondent + [
            'actor sessions purged' => fn () => (new ApiActorSession())->purge_stale(),
        ] + $clock,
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
            // Phase 3 gate F-5: the exit status alone goes unnoticed inside a cron line; one clear line in the error log.
            error_log('api-maintenance: ' . $label . ' FAILED (' . get_class($e) . ': ' . $e->getMessage() . ')');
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
