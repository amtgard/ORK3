<?php

declare(strict_types=1);

/**
 * Real-constructor driver for the battle game controllers: one request in one child process, dispatched the way
 * orkui/index.php dispatches it (controller file, `new $class($call, $action)`, `$C->$call($action)`, then `$C->view()` for a page).
 * Nothing is built with newInstanceWithoutConstructor() here, which is the point: a constructor or wiring bug (a model that is never
 * loaded, a property that is never set) is a fatal on a real server, and a unit test that skips the constructor cannot see it.
 *
 * argv[1] (or, when absent, stdin) is JSON: {route:'BattleGameX/card/12', uid, csrf, header, post, get, session}. uid 0 is signed out; `csrf` is stored in the
 * session; `header` is sent as X-CSRF-Token. After the request (also after exit(), a fatal error or an uncaught throwable) one line
 * `@@BGLSMOKE@@<json>` is printed: http (status code), headers, body, body_len, warnings (every non-deprecation PHP diagnostic raised
 * after boot, with file and line), fatal (error_get_last when it was fatal), exception (class and message), exited (true when the request
 * ended through exit()), template (the controller's template after the action).
 */

$in = json_decode((string) ($argv[1] ?? stream_get_contents(STDIN)), true, 512, JSON_THROW_ON_ERROR);

require __DIR__ . '/../bootstrap.php';

if (!defined('UIR')) {
    define('UIR', HTTP_UI_REMOTE . 'index.php?Route=');
}

$_POST = $in['post'] ?? [];
$_GET = $in['get'] ?? [];
$_REQUEST = $_POST + $_GET;
$_SERVER['REQUEST_METHOD'] = $_POST ? 'POST' : 'GET';
if (isset($in['header'])) {
    $_SERVER['HTTP_X_CSRF_TOKEN'] = (string) $in['header'];
}

$DONOTWEBSERVICE = true;
$Settings = new Settings();
$Session = new Session();
$Request = new Request();
if ((int) ($in['uid'] ?? 0) > 0) {
    $Session->user_id = (int) $in['uid'];
}
if (!empty($in['csrf'])) {
    $Session->battlegame_csrf = (string) $in['csrf'];
}
foreach (($in['session'] ?? []) as $k => $v) {
    $Session->$k = $v;
}

$bglSmoke = ['warnings' => [], 'exception' => null, 'done' => false, 'template' => null];

set_error_handler(static function (int $errno, string $errstr, string $errfile = '', int $errline = 0) use (&$bglSmoke): bool {
    if ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED || !(error_reporting() & $errno)) {
        return true;
    }
    $where = [];
    foreach (array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 1, 12) as $f) {
        if (isset($f['file']) && preg_match('/battlegame|BattleGame|Bgl|bgl_/i', $f['file'])) {
            $where[] = basename($f['file']) . ':' . ($f['line'] ?? 0);
            break;
        }
    }
    $bglSmoke['warnings'][] = ['errno' => $errno, 'message' => $errstr, 'file' => $errfile, 'line' => $errline, 'bgl' => $where[0] ?? null];
    return true;
});

set_exception_handler(static function (Throwable $e) use (&$bglSmoke): void {
    $bglSmoke['exception'] = ['class' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()];
});

ob_start();

register_shutdown_function(static function () use (&$bglSmoke): void {
    $last = error_get_last();
    $fatal = null;
    if ($last !== null && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        $fatal = $last;
    }
    while (ob_get_level() > 1) {
        ob_end_flush();
    }
    $body = (string) ob_get_clean();
    $out = [
        'http' => http_response_code() ?: 200,
        'headers' => headers_list(),
        'body' => strlen($body) > 400000 ? substr($body, 0, 400000) : $body,
        'body_len' => strlen($body),
        'warnings' => $bglSmoke['warnings'],
        'fatal' => $fatal,
        'exception' => $bglSmoke['exception'],
        'exited' => !$bglSmoke['done'],
        'template' => $bglSmoke['template'],
    ];
    echo "\n@@BGLSMOKE@@" . json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
});

// ---- the dispatch of orkui/index.php ----
$route = explode('/', (string) $in['route']);
$file = DIR_CONTROLLER . 'controller.' . trim($route[0]) . '.php';
if (!file_exists($file)) {
    $bglSmoke['exception'] = ['class' => 'RuntimeException', 'message' => 'no such controller file ' . $route[0], 'file' => '', 'line' => 0];
    exit;
}
include_once $file;
$class = 'Controller_' . trim($route[0]);
$call = trim($route[1] ?? '');
if (count($route) === 1) {
    $C = new $class('index');
    $C->index();
} elseif (count($route) === 2) {
    $C = new $class($call);
    $C->$call();
} else {
    $action = implode('/', array_slice($route, 2));
    $C = new $class($call, $action);
    $C->$call($action);
}
$bglSmoke['template'] = $C->template ?? null;
if (!empty($in['view'])) {
    echo $C->view();
}
$bglSmoke['done'] = true;
