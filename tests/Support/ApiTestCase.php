<?php

declare(strict_types=1);

use Ork\Api\Kernel\KernelFactory;
use Ork\Api\Kernel\KillSwitch;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\Validation\SchemaValidator;
use Ork\Api\Policy\PolicySupport;
use Ork\Api\RateLimit\ArrayStore;
use PHPUnit\Framework\TestCase;

// tests/bootstrap.php also loads this file in child processes without PHPUnit (admin_api_endpoint_driver.php).
if (!class_exists(TestCase::class)) {
    return;
}
require_once __DIR__ . '/RouteSampler.php';

/**
 * The shared harness every v2 resource test extends (standard section 1). It drives the real kernel
 * in-process: KernelFactory builds the onion with an ArrayStore, call() makes a Request (the middleware does
 * everything fromGlobals would not), keys come from ApiKeyFixture and sessions from ApiSessionFixture. F-28
 * adds assertBoundary; F-24 and F-28 extend this class.
 *
 * call() options:
 *   query    array   query parameters (credential-like names fill $request->queryCredentials, as fromGlobals does)
 *   headers  array   extra headers, any case
 *   body     array|string|null   an array is sent as JSON
 *   key      null | string | array   null: no key; string: a presented key as is; array: overrides for
 *            ApiKeyFixture::seedApiKey (default a secret key with players:read), seeded once per distinct array
 *   actor    int     a player id: a session is seeded for it and sent as a Bearer token (needs a key)
 *   ip       string  client address (default 127.0.0.1)
 *
 * A subclass that overrides tearDown() must call parent::tearDown() (it releases the fixtures' connections).
 * Everything the test seeds, the usage rows of its client label and the audit rows of its requests are removed
 * in tearDown; its respondent calls, counted with no key and no client, are taken back from that shared bucket.
 */
