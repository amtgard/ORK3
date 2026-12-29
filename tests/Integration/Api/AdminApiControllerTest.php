<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.AdminApi.php';
require_once DIR_UI . 'model/model.AdminApi.php';
require_once DIR_UI . 'model/model.KeyPageSecurity.php';
require_once DIR_UI . 'model/model.Authorization.php';

/**
 * Controller_AdminApi decisions (gate, verb, CSRF, step-up, one happy path per action).
 * dispatch() is driven directly with the constructor skipped; the real models, the real
 * password check and the sandbox database sit behind it. Nothing logs in as a real account.
 */
final class AdminApiControllerTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiFactsFixture $fx;
    private ApiKeyFixture $keys;
    private PDO $pdo;
    private int $admin = 0;
    private int $owner = 0;
    private int $plain = 0;
    private object $session;
    private Model_KeyPageSecurity $sec;
    private Controller_AdminApi $ctl;
    private KpsFakeStore $store;
    /** @var list<int> */
    private array $madeKeyIds = [];
    /** @var list<string> exact credential keys this test inserted */
    private array $credentialKeys = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        require_once __DIR__ . '/KeyPageSecurityTest.php';
        $this->fx = ApiFactsFixture::create();
        $this->keys = ApiKeyFixture::create();
        $this->pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $this->admin = $this->playerWithPassword('Admin pass 1');
        $this->owner = $this->fx->player();
        $this->plain = $this->playerWithPassword('Plain pass 1');
        $this->fx->insert('authorization', ['mundane_id' => $this->admin, 'role' => 'admin']);

        $this->store = new KpsFakeStore();
        $this->boot($this->admin);
    }

    protected function tearDown(): void
    {
        if (!isset($this->fx)) {
            return;
        }
        foreach ($this->madeKeyIds as $id) {
            $this->keys->track($id);
        }
        $this->keys->cleanup();
        foreach ([$this->admin, $this->owner, $this->plain] as $p) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . (int)$p);
        }
        $del = $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'credential WHERE `key` = ?');
        foreach ($this->credentialKeys as $k) {
            $del->execute([$k]);
        }
        $this->fx->cleanup();
    }

    private function playerWithPassword(string $password): int
    {
        $id = $this->fx->player();
        $user = (string)$this->pdo->query('SELECT username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $id)->fetchColumn();
        $salt = bin2hex(random_bytes(8));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET password_salt = ? WHERE mundane_id = ?')->execute([$salt, $id]);
        $plain = strtoupper($user) . $password;
        Authorization::SaltPassword($salt, $plain, date('Y-m-d H:i:s', time() + 86400));
        $this->credentialKeys[] = Authorization::CryptStrip512(trim($salt) . trim($plain), $salt);
        return $id;
    }

    /** A controller as player $uid, with a fresh PHP session (the failure store is kept). */
    private function boot(int $uid): void
    {
        $this->session = new KpsFakeSession();
        $this->session->user_id = $uid;
        $this->sec = new Model_KeyPageSecurity($this->session, $this->store);
        $ctl = (new ReflectionClass(Controller_AdminApi::class))->newInstanceWithoutConstructor();
        $ctl->session = $this->session;
        $ctl->Authorization = new Model_Authorization();
        $ctl->AdminApi = new Model_AdminApi();
        $ctl->KeyPageSecurity = $this->sec;
        $this->ctl = $ctl;
    }

    private function call(string $path, string $verb = 'POST', array $in = [], string|null|false $csrf = false): array
    {
        $csrf = $csrf === false ? $this->sec->csrf_token() : $csrf;
        $r = (new ReflectionMethod(Controller_AdminApi::class, 'dispatch'))->invoke($this->ctl, $path, $verb, $in, $csrf);
        foreach (['record', 'previous'] as $k) {
            if (isset($r[$k]['api_key_id'])) {
                $this->madeKeyIds[] = (int)$r[$k]['api_key_id'];
            }
        }
        return $r;
    }

    private function stepUp(): void
    {
        $r = $this->call('stepup', 'POST', ['password' => 'Admin pass 1']);
        $this->assertSame(0, $r['status'], json_encode($r));
    }

    private function spec(array $o = []): array
    {
        return $o + [
            'name' => 'f22-' . bin2hex(random_bytes(3)), 'owner_mundane_id' => $this->owner, 'key_type' => 'secret',
            'environment' => 'test', 'scopes' => ['players:read'],
        ];
    }

    private function actingSpec(array $o = []): array
    {
        return $this->spec($o + ['acts_as_owner' => true, 'allowed_ips' => ['203.0.113.0/24'], 'expires_at' => gmdate('Y-m-d H:i:s', time() + 30 * 86400)]);
    }

    private function noticesFor(int $player): array
    {
        $st = $this->pdo->prepare('SELECT type, message, link FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ? ORDER BY notification_id');
        $st->execute([$player]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- gate, verb, CSRF -----------------------------------------------------

    public function testLoggedOutAndNonAdminAreRefusedOnEveryAction(): void
    {
        $actions = ['stepup', 'issue', 'request', 'update/1', 'rotate/1', 'suspend/1', 'resume/1', 'revoke/1', 'list', 'audit', 'ownersearch'];
        $this->boot($this->plain);
        foreach ($actions as $a) {
            $this->assertSame(['status' => 5, 'error' => 'Not authorized.'], $this->call($a, in_array($a, ['list', 'audit', 'ownersearch'], true) ? 'GET' : 'POST'), $a);
        }
        $this->session->user_id = null;
        $this->assertSame(['status' => 5, 'error' => 'Not logged in.'], $this->call('list', 'GET'));
    }

    public function testVerbRule(): void
    {
        foreach (['issue', 'request', 'update/1', 'rotate/1', 'suspend/1', 'resume/1', 'revoke/1', 'stepup'] as $a) {
            $r = $this->call($a, 'GET');
            $this->assertSame([1, 'method_not_allowed'], [$r['status'], $r['error']], $a);
        }
        $this->assertSame('method_not_allowed', $this->call('list', 'POST')['error']);
        $this->assertSame('unknown_action', $this->call('nonsense', 'GET')['error']);
    }

    public function testCsrfRequiredOnEveryMutation(): void
    {
        foreach (['stepup', 'issue', 'request', 'update/1', 'rotate/1', 'suspend/1', 'resume/1', 'revoke/1'] as $a) {
            foreach ([null, 'nope'] as $bad) {
                $r = $this->call($a, 'POST', ['password' => 'Admin pass 1'], $bad);
                $this->assertSame([5, 'csrf_invalid'], [$r['status'], $r['error']], $a);
            }
        }
        $this->assertSame(0, $this->call('list', 'GET', [], null)['status'], 'reads need no token');
    }

    // ---- step-up --------------------------------------------------------------

    public function testStepUpMissingWrongAndExpired(): void
    {
        $this->assertSame([5, 'step_up_required'], $this->pair($this->call('issue', 'POST', $this->spec())));
        $this->assertSame([5, 'step_up_required'], $this->pair($this->call('request', 'POST', $this->actingSpec())));
        $this->assertSame([5, 'step_up_required'], $this->pair($this->call('rotate/1')));
        $wrong = $this->call('stepup', 'POST', ['password' => 'nope']);
        $this->assertSame([1, 'step_up_failed'], $this->pair($wrong));
        $this->assertSame([5, 'step_up_required'], $this->pair($this->call('issue', 'POST', $this->spec())));

        $this->stepUp();
        $this->session->key_page_stepup_at = time() - 11 * 60;   // expired
        $this->assertSame([5, 'step_up_required'], $this->pair($this->call('issue', 'POST', $this->spec())));
    }

    public function testSixthAttemptRefusedEvenWithTheRightPasswordAndCountSurvivesANewSession(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame([1, 'step_up_failed'], $this->pair($this->call('stepup', 'POST', ['password' => 'bad' . $i])));
        }
        $this->boot($this->admin);   // a new PHP session, same player
        $this->assertSame([5, 'step_up_locked'], $this->pair($this->call('stepup', 'POST', ['password' => 'Admin pass 1'])));
        $this->assertSame([5, 'step_up_required'], $this->pair($this->call('issue', 'POST', $this->spec())));
    }

    public function testUpdateNeedsStepUpOnlyWhenItWidens(): void
    {
        $k = $this->keys->seedApiKey(['owner_mundane_id' => $this->owner, 'scopes' => ['players:read'], 'allowed_origins' => ['https://a.example']])['row'];
        $id = (int)$k['api_key_id'];
        $r = $this->call("update/$id", 'POST', ['description' => 'narrow ok']);
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertSame([5, 'step_up_required'], $this->pair($this->call("update/$id", 'POST', ['scopes' => ['players:read', 'awards:read']])));
        $this->assertSame([5, 'step_up_required'], $this->pair($this->call("update/$id", 'POST', ['allowed_origins' => []])), 'lifting a restriction widens');
        $soon = gmdate('Y-m-d H:i:s', time() + 86400);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "api_key SET expires_at = '$soon', rate_per_minute = 50 WHERE api_key_id = $id");
        foreach ([['expires_at' => ''], ['expires_at' => gmdate('Y-m-d H:i:s', time() + 9 * 86400)], ['rate_per_minute' => 51], ['rate_per_minute' => 0], ['quota_per_day' => 9]] as $wider) {
            $this->assertSame([5, 'step_up_required'], $this->pair($this->call("update/$id", 'POST', $wider)), json_encode($wider));
        }
        $this->assertSame(0, $this->call("update/$id", 'POST', ['expires_at' => $soon, 'rate_per_minute' => 40])['status']);
        $this->stepUp();
        $this->assertSame(0, $this->call("update/$id", 'POST', ['allowed_origins' => ['https://a.example', 'https://b.example']])['status']);
    }

    private function pair(array $r): array
    {
        return [$r['status'], $r['error'] ?? ''];
    }

    // ---- happy paths ------------------------------------------------------------

    public function testIssueReturnsKeyOnceAndNotifiesOwner(): void
    {
        $this->stepUp();
        $r = $this->call('issue', 'POST', $this->spec());
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertMatchesRegularExpression('/^ork_sk_test_/', $r['key']);
        $this->assertSame('active', $r['record']['status']);
        $this->assertArrayNotHasKey('secret_hash', $r['record']);
        $list = $this->call('list', 'GET');
        $this->assertStringNotContainsString($r['key'], json_encode($list));
        $n = $this->noticesFor($this->owner);
        $this->assertSame('api_key_issued', $n[0]['type']);
        $this->assertStringNotContainsString($r['key'], json_encode($n));
    }

    public function testIssueWithActsAsOwnerIsRefused(): void
    {
        $this->stepUp();
        $r = $this->call('issue', 'POST', $this->actingSpec());
        $this->assertSame([1, 'acts_as_owner_requires_request'], $this->pair($r));
        $this->assertSame([], $this->noticesFor($this->owner));
    }

    public function testRequestCreatesPendingRecordWithoutKeyMaterialAndNotifies(): void
    {
        $this->stepUp();
        $r = $this->call('request', 'POST', $this->actingSpec());
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertSame('pending', $r['record']['status']);
        $this->assertSame($this->owner, $r['record']['owner_mundane_id']);
        $this->assertArrayNotHasKey('key', $r);
        $this->assertArrayNotHasKey('secret_hash', $r['record']);
        $this->assertSame('', (string)$this->pdo->query('SELECT secret_hash FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ' . (int)$r['record']['api_key_id'])->fetchColumn());
        $n = $this->noticesFor($this->owner);
        $this->assertSame('api_key_request', $n[0]['type']);
        $this->assertStringContainsString('ApiKeyOwner', (string)$n[0]['link']);
        $bad = $this->call('request', 'POST', $this->actingSpec(['scopes' => ['admin:write']]));
        $this->assertSame(1, $bad['status'], 'acting keys never carry admin:write');
    }

    public function testUpdateHappyPath(): void
    {
        $k = $this->keys->seedApiKey(['owner_mundane_id' => $this->owner])['row'];
        $r = $this->call('update/' . $k['api_key_id'], 'POST', ['name' => 'renamed-f22']);
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertSame('renamed-f22', $r['record']['name']);
    }

    public function testRotateHappyPathAndGraceValidation(): void
    {
        $k = $this->keys->seedApiKey(['owner_mundane_id' => $this->owner])['row'];
        $id = (int)$k['api_key_id'];
        $this->stepUp();
        $bad = $this->call("rotate/$id", 'POST', ['grace_days' => 31]);
        $this->assertSame([1, 'validation_failed'], $this->pair($bad));
        $r = $this->call("rotate/$id", 'POST', ['grace_days' => 3]);
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertMatchesRegularExpression('/^ork_sk_/', $r['key']);
        $this->assertSame($id, $r['record']['rotated_from_id']);
        $this->assertNotNull($r['previous']['expires_at']);
        $this->assertSame('api_key_rotated', $this->noticesFor($this->owner)[0]['type']);
    }

    public function testRotateDefaultsGraceToSevenDays(): void
    {
        $k = $this->keys->seedApiKey(['owner_mundane_id' => $this->owner])['row'];
        $this->stepUp();
        $r = $this->call('rotate/' . $k['api_key_id']);
        $this->assertSame(0, $r['status'], json_encode($r));
        $exp = strtotime($r['previous']['expires_at'] . ' UTC');
        $this->assertEqualsWithDelta(time() + 7 * 86400, $exp, 120);
    }

    public function testSuspendResumeRevoke(): void
    {
        $k = $this->keys->seedApiKey(['owner_mundane_id' => $this->owner])['row'];
        $id = (int)$k['api_key_id'];
        $this->assertSame('suspended', $this->call("suspend/$id", 'POST', ['reason' => 'abuse'])['record']['status']);
        $this->assertSame('active', $this->call("resume/$id")['record']['status']);
        $this->assertSame([1, 'validation_failed'], $this->pair($this->call("revoke/$id")), 'revoke needs a reason');
        $this->assertSame([1, 'validation_failed'], $this->pair($this->call("revoke/$id", 'POST', ['reason' => '  '])));
        $this->assertSame('active', $this->pdo->query('SELECT status FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ' . $id)->fetchColumn());
        $r = $this->call("revoke/$id", 'POST', ['reason' => 'gone']);
        $this->assertSame('revoked', $r['record']['status']);
        $this->assertSame([1, 'conflict'], $this->pair($this->call("resume/$id")));
        $types = array_column($this->noticesFor($this->owner), 'type');
        $this->assertSame(['api_key_revoked'], $types, 'only revoke notifies');
    }

    public function testListAndAudit(): void
    {
        $k = $this->keys->seedApiKey(['owner_mundane_id' => $this->owner, 'name' => 'f22-listed'])['row'];
        $r = $this->call('list', 'GET', ['q' => 'f22-listed']);
        $this->assertSame(0, $r['status']);
        $this->assertCount(1, $r['keys']);
        $this->assertArrayNotHasKey('secret_hash', $r['keys'][0]);
        $this->assertArrayHasKey('owner_persona', $r['keys'][0]);
        $this->call('suspend/' . $k['api_key_id']);
        $a = $this->call('audit/' . $k['api_key_id'], 'GET');
        $this->assertSame(0, $a['status']);
        $this->assertContains('key.suspended', array_column($a['events'], 'event'));
        $this->assertArrayHasKey('summary', $a['usage']);
    }

    public function testOwnerSearchReturnsRowsGlobally(): void
    {
        $persona = (string)$this->pdo->query('SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->owner)->fetchColumn();
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET active = 1 WHERE mundane_id = ' . $this->owner);
        $r = $this->call('ownersearch', 'GET', ['q' => $persona]);
        $this->assertSame(0, $r['status']);
        $ids = array_map(fn ($row) => (int)($row['MundaneId'] ?? $row['mundane_id'] ?? 0), $r['results']);
        $this->assertContains($this->owner, $ids, json_encode($r['results']));
        $this->assertSame([], $this->call('ownersearch', 'GET', ['q' => 'a'])['results']);
    }

    /** The JSON-body branch of read_input (F-22 carry-over): php://input swapped for a fixed body, then a real dispatch. */
    public function testJsonBodyPostIsReadAndDispatched(): void
    {
        $body = json_encode(['name' => 'json body key', 'description' => 'sent as JSON']);
        JsonInputWrapper::$body = $body;
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', JsonInputWrapper::class);
        $oldServer = $_SERVER;
        try {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['CONTENT_TYPE'] = 'application/json; charset=utf-8';
            $in = (new ReflectionMethod(Controller_AdminApi::class, 'read_input'))->invoke($this->ctl);
        } finally {
            stream_wrapper_restore('php');
            $_SERVER = $oldServer;
        }
        $this->assertSame(['name' => 'json body key', 'description' => 'sent as JSON'], $in);

        $k = $this->keys->seedApiKey(['owner_mundane_id' => $this->owner])['row'];
        $r = $this->call('update/' . (int)$k['api_key_id'], 'POST', $in);
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertSame('json body key', $r['record']['name']);
    }

    // ---- through the real controller (child process, same dispatch rule as orkui/index.php) ----

    /** @return array decoded JSON the controller echoed */
    private function http(string $route, string $method, int $uid, ?string $csrfHeader, array $post = [], string $sessionCsrf = ''): array
    {
        $arg = json_encode(['route' => $route, 'method' => $method, 'uid' => $uid, 'csrf_session' => $sessionCsrf,
            'csrf_header' => $csrfHeader, 'post' => $post]);
        $cmd = [PHP_BINARY, __DIR__ . '/../../Support/admin_api_endpoint_driver.php', $arg];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['ENVIRONMENT' => 'TEST', 'PATH' => (string)getenv('PATH')] + array_intersect_key(getenv(), ['ORK3_TEST_DB_HOST' => 1, 'ORK3_TEST_DB_PORT' => 1]));
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($p);
        $j = json_decode($out, true);
        $this->assertIsArray($j, 'driver output: ' . $out . $err);
        return $j;
    }

    public function testRealControllerCsrfHeaderRouteSplitAndGate(): void
    {
        $k = $this->keys->seedApiKey(['owner_mundane_id' => $this->owner])['row'];
        $id = (int)$k['api_key_id'];
        $token = bin2hex(random_bytes(32));
        $route = "AdminApi/keysajax/update/$id";   // four segments: the router collapses "update/ID"
        $post = ['description' => 'via real controller'];

        $r = $this->http($route, 'POST', $this->admin, null, $post, $token);
        $this->assertSame([5, 'csrf_invalid'], $this->pair($r), 'missing X-CSRF-Token');
        $r = $this->http($route, 'POST', $this->admin, str_repeat('0', 64), $post, $token);
        $this->assertSame([5, 'csrf_invalid'], $this->pair($r), 'wrong X-CSRF-Token');
        $this->assertSame('', (string)$this->pdo->query('SELECT description FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ' . $id)->fetchColumn());

        $r = $this->http($route, 'POST', $this->admin, $token, $post, $token);
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertSame($id, $r['record']['api_key_id']);
        $this->assertSame('via real controller', (string)$this->pdo->query('SELECT description FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ' . $id)->fetchColumn());

        $r = $this->http($route, 'POST', $this->plain, $token, $post, $token);
        $this->assertSame([5, 'Not authorized.'], $this->pair($r), 'non-admin session');
        $r = $this->http($route, 'POST', 0, $token, $post, $token);
        $this->assertSame([5, 'Not logged in.'], $this->pair($r));
        $r = $this->http("AdminApi/keysajax/audit/$id", 'GET', $this->admin, null);
        $this->assertSame(0, $r['status'], json_encode($r));
    }
}

/** Stand-in for the php:// stream wrapper that answers php://input with a fixed body. */
final class JsonInputWrapper
{
    public static string $body = '';
    private int $pos = 0;
    public $context;
    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return $path === 'php://input';
    }
    public function stream_read(int $count): string
    {
        $chunk = substr(self::$body, $this->pos, $count);
        $this->pos += strlen($chunk);
        return $chunk;
    }
    public function stream_eof(): bool
    {
        return $this->pos >= strlen(self::$body);
    }
    public function stream_stat(): array
    {
        return [];
    }
}
