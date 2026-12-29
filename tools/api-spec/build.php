<?php

declare(strict_types=1);

// The compiled spec outgrew the 128M CLI default (json_encode of the full document); the build is a dev tool.
ini_set('memory_limit', '1G');

/**
 * Builds the v2 API spec and compiled tables from the OpenAPI attributes in
 * orkservice/Api/src/V2 (the spec is the router: no attribute, no route).
 *
 *   php tools/api-spec/build.php              write the four outputs
 *   php tools/api-spec/build.php --out=DIR    write them under DIR instead of orkservice/Api
 *   php tools/api-spec/build.php --check      lint, rebuild into a temp dir and fail when any output differs
 *                                             from the file on disk (under --out, default orkservice/Api)
 *   php tools/api-spec/build.php --src=PATH   scan PATH (repeatable) instead of orkservice/Api/src/V2; for tests
 *   php tools/api-spec/build.php --nav=DIR    read the navigation manifest from DIR instead of tools/api-spec/nav; for tests
 *
 * Both modes run the ORK lint rules (standard section 3) before anything is written, so a route with
 * incomplete documentation never compiles. The generated files are untouched when lint fails.
 *
 * Tags, their order and the explorer's sections come from the navigation manifest (tools/api-spec/nav, DOC-IA);
 * its gates (NAV-01 to NAV-04) run with the lint rules.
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

require_once __DIR__ . '/src/ToolResolver.php';

$autoload = null;
foreach (\Ork\ApiSpec\ToolResolver::roots($root) as $candidate) {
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
foreach (['BuildError', 'Scanner', 'SchemaCompiler', 'RouteCompiler', 'NavManifest', 'SpecWriter', 'Linter'] as $class) {
    require_once __DIR__ . '/src/' . $class . '.php';
}

$outDir = $root . '/orkservice/Api';
$navDir = __DIR__ . '/nav';
$check = false;
$sources = [];
foreach (array_slice($argv, 1) as $arg) {
    if (strncmp($arg, '--out=', 6) === 0) {
        $outDir = rtrim(substr($arg, 6), '/');
    } elseif (strncmp($arg, '--src=', 6) === 0) {
        $path = substr($arg, 6);
        $sources[] = $path !== '' && $path[0] === '/' ? $path : $root . '/' . $path;
    } elseif (strncmp($arg, '--nav=', 6) === 0) {
        $path = rtrim(substr($arg, 6), '/');
        $navDir = $path !== '' && $path[0] === '/' ? $path : $root . '/' . $path;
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
$buildAndLint = static function () use ($root, $sources, $navDir): array {
    $scanned = $sources === [] ? [$root . '/orkservice/Api/src/V2'] : $sources;
    $nav = \Ork\ApiSpec\NavManifest::load($navDir);
    $scan = (new \Ork\ApiSpec\Scanner($scanned))->scan();
    $sourceViolations = \Ork\ApiSpec\Linter::sourceTags(\Ork\ApiSpec\SpecWriter::toArray($scan['spec']));
    $outputs = (new \Ork\ApiSpec\SpecWriter())->outputs($scan['spec'], $scan['handlers'], $nav);
    $doc = json_decode($outputs[\Ork\ApiSpec\SpecWriter::SPEC_FILE], true, 512, JSON_THROW_ON_ERROR);
    // DOC-01 checks the real resource classes only when this build scans them: a --src build of fixtures must not
    // report the real resources' public methods as undocumented (their attributes were not scanned).
    $resourcesDir = $root . '/orkservice/Api/src/V2/Resources';
    $doc01 = null;
    foreach ($scanned as $source) {
        if (str_starts_with($resourcesDir . '/', rtrim($source, '/') . '/')) {
            $doc01 = $resourcesDir;
        }
    }
    $violations = array_merge($sourceViolations, $nav->violations($doc), \Ork\ApiSpec\Linter::lint($doc, $scan['handlers'], $doc01));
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
    exit(ork_api_spec_check($outputs, $again, $outDir, $root));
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

/**
 * `--check`: writes the fresh build to a temp dir, compares it with $outDir, then runs redocly on it.
 * Returns the exit status (0 clean, 1 drift or redocly failure, 2 tool error); the temp dir is always removed.
 *
 * @param array<string, string> $outputs
 * @param array<string, string> $again a second build of the same sources
 */
function ork_api_spec_check(array $outputs, array $again, string $outDir, string $root): int
{
    $tmp = sys_get_temp_dir() . '/api-spec-check-' . bin2hex(random_bytes(6));
    $problems = [];
    $status = 0;
    try {
        foreach ($outputs as $relative => $bytes) {
            $path = $tmp . '/' . $relative;
            if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
                fwrite(STDERR, "api-spec: cannot create " . dirname($path) . "\n");
                return 2;
            }
            if (file_put_contents($path, $bytes) === false) {
                fwrite(STDERR, "api-spec: cannot write $path\n");
                return 2;
            }
        }
        if (array_keys($again) !== array_keys($outputs)) {
            $problems[] = 'two builds of the same sources produced different file sets (the build is not deterministic)';
        }
        foreach (array_keys($outputs) as $relative) {
            $fresh = (string) file_get_contents($tmp . '/' . $relative);
            if (($again[$relative] ?? null) !== $fresh) {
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
        if ($problems !== []) {
            fwrite(STDERR, "api-spec: generated files are out of date:\n  - " . implode("\n  - ", $problems) . "\n");
            fwrite(STDERR, "Run `php tools/api-spec/build.php` and commit the result.\n");
            $status = 1;
        }
        $redocly = \Ork\ApiSpec\ToolResolver::redocly(\Ork\ApiSpec\ToolResolver::roots($root));
        if ($redocly === null) {
            fwrite(STDOUT, "api-spec: notice: redocly not found (looked in ORK_API_TOOLS_ROOT, this checkout and the main checkout); skipping `redocly lint`. Run `npm ci` to enable it.\n");
        } else {
            $config = is_file($root . '/redocly.yaml') ? ['--config', $root . '/redocly.yaml'] : [];
            $cmd = array_merge([$redocly, 'lint', $tmp . '/' . \Ork\ApiSpec\SpecWriter::SPEC_FILE], $config);
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            if (!is_resource($proc)) {
                fwrite(STDERR, "api-spec: cannot start $redocly\n");
                return 2;
            }
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            if (proc_close($proc) !== 0) {
                fwrite(STDERR, "api-spec: redocly lint failed ($redocly):\n" . $out . $err);
                $status = 1;
            } else {
                fwrite(STDOUT, "api-spec: redocly lint passed ($redocly)\n");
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
    if ($status === 0) {
        fwrite(STDOUT, sprintf("api-spec: check passed (lint clean, %d files match a fresh build)\n", count($outputs)));
    }
    return $status;
}
