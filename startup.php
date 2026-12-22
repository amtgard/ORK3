<?php

require_once dirname(__FILE__) . '/config/bootstrap.php';

/**
 * Escapes a value for use INSIDE a quoted SQL string literal.
 *
 * PHP 7 removed the real mysql_real_escape_string(); from the 2023 PHP 8 move
 * until 2026-12 this stand-in returned its argument unchanged, so every caller
 * that looked escaped was not. It now asks the open connection to do the
 * escaping (PDO::quote, via YapoMysql::EscapeString), so the result follows the
 * connection's character set and sql_mode. Before a connection exists it falls
 * back to ork3_sql_escape_fallback() below.
 *
 * It protects a value placed between quotes ('...'). It does NOT protect a
 * value placed bare in the SQL (an id, a LIMIT): cast those with (int).
 */
function mysql_real_escape_string($str)
{
	global $DB;

	if (is_array($str) || is_object($str)) {
		return '';
	}
	$str = (string)$str;
	if (is_object($DB) && method_exists($DB, 'EscapeString')) {
		$escaped = $DB->EscapeString($str);
		if ($escaped !== null) {
			return $escaped;
		}
	}
	return ork3_sql_escape_fallback($str);
}

/**
 * The same seven characters the original MySQL function escaped, done by hand.
 * Needs no connection. Sound for utf8mb4 / latin1 with backslash escapes on
 * (prod and dev, checked 2026-12-07); not for charsets such as GBK or SJIS.
 */
function ork3_sql_escape_fallback($str)
{
	return strtr((string)$str, array(
		"\\" => "\\\\", "\0" => "\\0", "\n" => "\\n", "\r" => "\\r",
		"'" => "\\'", '"' => '\\"', "\x1a" => "\\Z",
	));
}

// System Setup

global $DB, $LOG;

if (defined('ORK3_STARTUP_COMPLETE')) {
    return;
}

if (isset($LOG)) {
    return;
}

$LOG;
$DB;

if (!isset($DB)) {
    $DB = new YapoMysql(DB_HOSTNAME, DB_DATABASE, DB_USERNAME, DB_PASSWORD);
}

if (!DO_SETUP) {
    if (!isset($LOG)) {
        $LOG = new Log();
    }

    $classes = scandir(DIR_SYSTEMLIB);
    foreach ($classes as $k => $file) {
        $path_parts = pathinfo($file);
        if ('php' === ($path_parts['extension'] ?? '')) {
            require_once(DIR_SYSTEMLIB . $path_parts['basename']);
        }
    }

    $classes = scandir(DIR_ORK3);
    $GLOBALS['ORK3_SYSTEM'] = [];
    require_once(DIR_ORK3 . 'class.Ork3.php');
    $ORK3 = new Ork3();
    $LIB = new Ork3LibContainer();
    foreach ($classes as $k => $file) {
        $path_parts = pathinfo($file);
        if ('php' === ($path_parts['extension'] ?? '')) {
            require_once(DIR_ORK3 . $path_parts['basename']);
        }
    }
    foreach ($classes as $k => $file) {
        $path_parts = pathinfo($file);
        if ('php' === ($path_parts['extension'] ?? '')) {
            $class = explode('.', $path_parts['basename']);
            $class_name = $class[1];
            $chad_name = strtolower($class_name);
            if ('php' != $class_name && 'Ork3' != $class_name) {
                $LIB->$chad_name = new $class_name();
            }
        }
    }
    Ork3::$Lib = $LIB;
    Ork3::$Lib->Log = $LOG;
}

if (!defined('ORK3_STARTUP_COMPLETE')) {
    define('ORK3_STARTUP_COMPLETE', true);
}
