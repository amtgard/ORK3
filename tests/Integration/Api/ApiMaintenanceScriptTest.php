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
            $this->assertMatchesRegularExpression('/pending key requests expired [1-9]\d*, idempotency rows purged \d+, actor sessions purged \d+/', $out);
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
}
