<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/RouteSampler.php';
require_once dirname(__DIR__, 3) . '/Support/SurveysReadFixture.php';
require_once dirname(__DIR__, 3) . '/Support/VisibilityCanaryFixture.php';

use Ork\Api\Auth\Scopes;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Kernel;
use Ork\Api\Kernel\KernelFactory;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Middleware\PolicyCheck;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\RateLimit\ArrayStore;

/** Stands in for the policy layer: caching is about response headers, not who may call. */
final class CachingPassThrough implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        return $next($request);
    }
}

/**
 * HTTP and server-side caching conformance, data-driven off the compiled route table
 * (`orkservice/Api/generated/routes.v2.php`), so a route added later is covered with no change here.
 *
 * Header sweeps (one RouteSampler request per operation through the real kernel onion; the handler is a stub that
 * answers a small 200 JSON body, so the answer is decided by CacheHeaders and Kernel::finalize alone):
 *   - a route with `cache` and policy `public`, called with no actor: `public, max-age=<cache>`, a weak ETag and a Vary
 *     naming every request header that changes the answer; If-None-Match answers 304 with the same headers;
 *   - a route with `cache` and policy `key`: `private, max-age=<cache>`, never `public`;
 *   - the same route with a Bearer token, or with an acts_as_owner key: `private, no-store`;
 *   - a route with no `cache`: `no-store` (`private, no-store` with a Bearer token), never `public`, never a max-age;
 *   - an error answer (401 on a route that needs a key) is `no-store`.
 * Server-side: a payload cached by `Context::cached()` is shared by every caller, so a tiered route is called as the
 * admin and as the officer of the home kingdom first, then anonymously, and the anonymous answer must equal the answer
 * of a cold cache.
 */
final class CachingTest extends ApiTestCase
{
    private const REACHED = 'reached';
    /** Request headers the answer depends on: the cache key a shared cache must use. */
    private const VARY_NAMES = ['accept-encoding', 'origin', 'x-ork-key', 'authorization'];

    private static ?array $routeTable = null;
    private static ?array $schemaTable = null;

    private RouteSampler $sampler;
    private VisibilityCanaryFixture $vf;
    private bool $stub = true;
    private bool $freshStore = true;

    protected function setUp(): void
    {
        parent::setUp();
        self::$routeTable ??= require dirname(__DIR__, 4) . '/orkservice/Api/generated/routes.v2.php';
        self::$schemaTable ??= require dirname(__DIR__, 4) . '/orkservice/Api/generated/schemas.v2.php';
        $this->vf = new VisibilityCanaryFixture($this->pdo);
        $this->vf->build();
        $this->sampler = new RouteSampler(self::$routeTable, $this->vf->ids);
        $this->stub = true;
        $this->freshStore = true;
        $this->useStub();
    }

    protected function tearDown(): void
    {
        if (isset($this->vf)) {
            $this->vf->cleanup();
            unset($this->vf);
        }
        parent::tearDown();
    }

    private function useStub(): void
    {
        $this->useRoutes(self::$routeTable, self::$schemaTable, static fn (array $handler): callable => static fn (Request $r, Context $c): Response => new Response(
            200,
            ['Content-Type' => 'application/json', 'X-Caching' => self::REACHED],
            '{"data":{"reached":true}}'
        ));
        $this->kernelOverrides['usage'] = new class () {
            public function record_call(mixed ...$args): void
            {
            }
        };
    }

    protected function kernel(): Kernel
    {
        if ($this->freshStore) {
            $this->store = new ArrayStore();
        }
        if (!$this->stub) {
            return parent::kernel(); // the real handlers and the real policy engine, over the test's own store
        }
        $o = $this->kernelOverrides + ['store' => $this->store];
        $middleware = KernelFactory::middleware($o['routes'], $o['schemas'], $o);
        foreach ($middleware as $i => $m) {
            if ($m instanceof PolicyCheck || $m instanceof Middleware\Idempotency || $m instanceof Middleware\IdempotencyReplay) {
                $middleware[$i] = new CachingPassThrough();
            }
        }
        return new Kernel($o['routes'], $o['schemas'], $middleware, $o['handlerFactory']);
    }

