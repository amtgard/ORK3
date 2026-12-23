<?php

declare(strict_types=1);

/**
 * Runs CourtAjax::update_award against the test database and prints its JSON
 * reply. A child process, because CourtAjax's jsonOut() exits.
 *
 * argv[1] is JSON: {uid, post}.
 */

$in = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

require __DIR__ . '/../bootstrap.php';

if (!defined('UIR')) {
    define('UIR', HTTP_UI_REMOTE . 'index.php?Route=');
}

$_POST = $in['post'] ?? [];
$_GET = [];
$_REQUEST = $_POST;

$DONOTWEBSERVICE = true;
$Settings = new Settings();
$Session = new Session();
$Request = new Request();
if ((int) $in['uid'] > 0) {
    $Session->user_id = (int) $in['uid'];
}

require_once DIR_CONTROLLER . 'controller.CourtAjax.php';

$controller = new Controller_CourtAjax('update_award');
$controller->update_award();
