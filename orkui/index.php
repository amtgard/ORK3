<?php

include_once("../startup.php");
define('UIR', HTTP_UI_REMOTE . 'index.php?Route=');

ini_set("error_reporting", E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);

if (isset($_REQUEST['Route']) && $_REQUEST['Route'] === 'Health') {
    require_once DIR_MODEL . 'model.Health.php';
    $ok = (new Model_Health())->ping_db();
    http_response_code($ok ? 200 : 503);
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        header('Content-Type: text/plain');
        echo $ok ? "OK\n" : "DB UNAVAILABLE\n";
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
    http_response_code(200);
    exit;
}

/***********************************************
 * Simple MVC Site
 *
 * Requests are generated in controller/request/action format via GET or POST
 * Additional parameters are labeled as usual
 *
 * 1. The system searches for the controller in .../controller and instantiates the class as $C
 * 2. $C->$request($action, $additional_params) is called on the controller
 * 3. $C->render() is called, with the default template being .../template/<default|selected template set>/<optional kingdom template/<controller>[_request[_action]].tpl
 * 1. view() instantes a View class from .../view as {$controller}_{$view} to which all of the builtin controller $__data is passed prior to output
 * 2. view() wraps the local Controller template (.../template/<default|selected template set>/<optional kingdom template/{controller}.tpl) around the output and hands it back to the Controller
 * 3. view() substitutes the selected language strings .../language/controller.lang, .../language/controller_request.lang, .../language/controller_request_action.lang
 * 4. The output from view() is passed to the framework prettifier for disply
 ***********************************************/
$DONOTWEBSERVICE = true;

$Settings = new Settings();
$Session = new Session();
$Request = new Request();

if (empty($_REQUEST[ 'Route' ])) {
    $_REQUEST[ 'Route' ] = '';
}

// Short public addresses (class.PublicUrl.php): /join on the front door,
// {stub}.{base domain}/... for a kingdom or park. nginx hands any path that is
// not a real file to this script with REQUEST_URI intact.
$_pub       = PublicUrl::config();
$_host      = (string) ($_SERVER['HTTP_HOST'] ?? '');
$_scheme    = CmsMeta::Scheme();
$_label     = PublicUrl::siteLabel($_host, $_pub);
$_onFront   = $_pub['front'] !== '' && HostSplit::normalize($_host) === HostSplit::normalize($_pub['front']);
$_path      = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$_shortPath = strncmp($_path, '/orkui', 6) !== 0;
require_once DIR_MODEL . 'model.CmsSite.php';
$_stubInfo  = [new Model_CmsSite(), 'address_info'];

if ($_shortPath) {
    if ($_path === '/' && $_label === null && !$_onFront) {
        header('Location: ' . HTTP_UI); // the ORK's own root, as before
        exit;
    }
    if ($_path === '/robots.txt' && $_label === null) {
        header('Content-Type: text/plain; charset=UTF-8');
        $_robots = (string) file_get_contents(__DIR__ . '/../robots.txt');
        echo $_onFront
            ? preg_replace('/^Sitemap: .*$/m', 'Sitemap: ' . $_scheme . '://' . $_pub['front'] . '/sitemap.xml', $_robots)
            : $_robots;
        exit;
    }
    $_short = PublicUrl::routeFor($_path, $_label, $_pub, $_stubInfo);
    if ($_short !== null) {
        // One front-door address per page: lowercase, no trailing slash.
        $_tidy = $_path === '/' ? '/' : strtolower(rtrim($_path, '/'));
        if ($_label === null && $_tidy !== $_path) {
            $_query = (string) ($_SERVER['QUERY_STRING'] ?? '');
            header('Location: ' . $_tidy . ($_query !== '' ? '?' . $_query : ''), true, 301);
            exit;
        }
        $_REQUEST['Route'] = $_short;

        // A park reached by the form that is not official moves to the one that
        // is. Only a change of HOST redirects, so this can never loop.
        $_url = $_label !== null ? PublicUrl::urlFor($_short, $_pub, $_scheme, $_stubInfo) : null;
        if ($_url !== null && HostSplit::normalize((string) parse_url($_url, PHP_URL_HOST)) !== HostSplit::normalize($_host)) {
            $_query = $_GET;
            unset($_query['Route'], $_query['_pfx']);
            header('Location: ' . $_url . ($_query ? '?' . http_build_query($_query) : ''), true, 301);
            exit;
        }
    } elseif ($_REQUEST['Route'] === '') {
        http_response_code(404);
        exit('Not found');
    }
} elseif ($_label !== null && $_REQUEST['Route'] === '') {
    $_REQUEST['Route'] = 'Site/view/' . $_label;
}

// A public page asked for by its long address moves to the short one.
if (($_onFront || $_label !== null) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && (!$_shortPath || preg_match('#^/[kp]/#', $_path))
) {
    $_url = PublicUrl::urlFor((string) $_REQUEST['Route'], $_pub, $_scheme, $_stubInfo);
    if ($_url !== null) {
        $_extra = $_GET;
        unset($_extra['Route'], $_extra['_pfx']);
        header('Location: ' . $_url . ($_extra ? '?' . http_build_query($_extra) : ''), true, 301);
        exit;
    }
}

