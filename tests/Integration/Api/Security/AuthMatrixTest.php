<?php

declare(strict_types=1);

use Ork\Api\Auth\BearerAuthenticator;
use Ork\Api\Auth\KeyAuthenticator;
use Ork\Api\Auth\Scopes;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Kernel;
use Ork\Api\Kernel\KernelFactory;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Middleware\Idempotency;
use Ork\Api\Kernel\Middleware\IdempotencyReplay;
use Ork\Api\Kernel\Middleware\PolicyCheck;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Policy\PolicyRegistry;
use Ork\Api\RateLimit\ArrayStore;
use Ork\Api\RateLimit\Limits;

require_once __DIR__ . '/../../../Support/RouteSampler.php';
require_once DIR_UI . 'controller/controller.ApiKeyOwner.php';
require_once DIR_UI . 'model/model.ApiKeyOwner.php';
require_once DIR_UI . 'model/model.KeyPageSecurity.php';
require_once DIR_UI . 'model/model.AdminApi.php';
require_once __DIR__ . '/../KeyPageSecurityTest.php'; // KpsFakeSession, KpsFakeStore

/** Answers in place of a layer the authentication matrix does not exercise. */
final class AuthMatrixPassThrough implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        return $next($request);
    }
}

/**
 * The authentication boundary of EVERY compiled operation, data-driven off
 * `orkservice/Api/generated/routes.v2.php` (a route added later is covered with no change here).
 *
 * Each sweep sends one RouteSampler request per operation through the real kernel onion (RouteMatch, BodyLimits,
 * AuthFailGuard, KeyAuth, BearerAuth, RateLimit, ScopeCheck, InputValidation, Preconditions) and compares the answer
 * with the route's declared scope. The handler is always a stub that answers `X-Auth-Matrix: reached`, so no domain
 * code runs and nothing is written; PolicyCheck and the idempotency layers are pass-throughs except in the one sweep
 * that runs the real policy engine (actor_required). "Accepted" therefore means: every authentication layer let the
 * request through AND the sampled request passed validation and preconditions, which is also the proof that the
 * sampler built a valid request for every route (zero routes skipped; RouteSamplerFailure fails the test).
 *
 * Authorization (which actor may do what) is H-02's suite; this one is who is let in at all.
 */
final class AuthMatrixTest extends ApiTestCase
{
    private const REACHED = 'reached';

    private static ?array $routeTable = null;
    private static ?array $schemaTable = null;