abstract class ApiTestCase extends TestCase
{
    protected ArrayStore $store;
    protected ApiKeyFixture $keys;
    protected ApiSessionFixture $sessions;
    protected PDO $pdo;
    /** X-ORK-Client sent on every call: unique per test, so usage rows are isolated and removed. */
    protected string $client;
    protected ?Request $lastRequest = null;
    /** @var array<string,mixed> KernelFactory overrides (routes, schemas, handlerFactory, ...) */
    protected array $kernelOverrides = [];
    /** @var list<string> */
    private array $requestIds = [];
    /** @var list<int> */
    private array $keyIds = [];
    /** @var array<string,array{key:string,row:array}> */
    private array $seededKeys = [];
    /**
     * Respondent calls (`audit => respondent`) this test made: they are counted in the shared no-key, unknown-client usage
     * bucket, which tearDown cannot delete by client, so it takes back exactly these counts.
     *
     * @var list<array{day:string,endpoint:string,status:int}>
     */
    private array $respondentCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->store = new ArrayStore();
        // one connection for the test and every fixture (the whole API suite is near the server's limit)
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->keys = new ApiKeyFixture($this->pdo);
        $this->sessions = new ApiSessionFixture($this->pdo);
        $this->client = 'ktest-' . bin2hex(random_bytes(6));
        $this->kernelOverrides = [];
        $this->requestIds = [];
        $this->keyIds = [];
        $this->seededKeys = [];
        $this->respondentCalls = [];
        $this->lastRequest = null;
        KillSwitch::force(null);
    }

    protected function tearDown(): void
    {
        KillSwitch::force(null);
        PolicySupport::useFacts(null);
        if (isset($this->pdo)) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_usage WHERE client = ?')->execute([$this->client]);
            foreach ($this->keyIds as $id) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_usage WHERE api_key_id = ?')->execute([$id]);
            }
            foreach ($this->requestIds as $rid) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_audit WHERE request_id = ?')->execute([$rid]);
            }
            $this->takeBackRespondentUsage();
        }
        if (isset($this->sessions)) {
            $this->sessions->cleanup();
            $this->keys->cleanup();
        }
        // PHPUnit keeps every test object alive: release the connections the fixtures hold.
        unset($this->pdo, $this->keys, $this->sessions);
        parent::tearDown();
    }

    /** Sets the compiled tables and handler lookup the kernel is built with (fixture routes). */
    protected function useRoutes(array $routes, array $schemas, ?callable $handlerFactory = null): void
    {
        $this->kernelOverrides['routes'] = $routes;
        $this->kernelOverrides['schemas'] = $schemas;
        if ($handlerFactory !== null) {
            $this->kernelOverrides['handlerFactory'] = $handlerFactory;
        }
    }

    /** Seeds a key (see ApiKeyFixture) and remembers it for cleanup; returns ['key' => full key, 'row' => record]. */
    protected function seedKey(array $overrides = []): array
    {
        $seed = $this->keys->seedApiKey($overrides + ['scopes' => ['players:read']]);
        $this->keyIds[] = (int) $seed['row']['api_key_id'];
        return $seed;
    }

    protected function kernel(): \Ork\Api\Kernel\Kernel
    {
        return KernelFactory::create($this->kernelOverrides + ['store' => $this->store]);
    }

    /** One request through the real kernel. */
    protected function call(string $method, string $path, array $opts = []): Response
    {
        PolicySupport::useFacts(null); // facts are memoised per request, and this is one
        $headers = [];
        foreach ($opts['headers'] ?? [] as $name => $value) {
            $headers[strtolower((string) $name)] = (string) $value;
        }
        $headers += ['x-ork-client' => $this->client];

        $key = $opts['key'] ?? null;
        if (is_array($key)) {
            $sig = json_encode($key);
            $this->seededKeys[$sig] ??= $this->seedKey($key);
            $key = $this->seededKeys[$sig]['key'];
        }
        if (is_string($key) && $key !== '') {
            $headers['x-ork-key'] = $key;
        }
        if (isset($opts['actor'])) {
            $headers['authorization'] = 'Bearer ' . $this->sessions->seedSession((int) $opts['actor']);
        }

        $raw = '';
        if (isset($opts['body'])) {
            $raw = is_array($opts['body']) ? json_encode($opts['body'], JSON_UNESCAPED_SLASHES) : (string) $opts['body'];
            $headers += ['content-type' => 'application/json'];
        }
        $query = $opts['query'] ?? [];
        $request = new Request(strtoupper($method), $path, $query, $headers, $raw, [], (string) ($opts['ip'] ?? '127.0.0.1'), Request::newRequestId());
        foreach (['token', 'Token', 'key', 'x-ork-key'] as $name) {
            if (array_key_exists($name, $query)) {
                $request->queryCredentials[] = $name;
            }
        }
        $this->lastRequest = $request;
        $this->requestIds[] = $request->requestId;
        $response = $this->kernel()->handle($request);
        if (($request->route['audit'] ?? null) === 'respondent') {
            $this->respondentCalls[] = ['day' => gmdate('Y-m-d'), 'endpoint' => (string) $request->route['id'], 'status' => $response->status];
        }
        return $response;
    }

    /**
     * Subtracts this test's respondent calls from the shared no-key, unknown-client usage rows (UsageRecorder records them
     * there with no key and no client), then drops a row left at zero calls. Only counts are taken back, never another
     * test's rows; the latency columns cannot be, and do not matter in the sandbox.
     */
    private function takeBackRespondentUsage(): void
    {
        $sum = [];
        foreach ($this->respondentCalls as $c) {
            $k = $c['day'] . '|' . $c['endpoint'];
            $sum[$k] ??= ['day' => $c['day'], 'endpoint' => $c['endpoint'], 'calls' => 0, 'e4' => 0, 'e5' => 0, 'l429' => 0];
            $sum[$k]['calls']++;
            $sum[$k]['l429'] += $c['status'] === 429 ? 1 : 0;
            $sum[$k]['e4'] += $c['status'] >= 400 && $c['status'] < 500 && $c['status'] !== 429 ? 1 : 0;
            $sum[$k]['e5'] += $c['status'] >= 500 ? 1 : 0;
        }
        $label = (string) ork_session_client_label('');
        foreach ($sum as $u) {
            $where = ' WHERE day = ? AND api_version = 2 AND api_key_id = 0 AND client = ? AND endpoint = ?';
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'api_usage SET calls = GREATEST(0, CAST(calls AS SIGNED) - ?), '
                . 'errors_4xx = GREATEST(0, CAST(errors_4xx AS SIGNED) - ?), errors_5xx = GREATEST(0, CAST(errors_5xx AS SIGNED) - ?), '
                . 'limited_429 = GREATEST(0, CAST(limited_429 AS SIGNED) - ?)' . $where)
                ->execute([$u['calls'], $u['e4'], $u['e5'], $u['l429'], $u['day'], $label, $u['endpoint']]);
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_usage' . $where . ' AND calls = 0')->execute([$u['day'], $label, $u['endpoint']]);
        }
        $this->respondentCalls = [];
    }

    /** Decoded JSON body of a response. */
    protected function json(Response $r): array
    {
        $d = json_decode((string) $r->body, true);
        return is_array($d) ? $d : [];
    }

    /**
     * The body's `data` (each item of a list) satisfies the compiled schema: types, required, no unknown
     * property. $schemas defaults to the schemas the kernel was given, else generated/schemas.v2.php.
     */
    protected function assertMatchesSchema(Response $r, string $schema, ?array $schemas = null): void
    {
        $schemas ??= $this->kernelOverrides['schemas'] ?? require dirname(__DIR__, 2) . '/orkservice/Api/generated/schemas.v2.php';
        $this->assertArrayHasKey($schema, $schemas, "schema $schema is not compiled");
        $this->assertContains($r->status, [200, 201], 'only a success body is checked against a data schema');
        $body = $this->json($r);
        $this->assertArrayHasKey('data', $body, 'response has no data member');
        $data = $body['data'];
        $isList = isset($body['meta']) && is_array($data); // the list envelope: an empty page is still a list
        $items = $isList || (is_array($data) && array_is_list($data) && $data !== []) ? $data : [$data];
        $validator = new SchemaValidator();
        foreach ($items as $i => $item) {
            [, $errors] = $validator->validateBody($item, $schemas[$schema]);
            $this->assertSame([], $errors, "item $i does not match schema $schema: " . json_encode($errors));
        }
    }

    protected function assertProblem(Response $r, int $status, string $code): void
    {
        $this->assertSame($status, $r->status, (string) $r->body);
        $this->assertSame($code, $this->json($r)['code'] ?? null, (string) $r->body);
        $this->assertStringStartsWith('application/problem+json', $this->header($r, 'Content-Type'));
        $this->assertSame('no-store', $this->header($r, 'Cache-Control'));
    }

    protected function header(Response $r, string $name): string
    {
        foreach ($r->headers as $k => $v) {
            if (strcasecmp((string) $k, $name) === 0) {
                return (string) $v;
            }
        }
        return '';
    }

    /**
     * The generic boundary cases of one compiled route, in one call. Fan-out tasks call it once per route
     * instead of hand-writing these; the route's own tests then cover tiers, policy outcomes and data.
     *
     *   1. no key                                                  -> 401 key_required        (skipped when the scope is public)
     *   2. a key without the route's scope                         -> 403 insufficient_scope  (skipped for scope public)
     *   3. a key with the scope but no actor, where the policy needs one -> 401 actor_required
     *   4. a credential in the query string                        -> 400 credentials_in_query
     *   5. an unknown body property                                -> 422 validation_failed   (routes that take a JSON body)
     *
     * The method and path template come from the built spec (orkservice/Api/spec/openapi.v2.json), scope, policy
     * and body from the compiled route table, so the cases follow the attributes. $pathParams fill the template's
     * {names} and must be valid (an existing player, a note that belongs to that player): case 3 runs the policy,
     * and a child id that does not belong to its parent is a 404 before any actor check. $body must be a VALID body
     * for the route; case 5 adds one unknown property to it. $query, when given, is a VALID query for the route
     * (required parameters filled in) and is merged into every case; case 4 adds the credential to it.
     * $headers are extra request headers sent with every case: an idempotency-required route passes its
     * `Idempotency-Key` here, because Preconditions answers 400 idempotency_key_required before the policy's
     * actor check (case 3). Every case is refused before Idempotency runs, so one key serves them all.
     */
    protected function assertBoundary(string $operationId, array $pathParams, ?array $body = null, ?array $query = null, array $headers = []): void
    {
        [$method, $path] = $this->operationPath($operationId, $pathParams);
        $route = $this->compiledRoute($operationId);
        $scope = (string) $route['scope'];
        // A scope-public route passes ScopeCheck without a key whatever its policy (public, link_token, calendar_item.view).
        $isPublic = $scope === 'public';
        // $query is a VALID query for the route (a route with a required parameter needs one, or every case is a 422);
        // it is merged into every case, and case 4 adds the credential to it.
        $opts = ($body !== null ? ['body' => $body] : []) + ($query !== null ? ['query' => $query] : []) + ($headers !== [] ? ['headers' => $headers] : []);
        $withScope = ['key_type' => 'secret', 'scopes' => $scope === 'public' ? ['players:read'] : [$scope]];

        if (!$isPublic) {
            $this->assertProblem($this->call($method, $path, $opts), 401, 'key_required');
        }
        if ($scope !== 'public') {
            $other = array_values(array_diff(['players:read', 'account'], [$scope]))[0];
            $this->assertProblem($this->call($method, $path, $opts + ['key' => ['key_type' => 'secret', 'scopes' => [$other]]]), 403, 'insufficient_scope');
        }
        if (self::policyNeedsActor($route['policy'])) {
            $this->assertProblem($this->call($method, $path, $opts + ['key' => $withScope]), 401, 'actor_required');
        }
        $this->assertProblem($this->call($method, $path, ['key' => $withScope, 'query' => ($query ?? []) + ['key' => 'ork_sk_in_the_url']] + $opts), 400, 'credentials_in_query');
        if (is_array($route['body'] ?? null) && in_array('application/json', $route['body_types'] ?? [], true)) {
            $r = $this->call($method, $path, ['key' => $withScope, 'body' => ($body ?? []) + ['zz_not_a_property' => 1]] + $opts);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains('body.zz_not_a_property', array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
        }
    }

    /**
     * [METHOD, concrete path] of an operation in the built spec, with $pathParams substituted. `setBanner@park` is the
     * operation for one type of a path that serves several (RouteCases): the type parameter is filled in from it.
     */
    protected function operationPath(string $operationId, array $pathParams): array
    {
        if (str_contains($operationId, '@')) {
            [$operationId, $type] = explode('@', $operationId, 2);
            foreach ($this->compiledRoute("$operationId@$type")['params']['properties'] as $name => $node) {
                $pathParams += str_ends_with((string) $name, '_type') ? [$name => $type] : [];
            }
        }
        static $spec = null;
        $spec ??= json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/orkservice/Api/spec/openapi.v2.json'), true);
        foreach ($spec['paths'] ?? [] as $template => $ops) {
            foreach ($ops as $method => $op) {
                if (is_array($op) && ($op['operationId'] ?? null) === $operationId) {
                    $path = preg_replace_callback('/\{([a-z0-9_]+)\}/', function (array $m) use ($pathParams, $operationId) {
                        $this->assertArrayHasKey($m[1], $pathParams, "$operationId needs path parameter {$m[1]}");
                        return rawurlencode((string) $pathParams[$m[1]]);
                    }, (string) $template);
                    return [strtoupper((string) $method), $path];
                }
            }
        }
        $this->fail("operation $operationId is not in the built spec (run php tools/api-spec/build.php)");
    }

    /** The compiled route-table entry (plan 3.9) of an operation; `<operationId>@<type>` is one type's entry (RouteSampler::perType). */
    protected function compiledRoute(string $operationId): array
    {
        $routes = $this->kernelOverrides['routes'] ?? require dirname(__DIR__, 2) . '/orkservice/Api/generated/routes.v2.php';
        foreach ($routes['ops'] as $op) {
            if (($op['id'] ?? null) === strstr($operationId . '@', '@', true)) {
                foreach (RouteSampler::perType($op) as $entry) {
                    if ($entry['id'] === $operationId) {
                        return $entry;
                    }
                }
                return $op;
            }
        }
        $this->fail("operation $operationId is not compiled (run php tools/api-spec/build.php)");
    }

    /** True when no branch of the policy tree can pass without an actor (public, key, link_token and calendar_item.view can). */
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

    /** Usage rows of this test's client for an endpoint, summed. @return array<string,int> */
    protected function usage(string $endpoint): array
    {
        $st = $this->pdo->prepare(
            'SELECT COALESCE(SUM(calls),0) calls, COALESCE(SUM(errors_4xx),0) errors_4xx, COALESCE(SUM(errors_5xx),0) errors_5xx, '
            . 'COALESCE(SUM(limited_429),0) limited_429 FROM ' . DB_PREFIX . 'api_usage WHERE client = ? AND endpoint = ?'
        );
        $st->execute([$this->client, $endpoint]);
        return array_map('intval', (array) $st->fetch(PDO::FETCH_ASSOC));
    }

    /** Audit rows written for one request id. @return list<array> */
    protected function auditRows(string $requestId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'api_audit WHERE request_id = ? ORDER BY api_audit_id');
        $st->execute([$requestId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * A calendar date by the database's clock (the code under test compares with CURDATE()/NOW()).
     * PHP runs on the configured local zone while the database may run on UTC, so date('Y-m-d')
     * disagrees with CURDATE() for part of every day. $days offsets from today.
     */
    protected function dbDate(int $days = 0): string
    {
        return (string) $this->pdo->query('SELECT DATE_ADD(CURDATE(), INTERVAL ' . (int) $days . ' DAY)')->fetchColumn();
    }
}
