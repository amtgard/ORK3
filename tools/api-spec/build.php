<?php

declare(strict_types=1);

/**
 * Builds the v2 API spec and compiled tables from the OpenAPI attributes in
 * orkservice/Api/src/V2 (the spec is the router: no attribute, no route).
 *
 *   php tools/api-spec/build.php              write the four outputs
 *   php tools/api-spec/build.php --out=DIR    write them under DIR instead of orkservice/Api
 *
 * Never loads startup.php (no database). Composer's autoloader (swagger-php is
 * a dev dependency) is found under ORK_API_TOOLS_ROOT first, then this
 * checkout, then the main checkout (plan rule 9).
 *
 * Exit codes: 0 built, 1 build error (message names the problem), 2 tool error.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$root = dirname(__DIR__, 2);

/** @return list<string> candidate checkouts, in resolution order */
function ork_api_spec_tool_roots(string $root): array
{
    $roots = [];
    $env = getenv('ORK_API_TOOLS_ROOT');
    if (is_string($env) && $env !== '') {
        $roots[] = rtrim($env, '/');
    }
    $roots[] = $root;
    $common = trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --path-format=absolute --git-common-dir 2>/dev/null'));
    if ($common !== '') {
        $roots[] = dirname($common);
    }
    return array_values(array_unique($roots));
}

$autoload = null;
foreach (ork_api_spec_tool_roots($root) as $candidate) {
    if (is_file($candidate . '/vendor/autoload.php') && is_dir($candidate . '/vendor/zircote/swagger-php')) {
        $autoload = $candidate . '/vendor/autoload.php';
        break;
    }
}
if ($autoload === null) {
    fwrite(STDERR, "build.php: swagger-php not found (looked in ORK_API_TOOLS_ROOT, this checkout and the main checkout).\n"
        . "Run `composer install --ignore-platform-req=ext-redis`, or set ORK_API_TOOLS_ROOT to a checkout that has it.\n");
    exit(2);
}

require $autoload;
require_once $root . '/orkservice/Api/autoload.php';
foreach (['BuildError', 'Scanner', 'SchemaCompiler', 'RouteCompiler', 'SpecWriter'] as $class) {
    require_once __DIR__ . '/src/' . $class . '.php';
}

$outDir = $root . '/orkservice/Api';
foreach (array_slice($argv, 1) as $arg) {
    if (strncmp($arg, '--out=', 6) === 0) {
        $outDir = rtrim(substr($arg, 6), '/');
    } else {
        fwrite(STDERR, "build.php: unknown argument $arg\n");
        exit(2);
    }
}

$swagger = class_exists(\Composer\InstalledVersions::class)
    ? (string) \Composer\InstalledVersions::getPrettyVersion('zircote/swagger-php')
    : 'unknown';
fwrite(STDOUT, sprintf("api-spec: PHP %s, swagger-php %s, autoloader %s\n", PHP_VERSION, $swagger, $autoload));

try {
    $outputs = \Ork\ApiSpec\SpecWriter::build([$root . '/orkservice/Api/src/V2']);
} catch (\Ork\ApiSpec\BuildError $e) {
    fwrite(STDERR, "api-spec: build failed: " . $e->getMessage() . "\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, 'api-spec: tool error: ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(2);
}

foreach ($outputs as $relative => $bytes) {
    $path = $outDir . '/' . $relative;
    if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
        fwrite(STDERR, "api-spec: cannot create " . dirname($path) . "\n");
        exit(2);
    }
    $old = is_file($path) ? file_get_contents($path) : null;
    if ($old === $bytes) {
        fwrite(STDOUT, "  unchanged $relative\n");
        continue;
    }
    if (file_put_contents($path, $bytes) === false) {
        fwrite(STDERR, "api-spec: cannot write $path\n");
        exit(2);
    }
    fwrite(STDOUT, "  wrote     $relative\n");
}
exit(0);
