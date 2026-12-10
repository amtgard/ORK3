<?php

declare(strict_types=1);

/**
 * Generates orkservice/Json/v1-methods.frozen.php (API v2 Phase 5, V-06):
 * for each class whitelisted in orkservice/Json/index.php, every public method
 * that passes the v1 bridge's current name rule, lower-cased "class/method".
 * See system/lib/system/class.V1FrozenMethods.php.
 *
 * The list is generated ONCE. Afterwards the file is pinned (its hash is in
 * BridgeIsolationTest), so new public methods never become v1 endpoints.
 *
 *   ENVIRONMENT=TEST php tools/api-spec/freeze-v1.php            write the file if it does not exist yet
 *   ENVIRONMENT=TEST php tools/api-spec/freeze-v1.php --dry-run  print what would be generated today and
 *                                                                a diff against the committed file (V-12)
 *   ENVIRONMENT=TEST php tools/api-spec/freeze-v1.php --force    overwrite an existing file (needs the
 *                                                                hash in BridgeIsolationTest updated)
 *
 * Loads startup.php (the real runtime, so reflection sees exactly the classes
 * the bridge instantiates). ENVIRONMENT defaults to TEST.
 *
 * Exit codes: 0 written / dry run identical, 1 refused or dry run differs, 2 tool error.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$root = dirname(__DIR__, 2);
$args = array_slice($argv, 1);
$dry = in_array('--dry-run', $args, true);
$force = in_array('--force', $args, true);

if (getenv('ENVIRONMENT') === false || getenv('ENVIRONMENT') === '') {
    putenv('ENVIRONMENT=TEST');
}
$_SERVER['HTTP_HOST'] ??= 'localhost';
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
// Legacy startup emits dynamic-property deprecations (as tests/bootstrap.php notes).
set_error_handler(static fn (int $errno): bool => $errno === E_DEPRECATED || $errno === E_USER_DEPRECATED, E_ALL);

// Host PHP may lack the memcached extension; startup constructs the cache.
if (!class_exists('Memcached', false)) {
    eval('class Memcached { function addServer($h, $p) { return true; } function get($k) { return false; }'
        . ' function set($k, $v, $e = 0) { return true; } function delete($k) { return true; } }');
}

require_once $root . '/startup.php';

try {
    $whitelist = V1FrozenMethods::parseWhitelist((string)file_get_contents($root . '/orkservice/Json/index.php'));
    $content = V1FrozenMethods::render(V1FrozenMethods::compute($whitelist));
} catch (Throwable $e) {
    fwrite(STDERR, 'freeze-v1: ' . $e->getMessage() . "\n");
    exit(2);
}

$target = $root . '/orkservice/Json/v1-methods.frozen.php';

if ($dry) {
    $current = is_file($target) ? (string)file_get_contents($target) : '';
    $now = array_diff(explode("\n", $content), explode("\n", $current));
    $was = array_diff(explode("\n", $current), explode("\n", $content));
    foreach ($was as $line) {
        echo "- $line\n";
    }
    foreach ($now as $line) {
        echo "+ $line\n";
    }
    if ($current === $content) {
        echo "freeze-v1: the committed list equals today's callable set\n";
        exit(0);
    }
    echo "freeze-v1: the committed list differs from today's callable set (lines above)\n";
    exit(1);
}

if (is_file($target) && !$force) {
    fwrite(STDERR, "freeze-v1: $target exists; the list is generated once. Use --dry-run to compare, --force to overwrite.\n");
    exit(1);
}

file_put_contents($target, $content);
echo 'freeze-v1: wrote ' . $target . ' (' . count(V1FrozenMethods::compute($whitelist)['methods']) . " methods)\n";
exit(0);
