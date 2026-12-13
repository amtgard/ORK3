<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * F-30 G-02: bin/api-maintenance.php runs the key-request expiry, the idempotency purge and
 * the actor-session purge as well as the audit purge, with counts in its log line.
 */
final class ApiMaintenanceScriptTest extends TestCase
{
    use ApiReleasesConnections;

    private function run_script(string $only = ''): string
    {
        require_once dirname(__DIR__, 3) . '/bin/api-maintenance.php';
        $run = api_maintenance_run($only);
        $this->assertSame(0, $run['failed'], $run['line']);
        return $run['line'];
    }

    public function testAFailingStepDoesNotBlockTheRestAndIsCounted(): void
    {
        require_once dirname(__DIR__, 3) . '/bin/api-maintenance.php';
        $ran = [];
        $old = ini_set('error_log', '/dev/null'); // the failed step's error_log line (F-5) is asserted in its own test
        $run = api_maintenance_run('', [
            'first' => function () use (&$ran) {
                $ran[] = 'first';
                return 1;
            },
            'broken' => function () {
                throw new RuntimeException('boom');
            },
            'last' => function () use (&$ran) {
                $ran[] = 'last';
                return 2;
            },
        ]);
        ini_set('error_log', (string) $old);
        $this->assertSame(['first', 'last'], $ran);
        $this->assertSame(1, $run['failed']);
        $this->assertStringContainsString('first 1, broken FAILED (RuntimeException: boom), last 2', $run['line']);
    }

    public function testScriptCallsEveryMaintenanceStep(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/bin/api-maintenance.php');
        foreach (['purge_expired', 'expire_pending_requests', 'ApiIdempotency', 'purge_stale'] as $needle) {
            $this->assertStringContainsString($needle, $src);
        }
    }

