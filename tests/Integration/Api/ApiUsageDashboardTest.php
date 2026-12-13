<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.AdminApi.php';
require_once DIR_UI . 'model/model.AdminApi.php';
require_once DIR_UI . 'model/model.KeyPageSecurity.php';
require_once DIR_UI . 'model/model.Authorization.php';

/** H-06: usage model figures reconcile with ork_api_usage; the usageajax actions are admin only. */
final class ApiUsageDashboardTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiKeyFixture $keys;
    private ApiFactsFixture $fx;
    private PDO $pdo;
    private string $tag;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        require_once __DIR__ . '/KeyPageSecurityTest.php';
        $this->keys = ApiKeyFixture::create();
        $this->fx = ApiFactsFixture::create();
        $this->pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->tag = 'h06' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_usage WHERE client = ?')->execute([$this->tag]);
        $this->keys->cleanup();
        $this->fx->cleanup();
    }

    private function row(int $keyId, string $day, string $endpoint, int $calls, int $e4, int $e5, int $l429, array $b): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'api_usage (day, api_version, api_key_id, client, endpoint, calls, errors_4xx, errors_5xx, limited_429, ms_total, ms_max, b_lt100, b_lt300, b_lt1000, b_lt3000, b_ge3000) VALUES (?,2,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$day, $keyId, $this->tag, $endpoint, $calls, $e4, $e5, $l429, 1000, 400, $b[0], $b[1], $b[2], $b[3], $b[4]]);
    }

    public function testPercentilesFromBuckets(): void
    {
        $b = ['lt100' => 50, 'lt300' => 40, 'lt1000' => 8, 'lt3000' => 2, 'ge3000' => 0];
        $this->assertSame(100, Model_AdminApi::latency_percentile($b, 400, 0.50), 'half of the calls end exactly at 100 ms');
        $this->assertSame(738, Model_AdminApi::latency_percentile($b, 400, 0.95), '95th sits mid-way through the 300-1000 bucket');
        $this->assertNull(Model_AdminApi::latency_percentile(['lt100' => 0, 'lt300' => 0, 'lt1000' => 0, 'lt3000' => 0, 'ge3000' => 0], 0, 0.5));
        $slow = ['lt100' => 0, 'lt300' => 0, 'lt1000' => 0, 'lt3000' => 0, 'ge3000' => 4];
        $this->assertSame(9000, Model_AdminApi::latency_percentile($slow, 9000, 1.0), 'the open bucket ends at the slowest call');
    }

    public function testOverviewAndKeyDetailReconcileWithDirectSql(): void
    {
        $key = (int)$this->keys->seedApiKey(['quota_per_day' => 200, 'last_client' => 'jsork/1'])['row']['api_key_id'];
        $now = time();
        $today = gmdate('Y-m-d', $now);
        $yesterday = gmdate('Y-m-d', $now - 86400);
        $this->row($key, $today, '/v2/players', 100, 10, 2, 1, [60, 30, 8, 2, 0]);
        $this->row($key, $today, '/v2/events', 40, 0, 0, 0, [40, 0, 0, 0, 0]);
        $this->row($key, $yesterday, '/v2/players', 25, 5, 0, 0, [10, 10, 5, 0, 0]);

        $m = new Model_AdminApi();
        $d7 = $m->usage_key_detail($key, 7, $now);
        $this->assertSame(165, $d7['summary']['calls']);
        $this->assertSame(15, $d7['summary']['errors_4xx']);
        $this->assertSame(2, $d7['summary']['errors_5xx']);
        $this->assertSame(1, $d7['summary']['limited_429']);
        // today's 140 calls less the one rate-limited (H-13 F-1: a 429 does not spend the quota)
        $this->assertSame(139, $d7['quota']['calls_today']);
        $this->assertSame(200, $d7['quota']['per_day']);
        $this->assertSame(69.5, $d7['quota']['percent']);
        $this->assertSame('jsork/1', $d7['key']['last_client']);
        $this->assertSame('/v2/players', $d7['by_endpoint'][0]['endpoint']);
        $this->assertSame(125, $d7['by_endpoint'][0]['calls']);
        $this->assertCount(7, $d7['daily']);
        $this->assertSame(['day' => $today, 'calls' => 140, 'errors_4xx' => 10, 'errors_5xx' => 2, 'limited_429' => 1], end($d7['daily']));
        $this->assertSame(25, $d7['daily'][5]['calls']);

        $d1 = $m->usage_key_detail($key, 1, $now);
        $this->assertSame(140, $d1['summary']['calls'], 'the 24 hour range is the current UTC day');

        // Direct SELECT for the same key and window.
        $st = $this->pdo->prepare('SELECT SUM(calls), SUM(errors_4xx), SUM(errors_5xx), SUM(limited_429) FROM ' . DB_PREFIX . 'api_usage WHERE api_key_id = ? AND day >= ?');
        $st->execute([$key, gmdate('Y-m-d', $now - 6 * 86400)]);
        $this->assertEquals([165, 15, 2, 1], array_map('intval', $st->fetch(PDO::FETCH_NUM)));

        $ov = $m->usage_overview(7, $now);
        $row = null;
        foreach ($ov['by_key'] as $r) {
            if ($r['api_key_id'] === $key) {
                $row = $r;
            }
        }
        $this->assertNotNull($row);
        $this->assertSame(165, $row['calls']);
        $this->assertNotNull($row['p95_ms']);
        $this->assertGreaterThanOrEqual(165, $ov['versions'][2]['calls'], 'v2 split includes the key');
        $this->assertNull($m->usage_key_detail(2147483000, 7, $now));
    }

    public function testUsageAjaxIsAdminOnly(): void
    {
        $admin = $this->fx->player();
        $plain = $this->fx->player();
        $this->fx->insert('authorization', ['mundane_id' => $admin, 'role' => 'admin']);
        $call = function (int $uid, string $path, string $verb = 'GET', array $in = []): array {
            $s = new KpsFakeSession();
            $s->user_id = $uid;
            $ctl = (new ReflectionClass(Controller_AdminApi::class))->newInstanceWithoutConstructor();
            $ctl->session = $s;
            $ctl->Authorization = new Model_Authorization();
            $ctl->AdminApi = new Model_AdminApi();
            return (new ReflectionMethod(Controller_AdminApi::class, 'usage_dispatch'))->invoke($ctl, $path, $verb, $in);
        };
        $this->assertSame(5, $call(0, 'overview')['status']);
        $this->assertSame(5, $call($plain, 'overview')['status']);
        $this->assertSame('method_not_allowed', $call($admin, 'overview', 'POST')['error']);
        $this->assertSame(0, $call($admin, 'overview', 'GET', ['days' => 30])['status']);
        $this->assertSame(30, $call($admin, 'overview', 'GET', ['days' => 30])['days']);
        $this->assertSame(7, $call($admin, 'overview', 'GET', ['days' => 5])['days'], 'an unknown range falls back to 7 days');
        $this->assertSame(0, $call($admin, 'attention')['status']);
        $this->assertSame('not_found', $call($admin, 'key/2147483000')['error']);
        $this->assertSame('unknown_action', $call($admin, 'nope')['error']);
    }
}
