<?php

/**
 * API v2 performance probes (H-08). Defines one class and has no side effects when loaded.
 *
 * Every probe is read-only: the kernel is built with a no-op usage recorder, a no-op audit writer, a key
 * authenticator that never touches `ork_api_key`, and an in-memory rate-limit store, so a run against the local
 * mirror writes nothing. The ten-operation probe still runs the real handlers and their real domain queries.
 *
 * Entry points: `tools/api-perf/bench.php` (CLI). See tools/api-perf/README.md.
 */

declare(strict_types=1);

namespace OrkApiPerf;

use Ork\Api\Auth\KeyAuthenticator;
use Ork\Api\Kernel\Kernel;
use Ork\Api\Kernel\KernelFactory;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\Router;
use Ork\Api\Policy\PolicySupport;
use Ork\Api\RateLimit\ArrayStore;

final class ApiPerf
{
    /** The synthetic key the probes present: never stored, never looked up. */
    private const KEY_ID = 2147000001;
    private const KEY_SCOPES = ['players:read', 'attendance:read', 'events:read', 'reports:read'];

    private array $routes;
    private array $schemas;
    /** @var array<string,float> inclusive milliseconds per middleware class, for the last request */
    public array $layerMs = [];
    /** @var string[] layer names outer to inner */
    private array $layerOrder = [];
    public float $handlerMs = 0.0;

    public function __construct(array $routes, array $schemas)
    {
        $this->routes = $routes;
        $this->schemas = $schemas;
    }

    /** Milliseconds to require a PHP file that returns a table, and the table. @return array{0: float, 1: array} */
    public static function timeRequire(string $file): array
    {
        $t = hrtime(true);
        $table = require $file;
        return [(hrtime(true) - $t) / 1e6, is_array($table) ? $table : []];
    }

    /**
     * Median microseconds for Router::match on the last dynamic route of each method, the first one, a static
     * route, an unknown path (404, the worst case: every method's list is scanned twice) and a 405.
     *
     * @return array<string, array{path: string, us: float, result: string}>
     */
    public function routerProbe(int $iterations): array
    {
        $router = new Router($this->routes);
        $cases = [];
        foreach ($this->routes['dynamic'] ?? [] as $method => $list) {
            if ($list === []) {
                continue;
            }
            $cases[$method . ' last dynamic (#' . count($list) . ')'] = [$method, self::samplePath(end($list)[0])];
            $cases[$method . ' first dynamic'] = [$method, self::samplePath($list[0][0])];
        }
        $static = array_key_first($this->routes['static'] ?? []);
        if ($static !== null) {
            [$m, $p] = explode(' ', (string) $static, 2);
            $cases['static ' . $m] = [$m, $p];
        }
        $cases['unknown path (404)'] = ['GET', '/v2/no-such-resource/1/2/3'];
        $cases['wrong method (405)'] = ['PATCH', '/v2/ping'];

        $out = [];
        foreach ($cases as $label => [$method, $path]) {
            $samples = [];
            $result = '';
            for ($i = 0; $i < $iterations; $i++) {
                $t = hrtime(true);
                try {
                    $hit = $router->match($method, $path);
                    $result = (string) ($hit[0]['id'] ?? '?');
                } catch (\Ork\Api\Kernel\Problem $p) {
                    $result = (string) $p->status;
                }
                $samples[] = (hrtime(true) - $t) / 1e3;
            }
            $out[$label] = ['path' => $method . ' ' . $path, 'us' => self::median($samples), 'result' => $result];
        }
        return $out;
    }

    /** A concrete path that the compiled regex matches: integer groups become 1, string groups "x". */
    public static function samplePath(string $regex): string
    {
        $body = substr($regex, 2, strrpos($regex, '$') - 2);
        $body = str_replace(['(\d+)', '([^/]+)'], ['1', 'x'], $body);
        return stripslashes($body);
    }