// One app, two hostnames (class.HostSplit.php): the front door on one, the ORK
// on the other. Off unless the config defines both hosts. A GET is redirected
// with 302. Anything else aimed at an ORK page on the front-door host (a login
// form posted there by hand) is sent on with 307, method and body intact, so
// nothing of the ORK ever answers there; a non-GET for a front-door page on the
// app host is left to answer where it landed.
if (HostSplit::configured()) {
    $_split = HostSplit::decide(
        $_label !== null ? HostSplit::frontDoorHost() : $_host,
        (string) $_REQUEST['Route'],
        isset($Session->user_id) && (int) $Session->user_id > 0,
        HostSplit::appHost(),
        HostSplit::frontDoorHost()
    );
    if ($_split['action'] === HostSplit::REROUTE) {
        $_REQUEST['Route'] = $_split['route'];
    } elseif (
        $_split['action'] === HostSplit::REDIRECT
        && (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            || HostSplit::normalize($_split['host']) === HostSplit::normalize(HostSplit::appHost()))
    ) {
        $_splitScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
        // The destination depends on who is asking, so no shared cache may keep it.
        header('Cache-Control: private, no-store');
        header('Location: ' . HostSplit::redirectUrl(
            $_splitScheme,
            $_split['host'],
            (string) ($_SERVER['REQUEST_URI'] ?? '/'),
            (string) $_REQUEST['Route'],
            (string) $_split['route']
        ), true, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' ? 302 : 307);
        exit;
    }
}

// Redirect legacy index routes to their profile equivalents
$_legacyRedirects = [
    'Park/index/'       => 'Park/profile/',
    'Kingdom/index/'    => 'Kingdom/profile/',
    'Player/index/'     => 'Player/profile/',
    'Attendance/event/' => 'Event/detail/',
];
foreach ($_legacyRedirects as $_old => $_new) {
    if (strncasecmp($_REQUEST['Route'], $_old, strlen($_old)) === 0) {
        $remainder = substr($_REQUEST['Route'], strlen($_old));
        header('Location: ' . UIR . $_new . $remainder, true, 301);
        exit;
    }
}

// Redirect Event/index/{id} to the kingdom event attendance report with the event name as filter
if (preg_match('#^Event/index/(\d+)#i', $_REQUEST['Route'], $_m)) {
    $_event_id = (int)$_m[1];
    require_once DIR_MODEL . 'model.Event.php';
    $_summary = (new Model_Event())->get_event_summary_for_redirect($_event_id);
    if ($_summary['KingdomId'] > 0 && $_summary['Name'] !== '') {
        header('Location: ' . UIR . 'Reports/event_attendance/Kingdom/' . $_summary['KingdomId'] . '&filter=' . rawurlencode($_summary['Name']), true, 302);
        exit;
    }
}

$route = explode('/', $_REQUEST[ "Route" ]);
logtrace('Index: Route', $route);
$Session->times['Route'] = time();
if (file_exists(DIR_CONTROLLER . 'controller.' . trim($route[ 0 ]) . '.php')) {
    include_once(DIR_CONTROLLER . 'controller.' . trim($route[ 0 ]) . '.php');
    $class = 'Controller_' . trim($route[ 0 ]);
    $call = trim($route[ 1 ]);
    $action = trim($route[ 2 ]);
    if (count($route) == 1) {
        logtrace("Index: Route(1): $class(index)", null);

        if (required_parameter_count($class, 'index') > 0) {
            header("Location: " . UIR);
            return;
        }

        $C = new $class("index");
        $C->index();
    } elseif (count($route) == 2) {
        logtrace("Index: Route(2): $class($call)", null);

        if (required_parameter_count($class, $call) > 0) {
            header("Location: " . UIR);
            return;
        }

        $C = new $class($call);
        $C->$call();
    } elseif (count($route) == 3) {
        logtrace("Index: Route(3): $class($call,$action)", null);

        $C = new $class($call, $action);
        $C->$call($action);
    } elseif (count($route) > 3) {
        $action = implode('/', array_slice($route, 2));
        logtrace("Index: Route(3+): $class($call,$action)", null);

        $C = new $class($call, $action);
        $C->$call($action);
    }
} else {
    $C = new Controller("index");
    $C->index();
}
$Session->times['Route Complete'] = time();

$CONTENT = $C->render();

if ($_shortPath) {
    $CONTENT = PublicUrl::anchorRelativeLinks((string) $CONTENT, UIR);
}
if ($_onFront || $_label !== null) {
    $CONTENT = PublicUrl::shortenLinks((string) $CONTENT, UIR, $_pub, $_scheme, $_stubInfo);
}

$Session->times['Composite'] = time();

echo $CONTENT;

logtrace("Timing Information", $Session->times);

if (DUMPTRACE) {
    logtrace('Session', $_SESSION);
    dumplogtrace();
}

function required_parameter_count($class, $call)
{
    $classMethod = new ReflectionMethod($class, $call);
    $required = 0;
    foreach ($classMethod->getParameters() as $param) {
        if (!$param->isOptional()) {
            $required++;
        }
    }
    return $required;
}
