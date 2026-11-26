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

/**
 * The shared harness every v2 resource test extends (standard section 1, R-36). It drives the real kernel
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
 * in tearDown.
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
        return $this->kernel()->handle($request);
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
}
