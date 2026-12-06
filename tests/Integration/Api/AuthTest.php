<?php

declare(strict_types=1);

use Ork\Api\Auth\KeyAuthenticator;
use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Middleware\BearerAuth;
use Ork\Api\Kernel\Middleware\KeyAuth;
use Ork\Api\Kernel\Middleware\ScopeCheck;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use PHPUnit\Framework\TestCase;

/** F-17 against the ork_test sandbox: the real domain classes, fixtures for keys, players and sessions. */
final class AuthTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiKeyFixture $keys;
    private ApiSessionFixture $sessions;
    private ApiFactsFixture $players;
    private PDO $pdo;
    private int $owner;
    /** @var list<array> */
    private array $events = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->keys = ApiKeyFixture::create();
        $this->sessions = ApiSessionFixture::create();
        $this->players = ApiFactsFixture::create();
        $this->pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->owner = $this->players->player();
    }

    protected function tearDown(): void
    {
        ApiKey::override_config_(null);
        if (isset($this->keys)) {
            $this->sessions->cleanup();
            $this->keys->cleanup();
            $this->players->cleanup();
        }
    }

    private function seed(array $o = []): array
    {
        return $this->keys->seedApiKey($o + ['owner_mundane_id' => $this->owner]);
    }

    /** Runs KeyAuth, BearerAuth and ScopeCheck; returns the principal the terminal handler saw. */
    private function through(array $headers, string $scope = 'public', ?KeyAuthenticator $ka = null, string $ip = '127.0.0.1'): Principal
    {
        $r = new Request('GET', '/v2/x', [], $headers, '', [], $ip, '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $r->route = ['scope' => $scope];
        $seen = null;
        $terminal = function (Request $c) use (&$seen): Response {
            $seen = $c->principal;
            return new Response(200);
        };
        $scope = fn (Request $b): Response => (new ScopeCheck())->handle($b, $terminal);
        $bearer = fn (Request $a): Response => (new BearerAuth())->handle($a, $scope);
        (new KeyAuth($ka))->handle($r, $bearer);
        return $seen;
    }

    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (Problem $p) {
            return $p->status . ' ' . $p->errorCode;
        }
        return 'ok';
    }

    /** KeyAuthenticator whose audit calls are recorded and also forwarded to the real ApiAudit. */
    private function recording(): KeyAuthenticator
    {
        return new KeyAuthenticator(null, null, null, null, null, function (string $event, array $fields): void {
            $this->events[] = [$event, $fields];
            (new ApiAudit())->write_event($event, $fields);
        });
    }

    private function eventCount(string $event, int $keyId): int
    {
        return count(array_filter($this->events, static fn (array $e) => $e[0] === $event && $e[1]['api_key_id'] === $keyId));
    }

    // ---- the six Principal rows (overview 5.2) ----------------------------------------

    public function testRowAnonymous(): void
    {
        $p = $this->through([]);
        $this->assertSame([false, 0, 'none'], [$p->hasKey(), $p->actorId, $p->actorVia]);
    }

    public function testRowPublishableKeyNoActor(): void
    {
        $k = $this->seed(['key_type' => 'publishable', 'scopes' => ['players:read', 'admin:read']]);
        $p = $this->through(['x-ork-key' => $k['key']], 'players:read');
        $this->assertSame([$k['row']['api_key_id'], 0, 'none', ['players:read']], [$p->keyId(), $p->actorId, $p->actorVia, $p->scopes]);
    }

    public function testRowPublishableKeyWithBearer(): void
    {
        $actor = $this->players->player();
        $t = $this->sessions->seedSession($actor);
        $k = $this->seed(['key_type' => 'publishable']);
        $p = $this->through(['x-ork-key' => $k['key'], 'authorization' => 'Bearer ' . $t], 'players:read');
        $this->assertSame([$actor, 'session', $t], [$p->actorId, $p->actorVia, $p->sessionToken]);
    }

    public function testRowSecretKeyNoActor(): void
    {
        $k = $this->seed(['key_type' => 'secret', 'scopes' => ['players:read', 'idp:integration']]);
        $p = $this->through(['x-ork-key' => $k['key']], 'players:read');
        $this->assertFalse($p->hasActor());
        $this->assertTrue($p->hasKey());
        // Phase 3 gate F-1: idp:integration is held like admin:*, so it has no effect while the owner (a plain fixture
        // player, checked against the real authorization gate) is not an ORK admin.
        $this->assertSame(['players:read'], $p->scopes);
        $this->assertSame('403 insufficient_scope', $this->code(fn () => $this->through(['x-ork-key' => $k['key']], 'idp:integration')));
    }

    public function testRowSecretKeyWithBearer(): void
    {
        $actor = $this->players->player();
        $t = $this->sessions->seedSession($actor);
        $k = $this->seed(['key_type' => 'secret']);
        $p = $this->through(['x-ork-key' => $k['key'], 'authorization' => 'Bearer ' . $t]);
        $this->assertSame([$actor, 'session'], [$p->actorId, $p->actorVia]);
    }

    public function testRowActingKeyActsAsOwnerThroughEphemeralSession(): void
    {
        $k = $this->seed(['key_type' => 'secret', 'acts_as_owner' => 1, 'scopes' => ['players:read', 'admin:write']]);
        $p = $this->through(['x-ork-key' => $k['key']], 'players:read');
        $this->assertSame([$this->owner, 'service_key'], [$p->actorId, $p->actorVia]);
        $this->assertSame($this->owner, (int) (new Authorization())->IsAuthorized((string) $p->sessionToken));
        $this->assertSame(['players:read'], $p->scopes, 'admin:write never rides an acting key');
        (new ApiActorSession())->end_actor_session((string) $p->sessionToken);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "session WHERE mundane_id = ? AND user_agent LIKE 'ApiKey/%'");
        $st->execute([$this->owner]);
        $this->assertSame(0, (int) $st->fetchColumn());
        $this->assertSame('400 bad_request', $this->code(fn () => $this->through(['x-ork-key' => $k['key'], 'authorization' => 'Bearer ' . str_repeat('a', 32)])));
    }

    // ---- key failures -------------------------------------------------------------------

    public function testKeyStatesAndLastUsed(): void
    {
        $this->assertSame('401 invalid_key', $this->code(fn () => $this->through(['x-ork-key' => 'ork_sk_live_abcdefghijkl_' . str_repeat('x', 32)])));
        $this->assertSame('401 key_revoked', $this->code(fn () => $this->through(['x-ork-key' => $this->seed(['status' => 'revoked'])['key']])));
        $this->assertSame('401 key_expired', $this->code(fn () => $this->through(['x-ork-key' => $this->seed(['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)])['key']])));
        $this->assertSame('403 key_suspended', $this->code(fn () => $this->through(['x-ork-key' => $this->seed(['status' => 'suspended'])['key']])));
        $this->assertSame('401 invalid_key', $this->code(fn () => $this->through(['x-ork-key' => $this->seed(['status' => 'pending', 'secret_hash' => ''])['key']])));

        $k = $this->seed();
        $this->assertNull($k['row']['last_used_at']);
        $this->through(['x-ork-key' => $k['key'], 'x-ork-client' => 'authtest/1.0']);
        $st = $this->pdo->prepare('SELECT last_used_at, last_client FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ?');
        $st->execute([$k['row']['api_key_id']]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertNotNull($row['last_used_at']);
        $this->assertSame('authtest/1.0', $row['last_client']);
    }

    public function testDevPepperWithoutEnvironmentIs503(): void
    {
        $k = $this->seed();
        ApiKey::override_config_(['environment' => '', 'pepper' => ORK_API_DEV_PEPPER]);
        $this->assertSame('503 unavailable', $this->code(fn () => $this->through(['x-ork-key' => $k['key']])));
    }

    public function testSecretKeyWithOriginRefusedAndFlagged(): void
    {
        $k = $this->seed(['key_type' => 'secret']);
        $id = $k['row']['api_key_id'];
        $this->assertSame('403 origin_not_allowed', $this->code(fn () => $this->through(['x-ork-key' => $k['key'], 'origin' => 'https://a.example'], 'public', $this->recording())));
        // burst events are counted in the store and flushed to ork_api_audit by the daily job (F-12)
        $this->assertSame(1, $this->eventCount('key.secret_in_browser', $id));
        $this->assertNull($this->keyRow($id)['last_used_at'], 'a refused request does not count as use');
    }

    public function testAuditRowsNeverCarryACapabilityTokenFromThePath(): void
    {
        $token = 'Tok' . bin2hex(random_bytes(10));
        $k = $this->seed(['key_type' => 'secret']);
        $id = $k['row']['api_key_id'];
        $r = new Request('GET', "/v2/attendance-links/by-token/$token/sign-ins/me", [], ['x-ork-key' => $k['key'], 'origin' => 'https://a.example'], '', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $r->route = ['scope' => 'public'];
        $r->params = ['link_token' => $token];
        $this->assertSame('403 origin_not_allowed', $this->code(fn () => (new KeyAuth($this->recording()))->handle($r, fn (Request $q): Response => new Response(200))));
        $mine = array_values(array_filter($this->events, static fn (array $e) => $e[1]['api_key_id'] === $id));
        $this->assertNotEmpty($mine);
        foreach ($mine as [$event, $fields]) {
            $this->assertStringNotContainsString($token, json_encode($fields), "$event row leaks the token");
        }
        $this->assertSame('GET /v2/attendance-links/by-token/{link_token}/sign-ins/me', $mine[0][1]['operation']);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_audit WHERE operation LIKE ? OR target LIKE ?');
        $st->execute(["%$token%", "%$token%"]);
        $this->assertSame(0, (int) $st->fetchColumn());
    }

    public function testPublishableOriginLock(): void
    {
        $k = $this->seed(['key_type' => 'publishable', 'allowed_origins' => ['https://ok.example']]);
        $id = $k['row']['api_key_id'];
        $this->assertSame('ok', $this->code(fn () => $this->through(['x-ork-key' => $k['key'], 'origin' => 'https://ok.example'], 'public', $this->recording())));
        $this->assertSame('403 origin_not_allowed', $this->code(fn () => $this->through(['x-ork-key' => $k['key'], 'origin' => 'https://evil.example'], 'public', $this->recording())));
        $this->assertSame(1, $this->eventCount('origin.denied', $id));
    }

    public function testIpAllowList(): void
    {
        $k = $this->seed(['allowed_ips' => ['198.51.100.0/24']]);
        $this->assertSame('ok', $this->code(fn () => $this->through(['x-ork-key' => $k['key']], 'public', null, '198.51.100.4')));
        $this->assertSame('403 ip_not_allowed', $this->code(fn () => $this->through(['x-ork-key' => $k['key']], 'public', null, '203.0.113.4')));
    }

    public function testRestrictedOwnerOnlyAffectsActingAndAdminKeys(): void
    {
        $pub = $this->seed(['key_type' => 'publishable']);
        $sec = $this->seed(['key_type' => 'secret']);
        $acting = $this->seed(['key_type' => 'secret', 'acts_as_owner' => 1]);
        $admin = $this->seed(['key_type' => 'secret', 'scopes' => ['admin:read']]);
        $yes = new KeyAuthenticator(null, null, null, null, static fn () => true);
        $this->assertSame('ok', $this->code(fn () => $this->through(['x-ork-key' => $acting['key']])));
        $this->assertSame('ok', $this->code(fn () => $this->through(['x-ork-key' => $admin['key']], 'public', $yes)));
        $this->players->updatePlayer($this->owner, ['penalty_box' => 1]);
        // (c) other keys never read the owner's state
        $this->assertSame('ok', $this->code(fn () => $this->through(['x-ork-key' => $pub['key']])));
        $this->assertSame('ok', $this->code(fn () => $this->through(['x-ork-key' => $sec['key']])));
        // (a) acting key and (b) admin:* key are refused, every request
        $this->assertSame('403 account_restricted', $this->code(fn () => $this->through(['x-ork-key' => $acting['key']])));
        $this->assertSame('403 account_restricted', $this->code(fn () => $this->through(['x-ork-key' => $admin['key']], 'public', $yes)));
    }

    public function testMissingOwnerRefusedOnlyForActingAndAdminKeys(): void
    {
        $ghost = 2000000000;
        $this->assertSame('ok', $this->code(fn () => $this->through(['x-ork-key' => $this->seed(['owner_mundane_id' => $ghost])['key']])));
        $this->assertSame('403 account_restricted', $this->code(fn () => $this->through(['x-ork-key' => $this->seed(['owner_mundane_id' => $ghost, 'acts_as_owner' => 1])['key']])));
        $this->assertSame('403 account_restricted', $this->code(fn () => $this->through(['x-ork-key' => $this->seed(['owner_mundane_id' => $ghost, 'scopes' => ['admin:read']])['key']])));
    }

    // ---- bearer failures ------------------------------------------------------------------

    public function testBearerFailures(): void
    {
        $actor = $this->players->player();
        $t = $this->sessions->seedSession($actor);
        $k = $this->seed();
        $h = ['x-ork-key' => $k['key']];
        $this->assertSame('401 key_required', $this->code(fn () => $this->through(['authorization' => 'Bearer ' . $t])));
        $this->assertSame('401 invalid_token', $this->code(fn () => $this->through($h + ['authorization' => 'Bearer nothex'])));
        $this->assertSame('401 invalid_token', $this->code(fn () => $this->through($h + ['authorization' => 'Bearer ' . str_repeat('0', 32)])));
        // active = 0 is not a restriction
        $this->players->updatePlayer($actor, ['active' => 0]);
        $this->assertSame('ok', $this->code(fn () => $this->through($h + ['authorization' => 'Bearer ' . $t])));
        $this->players->updatePlayer($actor, ['active' => 1, 'penalty_box' => 1]);
        $this->assertSame('403 account_restricted', $this->code(fn () => $this->through($h + ['authorization' => 'Bearer ' . $t])));
    }

    public function testSuspensionFutureRefusedPastAccepted(): void
    {
        $actor = $this->players->player();
        $t = $this->sessions->seedSession($actor);
        $h = ['x-ork-key' => $this->seed()['key'], 'authorization' => 'Bearer ' . $t];
        $this->players->updatePlayer($actor, ['suspended' => 1, 'suspended_until' => date('Y-m-d', time() + 5 * 86400)]);
        // F-31: IsAuthorized itself already refuses a suspended player's token (401), before account_state
        $this->assertSame('401 invalid_token', $this->code(fn () => $this->through($h)));
        $this->players->updatePlayer($actor, ['suspended' => 1, 'suspended_until' => date('Y-m-d', time() - 5 * 86400)]);
        $this->assertSame('ok', $this->code(fn () => $this->through($h)));
    }

    public function testSessionOlderThanMaximumAgeRefused(): void
    {
        $actor = $this->players->player();
        $t = $this->sessions->seedSession($actor);
        $h = ['x-ork-key' => $this->seed()['key'], 'authorization' => 'Bearer ' . $t];
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'session SET created = ? WHERE token = ?')
            ->execute([date('Y-m-d H:i:s', time() - (ORK_API_SESSION_MAX_AGE_DAYS + 5) * 86400), SessionTokenDigest::digest_token($t)]);
        $this->assertSame('401 token_expired', $this->code(fn () => $this->through($h)));
    }

    // ---- admin scopes -----------------------------------------------------------------------

    public function testAdminScopeDroppedWhenOwnerIsNotAnAdmin(): void
    {
        $actor = $this->players->player();
        $t = $this->sessions->seedSession($actor);
        $k = $this->seed(['key_type' => 'secret', 'scopes' => ['admin:read']]);
        $h = ['x-ork-key' => $k['key'], 'authorization' => 'Bearer ' . $t];
        // the real AuthorizationGate: a fresh fixture player holds no admin authority
        $this->assertSame('403 insufficient_scope', $this->code(fn () => $this->through($h, 'admin:read')));
        // owner is an admin on this request (injected): the scope holds
        $yes = new KeyAuthenticator(null, null, null, null, static fn () => true);
        $this->assertSame('ok', $this->code(fn () => $this->through($h, 'admin:read', $yes)));
        // owner loses admin although the actor (a different player) still is one: refused
        $owner = $this->owner;
        $no = new KeyAuthenticator(null, null, null, null, static fn (int $id) => $id !== $owner);
        $this->assertSame('403 insufficient_scope', $this->code(fn () => $this->through($h, 'admin:read', $no)));
    }

    private function keyRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }
}
