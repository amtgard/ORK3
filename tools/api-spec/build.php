<?php

declare(strict_types=1);

/**
 * Builds the v2 API spec and compiled tables from the OpenAPI attributes in
 * orkservice/Api/src/V2 (the spec is the router: no attribute, no route).
 *
 *   php tools/api-spec/build.php              write the four outputs
 *   php tools/api-spec/build.php --out=DIR    write them under DIR instead of orkservice/Api
 *   php tools/api-spec/build.php --check      lint, rebuild into a temp dir and fail when any output differs
 *                                             from the file on disk (under --out, default orkservice/Api)
 *   php tools/api-spec/build.php --src=PATH   scan PATH (repeatable) instead of orkservice/Api/src/V2; for tests
 *
 * Both modes run the ORK lint rules (standard section 3) before anything is written, so a route with
 * incomplete documentation never compiles. The generated files are untouched when lint fails.
 *
 * Never loads startup.php (no database). Composer's autoloader (swagger-php is
 * a dev dependency) is found under ORK_API_TOOLS_ROOT first, then this
 * checkout, then the main checkout (plan rule 9).
 *
 * Exit codes: 0 built or clean, 1 build/lint error or drift (message names the problem), 2 tool error.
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
foreach (['BuildError', 'Scanner', 'SchemaCompiler', 'RouteCompiler', 'SpecWriter', 'Linter'] as $class) {
    require_once __DIR__ . '/src/' . $class . '.php';
}

$outDir = $root . '/orkservice/Api';
$check = false;
$sources = [];
foreach (array_slice($argv, 1) as $arg) {
    if (strncmp($arg, '--out=', 6) === 0) {
        $outDir = rtrim(substr($arg, 6), '/');
    } elseif (strncmp($arg, '--src=', 6) === 0) {
        $path = substr($arg, 6);
        $sources[] = $path !== '' && $path[0] === '/' ? $path : $root . '/' . $path;
    } elseif ($arg === '--check') {
        $check = true;
    } else {
        fwrite(STDERR, "build.php: unknown argument $arg\n");
        exit(2);
    }
}

$swagger = class_exists(\Composer\InstalledVersions::class)
    ? (string) \Composer\InstalledVersions::getPrettyVersion('zircote/swagger-php')
    : 'unknown';
fwrite(STDOUT, sprintf("api-spec: PHP %s, swagger-php %s, autoloader %s\n", PHP_VERSION, $swagger, $autoload));

/**
 * Scans, composes and lints. Returns [outputs, violations]; throws BuildError for a build failure.
 *
 * @return array{0: array<string, string>, 1: list<array{rule: string, where: string, message: string}>}
 */
$buildAndLint = static function () use ($root, $sources): array {
    $scan = (new \Ork\ApiSpec\Scanner($sources === [] ? [$root . '/orkservice/Api/src/V2'] : $sources))->scan();
    $outputs = (new \Ork\ApiSpec\SpecWriter())->outputs($scan['spec'], $scan['handlers']);
    $doc = json_decode($outputs[\Ork\ApiSpec\SpecWriter::SPEC_FILE], true, 512, JSON_THROW_ON_ERROR);
    $violations = \Ork\ApiSpec\Linter::lint($doc, $scan['handlers'], $root . '/orkservice/Api/src/V2/Resources');
    return [$outputs, $violations];
};

try {
    [$outputs, $violations] = $buildAndLint();
    if ($check) {
        [$again] = $buildAndLint(); // second pass: the build must be deterministic
    }
} catch (\Ork\ApiSpec\BuildError $e) {
    fwrite(STDERR, "api-spec: build failed: " . $e->getMessage() . "\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, 'api-spec: tool error: ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(2);
}

if ($violations !== []) {
    fwrite(STDERR, \Ork\ApiSpec\Linter::format($violations));
    fwrite(STDERR, sprintf("api-spec: lint failed, %d violation(s); nothing was written\n", count($violations)));
    exit(1);
}

if ($check) {
    $tmp = sys_get_temp_dir() . '/api-spec-check-' . bin2hex(random_bytes(6));
    $problems = [];
    try {
        foreach ($outputs as $relative => $bytes) {
            $path = $tmp . '/' . $relative;
            if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
                fwrite(STDERR, "api-spec: cannot create " . dirname($path) . "\n");
                exit(2);
            }
            if (file_put_contents($path, $bytes) === false) {
                fwrite(STDERR, "api-spec: cannot write $path\n");
                exit(2);
            }
        }
        foreach (array_keys($outputs) as $relative) {
            $fresh = (string) file_get_contents($tmp . '/' . $relative);
            if ($again[$relative] !== $fresh) {
                $problems[] = "$relative: two builds of the same sources differ (the build is not deterministic)";
            }
            $disk = $outDir . '/' . $relative;
            if (!is_file($disk)) {
                $problems[] = "$relative: missing on disk ($disk); run `php tools/api-spec/build.php`";
                continue;
            }
            $old = (string) file_get_contents($disk);
            if ($old !== $fresh) {
                $problems[] = $relative . ': ' . ork_api_spec_diff_summary($old, $fresh);
            }
        }
    } finally {
        foreach (array_keys($outputs) as $relative) {
            @unlink($tmp . '/' . $relative);
        }
        foreach (['spec', 'generated'] as $d) {
            @rmdir($tmp . '/' . $d);
        }
        @rmdir($tmp);
    }
    if ($problems !== []) {
        fwrite(STDERR, "api-spec: generated files are out of date:\n  - " . implode("\n  - ", $problems) . "\n");
        fwrite(STDERR, "Run `php tools/api-spec/build.php` and commit the result.\n");
        exit(1);
    }
    fwrite(STDOUT, sprintf("api-spec: check passed (lint clean, %d files match a fresh build)\n", count($outputs)));
    exit(0);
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

/** One line naming the first difference between two versions of a file. */
function ork_api_spec_diff_summary(string $old, string $new): string
{
    $a = explode("\n", $old);
    $b = explode("\n", $new);
    $n = max(count($a), count($b));
    $changed = 0;
    $first = null;
    for ($i = 0; $i < $n; $i++) {
        if (($a[$i] ?? null) !== ($b[$i] ?? null)) {
            $changed++;
            $first ??= $i;
        }
    }
    $clip = static fn (?string $l): string => $l === null ? '(end of file)' : (strlen($l) > 100 ? substr($l, 0, 97) . '...' : trim($l));
    return sprintf(
        'differs from a fresh build (%d lines on disk, %d fresh, %d differing; first at line %d: disk `%s`, fresh `%s`)',
        count($a),
        count($b),
        $changed,
        ($first ?? 0) + 1,
        $clip($a[$first ?? 0] ?? null),
        $clip($b[$first ?? 0] ?? null)
    );
}
