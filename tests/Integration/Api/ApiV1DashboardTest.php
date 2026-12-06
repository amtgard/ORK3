<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.AdminApi.php';
require_once DIR_UI . 'model/model.AdminApi.php';
require_once DIR_UI . 'model/model.KeyPageSecurity.php';
require_once DIR_UI . 'model/model.Authorization.php';

/** V-10: the model assembles both windows with key names; the v1ajax action is admin only. */
final class ApiV1DashboardTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiKeyFixture $keys;
    private ApiFactsFixture $fx;
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        require_once __DIR__ . '/KeyPageSecurityTest.php';
        $this->keys = ApiKeyFixture::create();
        $this->fx = ApiFactsFixture::create();
        $this->pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->wipe();
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $this->wipe();
        $this->keys->cleanup();
        $this->fx->cleanup();
    }

    private function wipe(): void
    {
        $this->pdo->exec("DELETE FROM " . DB_PREFIX . "api_usage WHERE day >= '2032-01-01' AND day < '2033-01-01'");
    }

    public function testDashboardHasBothWindowsAndNamesTheKey(): void
    {
        $seed = $this->keys->seedApiKey(['name' => 'v10 dash key']);
        $key = (int)$seed['row']['api_key_id'];
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'api_usage (day, api_version, api_key_id, client, endpoint, calls) VALUES (?,?,?,?,?,?)');
        $st->execute(['2032-03-10', 1, $key, 'Listmancer/1', 'Player/GetPlayer', 12]);
        $st->execute(['2032-02-01', 1, 0, 'ORK-Web', 'Search/Player', 8]);
        $st->execute(['2032-03-10', 2, $key, 'Listmancer/1', 'getPlayer', 4]);

        $d = (new Model_AdminApi())->v1_dashboard(strtotime('2032-03-12 10:00:00 UTC'));
        $this->assertSame([30, 90], array_keys($d['windows']));
        $this->assertSame(12, $d['windows'][30]['totals']['v1']);
        $this->assertSame(20, $d['windows'][90]['totals']['v1']);
        $this->assertSame(4, $d['windows'][30]['totals']['v2']);
        $byKey = array_column($d['windows'][30]['by_key'], null, 'api_key_id');
        $this->assertSame('v10 dash key', $byKey[$key]['key_name']);
        $this->assertNotSame('', $byKey[$key]['key_prefix']);
        $consumers = array_column($d['windows'][30]['consumers'], null, 'name');
        $this->assertSame(25.0, $consumers['Listmancer']['v2_percent']);
        $this->assertCount(11, $d['criteria']);
        $this->assertNotSame('', $d['consumers_note']);
    }

    public function testV1AjaxIsAdminOnly(): void
    {
        $admin = $this->fx->player();
        $plain = $this->fx->player();
        $this->fx->insert('authorization', ['mundane_id' => $admin, 'role' => 'admin']);
        $call = function (int $uid, string $path, string $verb = 'GET'): array {
            $s = new KpsFakeSession();
            $s->user_id = $uid;
            $ctl = (new ReflectionClass(Controller_AdminApi::class))->newInstanceWithoutConstructor();
            $ctl->session = $s;
            $ctl->Authorization = new Model_Authorization();
            $ctl->AdminApi = new Model_AdminApi();
            return (new ReflectionMethod(Controller_AdminApi::class, 'v1_dispatch'))->invoke($ctl, $path, $verb);
        };
        $this->assertSame(5, $call(0, 'readiness')['status']);
        $this->assertSame(5, $call($plain, 'readiness')['status']);
        $this->assertSame('method_not_allowed', $call($admin, 'readiness', 'POST')['error']);
        $this->assertSame('unknown_action', $call($admin, 'nope')['error']);
        $ok = $call($admin, 'readiness');
        $this->assertSame(0, $ok['status']);
        $this->assertArrayHasKey(90, $ok['windows']);
        $this->assertSame('json', json_decode(json_encode(['x' => 'json']), true)['x'], 'envelope is JSON-safe');
        $this->assertNotFalse(json_encode($ok));
    }
}
