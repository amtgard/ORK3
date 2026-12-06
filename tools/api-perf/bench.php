<?php

/**
 * API v2 performance bench (H-08). CLI only; writes nothing to any database.
 *
 * Run it in the PHP 8.1 app container with opcache on, so table loads are measured the way PHP-FPM serves them:
 *
 *   docker exec -e ENVIRONMENT=DEV ork3-php8-app php -d opcache.enable_cli=1 \
 *       /var/www/ork.amtgard.com/tools/api-perf/bench.php [--iterations=30] [--player=ID] [--park=ID]
 *       [--date=YYYY-MM-DD] [--kingdom=ID] [--event=ID] [--search=TEXT] [--only=boot,tables,router,kernel,io,ops]
 *
 * ENVIRONMENT=DEV reads the local mirror (`ork`), ENVIRONMENT=TEST the fixture database (`ork_test`).
 * Sections:
 *   boot    autoload.php, startup.php and Common.definitions.php (cold, once per process)
 *   tables  routes.v2.php and schemas.v2.php: first require (compile) and second require (opcache hit)
 *   router  Router::match for the first and last dynamic route of each method, a static route, a 404 and a 405
 *   kernel  GET /v2/ping through the full onion, anonymous and with a key, with a per-layer breakdown
 *   io      the per-request I/O the kernel probe stubs out: key lookup, daily-quota read, rate-limit store round
 *           trip, and (ENVIRONMENT=TEST only, they write) the usage upsert and the key touch
 *   ops     the ten most-called operations (ork_api_tally v1 traffic mapped through v1-map.json)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$opts = getopt('', ['iterations:', 'player:', 'park:', 'date:', 'kingdom:', 'event:', 'search:', 'only:']);
$iterations = max(1, (int) ($opts['iterations'] ?? 30));
$only = isset($opts['only']) ? explode(',', (string) $opts['only']) : ['boot', 'tables', 'router', 'kernel', 'io', 'ops'];
$root = dirname(__DIR__, 2);

$ms = static fn (float $v): string => number_format($v, 3) . ' ms';
$line = static function (string ...$cols): void {
    echo '| ' . implode(' | ', $cols) . " |\n";
};

printf("# API v2 bench — PHP %s, opcache %s, ENVIRONMENT=%s, iterations=%d\n\n", PHP_VERSION,
    function_exists('opcache_get_status') && is_array(@opcache_get_status(false)) ? 'on' : 'off',
    getenv('ENVIRONMENT') ?: '(unset)', $iterations);

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost'; // config.dev.php reads it
$t = hrtime(true);
require_once $root . '/orkservice/Api/autoload.php';
$bootAutoload = (hrtime(true) - $t) / 1e6;
$t = hrtime(true);
require_once $root . '/startup.php';
$bootStartup = (hrtime(true) - $t) / 1e6;
$t = hrtime(true);
require_once $root . '/orkservice/Common.definitions.php';
$bootCommon = (hrtime(true) - $t) / 1e6;
require_once __DIR__ . '/ApiPerf.php';

if (in_array('boot', $only, true)) {
    echo "## Boot (cold, this process)\n\n";
    $line('step', 'time');
    $line('---', '---:');
    $line('autoload.php', $ms($bootAutoload));
    $line('startup.php', $ms($bootStartup));
    $line('Common.definitions.php', $ms($bootCommon));
    echo "\n";
}

$gen = $root . '/orkservice/Api/generated/';
[$rCold, $routes] = \OrkApiPerf\ApiPerf::timeRequire($gen . 'routes.v2.php');
[$sCold, $schemas] = \OrkApiPerf\ApiPerf::timeRequire($gen . 'schemas.v2.php');
if (in_array('tables', $only, true)) {
    $rWarm = [];
    $sWarm = [];
    for ($i = 0; $i < $iterations; $i++) {
        $rWarm[] = \OrkApiPerf\ApiPerf::timeRequire($gen . 'routes.v2.php')[0];
        $sWarm[] = \OrkApiPerf\ApiPerf::timeRequire($gen . 'schemas.v2.php')[0];
    }
    echo "## Compiled tables\n\n";
    $line('file', 'bytes', 'first require', 'later require (median)');
    $line('---', '---:', '---:', '---:');
    $line('routes.v2.php', (string) filesize($gen . 'routes.v2.php'), $ms($rCold), $ms(\OrkApiPerf\ApiPerf::median($rWarm)));
    $line('schemas.v2.php', (string) filesize($gen . 'schemas.v2.php'), $ms($sCold), $ms(\OrkApiPerf\ApiPerf::median($sWarm)));
    echo "\n";
}

$perf = new \OrkApiPerf\ApiPerf($routes, $schemas);

if (in_array('router', $only, true)) {
    echo "## Router::match (median of " . max(200, $iterations) . ")\n\n";
    $line('case', 'request', 'matched', 'time');
    $line('---', '---', '---', '---:');
    foreach ($perf->routerProbe(max(200, $iterations)) as $label => $r) {
        $line($label, '`' . $r['path'] . '`', $r['result'], number_format($r['us'], 1) . ' µs');
    }
    echo "\n";
}

if (in_array('kernel', $only, true)) {
    echo "## Kernel overhead: GET /v2/ping (fresh kernel per request, as under PHP-FPM)\n\n";
    foreach (['anonymous' => false, 'with key' => true] as $label => $key) {
        $perf->request('GET', '/v2/ping', [], $key); // warm the class loader
        $samples = [];
        $layers = [];
        for ($i = 0; $i < $iterations; $i++) {
            [$total, $resp] = $perf->request('GET', '/v2/ping', [], $key);
            $samples[] = $total;
            foreach ($perf->exclusiveLayerMs() as $name => $v) {
                $layers[$name][] = $v;
            }
            $layers['(handler)'][] = $perf->handlerMs;
        }
        printf("**%s**: status %d, median %s, p95 %s\n\n", $label, $resp->status, $ms(\OrkApiPerf\ApiPerf::median($samples)), $ms(\OrkApiPerf\ApiPerf::percentile($samples, 95)));
        $line('layer (exclusive)', 'median');
        $line('---', '---:');
        foreach ($layers as $name => $v) {
            $line($name, $ms(\OrkApiPerf\ApiPerf::median($v)));
        }
        echo "\n";
    }
}

if (in_array('io', $only, true)) {
    $time = static function (callable $fn, int $n): float {
        $fn();
        $samples = [];
        for ($i = 0; $i < $n; $i++) {
            $t = hrtime(true);
            $fn();
            $samples[] = (hrtime(true) - $t) / 1e6;
        }
        return \OrkApiPerf\ApiPerf::median($samples);
    };
    $probeKeyId = 2147000001;
    $unknown = \ApiKey::generate_key('secret', 'live')['key'];
    $rows = [
        'ApiKey::verify_key (unknown key, prefix lookup)' => $time(static fn () => (new \ApiKey())->verify_key($unknown), $iterations),
        'ApiUsage::calls_today (daily quota read)' => $time(static fn () => (new \ApiUsage())->calls_today($probeKeyId), $iterations),
    ];
    $memcache = \Ork3::$Lib->ghettocache->memcache ?? null;
    if ($memcache instanceof \Memcached) {
        $store = new \Ork\Api\RateLimit\MemcachedStore($memcache);
        $rows['MemcachedStore::increment (one limiter bucket)'] = $time(static fn () => $store->increment('api-perf:probe', 1, 60), $iterations);
    }
    if (getenv('ENVIRONMENT') === 'TEST') {
        $rows['ApiUsage::record_call (usage upsert, ork_test)'] = $time(static fn () => (new \ApiUsage())->record_call(2, $probeKeyId, 'api-perf', 'api-perf-probe', 200, 1), $iterations);
        $rows['ApiKey::touch_last_used (no matching row, ork_test)'] = $time(static fn () => (new \ApiKey())->touch_last_used($probeKeyId, 'api-perf'), $iterations);
    }
    echo "## Per-request I/O stubbed out of the kernel probe (median)\n\n";
    $line('call', 'time');
    $line('---', '---:');
    foreach ($rows as $label => $v) {
        $line($label, $ms($v));
    }
    echo "\n";
}

if (in_array('ops', $only, true)) {
    $player = (int) ($opts['player'] ?? 0);
    $park = (int) ($opts['park'] ?? 0);
    $kingdom = (int) ($opts['kingdom'] ?? 0);
    $event = (int) ($opts['event'] ?? 0);
    $date = (string) ($opts['date'] ?? '');
    $search = (string) ($opts['search'] ?? 'smith');
    $ops = [
        'listParkAttendance (Report/AttendanceForDate)' => ['GET', "/v2/parks/$park/attendance", ['date' => $date], true],
        'listEventOccurrences (Event/GetEventDetails)' => ['GET', "/v2/events/$event/occurrences", [], false],
        'listPlayerAwards (Player/AwardsForPlayer)' => ['GET', "/v2/players/$player/awards", [], true],
        'listPlayerAttendance (Player/AttendanceForPlayer)' => ['GET', "/v2/players/$player/attendance", [], true],
        'listKingdomParks (Kingdom/GetParks)' => ['GET', "/v2/kingdoms/$kingdom/parks", [], false],
        'getPlayer (Player/GetPlayer)' => ['GET', "/v2/players/$player", [], true],
        'listEvents (SearchService/Event)' => ['GET', '/v2/events', ['kingdom_id' => (string) $kingdom], false],
        'listParkDays (Park/GetParkDays)' => ['GET', "/v2/parks/$park/days", [], false],
        'listPlayers (SearchService/Player)' => ['GET', '/v2/players', ['q' => $search], true],
        'listPlayerClasses (Player/GetPlayerClasses)' => ['GET', "/v2/players/$player/classes", [], true],
    ];
    echo "## Ten most-called operations (result cache empty on every call; ids: player $player, park $park, kingdom $kingdom, event $event, date $date)\n\n";
    $line('operation', 'status', 'items', 'median', 'p95', 'handler median', 'kernel median', 'costliest layers (median)');
    $line('---', '---:', '---:', '---:', '---:', '---:', '---:', '---');
    foreach ($ops as $label => [$method, $path, $query, $key]) {
        $perf->request($method, $path, $query, $key);
        $samples = [];
        $handler = [];
        $layers = [];
        $status = 0;
        $items = '';
        for ($i = 0; $i < $iterations; $i++) {
            [$total, $resp] = $perf->request($method, $path, $query, $key);
            $samples[] = $total;
            $handler[] = $perf->handlerMs;
            foreach ($perf->exclusiveLayerMs() as $name => $v) {
                $layers[$name][] = $v;
            }
            $status = $resp->status;
            $body = json_decode((string) $resp->body, true);
            $items = is_array($body['data'] ?? null) && array_is_list($body['data']) ? (string) count($body['data']) : '1';
        }
        $kernel = array_map(static fn (float $a, float $b): float => $a - $b, $samples, $handler);
        $layerMedians = array_map(static fn (array $v): float => \OrkApiPerf\ApiPerf::median($v), $layers);
        arsort($layerMedians);
        $top = [];
        foreach (array_slice($layerMedians, 0, 2, true) as $name => $v) {
            $top[] = $name . ' ' . number_format($v, 2);
        }
        $line($label, (string) $status, $status < 300 ? $items : (string) (json_decode((string) $resp->body, true)['code'] ?? ''),
            $ms(\OrkApiPerf\ApiPerf::median($samples)), $ms(\OrkApiPerf\ApiPerf::percentile($samples, 95)), $ms(\OrkApiPerf\ApiPerf::median($handler)), $ms(\OrkApiPerf\ApiPerf::median($kernel)), implode(', ', $top));
    }
    echo "\n";
}