    // ---- the declarations ---------------------------------------------------------------------------------

    /** `cache` only means something on a GET whose policy is `public` or `key`; anywhere else it would be silently ignored. */
    public function testCacheIsDeclaredOnlyWhereItCanTakeEffect(): void
    {
        $bad = [];
        $cached = 0;
        foreach (RouteSampler::expand(self::$routeTable) as $route) {
            if (!isset($route['cache']) || $route['cache'] === null || $route['cache'] === '') {
                continue;
            }
            $cached++;
            $policy = is_array($route['policy'] ?? null) ? ($route['policy']['name'] ?? '') : '';
            $method = $this->sampler->template((string) $route['id'])[0];
            if (!is_int($route['cache']) || $route['cache'] < 1) {
                $bad[] = $route['id'] . ': cache ' . json_encode($route['cache']) . ' is not a positive integer';
            }
            if (!in_array($policy, ['public', 'key'], true)) {
                $bad[] = $route['id'] . ": cache with policy '$policy' is always sent no-store";
            }
            if ($method !== 'GET') {
                $bad[] = $route['id'] . ": cache on a $method route";
            }
        }
        $this->assertGreaterThan(0, $cached, 'the table declares cached routes');
        $this->assertSame([], $bad);
    }

    // ---- header sweeps ------------------------------------------------------------------------------------

    public function testCachedPublicRoutesSendPublicMaxAgeEtagAndVary(): void
    {
        $key = $this->plainKey();
        $failures = [];
        $n = 0;
        foreach ($this->routesWhere(fn (array $r): bool => $this->isCached($r) && $this->policyName($r) === 'public') as $op => $route) {
            foreach (['no credentials' => [], 'a key' => ['key' => $key]] as $label => $creds) {
                $s = $this->sampler->sample($op);
                $r = $this->send($s, $creds);
                $n++;
                $this->expectReached($failures, $op, $label, $r);
                $this->expectControl($failures, $op, $label, $r, 'public, max-age=' . $route['cache']);
                $this->expectVary($failures, $op, $label, $r);
                if (!preg_match('/^W\/"[0-9a-f]{40}"$/', $this->header($r, 'ETag'))) {
                    $failures[] = "$op ($label): ETag " . json_encode($this->header($r, 'ETag'));
                    continue;
                }
                // a revalidation with the ETag is a 304 carrying the same cache headers and no body
                $again = $this->send($s, $creds + ['headers' => ['if-none-match' => $this->header($r, 'ETag')]]);
                if ($again->status !== 304 || (string) $again->body !== '' || $this->header($again, 'Cache-Control') !== $this->header($r, 'Cache-Control') || $this->header($again, 'Vary') === '') {
                    $failures[] = "$op ($label): If-None-Match answered {$again->status} / " . $this->header($again, 'Cache-Control');
                }
            }
        }
        $this->assertGreaterThan(0, $n);
        $this->assertSame([], $failures);
    }

    /** No route has policy `key` plus cache today; the loop is the guard for the day one does. */
    public function testCachedKeyRoutesSendPrivateMaxAgeNeverPublic(): void
    {
        $key = $this->plainKey();
        $failures = [];
        foreach ($this->routesWhere(fn (array $r): bool => $this->isCached($r) && $this->policyName($r) === 'key') as $op => $route) {
            $r = $this->send($this->sampler->sample($op), ['key' => $key]);
            $this->expectReached($failures, $op, 'key', $r);
            $this->expectControl($failures, $op, 'key', $r, 'private, max-age=' . $route['cache']);
            $this->expectVary($failures, $op, 'key', $r);
        }
        $this->assertSame([], $failures);
    }

