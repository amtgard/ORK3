<?php

declare(strict_types=1);

/**
 * Runs one CourtAjax action against the test database and prints its JSON
 * reply. A child process, because CourtAjax's jsonOut() exits.
 *
 * argv[1] is JSON: {uid, post, action?, server?, itemsUnreadable?}. The action
 * is update_award unless named; server overrides $_SERVER keys of a same-site
 * POST; itemsUnreadable makes every read of court_regalia_item throw.
 */

$in = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

require __DIR__ . '/../bootstrap.php';

if (!defined('UIR')) {
    define('UIR', HTTP_UI_REMOTE . 'index.php?Route=');
}

$_SERVER = ($in['server'] ?? []) + ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost'] + $_SERVER;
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

if ($in['itemsUnreadable'] ?? false) {
    ini_set('error_log', '/dev/null');
    $DB = new class ($DB) {
        public function __construct(private readonly object $real)
        {
        }

        public function DataSet(string $sql): mixed
        {
            if (str_contains($sql, 'court_regalia_item')) {
                throw new RuntimeException('read failed');
            }

            return $this->real->DataSet($sql);
        }

        public function __call(string $name, array $args): mixed
        {
            return $this->real->$name(...$args);
        }

        public function __get(string $name): mixed
        {
            return $this->real->$name;
        }

        public function __set(string $name, mixed $value): void
        {
            $this->real->$name = $value;
        }
    };
}

require_once DIR_CONTROLLER . 'controller.CourtAjax.php';

$action = $in['action'] ?? 'update_award';
$controller = new Controller_CourtAjax($action);
$controller->$action();