    /**
     * Runs one request through a freshly built kernel (as every PHP-FPM request does), with every middleware
     * wrapped in a timer. Returns [total ms, response]. $key true presents the synthetic key.
     *
     * @return array{0: float, 1: Response}
     */
    public function request(string $method, string $path, array $query = [], bool $key = false): array
    {
        PolicySupport::useFacts(null);
        $headers = ['x-ork-client' => 'api-perf'];
        if ($key) {
            $headers['x-ork-key'] = 'ork_sk_perfprobe_not_a_real_key';
        }
        $request = new Request($method, $path, $query, $headers, '', [], '127.0.0.1', Request::newRequestId());

        $t = hrtime(true);
        $kernel = $this->kernel();
        $response = $kernel->handle($request);
        return [(hrtime(true) - $t) / 1e6, $response];
    }

    /** The real middleware onion with read-only overrides, each layer wrapped in a timer. */
    private function kernel(): Kernel
    {
        $this->layerMs = [];
        $this->handlerMs = 0.0;
        $overrides = [
            'store' => new ArrayStore(),
            'usage' => new NullSink(),
            'audit' => new NullSink(),
            'logger' => static function (string $line): void {
            },
            'keyAuthenticator' => new KeyAuthenticator(
                static fn (): bool => true,
                static fn (string $k): ?array => [
                    'api_key_id' => self::KEY_ID,
                    'state' => 'active',
                    'key_type' => 'secret',
                    'acts_as_owner' => 0,
                    'owner_mundane_id' => 0,
                    'scopes' => self::KEY_SCOPES,
                    'allowed_origins' => null,
                    'allowed_ips' => null,
                ],
                static function (int $id, string $client): void {
                },
                null,
                null,
                static function (string $event, array $fields): void {
                }
            ),
        ];
        $layers = [];
        $this->layerOrder = [];
        foreach (KernelFactory::middleware($this->routes, $this->schemas, $overrides) as $mw) {
            $layers[] = new TimedLayer($mw, $this);
            $this->layerOrder[] = (new \ReflectionClass($mw))->getShortName();
        }
        $handlerFactory = function (array $handler): callable {
            [$class, $method] = $handler;
            $target = [new $class(), $method];
            return function (Request $r, $ctx) use ($target) {
                $t = hrtime(true);
                try {
                    return $target($r, $ctx);
                } finally {
                    $this->handlerMs += (hrtime(true) - $t) / 1e6;
                }
            };
        };
        return new Kernel($this->routes, $this->schemas, $layers, $handlerFactory);
    }

    /** Exclusive milliseconds per layer for the last request (inclusive minus the next layer's inclusive). */
    public function exclusiveLayerMs(): array
    {
        $out = [];
        foreach ($this->layerOrder as $i => $name) {
            if (!isset($this->layerMs[$name])) {
                break; // an outer layer answered; the rest never ran
            }
            $next = $this->layerOrder[$i + 1] ?? null;
            $inner = $next === null ? $this->handlerMs : ($this->layerMs[$next] ?? 0.0);
            $out[$name] = max(0.0, $this->layerMs[$name] - $inner);
        }
        return $out;
    }

    /** @param float[] $samples */
    public static function median(array $samples): float
    {
        if ($samples === []) {
            return 0.0;
        }
        sort($samples);
        $n = count($samples);
        return $n % 2 === 1 ? $samples[intdiv($n, 2)] : ($samples[$n / 2 - 1] + $samples[$n / 2]) / 2;
    }

    /** @param float[] $samples */
    public static function percentile(array $samples, float $p): float
    {
        if ($samples === []) {
            return 0.0;
        }
        sort($samples);
        $idx = (int) ceil($p / 100 * count($samples)) - 1;
        return $samples[max(0, min(count($samples) - 1, $idx))];
    }
}

/** Times one middleware's inclusive cost into ApiPerf::$layerMs. */
final class TimedLayer implements Middleware
{
    public function __construct(private readonly Middleware $inner, private readonly ApiPerf $perf)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $name = (new \ReflectionClass($this->inner))->getShortName();
        $t = hrtime(true);
        try {
            return $this->inner->handle($request, $next);
        } finally {
            $this->perf->layerMs[$name] = (hrtime(true) - $t) / 1e6;
        }
    }
}

/** Stands in for ApiUsage and ApiAudit: accepts every call and writes nothing. */
final class NullSink
{
    public function __call(string $name, array $args): mixed
    {
        return null;
    }
}
