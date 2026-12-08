<?php

/**
 * Deploy health check: "PHP runs, the config loads, the database answers".
 *
 * gb curls this on the idle slot (http://127.0.0.1:<port>/healthz.php) before
 * it points nginx there. It exists because a normal page is the wrong probe:
 * pages build absolute URLs from the Host header and cache what they render
 * under a key that leaves the host out, so a loopback request against a
 * freshly started container (empty cache) would cache loopback links for
 * every visitor. This script renders nothing and never touches the cache.
 *
 * Requests that arrived through a proxy get a 404: it is for on-box checks,
 * not a public status page.
 */

if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) || !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    http_response_code(404);
    exit;
}

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

try {
    require_once __DIR__ . '/config/bootstrap.php';

    [$host, $port] = YapoMysql::splitHostPort(DB_HOSTNAME, defined('DB_PORT') ? (int) DB_PORT : 3306);
    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=" . DB_DATABASE,
        DB_USERNAME,
        DB_PASSWORD,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
    );
    $pdo->query('SELECT 1 FROM ' . DB_PREFIX . 'kingdom LIMIT 1')->fetch();
} catch (Throwable $e) {
    // Class name only: connection errors carry the host and user name.
    http_response_code(503);
    echo 'fail: ', get_class($e), "\n";
    exit;
}

echo "ok\n";
