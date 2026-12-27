<?php

declare(strict_types=1);

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\KernelFactory;
use Ork\Api\Kernel\KillSwitch;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;
use Ork\Api\Auth\PrincipalFactory;
use Ork\Api\RateLimit\ArrayStore;

/**
 * F-20: the real kernel (every middleware of plan 3.10) over a fixture route table and fixture handlers, against
 * the ork_test sandbox. Keys and sessions come from the fixtures; players, a park and an officer grant are inserted
 * directly and removed afterwards. No real account is logged in.
 */
final class KernelTest extends ApiTestCase
{
    private ApiFactsFixture $fx;
    /** @var array<string,callable> handler name => fn(Request, Context): Result|Response */
    private array $handlers = [];
    private ?Request $seen = null;
    private int $park;
    private int $kingdom;
    private int $officer;
    private int $stranger;
    private int $target;
    private int $target2;
    private int $inSession = -1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $tag = bin2hex(random_bytes(2));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "KT$tag", 'abbreviation' => 'KT', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "KTpark$tag", 'abbreviation' => 'KP', 'active' => 'Active']);
        $pl = fn () => $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->park]);
        $this->officer = $pl();
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0]);
        $this->target = $pl();
        $this->target2 = $pl();
        $this->fx->insert('authorization', ['mundane_id' => $this->officer, 'park_id' => $this->park, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $this->fx->updatePlayer($this->target, ['restricted' => 0]);

        $this->handlers = [
            'ping' => fn () => Result::ok(['id' => 1, 'name' => 'pong', 'internal' => 'officers only'], 'FxThing'),
            'keyed' => fn () => Result::ok(['id' => 2, 'name' => 'keyed', 'internal' => 'x'], 'FxThing'),
            'sensitive' => fn () => Result::ok(['id' => 3, 'name' => 's', 'internal' => 'x'], 'FxThing'),
            'boom' => function () {
                throw new RuntimeException('handler exploded with secret detail');
            },
            'create' => fn (Request $r) => Result::created(['id' => 9, 'name' => $r->input['body']['name'], 'internal' => 'x'], 'FxThing', '/api/v2/_t/things/9'),
            'player' => fn (Request $r) => Result::ok(
                ['id' => $r->params['player_id'], 'persona' => 'P', 'email' => 'a@example.org', 'note' => 'officer note'],
                'FxPlayer',
                Subject::player($r->params['player_id'])
            ),
            'publicPlayer' => fn (Request $r) => Result::ok(['id' => $r->params['player_id'], 'persona' => 'P', 'email' => 'a@example.org', 'note' => 'n'], 'FxPlayer', Subject::player($r->params['player_id'])),
            'players' => fn () => Result::collection(
                [['id' => $this->target, 'persona' => 'A', 'email' => 'a@example.org', 'note' => 'n'], ['id' => $this->target2, 'persona' => 'B', 'email' => 'b@example.org', 'note' => 'n']],
                'FxPlayer',
                'next-cursor-value',
                fn (array $i) => Subject::player($i['id'])
            ),
            'echo' => function (Request $r) {
                $this->seen = $r;
                return Result::ok(['id' => 1, 'name' => 'echo', 'internal' => 'x'], 'FxThing');
            },
            'session' => function (Request $r, Context $c) {
                $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "session WHERE mundane_id = ? AND user_agent LIKE 'ApiKey/%'");
                $st->execute([$c->actorId()]);
                $this->inSession = (int) $st->fetchColumn();
                return Result::ok(['id' => 1, 'name' => 'session', 'internal' => 'x'], 'FxThing');
            },
            'sessionBoom' => function (Request $r, Context $c) {
                $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "session WHERE mundane_id = ? AND user_agent LIKE 'ApiKey/%'");
                $st->execute([$c->actorId()]);
                $this->inSession = (int) $st->fetchColumn();
                throw new RuntimeException('boom');
            },
            'conflict' => function (): never {
                throw new \Ork\Api\Kernel\Problem(409, 'conflict', 'Conflict', 'already exists');
            },
            'old' => fn () => Result::ok(['id' => 1, 'name' => 'old', 'internal' => 'x'], 'FxThing'),
            'nothing' => fn () => Result::noContent(),
        ];
        $this->useRoutes($this->routes(), $this->schemas(), fn (array $h) => $this->handlers[$h[1]]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
    }

    // ---- fixture tables -------------------------------------------------------------------------------

    private function op(string $id, string $handler, array $over = []): array
    {
        $isKey = ($over['policy']['name'] ?? '') === 'key';
        if (array_key_exists('person_level', $over) && $over['person_level'] === null) {
            unset($over['person_level']);
            $isKey = false;
        }
        return $over + ($isKey ? ['person_level' => false] : []) + [
            'id' => $id, 'handler' => ['Fx', $handler], 'scope' => 'public', 'policy' => ['name' => 'public'], 'cost' => 1,
            'cache' => null, 'idempotency' => 'none', 'if_match' => false, 'max_body' => 65536, 'body_types' => [],
            'params' => ['type' => 'object', 'nullable' => false, 'properties' => []],
            'query' => ['type' => 'object', 'nullable' => false, 'properties' => []],
            'body' => null, 'response' => ['schema' => 'FxThing', 'collection' => false],
            'replaces' => [], 'deprecated' => false, 'sunset' => null,
        ];
    }

    private function routes(): array
    {
        $playerParams = ['type' => 'object', 'nullable' => false, 'properties' => ['player_id' => ['type' => 'integer', 'nullable' => false]], 'required' => ['player_id']];
        $ops = [
            0 => $this->op('fxPing', 'ping', ['cache' => 60]),
            1 => $this->op('fxKeyed', 'keyed', ['scope' => 'players:read', 'policy' => ['name' => 'key'], 'cache' => 30]),
            2 => $this->op('fxSensitive', 'sensitive', ['scope' => 'players:sensitive', 'policy' => ['name' => 'key']]),
            3 => $this->op('fxBoom', 'boom', ['scope' => 'players:read', 'policy' => ['name' => 'key']]),
            4 => $this->op('fxCreate', 'create', [
                'scope' => 'players:write', 'policy' => ['name' => 'key'], 'body_types' => ['application/json'],
                'body' => ['type' => 'object', 'nullable' => false, 'properties' => ['name' => ['type' => 'string', 'nullable' => false, 'minLength' => 1, 'maxLength' => 40]], 'required' => ['name'], 'additionalProperties' => false],
            ]),
            5 => $this->op('fxPlayer', 'player', ['scope' => 'players:read', 'policy' => ['name' => 'key'], 'person_level' => true, 'params' => $playerParams, 'response' => ['schema' => 'FxPlayer', 'collection' => false]]),
            6 => $this->op('fxPublicPlayer', 'publicPlayer', ['params' => $playerParams, 'response' => ['schema' => 'FxPlayer', 'collection' => false]]),
            7 => $this->op('fxPlayers', 'players', ['scope' => 'players:read', 'policy' => ['name' => 'key'], 'person_level' => true, 'response' => ['schema' => 'FxPlayer', 'collection' => true]]),
            8 => $this->op('fxEcho', 'echo', ['query' => ['type' => 'object', 'nullable' => false, 'properties' => ['limit' => ['type' => 'integer', 'nullable' => false]]]]),
            9 => $this->op('fxSession', 'session', ['scope' => 'players:read', 'policy' => ['name' => 'key']]),
            10 => $this->op('fxSessionBoom', 'sessionBoom', ['scope' => 'players:read', 'policy' => ['name' => 'key']]),
            11 => $this->op('fxOld', 'old', ['deprecated' => true, 'sunset' => '2027-06-30', 'successor' => '/api/v2/_t/ping']),
            12 => $this->op('fxNothing', 'nothing', ['response' => ['schema' => null, 'collection' => false]]),
            13 => $this->op('fxPlain', 'ping', []),
            15 => $this->op('fxUnflagged', 'keyed', ['scope' => 'players:read', 'policy' => ['name' => 'key'], 'person_level' => null]),
            16 => $this->op('fxOldNoLink', 'old', ['deprecated' => true, 'sunset' => '2027-06-30']),
            17 => $this->op('fxCreateBoom', 'boom', ['scope' => 'players:write', 'policy' => ['name' => 'key'], 'body_types' => ['application/json']]),
            18 => $this->op('fxMixed', 'keyed', ['scope' => 'players:read', 'policy' => ['any' => [['name' => 'key'], ['name' => 'admin']]], 'person_level' => true]),
            19 => $this->op('fxCreateAdmin', 'create', [
                'scope' => 'players:write', 'policy' => ['name' => 'admin'], 'body_types' => ['application/json'],
                'body' => ['type' => 'object', 'nullable' => false, 'properties' => ['name' => ['type' => 'string', 'nullable' => false]], 'required' => ['name'], 'additionalProperties' => false],
            ]),
            20 => $this->op('fxCreateConflict', 'conflict', ['scope' => 'players:write', 'policy' => ['name' => 'key'], 'body_types' => ['application/json']]),
            14 => $this->op('fxCreateIdem', 'create', [
                'scope' => 'players:write', 'policy' => ['name' => 'key'], 'body_types' => ['application/json'], 'idempotency' => 'optional',
                'body' => ['type' => 'object', 'nullable' => false, 'properties' => ['name' => ['type' => 'string', 'nullable' => false]], 'required' => ['name'], 'additionalProperties' => false],
            ]),
        ];
        return [
            'api_version' => '2.0.0',
            'static' => [
                'GET /v2/_t/ping' => 0, 'GET /v2/_t/keyed' => 1, 'GET /v2/_t/sensitive' => 2, 'GET /v2/_t/boom' => 3,
                'POST /v2/_t/things' => 4, 'GET /v2/_t/unflagged' => 15, 'GET /v2/_t/old-nolink' => 16, 'POST /v2/_t/things-boom' => 17, 'GET /v2/_t/mixed' => 18, 'POST /v2/_t/things-idem' => 14, 'POST /v2/_t/things-admin' => 19, 'POST /v2/_t/things-conflict' => 20, 'GET /v2/_t/players' => 7, 'GET /v2/_t/echo' => 8, 'GET /v2/_t/session' => 9,
                'GET /v2/_t/session-boom' => 10, 'GET /v2/_t/old' => 11, 'GET /v2/_t/nothing' => 12, 'GET /v2/_t/plain' => 13,
            ],
            'dynamic' => ['GET' => [
                ['#^/v2/_t/players/(\d+)$#', ['player_id'], 5],
                ['#^/v2/_t/public-players/(\d+)$#', ['player_id'], 6],
            ]],
            'ops' => $ops,
        ];
    }

    private function schemas(): array
    {
        $n = fn (string $type, string $vis) => ['type' => $type, 'nullable' => false, 'visibility' => $vis];
        return [
            'FxThing' => ['type' => 'object', 'nullable' => false, 'required' => ['id', 'name'], 'additionalProperties' => false, 'properties' => [
                'id' => $n('integer', 'public'), 'name' => $n('string', 'public'), 'internal' => $n('string', 'officer'),
            ]],
            'FxPlayer' => ['type' => 'object', 'nullable' => false, 'required' => ['id'], 'additionalProperties' => false, 'properties' => [
                'id' => $n('integer', 'public'), 'persona' => $n('string', 'public'), 'email' => $n('string', 'player.email'), 'note' => $n('string', 'officer'),
            ]],
        ];
    }

    private function key(array $o = []): array
    {
        return $o + ['key_type' => 'secret', 'scopes' => ['players:read', 'players:write']];
    }

    // ---- the middleware order -------------------------------------------------------------------------

    public function testAssembledOrderIsPlan310(): void
    {
        $built = array_map(static fn ($m) => get_class($m), KernelFactory::middleware($this->routes(), $this->schemas(), ['store' => new ArrayStore()]));
        $short = array_map(static fn (string $c) => substr((string) strrchr($c, '\\'), 1), $built);
        $this->assertSame([
            'RequestId', 'UsageRecorder', 'WriteAudit', 'EndActorSession', 'SecurityHeaders', 'Cors', 'ErrorBoundary', 'CredentialsInQuery',
            'BodyCap', 'RouteMatch', 'BodyLimits', 'AuthFailGuard', 'KeyAuth', 'BearerAuth', 'RateLimit', 'ScopeCheck', 'InputValidation',
            'Preconditions', 'IdempotencyReplay', 'PolicyCheck', 'Idempotency', 'CacheHeaders', 'Present',
        ], $short);
        $this->assertSame(KernelFactory::ORDER, $built);
    }

    // ---- outcomes through Kernel::handle: response, headers, usage row --------------------------------

    public function testOk200ThenConditional304(): void
    {
        $r = $this->call('GET', '/v2/_t/ping');
        $this->assertSame(200, $r->status);
        $body = $this->json($r);
        $this->assertSame(['id' => 1, 'name' => 'pong'], $body['data'], 'anonymous viewer does not get the officer-tier property');
        $this->assertSame('/api/v2/_t/ping', $body['links']['self']);
        $this->assertSame('public, max-age=60', $this->header($r, 'Cache-Control'));
        $this->assertStringStartsWith('W/"', $this->header($r, 'ETag'));
        $this->assertSame('Accept-Encoding, Origin, X-Ork-Key, Authorization', $this->header($r, 'Vary'));
        $this->assertSame('2.0.0', $this->header($r, 'Ork-Api-Version'));
        $this->assertSame($this->lastRequest->requestId, $this->header($r, 'X-Request-Id'));
        $this->assertMatchesSchema($r, 'FxThing');

        $again = $this->call('GET', '/v2/_t/ping', ['headers' => ['If-None-Match' => $this->header($r, 'ETag')]]);
        $this->assertSame(304, $again->status);
        $this->assertNull($again->body);
        $this->assertSame($this->header($r, 'ETag'), $this->header($again, 'ETag'));
        $this->assertSame(['calls' => 2, 'errors_4xx' => 0, 'errors_5xx' => 0, 'limited_429' => 0], $this->usage('fxPing'));
    }

    public function testKeyedRouteIsPrivateCacheAndPublicRouteWithActorIsNot(): void
    {
        $r = $this->call('GET', '/v2/_t/keyed', ['key' => $this->key()]);
        $this->assertSame(200, $r->status);
        $this->assertSame('private, max-age=30', $this->header($r, 'Cache-Control'));
    }

    public function testBearerTokenAlwaysNoStore(): void
    {
        $r = $this->call('GET', '/v2/_t/ping', ['key' => $this->key(), 'actor' => $this->stranger]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
        $this->assertSame(['id' => 1, 'name' => 'pong'], $this->json($r)['data']);

        $problem = $this->call('GET', '/v2/_t/nope', ['key' => $this->key(), 'actor' => $this->stranger]);
        $this->assertProblem($problem, 404, 'not_found');

        $bad = $this->call('GET', '/v2/_t/ping', ['key' => $this->key(), 'headers' => ['Authorization' => 'Bearer ' . str_repeat('0', 32)]]);
        $this->assertProblem($bad, 401, 'invalid_token');
    }

    public function testUnauthenticated401IsRecorded(): void
    {
        // key_required comes from ScopeCheck, after the anonymous per-IP bucket charged the request: it keeps its label.
        $r = $this->call('GET', '/v2/_t/keyed');
        $this->assertProblem($r, 401, 'key_required');
        $this->assertSame(['calls' => 1, 'errors_4xx' => 1, 'errors_5xx' => 0, 'limited_429' => 0], $this->usage('fxKeyed'));

        // invalid_key comes from KeyAuth, before any limiter: counted, but without its client label (H-13 F-2).
        $before = $this->unlabelledUsage('fxKeyed');
        $bad = $this->call('GET', '/v2/_t/keyed', ['key' => 'ork_pk_live_nosuchkey_' . str_repeat('a', 40)]);
        $this->assertProblem($bad, 401, 'invalid_key');
        $this->assertSame(['calls' => 1, 'errors_4xx' => 1, 'errors_5xx' => 0, 'limited_429' => 0], $this->delta($before, $this->unlabelledUsage('fxKeyed')));
        $this->assertSame(1, $this->usage('fxKeyed')['calls']);
    }

    /** Usage of the unlabelled, keyless bucket for a fixture endpoint (shared rows: compare before and after). */
    private function unlabelledUsage(string $endpoint, int $keyId = 0): array
    {
        $st = $this->pdo->prepare(
            'SELECT COALESCE(SUM(calls),0) calls, COALESCE(SUM(errors_4xx),0) errors_4xx, COALESCE(SUM(errors_5xx),0) errors_5xx, '
            . 'COALESCE(SUM(limited_429),0) limited_429 FROM ' . DB_PREFIX . "api_usage WHERE client = ? AND endpoint = ? AND api_key_id = ? AND day = ?"
        );
        $st->execute([(string) ork_session_client_label(''), $endpoint, $keyId, gmdate('Y-m-d')]);
        return array_map('intval', (array) $st->fetch(PDO::FETCH_ASSOC));
    }

    private function delta(array $before, array $after): array
    {
        $out = [];
        foreach ($after as $k => $v) {
            $out[$k] = $v - ($before[$k] ?? 0);
        }
        return $out;
    }

    /**
     * H-13 F-2: the client label is part of the usage row's primary key, so a label on a request no limiter bounds (an
     * unmatched path, a refusal before the rate limiter, a 429) let one address add a usage row per request.
     */
    public function testClientLabelIsRecordedOnlyForRequestsTheLimiterCharged(): void
    {
        $prefix = 'h13lbl-' . bin2hex(random_bytes(4)) . '-';
        try {
            for ($i = 0; $i < 5; $i++) {
                $this->assertProblem($this->call('GET', '/v2/_t/missing-' . $i, ['headers' => ['X-ORK-Client' => $prefix . $i]]), 404, 'not_found');
                $this->assertProblem($this->call('GET', '/v2/_t/keyed', [
                    'key' => 'ork_pk_live_nosuchkey_' . str_repeat('a', 40),
                    'headers' => ['X-ORK-Client' => $prefix . 'k' . $i],
                ]), 401, 'invalid_key');
            }
            $key = $this->key(['rate_per_minute' => 1]);
            $this->assertSame(200, $this->call('GET', '/v2/_t/keyed', ['key' => $key])->status);
            for ($i = 0; $i < 5; $i++) {
                $this->assertProblem($this->call('GET', '/v2/_t/keyed', ['key' => $key, 'headers' => ['X-ORK-Client' => $prefix . 'r' . $i]]), 429, 'rate_limited');
            }
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_usage WHERE client LIKE ?');
            $st->execute([$prefix . '%']);
            $this->assertSame(0, (int) $st->fetchColumn(), 'no usage row may carry a label from an uncharged request: '
                . json_encode($this->pdo->query('SELECT client, endpoint, calls FROM ' . DB_PREFIX . "api_usage WHERE client LIKE 'h13lbl-%'")->fetchAll(PDO::FETCH_ASSOC)));
            // A charged request keeps its label.
            $this->assertSame(['calls' => 1, 'errors_4xx' => 0, 'errors_5xx' => 0, 'limited_429' => 0], $this->usage('fxKeyed'));
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_usage WHERE client LIKE ?')->execute([$prefix . '%']);
        }
    }

    /**
     * H-13 F-1: a request the rate limiter refused (429) must not spend the key's daily quota, or one address that keeps
     * hammering a published key (a publishable key is public) turns its own refusals into a lockout of every user of
     * that key until midnight UTC.
     */
    public function testRateLimitedRequestsDoNotSpendTheDailyQuota(): void
    {
        $key = $this->key(['rate_per_minute' => 1, 'quota_per_day' => 3]);
        $this->assertSame(200, $this->call('GET', '/v2/_t/keyed', ['key' => $key])->status);
        for ($i = 0; $i < 4; $i++) {
            $this->assertProblem($this->call('GET', '/v2/_t/keyed', ['key' => $key]), 429, 'rate_limited');
        }
        // Next minute (a fresh store: the minute bucket and the 60 s quota cache are gone): one call was served, so the quota stands.
        $this->store = new ArrayStore();
        $r = $this->call('GET', '/v2/_t/keyed', ['key' => $key]);
        $this->assertSame(200, $r->status, (string) $r->body);
    }

    public function testInsufficientScope403(): void
    {
        $r = $this->call('GET', '/v2/_t/sensitive', ['key' => $this->key()]);
        $this->assertProblem($r, 403, 'insufficient_scope');
        $this->assertSame(1, $this->usage('fxSensitive')['errors_4xx']);
    }

    public function testNotFoundAndMethodNotAllowedAreUnmatched(): void
    {
        $this->assertProblem($this->call('GET', '/v2/_t/missing'), 404, 'not_found');
        $r = $this->call('DELETE', '/v2/_t/ping');
        $this->assertProblem($r, 405, 'method_not_allowed');
        $this->assertStringContainsString('GET', $this->header($r, 'Allow'));
        // H-13 F-2: unmatched requests are counted, but never under the caller's label.
        $this->assertSame(['calls' => 0, 'errors_4xx' => 0, 'errors_5xx' => 0, 'limited_429' => 0], $this->usage('unmatched'));
    }

    public function testValidationFailure422(): void
    {
        $r = $this->call('POST', '/v2/_t/things', ['key' => $this->key(), 'body' => ['name' => '']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.name', $this->json($r)['errors'][0]['field']);
        $this->assertSame(1, $this->usage('fxCreate')['errors_4xx']);
        $this->assertSame([], $this->auditRows($this->lastRequest->requestId), 'a refusal before PolicyCheck writes no audit row (G-07)');
    }

    public function testRateLimit429CountsSeparatelyFromClientErrors(): void
    {
        $key = $this->key(['rate_per_minute' => 1]);
        $this->assertSame(200, $this->call('GET', '/v2/_t/keyed', ['key' => $key])->status);
        $r = $this->call('GET', '/v2/_t/keyed', ['key' => $key]);
        $this->assertProblem($r, 429, 'rate_limited');
        $this->assertNotSame('', $this->header($r, 'Retry-After'));
        // The 429 is counted on the key, without the client label (H-13 F-2).
        $keyId = (int) $this->pdo->query('SELECT api_key_id FROM ' . DB_PREFIX . 'api_usage WHERE client = ' . $this->pdo->quote($this->client) . " AND endpoint = 'fxKeyed'")->fetchColumn();
        $this->assertSame(['calls' => 1, 'errors_4xx' => 0, 'errors_5xx' => 0, 'limited_429' => 0], $this->usage('fxKeyed'));
        $this->assertSame(['calls' => 1, 'errors_4xx' => 0, 'errors_5xx' => 0, 'limited_429' => 1], $this->unlabelledUsage('fxKeyed', $keyId));
    }

    public function testHandlerException500IsRenderedRecordedAndHidesDetail(): void
    {
        $r = $this->call('GET', '/v2/_t/boom', ['key' => $this->key()]);
        $this->assertProblem($r, 500, 'internal_error');
        $this->assertStringNotContainsString('secret detail', (string) $r->body);
        $this->assertSame(['calls' => 1, 'errors_4xx' => 0, 'errors_5xx' => 1, 'limited_429' => 0], $this->usage('fxBoom'));
        $this->assertSame('nosniff', $this->header($r, 'X-Content-Type-Options'));
    }

    public function testKillSwitchAnswers503(): void
    {
        KillSwitch::force(false);
        $r = $this->call('GET', '/v2/_t/ping');
        $this->assertProblem($r, 503, 'unavailable');
        $this->assertSame('2.0.0', $this->header($r, 'Ork-Api-Version'));
    }

    public function testKernelNeverThrows(): void
    {
        $boom = new class () implements \Ork\Api\Kernel\Middleware {
            public function handle(Request $request, callable $next): Response
            {
                throw new LogicException('outer layer failed');
            }
        };
        $kernel = new \Ork\Api\Kernel\Kernel([], [], [$boom], fn () => fn () => null);
        $req = new Request('GET', '/v2/x', [], [], '', [], '127.0.0.1', Request::newRequestId());
        $r = $kernel->handle($req);
        $this->assertSame(500, $r->status);
        $this->assertSame('no-store', $this->header($r, 'Cache-Control'));
        $this->assertSame($req->requestId, $this->header($r, 'X-Request-Id'));
    }

    public function testDeprecatedRouteHeaders(): void
    {
        $r = $this->call('GET', '/v2/_t/old');
        $this->assertSame('true', $this->header($r, 'Deprecation'));
        $this->assertSame('Wed, 30 Jun 2027 00:00:00 GMT', $this->header($r, 'Sunset'));
        $this->assertSame('</api/v2/_t/ping>; rel="successor-version"', $this->header($r, 'Link'));
        $none = $this->call('GET', '/v2/_t/old-nolink');
        $this->assertSame('true', $this->header($none, 'Deprecation'));
        $this->assertSame('', $this->header($none, 'Link'), 'no known successor, no Link');
    }

    public function testCollectionEnvelopeAndNoContent(): void
    {
        $r = $this->call('GET', '/v2/_t/players', ['key' => $this->key(), 'query' => ['_path' => '/v2/_t/players', 'x' => '1']]);
        $this->assertSame(200, $r->status);
        $b = $this->json($r);
        $this->assertSame('next-cursor-value', $b['meta']['next_cursor']);
        $this->assertSame('/api/v2/_t/players?x=1', $b['links']['self'], '_path never appears in links');
        $this->assertSame('/api/v2/_t/players?x=1&cursor=next-cursor-value', $b['links']['next']);
        $this->assertCount(2, $b['data']);
        $this->assertArrayNotHasKey('note', $b['data'][0]);
        $this->assertMatchesSchema($r, 'FxPlayer');

        $n = $this->call('GET', '/v2/_t/nothing');
        $this->assertSame(204, $n->status);
        $this->assertNull($n->body);
    }

    // ---- carry-overs ----------------------------------------------------------------------------------

    public function testCredentialsInQueryIs400AndPathDoesNotLeakIntoInput(): void
    {
        $r = $this->call('GET', '/v2/_t/ping', ['query' => ['token' => 'x']]);
        $this->assertProblem($r, 400, 'credentials_in_query');

        $ok = $this->call('GET', '/v2/_t/echo', ['query' => ['_path' => '/v2/_t/echo', 'limit' => '5']]);
        $this->assertSame(200, $ok->status);
        $this->assertSame(['limit' => 5], $this->seen->input['query']);
    }

    public function testRequestIdReachesDomainResult(): void
    {
        $this->call('GET', '/v2/_t/ping');
        $p = new ReflectionProperty(DomainResult::class, 'requestId');
        $p->setAccessible(true);
        $this->assertSame($this->lastRequest->requestId, $p->getValue());
    }

    public function testPersonLevelCostFollowsTheDeclaredFlagOnKeyRoutesOnly(): void
    {
        $remaining = function (string $path, array $opts = []): string {
            $this->store = new ArrayStore();
            $r = $this->call('GET', $path, $opts);
            $this->assertSame(200, $r->status, (string) $r->body);
            return $this->header($r, 'RateLimit-Remaining');
        };
        $key = $this->key();
        $this->assertSame('59', $remaining('/v2/_t/ping'), 'anonymous public route: cost 1');
        $this->assertSame('59', $remaining('/v2/_t/public-players/' . $this->target), 'a public policy is never person-level, whatever its path');
        $this->assertSame('599', $remaining('/v2/_t/keyed', ['key' => $key]), 'key route declared person_level false: cost 1');
        $this->assertSame('595', $remaining('/v2/_t/players', ['key' => $key]), 'key route declared person_level true, no actor: cost 5');
        $this->assertSame('595', $remaining('/v2/_t/mixed', ['key' => $key]), 'key inside any/all counts');
        $this->assertSame('595', $remaining('/v2/_t/unflagged', ['key' => $key]), 'a key route without the flag fails closed');
        $this->assertSame('599', $remaining('/v2/_t/players', ['key' => $key, 'actor' => $this->stranger]), 'with an actor the route costs its own 1');
    }

    // ---- write audit ----------------------------------------------------------------------------------

    public function testWriteIsAuditedOnceWithoutSecretsOrBodies(): void
    {
        $seed = $this->seedKey($this->key());
        $r = $this->call('POST', '/v2/_t/things', ['key' => $seed['key'], 'body' => ['name' => 'Zebediah-private']]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame('/api/v2/_t/things/9', $this->header($r, 'Location'));
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows);
        $this->assertSame('request.write', $rows[0]['event']);
        $this->assertSame('fxCreate', $rows[0]['operation']);
        $this->assertSame((int) $seed['row']['api_key_id'], (int) $rows[0]['api_key_id']);
        $this->assertSame(201, (int) $rows[0]['status']);
        $dump = json_encode($rows);
        $this->assertStringNotContainsString('Zebediah', $dump);
        $this->assertStringNotContainsString($seed['key'], $dump);
    }

    public function testFailedWritesAreAuditedWithTheirFinalStatus(): void
    {
        $seed = $this->seedKey($this->key());
        $boom = $this->call('POST', '/v2/_t/things-boom', ['key' => $seed['key'], 'body' => ['name' => 'secret-value-123']]);
        $this->assertProblem($boom, 500, 'internal_error');
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows);
        $this->assertSame([500, 'request.write', 'fxCreateBoom'], [(int) $rows[0]['status'], $rows[0]['event'], $rows[0]['operation']]);
        $this->assertStringNotContainsString('secret-value-123', json_encode($rows));

        $anon = $this->call('POST', '/v2/_t/things', ['body' => ['name' => 'x']]);
        $this->assertProblem($anon, 401, 'key_required');
        $this->assertSame([], $this->auditRows($this->lastRequest->requestId), 'a keyless 401 writes no request.write row (G-07)');

        $limited = $this->key(['rate_per_minute' => 1]);
        $this->call('POST', '/v2/_t/things', ['key' => $limited, 'body' => ['name' => 'a']]);
        $r429 = $this->call('POST', '/v2/_t/things', ['key' => $limited, 'body' => ['name' => 'b']]);
        $this->assertProblem($r429, 429, 'rate_limited');
        $this->assertSame([], $this->auditRows($this->lastRequest->requestId), 'a 429 writes no request.write row (G-07)');

        $denied = $this->call('POST', '/v2/_t/things-admin', ['key' => $this->key(), 'actor' => $this->stranger, 'body' => ['name' => 'x']]);
        $this->assertSame(403, $denied->status, (string) $denied->body);
        // the denial is also counted in an authz.denied_burst row, which is not this test's subject
        $rows = array_values(array_filter($this->auditRows($this->lastRequest->requestId), static fn (array $r): bool => $r['event'] !== 'authz.denied_burst'));
        $this->assertCount(1, $rows, 'a policy 403 is audited');
        $this->assertSame([403, 'request.write'], [(int) $rows[0]['status'], $rows[0]['event']]);

        $conflict = $this->call('POST', '/v2/_t/things-conflict', ['key' => $seed['key'], 'body' => []]);
        $this->assertProblem($conflict, 409, 'conflict');
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows, 'a handler 4xx after policy writes exactly one row');
        $this->assertSame([409, 'request.write', 'fxCreateConflict'], [(int) $rows[0]['status'], $rows[0]['event'], $rows[0]['operation']]);

        $get = $this->call('GET', '/v2/_t/boom', ['key' => $seed['key']]);
        $this->assertSame([], $this->auditRows($this->lastRequest->requestId), 'a failed non-sensitive read writes nothing');
    }

    public function testReplayedWriteIsNotAuditedAgain(): void
    {
        $seed = $this->seedKey($this->key());
        $opts = ['key' => $seed['key'], 'body' => ['name' => 'Once'], 'headers' => ['Idempotency-Key' => 'kernel-test-' . bin2hex(random_bytes(6))]];
        try {
            $first = $this->call('POST', '/v2/_t/things-idem', $opts);
            $firstId = $this->lastRequest->requestId;
            $replay = $this->call('POST', '/v2/_t/things-idem', $opts);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
            $this->assertCount(1, $this->auditRows($firstId));
            $this->assertSame([], $this->auditRows($this->lastRequest->requestId));
            $this->assertSame('no-store', $this->header($replay, 'Cache-Control'), 'a replay still carries an explicit Cache-Control');
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE api_key_id = ?')->execute([(int) $seed['row']['api_key_id']]);
        }
    }

    public function testOfficerReadingAPlayerWritesOneSensitiveRowAndOthersWriteNone(): void
    {
        $key = $this->key();
        $path = '/v2/_t/players/' . $this->target;

        $r = $this->call('GET', $path, ['key' => $key, 'actor' => $this->officer]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('officer note', $this->json($r)['data']['note'] ?? null, 'the home officer holds the officer tier for this player');
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows);
        $this->assertSame('request.read_sensitive', $rows[0]['event']);
        $this->assertSame($this->officer, (int) $rows[0]['actor_mundane_id']);
        $this->assertSame('player_id=' . $this->target, $rows[0]['target']);

        $etag = $this->header($r, 'ETag');
        $again = $this->call('GET', $path, ['key' => $key, 'actor' => $this->officer, 'headers' => ['If-None-Match' => $etag]]);
        $this->assertSame(304, $again->status);
        $rows304 = $this->auditRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows304, 'an officer revalidating a player read is still audited');
        $this->assertSame(304, (int) $rows304[0]['status']);

        $anon = $this->call('GET', $path, ['key' => $key]);
        $this->assertSame(200, $anon->status);
        $this->assertArrayNotHasKey('note', $this->json($anon)['data']);
        $this->assertSame([], $this->auditRows($this->lastRequest->requestId), 'an anonymous read is not audited');

        $other = $this->call('GET', $path, ['key' => $key, 'actor' => $this->stranger]);
        $this->assertSame(200, $other->status);
        $this->assertSame([], $this->auditRows($this->lastRequest->requestId), 'an authenticated stranger holds no officer tier');

        $self = $this->call('GET', '/v2/_t/players/' . $this->stranger, ['key' => $key, 'actor' => $this->stranger]);
        $this->assertSame([], $this->auditRows($this->lastRequest->requestId), 'self is not officer or admin');
    }

    public function testSensitiveScopeReadIsAudited(): void
    {
        $r = $this->call('GET', '/v2/_t/sensitive', ['key' => $this->key(['scopes' => ['players:sensitive']])]);
        $this->assertSame(200, $r->status);
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows);
        $this->assertSame('request.read_sensitive', $rows[0]['event']);
    }

    // ---- Context ---------------------------------------------------------------------------------------

    public function testTierSetsAndOneAuthorityCheckPerHomePark(): void
    {
        $counting = new class () extends AuthorizationGate {
            public int $checks = 0;

            public function check(int $mundaneId, string $type, $id, ?string $role): bool
            {
                $this->checks++;
                return parent::check($mundaneId, $type, $id, $role);
            }
        };
        $original = Ork3::$Lib->authorizationgate;
        Ork3::$Lib->authorizationgate = $counting;
        try {
            $req = new Request('GET', '/v2/x', [], [], '', [], '127.0.0.1', Request::newRequestId());
            $mk = fn (int $actor) => new Context($req, PrincipalFactory::withActor(PrincipalFactory::anonymous(), $actor, 'session', 'x'));
            \Ork\Api\Policy\PolicySupport::useFacts(null);

            $ctx = $mk($this->officer);
            $this->assertSame([Tier::PUBLIC, Tier::AUTHENTICATED, Tier::OFFICER], $ctx->tierFor(Subject::player($this->target)));
            $before = $counting->checks;
            for ($i = 0; $i < 5; $i++) {
                $this->assertContains(Tier::OFFICER, $ctx->tierFor(Subject::player($i % 2 === 0 ? $this->target : $this->target2)));
            }
            $this->assertSame($before, $counting->checks, 'same home park: no further authority checks');

            $this->assertSame([Tier::PUBLIC, Tier::AUTHENTICATED, Tier::SELF], $mk($this->target)->tierFor(Subject::player($this->target)));
            $this->assertSame([Tier::PUBLIC, Tier::AUTHENTICATED], $mk($this->stranger)->tierFor(Subject::player($this->target)));
            $this->assertSame([Tier::PUBLIC], (new Context($req, PrincipalFactory::anonymous()))->tierFor(Subject::player($this->target)));
        } finally {
            Ork3::$Lib->authorizationgate = $original;
        }
    }

    // ---- actor sessions --------------------------------------------------------------------------------

    public function testActorSessionEndsOnNormalAndExceptionPaths(): void
    {
        $owner = $this->fx->player();
        $key = ['key_type' => 'secret', 'scopes' => ['players:read'], 'acts_as_owner' => 1, 'owner_mundane_id' => $owner, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];

        $this->inSession = -1;
        $ok = $this->call('GET', '/v2/_t/session', ['key' => $key]);
        $this->assertSame(200, $ok->status, (string) $ok->body);
        $this->assertSame(1, $this->inSession, 'the actor session exists while the handler runs');
        $this->assertSame(0, $this->actorSessions($owner), 'and is gone afterwards');

        $this->inSession = -1;
        $boom = $this->call('GET', '/v2/_t/session-boom', ['key' => $key]);
        $this->assertProblem($boom, 500, 'internal_error');
        $this->assertSame(1, $this->inSession);
        $this->assertSame(0, $this->actorSessions($owner), 'an exception still ends it');
    }

    public function testAnActingKeyIsNotPubliclyCached(): void
    {
        $owner = $this->fx->player();
        $key = ['key_type' => 'secret', 'scopes' => ['players:read'], 'acts_as_owner' => 1, 'owner_mundane_id' => $owner, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->call('GET', '/v2/_t/ping', ['key' => $key]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'), 'any response for a request with an actor is private, no-store (plan 1.4, overview 7)');
    }

    public function testAnActingAdminKeyWithoutBearerIsNoStoreOnACachedRoute(): void
    {
        $owner = $this->fx->player();
        $key = ['key_type' => 'secret', 'scopes' => ['players:read', 'admin:read'], 'acts_as_owner' => 1, 'owner_mundane_id' => $owner, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        foreach (['/v2/_t/ping', '/v2/_t/keyed'] as $path) {
            $r = $this->call('GET', $path, ['key' => $key]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'), $path);
        }
    }

    private function actorSessions(int $owner): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "session WHERE mundane_id = ? AND user_agent LIKE 'ApiKey/%'");
        $st->execute([$owner]);
        return (int) $st->fetchColumn();
    }
}