    public function testEveryRouteWithABearerTokenIsPrivateNoStore(): void
    {
        $key = $this->adminKey();
        $token = $this->sessions->seedSession($this->vf->stranger);
        $failures = [];
        $n = 0;
        foreach ($this->sampler->operationIds() as $op) {
            $r = $this->send($this->sampler->sample($op), ['key' => $key, 'headers' => ['authorization' => 'Bearer ' . $token]]);
            $n++;
            $this->expectReached($failures, $op, 'bearer', $r);
            $this->expectControl($failures, $op, 'bearer', $r, 'private, no-store');
            $this->expectVary($failures, $op, 'bearer', $r);
        }
        $this->assertSame(count(RouteSampler::expand(self::$routeTable)), $n);
        $this->assertSame([], $failures);
    }

    /** An acting key (acts_as_owner) sends no Authorization header yet carries an actor: its answers are never shared. */
    public function testActingKeyAnswersAreNeverShared(): void
    {
        $key = $this->seedKey([
            'owner_mundane_id' => $this->vf->admin, 'acts_as_owner' => 1, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s'),
            'scopes' => array_values(array_diff(Scopes::ALL, Scopes::ACTS_AS_OWNER_FORBIDDEN)),
        ])['key'];
        $failures = [];
        foreach ($this->routesWhere(fn (array $r): bool => !in_array($r['scope'], Scopes::ACTS_AS_OWNER_FORBIDDEN, true)) as $op => $route) {
            $r = $this->send($this->sampler->sample($op), ['key' => $key]);
            $this->expectReached($failures, $op, 'acting key', $r);
            $this->expectControl($failures, $op, 'acting key', $r, 'private, no-store');
        }
        $this->assertSame([], $failures);
    }

    /** A route without `cache` is never public and never carries a max-age, whoever calls. */
    public function testRoutesWithoutCacheAreNeverPublic(): void
    {
        $key = $this->adminKey();
        $failures = [];
        $n = 0;
        foreach ($this->routesWhere(fn (array $r): bool => !$this->isCached($r)) as $op => $route) {
            $creds = $route['scope'] === 'public' ? [] : ['key' => $key];
            $r = $this->send($this->sampler->sample($op), $creds);
            $n++;
            $this->expectReached($failures, $op, 'uncached', $r);
            $this->expectControl($failures, $op, 'uncached', $r, 'no-store');
            $this->expectVary($failures, $op, 'uncached', $r);
        }
        $this->assertGreaterThan(0, $n);
        $this->assertSame([], $failures);
    }

    /** Every refusal is no-store and never public, whatever the route declares (a cached route refused is not cacheable). */
    public function testErrorAnswersAreNoStore(): void
    {
        $failures = [];
        $n = 0;
        foreach ($this->routesWhere(fn (array $r): bool => $r['scope'] !== 'public') as $op => $route) {
            $r = $this->send($this->sampler->sample($op), []); // no credentials: 401
            $n++;
            if ($r->status !== 401) {
                $failures[] = "$op: expected 401 without credentials, got {$r->status}";
            }
            $this->expectControl($failures, $op, 'error', $r, 'no-store');
        }
        // a cached public route refused for a bad key is not served from any shared cache either
        foreach ($this->routesWhere(fn (array $r): bool => $this->isCached($r)) as $op => $route) {
            $r = $this->send($this->sampler->sample($op), ['key' => 'ork_sk_live_not-a-key']);
            $n++;
            if ($r->status < 400) {
                $failures[] = "$op: a malformed key was answered {$r->status}";
            }
            $this->expectControl($failures, $op, 'bad key', $r, 'no-store');
        }
        $this->assertGreaterThan(0, $n);
        $this->assertSame([], $failures);
    }

    // ---- server-side result cache -------------------------------------------------------------------------

