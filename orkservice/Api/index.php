<?php

/**
 * v2 API front controller (F-01 stub; F-20 replaces it).
 *
 * Answers OPTIONS with an empty 204 and every other request with a fixed JSON
 * 404 problem. It loads nothing, builds no Request and runs no kernel.
 */

declare(strict_types=1);

$ork_api_problem = static function (int $status, string $code, string $title): void {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/problem+json');
        header('Cache-Control: no-store');
    }
    echo json_encode([
        'type' => 'about:blank',
        'title' => $title,
        'status' => $status,
        'code' => $code,
    ], JSON_UNESCAPED_SLASHES);
};

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(static function (Throwable $e) use ($ork_api_problem): void {
    error_log('api v2: ' . get_class($e) . ': ' . $e->getMessage());
    if (!headers_sent()) {
        header_remove('Content-Length');
    }
    $ork_api_problem(500, 'internal_error', 'Internal error');
});

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$ork_api_problem(404, 'not_found', 'Not found');
