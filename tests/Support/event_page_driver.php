<?php

declare(strict_types=1);

/**
 * Renders one Event page against the test database and prints the HTML, as
 * orkui/index.php does. A child process, because actions may redirect and exit.
 *
 * argv[1] is JSON: {call: 'detail'|'template', path: '{event}/{detail}[/action]', uid, token, post, session}.
 * uid 0 means logged out.
 */

$in = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

require __DIR__ . '/../bootstrap.php';

if (!defined('UIR')) {
    define('UIR', HTTP_UI_REMOTE . 'index.php?Route=');
}

$_POST = $in['post'] ?? [];
$_REQUEST = $_POST + ['Route' => 'Event/' . $in['call'] . '/' . $in['path']];
$_SERVER['REQUEST_METHOD'] = $_POST ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = '/orkui/index.php?Route=' . $_REQUEST['Route'];

chdir(ORK3_ROOT . '/orkui');
$DONOTWEBSERVICE = true;
$Settings = new Settings();
$Session = new Session();
$Request = new Request();
if ((int) $in['uid'] > 0) {
    $Session->user_id = (int) $in['uid'];
    $Session->token = (string) $in['token'];
    $Session->user_name = 'Page Tester';
}
foreach ($in['session'] ?? [] as $key => $value) {
    $Session->$key = $value;
}

require_once DIR_CONTROLLER . 'controller.Event.php';
$controller = new Controller_Event($in['call'], $in['path']);
$controller->{$in['call']}($in['path']);
echo $controller->view();