    /**
     * Context::cached() stores one payload per operation and parameter set for every caller. Each cached public GET
     * the fixture can fill is called as the ORK admin and the home officer first (the viewers with the widest tiers),
     * then anonymously; the anonymous answer must equal the answer of a cold cache, and a body the officers saw must
     * not leak into it. Real handlers, so this is the only sweep that runs domain code.
     */
    public function testTieredAnswersAreNeverServedAcrossTiersFromTheResultCache(): void
    {
        $this->stub = false;
        $this->freshStore = false;
        $this->kernelOverrides = [];
        $key = $this->seedKey(['key_type' => 'secret', 'owner_mundane_id' => $this->vf->admin, 'scopes' => ['players:read', 'admin:read']])['key'];
        $tokens = [
            'admin' => $this->sessions->seedSession($this->vf->admin),
            'home officer' => $this->sessions->seedSession($this->vf->home),
        ];
        $compared = 0;
        $differs = 0;
        $failures = [];
        foreach ($this->routesWhere(fn (array $r): bool => $this->isCached($r) && $this->sampler->template((string) $r['id'])[0] === 'GET') as $op => $route) {
            $s = $this->sampler->sample($op);
            // Other test processes add and remove rows in the shared database while this runs; a real leak repeats on
            // every attempt, churn does not.
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $found = $this->tierProbe($op, $s, $key, $tokens);
                if ($found === null || $found['failures'] === []) {
                    break;
                }
            }
            if ($found === null) {
                continue; // the fixture has no data for this route; the header sweeps already cover it
            }
            $compared++;
            $differs += $found['tiered'] ? 1 : 0;
            array_push($failures, ...$found['failures']);
        }
        $this->assertGreaterThanOrEqual(10, $compared, 'the sweep compared many cached routes');
        $this->assertGreaterThan(0, $differs, 'at least one cached route answers differently for the admin than for an anonymous caller');
        $this->assertSame([], $failures);
    }


    /**
     * One cold anonymous answer, then for each tiered viewer: that viewer on a fresh store, an anonymous call on the same
     * store (must equal the cold answer), the viewer again (must be unchanged). Null when the route has no data (not 200).
     *
     * @param array<string,string> $tokens label => Bearer token
     * @return ?array{failures:list<string>,tiered:bool}
     */
    private function tierProbe(string $op, array $s, string $key, array $tokens): ?array
    {
        $this->store = new ArrayStore();
        $cold = $this->send($s, []);
        if ($cold->status !== 200) {
            return null;
        }
        $coldBody = $this->stable($this->bodyOf($cold));
        $failures = [];
        $seen = [];
        foreach ($tokens as $label => $token) {
            $this->store = new ArrayStore();
            $creds = ['key' => $key, 'headers' => ['authorization' => 'Bearer ' . $token]];
            $viewer = $this->send($s, $creds);
            $seen[$label] = $viewer->status === 200 ? $this->stable($this->bodyOf($viewer)) : '';
            $anon = $this->send($s, []); // the same store now serves an anonymous caller
            if ($anon->status !== 200 || !$this->sameModuloChurn($coldBody, $this->stable($this->bodyOf($anon)))) {
                $failures[] = "$op: anonymous answer after $label differs from a cold anonymous answer (status {$anon->status})";
            }
            $cc = $this->header($anon, 'Cache-Control');
            if (!str_starts_with($cc, 'public, max-age=')) {
                $failures[] = "$op: anonymous answer after $label sent Cache-Control '$cc'";
            }
            $again = $this->send($s, $creds);
            if ($again->status === 200 && !$this->sameModuloChurn($seen[$label], $this->stable($this->bodyOf($again)))) {
                $failures[] = "$op: $label answer changed after an anonymous call filled the shared cache";
            }
        }
        return ['failures' => $failures, 'tiered' => ($seen['admin'] ?? '') !== '' && $seen['admin'] !== $coldBody];
    }

    // ---- plumbing -------------------------------------------------------------------------------------------

    /**
     * Equal bodies, except that in a top-level `data` list a row whose id (its first `*_id` property) is on one side only is
     * ignored: other test processes create and delete kingdoms, parks and players in the shared database mid-run. A row
     * present on both sides must be identical, so tier-dependent fields still fail.
     */
    private function sameModuloChurn(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $da = json_decode($a, true);
        $db = json_decode($b, true);
        if (!is_array($da) || !is_array($db) || !isset($da['data'], $db['data']) || !array_is_list((array) $da['data']) || !array_is_list((array) $db['data'])) {
            return false;
        }
        $rowId = static function (mixed $row): ?string {
            if (!is_array($row)) {
                return null;
            }
            foreach ($row as $k => $v) {
                if (is_string($k) && str_ends_with($k, '_id') && is_scalar($v)) {
                    return $k . '=' . $v;
                }
            }
            return null;
        };
        $index = static function (array $rows) use ($rowId): ?array {
            $out = [];
            foreach ($rows as $row) {
                $id = $rowId($row);
                if ($id === null) {
                    return null;
                }
                $out[$id] = $row;
            }
            return $out;
        };
        $ia = $index($da['data']);
        $ib = $index($db['data']);
        if ($ia === null || $ib === null) {
            return false;
        }
        $common = array_intersect_key($ia, $ib);
        foreach ($common as $id => $row) {
            if (json_encode($row) !== json_encode($ib[$id])) {
                return false;
            }
        }
        unset($da['data'], $db['data']);
        return $da == $db;
    }

    /** A response body without the per-request fields. */
    private function stable(string $body): string
    {
        $d = json_decode($body, true);
        if (!is_array($d)) {
            return $body;
        }
        $strip = static function (array $a) use (&$strip): array {
            foreach ($a as $k => $v) {
                if (in_array($k, ['request_id', 'generated_at', 'now'], true)) {
                    unset($a[$k]);
                } elseif (is_array($v)) {
                    $a[$k] = $strip($v);
                }
            }
            return $a;
        };
        return (string) json_encode($strip($d));
    }

    private function bodyOf(Response $r): string
    {
        if ($r->emit !== null) {
            ob_start();
            ($r->emit)();
            return (string) ob_get_clean();
        }
        return (string) $r->body;
    }

    private function isCached(array $route): bool
    {
        return isset($route['cache']) && $route['cache'] !== null && $route['cache'] !== '';
    }

    private function policyName(array $route): string
    {
        return is_array($route['policy'] ?? null) ? (string) ($route['policy']['name'] ?? '') : '';
    }

    /** @return array<string,array> operation id => route, for the routes the predicate accepts */
    private function routesWhere(callable $pred): array
    {
        $out = [];
        foreach ($this->sampler->operationIds() as $op) {
            $route = $this->sampler->route($op);
            if ($pred($route)) {
                $out[$op] = $route;
            }
        }
        return $out;
    }

    private function send(array $sample, array $creds): Response
    {
        $opts = RouteSampler::callOptions($sample);
        $opts['headers'] = ($creds['headers'] ?? []) + $opts['headers'];
        unset($creds['headers']);
        return $this->call($sample['method'], $sample['path'], $creds + $opts);
    }

    private function expectReached(array &$failures, string $op, string $label, Response $r): void
    {
        if ($this->header($r, 'X-Caching') !== self::REACHED) {
            $failures[] = "$op ($label): the request did not reach the handler (status {$r->status}); fix the sampler or the credential";
        }
    }

    private function expectControl(array &$failures, string $op, string $label, Response $r, string $want): void
    {
        $got = $this->header($r, 'Cache-Control');
        if ($got !== $want) {
            $failures[] = "$op ($label): Cache-Control '$got', expected '$want'";
        }
    }

    private function expectVary(array &$failures, string $op, string $label, Response $r): void
    {
        $have = array_map(static fn (string $v): string => strtolower(trim($v)), explode(',', $this->header($r, 'Vary')));
        $missing = array_diff(self::VARY_NAMES, $have);
        if ($missing !== []) {
            $failures[] = "$op ($label): Vary '" . $this->header($r, 'Vary') . "' lacks " . implode(', ', $missing);
        }
    }

    private function plainKey(): string
    {
        return $this->seedKey(['owner_mundane_id' => $this->vf->admin, 'scopes' => Scopes::ALL])['key'];
    }

    private function adminKey(): string
    {
        return $this->plainKey();
    }
}
