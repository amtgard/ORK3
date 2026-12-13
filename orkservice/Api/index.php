<?php

/**
 * v2 API front controller (F-20; replaces F-01's stub).
 *
 * OPTIONS is answered by Cors::preflight() after loading autoload.php only (never startup.php, the database
 * or Ork3). Every other request loads bootstrap.php, builds the Request from the globals, runs the kernel
 * and emits the Response through Emitter. This file owns the error and exception handlers (bootstrap.php
 * installs none) and never lets PHP's own output or a fatal reach the client as anything but a problem body.
 */

declare(strict_types=1);

$ork_api_problem = static function (string $requestId = ''): void {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/problem+json');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        if ($requestId !== '') {
            header('X-Request-Id: ' . preg_replace('/[^0-9A-Za-z]/', '', $requestId));
        }
    }
    echo json_encode([
        'type' => 'https://ork.amtgard.com/api/v2/problems/internal_error',
        'title' => 'Internal Server Error',
        'status' => 500,
        'code' => 'internal_error',
        'request_id' => preg_replace('/[^0-9A-Za-z]/', '', $requestId),
    ], JSON_UNESCAPED_SLASHES);
};

$ork_api_request_id = '';

// Warnings and notices from the legacy domain code are logged, never thrown or printed: a stray warning must
// not turn a good answer into a 500 or corrupt the JSON. Exceptions and TypeErrors still reach the kernel.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    if (($severity & (E_USER_ERROR | E_RECOVERABLE_ERROR)) !== 0) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
    if (($severity & (E_DEPRECATED | E_USER_DEPRECATED)) === 0) {
        error_log(sprintf('api v2 php error %d: %s in %s:%d', $severity, $message, $file, $line));
    }
    return true;
});

set_exception_handler(static function (Throwable $e) use ($ork_api_problem, &$ork_api_request_id): void {
    error_log('api v2: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $ork_api_problem($ork_api_request_id);
});

register_shutdown_function(static function () use ($ork_api_problem, &$ork_api_request_id): void {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) && !headers_sent()) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $ork_api_problem($ork_api_request_id);
    }
});

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'OPTIONS') {
    require_once __DIR__ . '/autoload.php';
    \Ork\Api\Kernel\Middleware\Cors::preflight();
    exit;
}

ob_start();
require_once __DIR__ . '/bootstrap.php';

$request = \Ork\Api\Kernel\Request::fromGlobals();
$ork_api_request_id = $request->requestId;
$response = \Ork\Api\Kernel\KernelFactory::create()->handle($request);

$stray = '';
while (ob_get_level() > 0) {
    $stray .= (string) ob_get_clean();
}
if ($stray !== '') {
    error_log('api v2: discarded ' . strlen($stray) . ' bytes of stray output, request_id=' . $request->requestId);
}
(new \Ork\Api\Kernel\Emitter())->emit($response);