    private RouteSampler $sampler;
    private ApiFactsFixture $fx;
    /** A global ORK admin: owner of every matrix key, so admin:* scopes are effective. */
    private int $owner = 0;
    /** An inactive player (active = 0): accepted as an actor. */
    private int $actor = 0;
    /** Replace PolicyCheck (and the idempotency layers) with pass-throughs. */
    private bool $stubPolicy = true;
    /** A new rate-limit store per request, so one sweep never trips the per-key or failed-auth buckets. */
    private bool $freshStore = true;
    /** @var list<int> */
    private array $notified = [];
    /** @var list<string> */
    private array $credentialKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$routeTable ??= require dirname(__DIR__, 4) . '/orkservice/Api/generated/routes.v2.php';
        self::$schemaTable ??= require dirname(__DIR__, 4) . '/orkservice/Api/generated/schemas.v2.php';
        $this->useRoutes(self::$routeTable, self::$schemaTable, static fn (array $handler): callable => static fn (Request $r, Context $c): Response => new Response(
            200,
            ['Content-Type' => 'application/json', 'X-Auth-Matrix' => self::REACHED],
            '{"data":{"reached":true}}'
        ));
        $this->kernelOverrides['usage'] = new class () {
            public function record_call(mixed ...$args): void
            {
            }
        };
        $this->sampler = new RouteSampler(self::$routeTable);
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->owner = $this->fx->player();
        $this->grantAdmin($this->owner);
        $this->actor = $this->fx->player(['active' => 0]);
        $this->stubPolicy = true;
        $this->freshStore = true;
        $this->notified = [$this->owner];
        $this->credentialKeys = [];
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            foreach ($this->notified as $p) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ?')->execute([$p]);
            }
            $del = $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'credential WHERE `key` = ?');
            foreach ($this->credentialKeys as $k) {
                $del->execute([$k]);
            }
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    protected function kernel(): Kernel
    {
        if ($this->freshStore) {
            $this->store = new ArrayStore();
        }
        $o = $this->kernelOverrides + ['store' => $this->store];
        $middleware = KernelFactory::middleware($o['routes'], $o['schemas'], $o);
        foreach ($middleware as $i => $m) {
            $skip = $m instanceof IdempotencyReplay || $m instanceof Idempotency || ($this->stubPolicy && $m instanceof PolicyCheck);
            if ($skip) {
                $middleware[$i] = new AuthMatrixPassThrough();
            }
        }
        return new Kernel($o['routes'], $o['schemas'], $middleware, $o['handlerFactory']);
    }

    /** The matrix is only as good as the declarations it reads: every operation names a known scope and policy. */
    public function testEveryRouteDeclaresAKnownScopeAndPolicy(): void
    {
        $bad = [];
        $leaves = static function (array $node) use (&$leaves): array {
            foreach (['all', 'any'] as $op) {
                if (isset($node[$op])) {
                    return array_merge(...array_map($leaves, $node[$op]));
                }
            }
            return [(string) ($node['name'] ?? '')];
        };
        foreach (RouteSampler::expand(self::$routeTable) as $route) {
            $scope = $route['scope'] ?? null;
            if (!is_string($scope) || ($scope !== 'public' && !in_array($scope, Scopes::ALL, true))) {
                $bad[] = $route['id'] . ': scope ' . json_encode($scope);
            }
            $policy = $route['policy'] ?? null;
            $unknown = is_array($policy) && $policy !== [] ? array_diff($leaves($policy), PolicyRegistry::NAMES) : ['(none)'];
            if ($unknown !== []) {
                $bad[] = $route['id'] . ': policy ' . implode(', ', $unknown);
            }
        }
        $this->assertNotEmpty(self::$routeTable['ops']);
        $this->assertSame([], $bad);
    }

    // ---- per-route sweeps: keys -------------------------------------------------------------

    /** The positive control: a key holding every scope plus an inactive player's token is let in on every route. */
    public function testEveryRouteAcceptsAFullKeyWithAnInactivePlayersToken(): void
    {
        $key = $this->fullKey();
        $token = $this->sessions->seedSession($this->actor);
        $this->sweep(
            fn (array $s): array => ['key' => $key, 'headers' => ['authorization' => 'Bearer ' . $token]],
            fn (array $route): string => self::REACHED
        );
    }

    public function testNoCredentialIsRefusedUnlessTheRouteIsPublic(): void
    {
        $this->sweep(
            fn (array $s): array => [],
            fn (array $route): string => $route['scope'] === 'public' ? self::REACHED : '401 key_required'
        );
    }

    /** @return array<string,array{0:string,1:string}> case => [key kind, expected outcome] */
    public static function badKeys(): array
    {
        return [
            'malformed key' => ['malformed', '401 invalid_key'],
            'well-formed key with an unknown prefix' => ['unknown_prefix', '401 invalid_key'],
            'right prefix, wrong secret' => ['wrong_secret', '401 invalid_key'],
            'revoked key' => ['revoked', '401 key_revoked'],
            'suspended key' => ['suspended', '403 key_suspended'],
            'expired key' => ['expired', '401 key_expired'],
            'pending acting-key request (no secret yet)' => ['pending', '401 invalid_key'],
            'key restricted to other addresses' => ['ip_restricted', '403 ip_not_allowed'],
        ];
    }

    /** A presented key that is not usable is refused on every route, public ones included (a sent key is always checked). */
    #[\PHPUnit\Framework\Attributes\DataProvider('badKeys')]
    public function testUnusableKeyIsRefusedOnEveryRoute(string $kind, string $expected): void
    {
        $key = match ($kind) {
            'malformed' => 'ork_sk_live_not-a-key',
            'unknown_prefix' => ApiKey::generate_key('secret', 'live')['key'],
            'wrong_secret' => $this->wrongSecret($this->fullKey()),
            'revoked' => $this->fullKey(['status' => 'revoked']),
            'suspended' => $this->fullKey(['status' => 'suspended']),
            'expired' => $this->fullKey(['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]),
            'pending' => $this->pendingActingKey(),
            'ip_restricted' => $this->fullKey(['allowed_ips' => ['198.51.100.0/24']]),
        };
        $this->sweep(fn (array $s): array => ['key' => $key], fn (array $route): string => $expected);
    }

    public function testPublishableKeyFromADisallowedOriginIsRefused(): void
    {
        $key = $this->fullKey(['key_type' => 'publishable', 'allowed_origins' => ['https://allowed.example']]);
        $this->sweep(
            fn (array $s): array => ['key' => $key, 'headers' => ['origin' => 'https://evil.example']],
            fn (array $route): string => '403 origin_not_allowed'
        );
    }

    public function testSecretKeySentWithAnOriginHeaderIsRefused(): void
    {
        $key = $this->fullKey();
        $this->sweep(
            fn (array $s): array => ['key' => $key, 'headers' => ['origin' => 'https://app.example']],
            fn (array $route): string => '403 origin_not_allowed'
        );
    }

    /** A key holding every scope EXCEPT the route's own: no scope implies another (admin:write does not grant admin:read). */
    public function testKeyLackingOnlyTheRoutesScopeIsRefused(): void
    {
        $this->sweep(
            fn (array $s): array => ['key' => $this->fullKey(['scopes' => array_values(array_diff(Scopes::ALL, [$s['route']['scope']]))])],
            fn (array $route): string => $route['scope'] === 'public' ? self::REACHED : '403 insufficient_scope'
        );
    }

    /** A publishable key never carries admin:* or idp:integration, even when stored with them and owned by an admin. */
    public function testPublishableKeyIsRefusedOnAdminRoutesOnly(): void
    {
        $key = $this->fullKey(['key_type' => 'publishable']);
        $this->sweep(
            fn (array $s): array => ['key' => $key],
            fn (array $route): string => in_array($route['scope'], Scopes::PUBLISHABLE_FORBIDDEN, true) ? '403 insufficient_scope' : self::REACHED
        );
    }

    public function testCredentialsInTheQueryStringAreRefused(): void
    {
        $key = $this->fullKey();
        $names = ['key', 'token', 'Token', 'x-ork-key'];
        $i = 0;
        $this->sweep(
            function (array $s) use ($key, $names, &$i): array {
                return ['key' => $key, 'query' => [$names[$i++ % count($names)] => $key]];
            },
            fn (array $route): string => '400 credentials_in_query'
        );
    }

    // ---- per-route sweeps: Bearer tokens ------------------------------------------------------

    /** @return array<string,array{0:string,1:string}> case => [token kind, expected outcome] */
    public static function badTokens(): array
    {
        return [
            'Bearer without a key' => ['no_key', '401 key_required'],
            'malformed token' => ['malformed', '401 invalid_token'],
            'unknown token' => ['unknown', '401 invalid_token'],
            'expired session' => ['expired', '401 invalid_token'],
            'session past the absolute maximum age' => ['too_old', '401 token_expired'],
            'stored digest presented as the token (F-31)' => ['digest', '401 invalid_token'],
            // Deviation from the plan's "403 account_restricted": Authorization::IsAuthorized already refuses a
            // restricted player's token, so BearerAuthenticator never reaches its account_state check for a fresh token.
            // The request is refused either way; see the H-01 report.
            'player with an effective suspension' => ['suspended', '401 invalid_token'],
            'player in the penalty box' => ['penalty_box', '401 invalid_token'],
            'player marked as a Legend (in memoriam)' => ['legend', '401 invalid_token'],
            'valid token sent with an acting (acts_as_owner) key' => ['acting', '400 bad_request'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badTokens')]
    public function testUnusableBearerTokenIsRefusedOnEveryRoute(string $kind, string $expected): void
    {
        $key = $kind === 'acting'
            ? $this->actingKey($this->owner, array_values(array_diff(Scopes::ALL, Scopes::ACTS_AS_OWNER_FORBIDDEN)))
            : $this->fullKey();
        $headers = ['authorization' => 'Bearer ' . $this->badToken($kind)];
        $this->sweep(
            fn (array $s): array => ($kind === 'no_key' ? [] : ['key' => $key]) + ['headers' => $headers],
            fn (array $route): string => $expected
        );
    }

    /** The real policy engine: a keyed caller without an actor is answered 401 actor_required where no branch can allow it. */
    public function testActorPoliciesRefuseAKeyWithoutAnActor(): void
    {
        $this->stubPolicy = false;
        $key = $this->fullKey(['scopes' => array_values(array_diff(Scopes::ALL, ['admin:read', 'admin:write']))]);
        $admin = $this->fullKey();
        $this->sweep(
            // admin routes keep the admin-owned key (their policy `admin` is an actor policy too)
            fn (array $s): array => ['key' => str_starts_with($s['route']['scope'], 'admin:') ? $admin : $key],
            fn (array $route): string => self::policyNeedsActor($route['policy']) ? '401 actor_required' : 'not 401 and not 5xx'
        );
    }

    /**
     * AuthFailGuard on every route: after AUTH_FAIL_PER_MINUTE failed credentials from one address (the plan's "ten" is
     * 30/min per IP, overview 6.4), a GOOD key from that address is 429 without any key or token lookup.
     */
    public function testFailedAuthenticationBucketRefusesBeforeAnyLookupOnEveryRoute(): void
    {
        $lookups = 0;
        $this->countLookups($lookups);
        $good = $this->fullKey();
        $this->freshStore = false;
        $failures = [];
        $n = 0;
        foreach ($this->sampler->operationIds() as $op) {
            $s = $this->sampler->sample($op);
            $this->store = new ArrayStore();
            $ip = '198.51.100.' . (1 + $n % 250);
            for ($i = 0; $i < Limits::AUTH_FAIL_PER_MINUTE; $i++) {
                $this->send($s, ['key' => 'ork_sk_live_bad' . $i, 'ip' => $ip]);
            }
            $before = $lookups;
            $r = $this->send($s, ['key' => $good, 'ip' => $ip]);
            $got = $this->outcome($r);
            if ($got !== '429 rate_limited' || $lookups !== $before || $this->header($r, 'Retry-After') === '') {
                $failures[] = sprintf('%s: %s, %d lookup(s), Retry-After "%s"', $op, $got, $lookups - $before, $this->header($r, 'Retry-After'));
            }
            $n++;
        }
        $this->assertSame(count(RouteSampler::expand(self::$routeTable)), $n);
        $this->assertSame([], $failures);
    }

    // ---- once, not per route --------------------------------------------------------------------

    /** Mixed failures (bad keys and bad tokens) share the bucket; the good key is refused unlooked-up; another address is not. */
    public function testTenBadCredentialsThenAGoodKeyIsRateLimitedWithoutLookup(): void
    {
        $lookups = 0;
        $this->countLookups($lookups);
        $this->freshStore = false;
        $this->store = new ArrayStore();
        $good = $this->fullKey();
        $s = $this->sampleFor('players:read');
        $bad = [
            ['key' => 'ork_sk_live_not-a-key'],
            ['key' => ApiKey::generate_key('secret', 'live')['key']],
            ['key' => $this->wrongSecret($good)],
            ['key' => $good, 'headers' => ['authorization' => 'Bearer ' . str_repeat('0', 32)]],
            ['key' => $good, 'headers' => ['authorization' => 'Bearer nothex']],
        ];
        for ($i = 0; $i < Limits::AUTH_FAIL_PER_MINUTE; $i++) {
            $this->assertSame(401, $this->send($s, $bad[$i % count($bad)] + ['ip' => '203.0.113.7'])->status);
        }
        $before = $lookups;
        $r = $this->send($s, ['key' => $good, 'ip' => '203.0.113.7']);
        $this->assertProblem($r, 429, 'rate_limited');
        $this->assertSame($before, $lookups, 'the refused request looked up no key and no token');
        $this->assertNotSame('', $this->header($r, 'Retry-After'));
        $this->assertSame(self::REACHED, $this->outcome($this->send($s, ['key' => $good, 'ip' => '203.0.113.8'])));
    }

    /**
     * The acting-key lifecycle: an admin's request yields no key material; the key is unusable (401 invalid_key) until
     * its owner confirms with the right password; a wrong password does not activate it; once confirmed it works; a
     * declined or lapsed request never activates.
     */
    public function testActingKeyIsUnusableUntilItsOwnerConfirmsWithTheirPassword(): void
    {
        $ownerPassword = 'Matrix pass 1';
        $keyOwner = $this->playerWithPassword($ownerPassword);
        $this->notified[] = $keyOwner;
        $admin = new Model_AdminApi();
        $spec = [
            'name' => 'auth-matrix acting', 'owner_mundane_id' => $keyOwner, 'key_type' => 'secret', 'environment' => 'live',
            'scopes' => ['players:read'], 'allowed_ips' => ['0.0.0.0/0'],
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 30 * 86400),
        ];
        $request = function () use ($admin, $spec): array {
            $r = $admin->request($spec, $this->owner);
            $this->assertTrue($r['ok'] ?? false, json_encode($r));
            $this->keys->track((int) $r['record']['api_key_id']);
            $this->assertArrayNotHasKey('key', $r, 'the requesting admin never receives key material');
            $this->assertDoesNotMatchRegularExpression('/ork_sk_/', json_encode($r));
            $this->assertArrayNotHasKey('secret_hash', $r['record']);
            return $r['record'];
        };
        $s = $this->sampleFor('players:read');

        // pending: no secret exists, so any key with its prefix is refused
        $rec = $request();
        $id = (int) $rec['api_key_id'];
        $forged = 'ork_sk_live_' . $rec['key_prefix'] . '_' . str_repeat('A', 32);
        $this->assertSame('401 invalid_key', $this->outcome($this->send($s, ['key' => $forged])));

        // a wrong password does not activate it
        $ctl = $this->ownerController($keyOwner);
        $this->assertSame('step_up_failed', $ctl("confirm/$id", ['password' => 'not the password'])['error'] ?? null);
        $this->assertSame(['pending', ''], $this->keyState($id));
        $this->assertSame('401 invalid_key', $this->outcome($this->send($s, ['key' => $forged])));

        // the right password: the owner (only) receives the key, and it works at once
        $ok = $ctl("confirm/$id", ['password' => $ownerPassword]);
        $this->assertSame(0, $ok['status'], json_encode($ok));
        $key = (string) $ok['key'];
        $this->assertStringStartsWith('ork_sk_live_' . $rec['key_prefix'] . '_', $key);
        $this->assertSame(self::REACHED, $this->outcome($this->send($s, ['key' => $key])));
        $this->assertKeyMaterialNowhere($key, $id);

        // declined: can never be confirmed
        $declined = (int) $request()['api_key_id'];
        $this->assertSame(0, $ctl("decline/$declined", ['reason' => 'not mine'])['status']);
        $this->assertSame('conflict', $ctl("confirm/$declined", ['password' => $ownerPassword])['error'] ?? null);
        $this->assertSame(['revoked', ''], $this->keyState($declined));

        // lapsed (older than the 7-day window): can never be confirmed
        $lapsed = (int) $request()['api_key_id'];
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'api_key SET created_at = ? WHERE api_key_id = ?')
            ->execute([gmdate('Y-m-d H:i:s', time() - 8 * 86400), $lapsed]);
        $this->assertSame('conflict', $ctl("confirm/$lapsed", ['password' => $ownerPassword])['error'] ?? null);
        $this->assertSame('', $this->keyState($lapsed)[1]);
    }

    public function testActiveActingKeyIsRefusedOnTheNextRequestOnceItsOwnerIsRestricted(): void
    {
        $s = $this->sampleFor('players:read');
        foreach (['penalty_box' => 1, 'suspended' => 1, 'is_legend' => 1] as $column => $value) {
            $keyOwner = $this->fx->player();
            $key = $this->actingKey($keyOwner);
            $this->assertSame(self::REACHED, $this->outcome($this->send($s, ['key' => $key])), $column);
            $this->fx->updatePlayer($keyOwner, [$column => $value]);
            $this->assertSame('403 account_restricted', $this->outcome($this->send($s, ['key' => $key])), $column);
        }
    }

    public function testActingKeyRequestLeavesNoSessionRowAndKeepsTheOwnersOwnSessions(): void
    {
        $keyOwner = $this->fx->player();
        $own = $this->sessions->seedSession($keyOwner);
        $key = $this->actingKey($keyOwner, ['players:read', 'players:write']);
        $before = $this->sessionRows($keyOwner);
        // reached the handler, and refused after BearerAuth began the actor session (by ScopeCheck, by InputValidation)
        $this->assertSame(self::REACHED, $this->outcome($this->send($this->sampleFor('players:read'), ['key' => $key])));
        $this->assertSame('403 insufficient_scope', $this->outcome($this->send($this->sampleFor('reports:read'), ['key' => $key])));
        $w = $this->sampleFor('players:write', true);
        $w['raw_body'] = json_encode(($w['body'] ?: []) + ['zz_not_a_property' => 1]);
        $this->assertSame('422 validation_failed', $this->outcome($this->send($w, ['key' => $key])));
        $this->assertSame($before, $this->sessionRows($keyOwner), 'no ork_session row is left behind, none of the owner\'s removed');
        $s = $this->sampleFor('players:read');
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "session WHERE mundane_id = ? AND user_agent LIKE 'ApiKey/%'");
        $st->execute([$keyOwner]);
        $this->assertSame(0, (int) $st->fetchColumn());
        $this->assertSame(self::REACHED, $this->outcome($this->send($s, ['key' => $this->fullKey(), 'headers' => ['authorization' => 'Bearer ' . $own]])));
    }

    public function testRevokedKeyFailsOnTheVeryNextRequest(): void
    {
        $s = $this->sampleFor('players:read');

        // by an admin
        $seed = $this->seedKey(['owner_mundane_id' => $this->owner, 'scopes' => ['players:read']]);
        $this->assertSame(self::REACHED, $this->outcome($this->send($s, ['key' => $seed['key']])));
        $r = (new Model_AdminApi())->set_status((int) $seed['row']['api_key_id'], 'revoked', 'auth matrix', $this->owner);
        $this->assertTrue($r['ok'] ?? false, json_encode($r));
        $this->assertSame('401 key_revoked', $this->outcome($this->send($s, ['key' => $seed['key']])));

        // by its owner, on the owner's page
        $keyOwner = $this->fx->player();
        $this->notified[] = $keyOwner;
        $key = $this->actingKey($keyOwner);
        $this->assertSame(self::REACHED, $this->outcome($this->send($s, ['key' => $key])));
        $id = (int) $this->keyRowByKey($key)['api_key_id'];
        $this->assertSame(0, $this->ownerController($keyOwner)("revoke/$id", [])['status']);
        $this->assertSame('401 key_revoked', $this->outcome($this->send($s, ['key' => $key])));

        // a suspension takes effect as fast
        $seed = $this->seedKey(['owner_mundane_id' => $this->owner, 'scopes' => ['players:read']]);
        $this->assertTrue((new ApiKey())->set_status((int) $seed['row']['api_key_id'], 'suspended', 'auth matrix', $this->owner)['ok']);
        $this->assertSame('403 key_suspended', $this->outcome($this->send($s, ['key' => $seed['key']])));
    }

    /** The session row stores the digest; the raw token authenticates and the stored digest does not. */
    public function testBearerTokenWorksAgainstItsStoredDigestAndTheDigestIsNotAToken(): void
    {
        $token = $this->sessions->seedSession($this->actor);
        $digest = SessionTokenDigest::digest_token($token);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE token = ?');
        $st->execute([$digest]);
        $this->assertSame(1, (int) $st->fetchColumn());
        $st->execute([$token]);
        $this->assertSame(0, (int) $st->fetchColumn(), 'the raw token is not stored');
        $this->assertSame(64, strlen($digest));

        $s = $this->sampleFor('account');
        $key = $this->fullKey();
        $this->assertSame(self::REACHED, $this->outcome($this->send($s, ['key' => $key, 'headers' => ['authorization' => 'Bearer ' . $token]])));
        $this->assertSame('401 invalid_token', $this->outcome($this->send($s, ['key' => $key, 'headers' => ['authorization' => 'Bearer ' . $digest]])));
        $this->assertSame('401 invalid_token', $this->outcome($this->send($s, ['key' => $key, 'headers' => ['authorization' => 'Bearer ' . substr($digest, 0, 32)]])));
    }

    // ---- the sweep ---------------------------------------------------------------------------------

    /**
     * Sends one sampled request per compiled operation with the credentials $credentials returns, and compares the
     * outcome with $expect(route): 'reached', '<status> <code>', or 'not 401 and not 5xx'. Every mismatch is collected
     * and reported together; a route the sampler cannot build is an error, never a skip.
     *
     * @param callable(array $sample): array $credentials ApiTestCase::call options (key, headers, query, ip)
     * @param callable(array $route): string $expect
     */
    private function sweep(callable $credentials, callable $expect): void
    {
        $failures = [];
        $n = 0;
        foreach ($this->sampler->operationIds() as $op) {
            $s = $this->sampler->sample($op);
            $r = $this->send($s, $credentials($s));
            $got = $this->outcome($r);
            $want = $expect($s['route']);
            $ok = $want === 'not 401 and not 5xx' ? $r->status !== 401 && $r->status < 500 : $got === $want;
            if (!$ok) {
                $failures[] = sprintf('%s (%s %s, scope %s): expected %s, got %s', $op, $s['method'], $s['template'], $s['route']['scope'], $want, $got);
            }
            $n++;
        }
        $this->assertSame(count(RouteSampler::expand(self::$routeTable)), $n, 'every compiled operation was sent');
        $this->assertSame([], $failures, count($failures) . ' of ' . $n . ' routes answered otherwise');
    }

    /** One sampled request with credentials merged in (headers and query are merged, the rest replaced). */
    private function send(array $sample, array $credentials): Response
    {
        $opts = RouteSampler::callOptions($sample);
        $opts['headers'] = ($credentials['headers'] ?? []) + $opts['headers'];
        $opts['query'] = ($credentials['query'] ?? []) + $opts['query'];
        unset($credentials['headers'], $credentials['query']);
        return $this->call($sample['method'], $sample['path'], $credentials + $opts);
    }

    private function outcome(Response $r): string
    {
        if ($this->header($r, 'X-Auth-Matrix') === self::REACHED) {
            return self::REACHED;
        }
        return $r->status . ' ' . ($this->json($r)['code'] ?? '?');
    }

    /** A sample of the first operation with this scope (a GET unless $jsonBody asks for a route taking a JSON body). */
    private function sampleFor(string $scope, bool $jsonBody = false): array
    {
        foreach ($this->sampler->operationIds() as $op) {
            $route = $this->sampler->route($op);
            $hasBody = is_array($route['body'] ?? null) && in_array('application/json', $route['body_types'] ?? [], true);
            if ($route['scope'] === $scope && ($jsonBody ? $hasBody : $this->sampler->template($op)[0] === 'GET')) {
                return $this->sampler->sample($op);
            }
        }
        $this->fail("no operation with scope $scope");
    }

    // ---- credentials ------------------------------------------------------------------------------

    /** A secret key (or overrides) owned by the admin owner, holding every scope unless overridden. */
    private function fullKey(array $overrides = []): string
    {
        return $this->seedKey($overrides + ['owner_mundane_id' => $this->owner, 'scopes' => Scopes::ALL])['key'];
    }

    private function wrongSecret(string $key): string
    {
        $secret = substr($key, -32);
        return substr($key, 0, -32) . ($secret[0] === 'A' ? 'B' : 'A') . substr($secret, 1);
    }

    /** A pending acting-key request: its key cannot exist yet, so present one with its prefix. */
    private function pendingActingKey(): string
    {
        $row = $this->seedKey(['owner_mundane_id' => $this->owner, 'acts_as_owner' => 1, 'status' => 'pending', 'secret_hash' => ''])['row'];
        return 'ork_sk_live_' . $row['key_prefix'] . '_' . str_repeat('A', 32);
    }

    /** An active, well-formed acting key of $owner (players:read unless $scopes says otherwise). */
    private function actingKey(int $owner, array $scopes = ['players:read']): string
    {
        return $this->seedKey(['owner_mundane_id' => $owner, 'acts_as_owner' => 1, 'scopes' => $scopes, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')])['key'];
    }

    private function badToken(string $kind): string
    {
        switch ($kind) {
            case 'no_key':
            case 'acting':
                return $this->sessions->seedSession($this->actor);
            case 'malformed':
                return 'not-a-token';
            case 'unknown':
                return bin2hex(random_bytes(16));
            case 'digest':
                return SessionTokenDigest::digest_token($this->sessions->seedSession($this->actor));
            case 'expired':
                $t = $this->sessions->seedSession($this->actor);
                $this->setSession($t, 'expires', date('Y-m-d H:i:s', time() - 3600));
                return $t;
            case 'too_old':
                $t = $this->sessions->seedSession($this->actor);
                $this->setSession($t, 'created', date('Y-m-d H:i:s', time() - (ORK_API_SESSION_MAX_AGE_DAYS + 5) * 86400));
                return $t;
        }
        // restricted players, restricted before their token is ever presented (no in-process memo of an earlier success)
        $restriction = match ($kind) {
            'suspended' => ['suspended' => 1, 'suspended_until' => date('Y-m-d', time() + 5 * 86400)],
            'penalty_box' => ['penalty_box' => 1],
            'legend' => ['is_legend' => 1],
        };
        return $this->sessions->seedSession($this->fx->player($restriction));
    }

    private function setSession(string $token, string $column, string $value): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'session SET `' . $column . '` = ? WHERE token = ?')
            ->execute([$value, SessionTokenDigest::digest_token($token)]);
    }

    /** Wraps the real key and token lookups in counters (AuthFailGuard must answer before either). */
    private function countLookups(int &$lookups): void
    {
        $this->kernelOverrides['keyAuthenticator'] = new KeyAuthenticator(null, static function (string $k) use (&$lookups): ?array {
            $lookups++;
            return (new ApiKey())->verify_key($k);
        });
        $this->kernelOverrides['bearerAuthenticator'] = new BearerAuthenticator(static function (string $t) use (&$lookups): int {
            $lookups++;
            return (int) \Ork3::$Lib->authorization->IsAuthorized($t);
        });
    }

    // ---- fixtures and lookups ---------------------------------------------------------------------

    private function grantAdmin(int $player): void
    {
        $this->fx->insert('authorization', ['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => AUTH_ADMIN]);
    }

    /** A player whose password is $password (as ApiKeyOwnerControllerTest builds one). */
    private function playerWithPassword(string $password): int
    {
        $id = $this->fx->player();
        $user = (string) $this->pdo->query('SELECT username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $id)->fetchColumn();
        $salt = bin2hex(random_bytes(8));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET password_salt = ? WHERE mundane_id = ?')->execute([$salt, $id]);
        $plain = strtoupper($user) . $password;
        Authorization::SaltPassword($salt, $plain, date('Y-m-d H:i:s', time() + 86400));
        $this->credentialKeys[] = Authorization::CryptStrip512(trim($salt) . trim($plain), $salt);
        return $id;
    }

    /** The owner's key page (Controller_ApiKeyOwner::dispatch, CSRF and step-up included), signed in as $owner. */
    private function ownerController(int $owner): callable
    {
        $session = new KpsFakeSession();
        $session->user_id = $owner;
        $sec = new Model_KeyPageSecurity($session, new KpsFakeStore());
        $ctl = (new ReflectionClass(Controller_ApiKeyOwner::class))->newInstanceWithoutConstructor();
        $ctl->session = $session;
        $ctl->ApiKeyOwner = new Model_ApiKeyOwner();
        $ctl->KeyPageSecurity = $sec;
        $dispatch = new ReflectionMethod(Controller_ApiKeyOwner::class, 'dispatch');
        return static fn (string $path, array $in): array => $dispatch->invoke($ctl, $path, 'POST', $in, $sec->csrf_token());
    }

    /** @return array{0:string,1:string} [status, secret_hash] */
    private function keyState(int $id): array
    {
        $row = $this->pdo->query('SELECT status, secret_hash FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        return [(string) $row['status'], (string) $row['secret_hash']];
    }

    private function keyRowByKey(string $key): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'api_key WHERE key_prefix = ?');
        $st->execute([(string) ApiKey::parse_key($key)['prefix']]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }

    private function sessionRows(int $player): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ?');
        $st->execute([$player]);
        return (int) $st->fetchColumn();
    }

    /** The confirmed key appears in no audit row and no notification (the admin's included); the row holds only its hash. */
    private function assertKeyMaterialNowhere(string $key, int $id): void
    {
        $secret = substr($key, -32);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_audit WHERE api_key_id = ? AND (detail LIKE ? OR target LIKE ?)');
        $st->execute([$id, "%$secret%", "%$secret%"]);
        $this->assertSame(0, (int) $st->fetchColumn());
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'notification WHERE mundane_id IN (' . implode(',', array_map('intval', $this->notified)) . ') AND message LIKE ?');
        $st->execute(["%$secret%"]);
        $this->assertSame(0, (int) $st->fetchColumn());
        $this->assertNotSame($key, $this->keyRowByKey($key)['secret_hash']);
        $this->assertStringNotContainsString($secret, (string) $this->keyRowByKey($key)['secret_hash']);
    }

    /** True when no branch of the policy tree can pass without an actor (as ApiTestCase::assertBoundary decides). */
    private static function policyNeedsActor(array $node): bool
    {
        if (isset($node['all'])) {
            return array_filter($node['all'], self::policyNeedsActor(...)) !== [];
        }
        if (isset($node['any'])) {
            return count(array_filter($node['any'], self::policyNeedsActor(...))) === count($node['any']);
        }
        return !in_array($node['name'] ?? '', ['public', 'key', 'link_token', 'calendar_item.view'], true);
    }
}
