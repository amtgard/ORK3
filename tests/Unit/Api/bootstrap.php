<?php

declare(strict_types=1);

/**
 * Bootstrap for the DB-free v2 API unit suite (phpunit.api-unit.xml.dist).
 *
 * Loads the API autoloader and the test-environment API constants only: no
 * startup.php, no database, no session. Kernel unit tests must also pass under
 * phpunit.xml.dist, where config.test.php defines the same constants first, so
 * every define here is guarded.
 */

defined('ORK3_ROOT') || define('ORK3_ROOT', dirname(__DIR__, 3));
putenv('ENVIRONMENT=TEST');

require_once ORK3_ROOT . '/orkservice/Api/autoload.php';

defined('ORK_API_KEY_PEPPER') || define('ORK_API_KEY_PEPPER', ORK_API_DEV_PEPPER);
defined('ORK_API_KEY_PEPPER_VERSION') || define('ORK_API_KEY_PEPPER_VERSION', 1);
defined('ORK_API_KEY_PEPPER_PREVIOUS') || define('ORK_API_KEY_PEPPER_PREVIOUS', '');
defined('ORK_API_CURSOR_SECRET') || define('ORK_API_CURSOR_SECRET', ORK_API_DEV_CURSOR_SECRET);
defined('ORK_API_IDEMPOTENCY_SECRET') || define('ORK_API_IDEMPOTENCY_SECRET', ORK_API_DEV_IDEMPOTENCY_SECRET);
defined('ORK_API_SESSION_MAX_AGE_DAYS') || define('ORK_API_SESSION_MAX_AGE_DAYS', 180);
defined('ORK_API_GEOCODE_DAILY_GLOBAL') || define('ORK_API_GEOCODE_DAILY_GLOBAL', 500);
defined('ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL') || define('ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL', 1000);
defined('ORK_API_V2_ENABLED') || define('ORK_API_V2_ENABLED', 1);
defined('ORK_API_DOCS_KEY') || define('ORK_API_DOCS_KEY', '');
defined('ORK_API_V1_DEPRECATION_DATE') || define('ORK_API_V1_DEPRECATION_DATE', '');

// KeyAuthenticator reads the ApiKey constants (one copy). The class file only defines the class, so it loads DB-free.
if (!class_exists('ApiKey', false)) {
    require_once ORK3_ROOT . '/system/lib/ork3/class.Ork3.php';
    require_once ORK3_ROOT . '/system/lib/ork3/class.ApiKey.php';
}
