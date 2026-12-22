<?php

/**
 * Runs one Controller_DuesPaymentAjax request for DuesPaymentAjaxTest, in its own process because the
 * controller ends with exit. The controller and both models are the real ones; the framework base classes
 * are stubs and the library is a recorder, so no database is touched.
 *
 * stdin: {action, route, http, post, get, session, returns: {LibraryMethod: response}}
 * stdout: what the controller echoed. stderr: the library calls, as JSON.
 */

$in = json_decode((string)stream_get_contents(STDIN), true);
$root = dirname(__DIR__, 2) . '/orkui/';
$GLOBALS['calls'] = array();

class APIModel
{
    public function __construct(private string $source)
    {
    }

    public function __call($method, $args)
    {
        $GLOBALS['calls'][] = array($this->source, $method, $args);
        return $GLOBALS['in']['returns'][$method] ?? array('Status' => 0, 'Error' => 'Success', 'Detail' => null);
    }
}

#[AllowDynamicProperties]
class Model
{
    public function __construct()
    {
    }
}

#[AllowDynamicProperties]
class Controller
{
    public function load_model($name)
    {
        require_once $GLOBALS['root'] . "model/model.$name.php";
        $class = 'Model_' . $name;
        $this->$name = new $class();
    }
}

function valid_id($id)
{
    return is_numeric($id) && $id > 0;
}

register_shutdown_function(static function () {
    fwrite(STDERR, json_encode($GLOBALS['calls']));
});

$_SERVER['REQUEST_METHOD'] = $in['http'];
$_POST = $in['post'];
$_GET = $in['get'];

require $root . 'controller/controller.DuesPaymentAjax.php';
$controller = new Controller_DuesPaymentAjax();
$controller->session = (object)$in['session'];
$controller->{$in['action']}($in['route']);
