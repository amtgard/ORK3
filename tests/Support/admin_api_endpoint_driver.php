<?php

declare(strict_types=1);

/**
 * Runs one key-page request (AdminApi/keysajax, ApiKeyOwner/ajax: any route) through the real controller constructor and the router's own
 * dispatch rule (orkui/index.php: segments past the second collapse into one argument),
 * against the test database. A child process, because the ajax actions end in exit().
 *
 * argv[1] is JSON: {route, method, uid, csrf_session, csrf_header, post, get}.
 * uid 0 is logged out. csrf_session seeds the session's key-page token; csrf_header is
 * sent as X-CSRF-Token (omit for none). The JSON the controller echoes is printed.
 */

$in = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

require __DIR__ . '/../bootstrap.php';

if (!defined('UIR')) {
    define('UIR', HTTP_UI_REMOTE . 'index.php?Route=');
}

$_SERVER['REQUEST_METHOD'] = $in['method'];
if (isset($in['csrf_header'])) {
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $in['csrf_header'];
}
$_POST = $in['post'] ?? [];
$_GET = $in['get'] ?? [];
$_REQUEST = $_POST + $_GET + ['Route' => $in['route']];

$DONOTWEBSERVICE = true;
$Settings = new Settings();
$Session = new Session();
$Request = new Request();
$Session->user_id = (int) $in['uid'] > 0 ? (int) $in['uid'] : null;
if (!empty($in['csrf_session'])) {
    $Session->key_page_csrf = $in['csrf_session'];
}

$route = explode('/', $in['route']);
require_once DIR_CONTROLLER . 'controller.' . $route[0] . '.php';
$class = 'Controller_' . $route[0];
$call = $route[1];
$action = count($route) > 3 ? implode('/', array_slice($route, 2)) : ($route[2] ?? null);
$C = new $class($call, $action);
$C->$call($action);
