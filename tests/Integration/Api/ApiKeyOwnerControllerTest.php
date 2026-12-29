<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.ApiKeyOwner.php';
require_once DIR_UI . 'model/model.ApiKeyOwner.php';
require_once DIR_UI . 'model/model.KeyPageSecurity.php';

/**
 * Controller_ApiKeyOwner decisions: ownership 404s, password step-up on confirm, lapse,
 * restricted owner, audit rows, verbs, plus one pass through the real controller in a child
 * process. dispatch() is driven directly with the constructor skipped. No real account.
 */
final class ApiKeyOwnerControllerTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiFactsFixture $fx;
    private ApiKeyFixture $keys;
    private PDO $pdo;
    private int $admin = 0;
    private int $owner = 0;
    private int $other = 0;
    private object $session;
    private Model_KeyPageSecurity $sec;
    private Controller_ApiKeyOwner $ctl;
    private KpsFakeStore $store;
    /** @var list<string> */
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
        $this->admin = $this->fx->player();
        $this->owner = $this->playerWithPassword('Owner pass 1');
        $this->other = $this->playerWithPassword('Other pass 1');
        $this->store = new KpsFakeStore();
        $this->boot($this->owner);
    }

    protected function tearDown(): void
    {
        if (!isset($this->fx)) {
            return;
        }
        $this->keys->cleanup();
        foreach ([$this->admin, $this->owner, $this->other] as $p) {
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

    private function boot(int $uid): void
    {
        $this->session = new KpsFakeSession();
        $this->session->user_id = $uid;
        $this->sec = new Model_KeyPageSecurity($this->session, $this->store);
        $ctl = (new ReflectionClass(Controller_ApiKeyOwner::class))->newInstanceWithoutConstructor();
        $ctl->session = $this->session;
        $ctl->ApiKeyOwner = new Model_ApiKeyOwner();
        $ctl->KeyPageSecurity = $this->sec;
        $this->ctl = $ctl;
    }

    private function call(string $path, string $verb = 'POST', array $in = [], string|null|false $csrf = false): array
    {
        $csrf = $csrf === false ? $this->sec->csrf_token() : $csrf;
        return (new ReflectionMethod(Controller_ApiKeyOwner::class, 'dispatch'))->invoke($this->ctl, $path, $verb, $in, $csrf);
    }

    private function acting(array $o = []): int
    {
        $row = $this->keys->seedApiKey($o + [
            'owner_mundane_id' => $this->owner, 'created_by' => $this->admin, 'acts_as_owner' => 1,
            'status' => 'pending', 'secret_hash' => '', 'environment' => 'test', 'scopes' => ['players:read'],
        ])['row'];
        return (int)$row['api_key_id'];
    }

    private function row(int $id): array
    {
        return $this->pdo->query('SELECT status, secret_hash FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    }

    private function audit(int $id, string $event): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_audit WHERE api_key_id = ? AND event = ?');
        $st->execute([$id, $event]);
        return (int)$st->fetchColumn();
    }

    private function pair(array $r): array
    {
        return [$r['status'], $r['error'] ?? ''];
    }

    public function testLoggedOutIsRefused(): void
    {
        $this->session->user_id = null;
        $this->assertSame([5, 'Not logged in.'], $this->pair($this->call('list', 'GET')));
    }

    public function testVerbsAndCsrf(): void
    {
        $id = $this->acting();
        foreach (['confirm', 'decline', 'revoke'] as $a) {
            $this->assertSame([1, 'method_not_allowed'], $this->pair($this->call("$a/$id", 'GET')), $a);
            foreach ([null, 'nope'] as $bad) {
                $this->assertSame([5, 'csrf_invalid'], $this->pair($this->call("$a/$id", 'POST', ['password' => 'Owner pass 1'], $bad)), $a);
            }
        }
        $this->assertSame('method_not_allowed', $this->call('list', 'POST')['error']);
        $this->assertSame('pending', $this->row($id)['status']);
    }

    public function testListShowsOnlyOwnKeysWithPersonaAndLapseDate(): void
    {
        $mine = $this->acting();
        $this->acting(['owner_mundane_id' => $this->other]);
        $r = $this->call('list', 'GET');
        $this->assertSame(0, $r['status']);
        $this->assertSame([$mine], array_column($r['keys'], 'id'));
        $k = $r['keys'][0];
        $this->assertSame((string)(new Player())->GetPersona($this->admin), $k['requested_by']);
        $this->assertNotNull($k['lapses_at']);
        $this->assertSame('Read player profiles', $k['scopes'][0]['words']);
        $this->assertStringNotContainsString('secret_hash', json_encode($r));
    }

    public function testAnotherPlayersKeyIs404ForConfirmDeclineAndRevoke(): void
    {
        $pending = $this->acting(['owner_mundane_id' => $this->other]);
        $active = $this->acting(['owner_mundane_id' => $this->other, 'status' => 'active']);
        foreach (['confirm' => $pending, 'decline' => $pending, 'revoke' => $active] as $a => $id) {
            $r = $this->call("$a/$id", 'POST', ['password' => 'Owner pass 1']);
            $this->assertSame([1, 'not_found', 404], [$r['status'], $r['error'], $r['http']], $a);
        }
        $this->assertSame('pending', $this->row($pending)['status']);
        $this->assertSame('active', $this->row($active)['status']);
        $this->assertSame(0, $this->audit($pending, 'key.owner_declined'));
        $this->assertSame('not_found', $this->call('confirm/999999999', 'POST', ['password' => 'Owner pass 1'])['error']);
        // a non-acting key owned by the viewer is not this page's business either
        $plain = (int)$this->keys->seedApiKey(['owner_mundane_id' => $this->owner])['row']['api_key_id'];
        $this->assertSame('not_found', $this->call("revoke/$plain")['error']);
        $this->assertSame('active', $this->row($plain)['status']);
    }

    public function testConfirmNeedsTheRightPassword(): void
    {
        $id = $this->acting();
        $this->assertSame([1, 'step_up_failed'], $this->pair($this->call("confirm/$id")));
        $this->assertSame([1, 'step_up_failed'], $this->pair($this->call("confirm/$id", 'POST', ['password' => 'wrong'])));
        $this->assertSame(['status' => 'pending', 'secret_hash' => ''], $this->row($id));
    }

    public function testConfirmActivatesAndReturnsKeyOnceThenFails(): void
    {
        $id = $this->acting();
        $r = $this->call("confirm/$id", 'POST', ['password' => 'Owner pass 1']);
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertMatchesRegularExpression('/^ork_sk_test_/', $r['key']);
        $this->assertSame('active', $r['record']['status']);
        $this->assertArrayNotHasKey('secret_hash', $r['record']);
        $this->assertSame('active', $this->row($id)['status']);
        $this->assertSame(1, $this->audit($id, 'key.owner_confirmed'));
        $list = json_encode($this->call('list', 'GET'));
        $this->assertStringNotContainsString($r['key'], $list);
        $this->assertStringNotContainsString($r['key'], json_encode($this->pdo->query('SELECT message FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . $this->admin)->fetchAll()));
        $again = $this->call("confirm/$id", 'POST', ['password' => 'Owner pass 1']);
        $this->assertSame([1, 'conflict'], $this->pair($again));
        $this->assertArrayNotHasKey('key', $again);
    }

    public function testRequesterWhoIsAlsoTheOwnerGetsOneNoticeOnConfirm(): void
    {
        $id = $this->acting(['created_by' => $this->owner]);
        $r = $this->call("confirm/$id", 'POST', ['password' => 'Owner pass 1']);
        $this->assertSame(0, $r['status'], json_encode($r));
        $types = $this->pdo->query('SELECT type FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . $this->owner . ' ORDER BY notification_id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['api_key_activated'], $types);
    }

    public function testConfirmAfterLapseFails(): void
    {
        $id = $this->acting(['created_at' => gmdate('Y-m-d H:i:s', time() - 8 * 86400)]);
        $r = $this->call("confirm/$id", 'POST', ['password' => 'Owner pass 1']);
        $this->assertSame([1, 'conflict'], $this->pair($r));
        $this->assertSame('pending', $this->row($id)['status']);
    }

    public function testRestrictedOwnerSeesListButCannotConfirm(): void
    {
        $id = $this->acting();
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET suspended = 1, suspended_until = NULL WHERE mundane_id = ' . $this->owner);
        $this->assertSame([$id], array_column($this->call('list', 'GET')['keys'], 'id'));
        $r = $this->call("confirm/$id", 'POST', ['password' => 'Owner pass 1']);
        $this->assertSame([1, 'owner_restricted'], $this->pair($r));
        $this->assertSame(['status' => 'pending', 'secret_hash' => ''], $this->row($id));
    }

    public function testDeclineWritesAuditAndNotifiesAdmin(): void
    {
        $id = $this->acting();
        $r = $this->call("decline/$id", 'POST', ['reason' => 'not me']);
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertSame('revoked', $this->row($id)['status']);
        $this->assertSame(1, $this->audit($id, 'key.owner_declined'));
        $this->assertSame('api_key_declined', $this->pdo->query('SELECT type FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . $this->admin)->fetchColumn());
        $this->assertSame([1, 'conflict'], $this->pair($this->call("decline/$id")));
    }

    public function testOwnerSeesAndRevokesASuspendedKey(): void
    {
        $id = $this->acting(['status' => 'suspended', 'secret_hash' => str_repeat('a', 64)]);
        $list = $this->call('list', 'GET');
        $this->assertContains($id, array_column($list['keys'], 'id'), 'a suspended key stays on the owner page');
        $this->assertSame('suspended', $list['keys'][array_search($id, array_column($list['keys'], 'id'), true)]['status']);
        $r = $this->call("revoke/$id");
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertSame('revoked', $this->row($id)['status']);
    }

    public function testRevokeWritesAuditAsOwnerAndNeedsNoPassword(): void
    {
        $id = $this->acting(['status' => 'active', 'secret_hash' => str_repeat('a', 64)]);
        $r = $this->call("revoke/$id");
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertSame('revoked', $this->row($id)['status']);
        $this->assertSame(1, $this->audit($id, 'key.revoked'));
        $detail = (string)$this->pdo->query('SELECT detail FROM ' . DB_PREFIX . 'api_audit WHERE api_key_id = ' . $id . " AND event = 'key.revoked'")->fetchColumn();
        $this->assertStringContainsString('"revoked_by_role":"owner"', $detail);
        $this->assertSame('api_key_owner_revoked', $this->pdo->query('SELECT type FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . $this->admin)->fetchColumn());
        $pending = $this->acting();
        $this->assertSame([1, 'conflict'], $this->pair($this->call("revoke/$pending")), 'a pending request is declined, not revoked');
    }

    public function testTheSixthWrongPasswordIsLocked(): void
    {
        $id = $this->acting();
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame('step_up_failed', $this->call("confirm/$id", 'POST', ['password' => 'bad' . $i])['error']);
        }
        $this->assertSame('step_up_locked', $this->call("confirm/$id", 'POST', ['password' => 'Owner pass 1'])['error']);
        $this->assertSame('pending', $this->row($id)['status']);
    }

    // ---- through the real controller (child process) ----

    private function http(string $route, string $method, int $uid, ?string $csrfHeader, array $post = [], string $sessionCsrf = ''): array
    {
        $arg = json_encode(['route' => $route, 'method' => $method, 'uid' => $uid, 'csrf_session' => $sessionCsrf, 'csrf_header' => $csrfHeader, 'post' => $post]);
        $cmd = [PHP_BINARY, __DIR__ . '/../../Support/admin_api_endpoint_driver.php', $arg];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['ENVIRONMENT' => 'TEST', 'PATH' => (string)getenv('PATH')] + array_intersect_key(getenv(), ['ORK3_TEST_DB_HOST' => 1, 'ORK3_TEST_DB_PORT' => 1]));
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($p);
        $j = json_decode($out, true);
        $this->assertIsArray($j, 'driver output: ' . $out . $err);
        return $j;
    }

    public function testRealControllerCsrfRouteSplitOwnershipAndConfirm(): void
    {
        $id = $this->acting();
        $mine = "ApiKeyOwner/ajax/confirm/$id";   // four segments: the router collapses "confirm/ID"
        $token = bin2hex(random_bytes(32));
        $post = ['password' => 'Owner pass 1'];

        $this->assertSame([5, 'csrf_invalid'], $this->pair($this->http($mine, 'POST', $this->owner, null, $post, $token)));
        $this->assertSame([5, 'csrf_invalid'], $this->pair($this->http($mine, 'POST', $this->owner, str_repeat('0', 64), $post, $token)));
        $this->assertSame([1, 'method_not_allowed'], $this->pair($this->http($mine, 'GET', $this->owner, null)));
        $this->assertSame('pending', $this->row($id)['status']);
        // a different logged-in player cannot confirm it
        $r = $this->http($mine, 'POST', $this->other, $token, ['password' => 'Other pass 1'], $token);
        $this->assertSame([1, 'not_found'], $this->pair($r));
        $this->assertSame('pending', $this->row($id)['status']);
        $this->assertSame([5, 'Not logged in.'], $this->pair($this->http($mine, 'POST', 0, $token, $post, $token)));

        $r = $this->http($mine, 'POST', $this->owner, $token, $post, $token);
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertMatchesRegularExpression('/^ork_sk_test_/', $r['key']);
        $this->assertSame('active', $this->row($id)['status']);
        $this->assertSame('not_found', $this->http("ApiKeyOwner/ajax/revoke/$id", 'POST', $this->other, $token, [], $token)['error']);
        $this->assertSame('active', $this->row($id)['status']);
    }
}
