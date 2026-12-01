<?php

/**
 * Autoloader for the v2 API (namespace Ork\Api\ => orkservice/Api/src/).
 *
 * Does no I/O beyond loading class files and the dev-defaults constants file.
 * It never loads startup.php, so the DB-free unit suite and the spec build can
 * use it on their own.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/system/lib/ork3/api_dev_defaults.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ork\\Api\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