    public function testRunExpiresALapsedRequestAndReportsCounts(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $pf = ApiFactsFixture::create();
        $kf = ApiKeyFixture::create();
        $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $owner = $pf->player();
        try {
            $row = $kf->seedApiKey(['owner_mundane_id' => $owner, 'acts_as_owner' => 1, 'status' => 'pending', 'secret_hash' => '', 'created_at' => gmdate('Y-m-d H:i:s', time() - 9 * 86400)])['row'];
            $id = (int)$row['api_key_id'];
            $out = $this->run_script();
            $this->assertMatchesRegularExpression('/pending key requests expired [1-9]\d*, idempotency rows purged \d+, respondent idempotency rows purged \d+, actor sessions purged \d+/', $out);
            $this->assertSame('revoked', $pdo->query('SELECT status FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ' . $id)->fetchColumn());
            $this->assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "api_audit WHERE api_key_id = $id AND event = 'key.request_expired'")->fetchColumn());
            $out = $this->run_script('actor-sessions');
            $this->assertMatchesRegularExpression('/actor sessions purged \d+/', $out);
            $this->assertStringNotContainsString('audit rows', $out);
        } finally {
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . (int)$owner);
            $kf->cleanup();
            $pf->cleanup();
        }
    }

    /**
     * CL-P3D item 3: every "today" rule of API v2 reads the database clock as UTC (ApiDataAwards::db_today). The daily run and
     * `--only=db-clock` (a deploy check) fail the step, and so exit 1, when the database clock is not UTC; nothing checks it at boot.
     */
    public function testTheDatabaseClockCheckFailsUnlessTheClockIsUtc(): void
    {
        require_once dirname(__DIR__, 3) . '/bin/api-maintenance.php';
        $this->assertSame(0, api_maintenance_check_db_clock(static fn (): int => 0));
        $this->assertSame(-30, api_maintenance_check_db_clock(static fn (): int => -30), 'within a minute is the same clock');
        try {
            api_maintenance_check_db_clock(static fn (): int => -21600);
            $this->fail('a database six hours behind UTC must fail the check');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('-21600', $e->getMessage());
        }
        $run = api_maintenance_run('db-clock', null);
        $this->assertSame(0, $run['failed'], $run['line']);
        $this->assertStringStartsWith('database clock offset seconds 0', $run['line'], 'the test database runs on UTC');
        $this->assertContains('db-clock', API_MAINTENANCE_ONLY);
    }

    /**
     * Phase 3 gate F-5: the clock check also compares the database's UNIX_TIMESTAMP() with PHP's time() (host-vs-database skew:
     * PHP writes expiry times that the database compares with NOW()), with the same one-minute tolerance.
     */
    public function testTheDatabaseClockCheckAlsoFailsOnHostSkew(): void
    {
        require_once dirname(__DIR__, 3) . '/bin/api-maintenance.php';
        $this->assertSame(0, api_maintenance_check_db_host_skew(static fn (): int => 1000, static fn (): int => 1000));
        $this->assertSame(-45, api_maintenance_check_db_host_skew(static fn (): int => 955, static fn (): int => 1000), 'within a minute');
        foreach ([[1000 + 61, 1000, '61'], [1000 - 300, 1000, '-300']] as [$db, $php, $needle]) {
            try {
                api_maintenance_check_db_host_skew(static fn (): int => $db, static fn (): int => $php);
                $this->fail("a skew of $needle seconds must fail the check");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($needle . ' seconds', $e->getMessage());
            }
        }
        // The real reading: the test database and PHP share a clock.
        $run = api_maintenance_run('db-clock', null);
        $this->assertSame(0, $run['failed'], $run['line']);
        $this->assertMatchesRegularExpression('/^database clock offset seconds 0, database host skew seconds -?\d+$/', $run['line']);
    }

    /** Phase 3 gate F-5: a failed step writes one clear error_log line naming the step (the exit status alone went unnoticed in cron). */
    public function testAFailedStepIsWrittenToTheErrorLog(): void
    {
        require_once dirname(__DIR__, 3) . '/bin/api-maintenance.php';
        $log = tempnam(sys_get_temp_dir(), 'apimaint');
        $old = ini_set('error_log', $log);
        try {
            $run = api_maintenance_run('db-clock', [
                'database clock offset seconds' => static fn () => api_maintenance_check_db_clock(static fn (): int => -21600),
                'database host skew seconds' => static fn () => 0,
            ]);
        } finally {
            ini_set('error_log', (string) $old);
        }
        $written = (string) file_get_contents($log);
        unlink($log);
        $this->assertSame(1, $run['failed']);
        $this->assertStringContainsString('api-maintenance: database clock offset seconds FAILED', $written);
        $this->assertStringContainsString('-21600', $written);
        $this->assertStringNotContainsString('host skew', $written, 'only the failed step is logged');
    }

    /** CL-P3C item 4: the operations flagged `x-ork-audit: respondent` are read from the compiled route table. */
    public function testRespondentOperationsComeFromTheRouteTable(): void
    {
        require_once dirname(__DIR__, 3) . '/bin/api-maintenance.php';
        $ops = api_maintenance_respondent_operations();
        sort($ops);
        // CL-P3D: the respondent reads are flagged too (their usage rows); a purge finds none of their records, which is harmless.
        $this->assertSame(['createSurveyResponse', 'createSurveyStart', 'getSurveyDefinition', 'getSurveyEligibility', 'getSurveyResponsesMine', 'listMySurveysAvailable', 'replaceSurveyResponsesMine', 'setSurveyDraft'], $ops);
        $this->assertSame(['a'], api_maintenance_respondent_operations(['ops' => [['id' => 'a', 'audit' => 'respondent'], ['id' => 'b'], ['id' => 'c', 'audit' => 'other']]]));
    }

    /**
     * CL-P3C item 4: `--only=respondent-idempotency` (hourly) removes the respondent operations' records older than the
     * kernel's retention (ten minutes) and nothing else; the daily run includes the step.
     */
    public function testTheRespondentPurgeRemovesOnlyOldRespondentRecords(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        require_once dirname(__DIR__, 3) . '/bin/api-maintenance.php';
        $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $tag = 'clp3c-' . bin2hex(random_bytes(6));
        $seed = function (string $op, int $ageSeconds, string $name) use ($pdo, $tag): int {
            $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'api_idempotency (api_key_id, actor_mundane_id, operation, idem_key_hash, request_hash, state, response_status,'
                . " response_body, response_headers, created_at) VALUES (0, 0, ?, ?, ?, 'done', 201, '', '{}', ?)")
                ->execute([$op, hash('sha256', $tag . $name), hash('sha256', 'r'), date('Y-m-d H:i:s', time() - $ageSeconds)]);
            return (int) $pdo->lastInsertId();
        };
        $ids = [];
        try {
            $ids['old_submit'] = $seed('createSurveyResponse', 11 * 60, 'a');
            $ids['old_edit'] = $seed('replaceSurveyResponsesMine', 3600, 'b');
            $ids['new_submit'] = $seed('createSurveyResponse', 5 * 60, 'c');
            $ids['old_other'] = $seed('createPlayerAward', 3600, 'd');
            $left = fn (): array => array_keys(array_filter($ids, fn (int $id): bool => (bool) $pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "api_idempotency WHERE api_idempotency_id = $id")->fetchColumn()));

            $out = $this->run_script('respondent-idempotency');
            $this->assertMatchesRegularExpression('/^respondent idempotency rows purged [2-9]\d*$/', $out);
            $this->assertSame(['new_submit', 'old_other'], $left());

            $ids['old_start'] = $seed('createSurveyStart', 20 * 60, 'e');
            $this->assertMatchesRegularExpression('/respondent idempotency rows purged [1-9]\d*/', $this->run_script());
            $this->assertSame(['new_submit', 'old_other'], $left());
        } finally {
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE api_idempotency_id IN (' . implode(',', array_map('intval', $ids ?: [0])) . ')');
        }
    }
}
