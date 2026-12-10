<?php

date_default_timezone_set('America/Chicago');
define('CONFIG', true);

error_reporting(E_ALL);
ini_set('display_errors', '1');

// HTTP
define('ORK_DIST_NAME', 'ork');

define('HTTP_SERVICE', 'http://' . $_SERVER['HTTP_HOST'] . '/' . ORK_DIST_NAME . '/orkservice/');
define('HTTP_UI', 'http://' . $_SERVER['HTTP_HOST'] . '/' . ORK_DIST_NAME . '/orkui/');
define('HTTP_UI_REMOTE', 'http://' . $_SERVER['HTTP_HOST'] . '/' . ORK_DIST_NAME . '/orkui/');
define('HTTP_TEMPLATE', HTTP_UI . 'template/');
define('HTTP_ASSETS', 'http://' . $_SERVER['HTTP_HOST'] . '/' . ORK_DIST_NAME . '/assets/');
define('HTTP_WAIVERS', HTTP_ASSETS . 'waivers/');
define('HTTP_HERALDRY', HTTP_ASSETS . 'heraldry/');
define('HTTP_SURVEY_IMAGE', HTTP_ASSETS . 'survey/');
define('HTTP_PLAYER_IMAGE', HTTP_ASSETS . 'players/');
define('HTTP_PLAYER_HERALDRY', HTTP_HERALDRY . 'player/');
define('HTTP_PARK_HERALDRY', HTTP_HERALDRY . 'park/');
define('HTTP_KINGDOM_HERALDRY', HTTP_HERALDRY . 'kingdom/');
define('HTTP_EVENT_HERALDRY', HTTP_HERALDRY . 'event/');
define('HTTP_EVENT_BANNER', HTTP_HERALDRY . 'event-banner/');
define('HTTP_PARK_BANNER', HTTP_HERALDRY . 'park-banner/');
define('HTTP_KINGDOM_BANNER', HTTP_HERALDRY . 'kingdom-banner/');
define('HTTP_PLAYER_BANNER', HTTP_HERALDRY . 'player-banner/');
define('HTTP_UNIT_BANNER', HTTP_HERALDRY . 'unit-banner/');
define('HTTP_UNIT_HERALDRY', HTTP_HERALDRY . 'unit/');

define('HERALDRY_PLAYER_DEFAULT', HTTP_PLAYER_HERALDRY . '000000.jpg');
define('HERALDRY_PARK_DEFAULT', HTTP_PARK_HERALDRY . '00000.jpg');
define('HERALDRY_KINGDOM_DEFAULT', HTTP_KINGDOM_HERALDRY . '0000.jpg');
define('HERALDRY_EVENT_DEFAULT', HTTP_EVENT_HERALDRY . '00000.jpg');
define('HERALDRY_UNIT_DEFAULT', HTTP_UNIT_HERALDRY . '00000.jpg');

// HTTPS
define('HTTPS_SERVICE', "https://{$_SERVER[HTTP_HOST]}/" . ORK_DIST_NAME . '/orkservice/');
define('HTTPS_UI', "https://{$_SERVER[HTTP_HOST]}/" . ORK_DIST_NAME . '/orkui/');

// DIR
define('DIR_BASENAME', dirname(__FILE__) . '/');
define('DIR_SERVICE', DIR_BASENAME . "orkservice/");
define('DIR_UI', DIR_BASENAME . "orkui/");
define('DIR_SYSTEM', DIR_BASENAME . "system/");
define('DIR_ASSETS', DIR_BASENAME . "assets/");
define('DIR_TMP', DIR_ASSETS . 'tmp/');
define('DIR_WAIVERS', DIR_ASSETS . "waivers/");
define('DIR_HERALDRY', DIR_ASSETS . "heraldry/");
define('DIR_SURVEY_IMAGE', DIR_ASSETS . "survey/");
define('DIR_PLAYER_IMAGE', DIR_ASSETS . "players/");
define('DIR_PLAYER_HERALDRY', DIR_HERALDRY . "player/");
define('DIR_PARK_HERALDRY', DIR_HERALDRY . "park/");
define('DIR_KINGDOM_HERALDRY', DIR_HERALDRY . "kingdom/");
define('DIR_EVENT_HERALDRY', DIR_HERALDRY . "event/");
define('DIR_EVENT_BANNER', DIR_HERALDRY . "event-banner/");
define('DIR_PARK_BANNER', DIR_HERALDRY . "park-banner/");
define('DIR_KINGDOM_BANNER', DIR_HERALDRY . "kingdom-banner/");
define('DIR_PLAYER_BANNER', DIR_HERALDRY . "player-banner/");
define('DIR_UNIT_BANNER', DIR_HERALDRY . "unit-banner/");
define('DIR_UNIT_HERALDRY', DIR_HERALDRY . "unit/");
define('DIR_CACHE', DIR_BASENAME . 'cache/');

// System
define('DIR_LIB', DIR_SYSTEM . 'lib/');
define('DIR_ORK3', DIR_LIB . 'ork3/');
define('DIR_SYSTEMLIB', DIR_LIB . 'system/');
define('DIR_LOGS', DIR_SYSTEM . 'logs/');

// UI
define('DIR_CONTROLLER', DIR_UI . 'controller/');
define('DIR_LANGUAGE', DIR_UI . 'language/');
define('DIR_TEMPLATE', DIR_UI . 'template/');
define('DIR_VIEW', DIR_UI . 'view/');
define('DIR_MODEL', DIR_UI . 'model/');
define('CUSTOM_CSS', HTTP_TEMPLATE . 'default/style/custom.css');

// DB
define('DB_DRIVER', 'mysql');
// DB_HOSTNAME must be a bare hostname — declare a non-default port via DB_PORT,
// never as a ';port=NNNN' suffix on the hostname (legacy format; see YapoMysql).
define('DB_HOSTNAME', 'mysql.amtgard.com');
define('DB_PORT', 3306);
define('DB_USERNAME', 'DB_USERNAME');
define('DB_PASSWORD', 'DB_PASSWORD');
define('DB_DATABASE', 'DB_DATABASE');
define('DB_PREFIX', 'ork_');
define('CACHE_HOST', 'ork.amtgard.com');

// System Config
define('LOGIN_TIMEOUT', 30 * 24 * 60 * 60);
define('APP_STAGE', 'DEV');
define('UI_LOCALITY', 'LOCAL'); // REMOTE
define('ORK3_SERVICE_URL', HTTP_SERVICE);

define('SETUP_ADMIN_EMAIL', 'amtgardinc@gmail.com');
define('DO_SETUP', false);

define('TRACE', false);
define('DUMPTRACE', false);

define('GOOGLE_MAPS_API_KEY', '');
define('GOOGLE_MAPS_ACCESS_API_KEY', '');
define('SENDGRID_API_KEY', '');
// Amazon SES SMTP credentials -- the outbound mail path for password reset
// (Authorization::ResetPassword). Leave empty here; the real values live in
// prod config.php. With these empty, a reset request fails cleanly and is
// logged instead of sending mail.
define('AMAZON_SES_HOST', '');
define('AMAZON_SES_USERNAME', '');
define('AMAZON_SES_PASSWORD', '');
define('BEHOLD_KEY', '');
// Cloudflare analytics — read-only token + zone tag for the weekly recap's
// ORK Data section. Leave empty in dev/dist; fill in the real values in prod
// config.php. If empty, the recap silently omits the platform-stats section.
define('CF_API_TOKEN', '');
define('CF_ZONE_ID', '');

// CARTO basemap tile key (Live Attendance + Weather maps). CARTO's free
// basemaps.cartocdn.com tiles now require a key -- leave empty in dev/dist;
// fill in the real value in prod config.php.
define('CARTO_API_KEY', '');

define('IDP_CLIENT_ID', 'ORK_CLIENT_ID');
define('IDP_CLIENT_SECRET', 'ORK_CLIENT_SECRET');

// Survey "Update my answers": the secret that keys each respondent's private
// edit link. Used for nothing else, so rotating other credentials never cuts
// respondents off. At least 32 characters; generate one with
//   php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
// Empty (or unset, with no SURVEY_EDIT_SECRET environment variable) turns the
// feature off. Changing it later ends every open survey's edit links.
define('SURVEY_EDIT_SECRET', '');
define('IDP_BASE_URL', 'https://idp.amtgard.com');
define('IDP_API_URL', 'https://idp.amtgard.com');

// INCLUDE
require_once(DIR_LIB . 'mail.php');
require_once(DIR_LIB . 'Yapo2/class.Yapo.php');

require_once(DIR_SYSTEMLIB . 'class.Log.php');

define('DIR_CACHE', DIR_BASENAME . '');

define('CACHE_ENABLED', false);

// ---- API v2 (see orkservice/Api/ and the README table "API v2 settings") ----
// The three non-secret dev defaults live in exactly one place.
require_once __DIR__ . '/system/lib/ork3/api_dev_defaults.php';

// HMAC pepper for API key hashes. Outside DEV/TEST an empty, short (< 32 bytes)
// or dev-default value makes key verification answer 503 (fail closed).
define('ORK_API_KEY_PEPPER', getenv('ORK_API_KEY_PEPPER') ?: ORK_API_DEV_PEPPER);
// Integer version of the current pepper; rotate by moving the old pepper to
// ORK_API_KEY_PEPPER_PREVIOUS, setting the new one and incrementing this.
define('ORK_API_KEY_PEPPER_VERSION', (int) (getenv('ORK_API_KEY_PEPPER_VERSION') === false || getenv('ORK_API_KEY_PEPPER_VERSION') === '' ? 1 : getenv('ORK_API_KEY_PEPPER_VERSION')));
define('ORK_API_KEY_PEPPER_PREVIOUS', getenv('ORK_API_KEY_PEPPER_PREVIOUS') ?: '');
// HMAC secret for pagination cursors; same fail-closed rule as the pepper.
define('ORK_API_CURSOR_SECRET', getenv('ORK_API_CURSOR_SECRET') ?: ORK_API_DEV_CURSOR_SECRET);
// HMAC secret for the idempotency request hash (CL-IDEM); same fail-closed rule:
// outside DEV/TEST a weak value makes keyed writes answer 503.
define('ORK_API_IDEMPOTENCY_SECRET', getenv('ORK_API_IDEMPOTENCY_SECRET') ?: ORK_API_DEV_IDEMPOTENCY_SECRET);
// Absolute session age accepted on v2, in days; 0 = off.
define('ORK_API_SESSION_MAX_AGE_DAYS', (int) (getenv('ORK_API_SESSION_MAX_AGE_DAYS') === false || getenv('ORK_API_SESSION_MAX_AGE_DAYS') === '' ? 180 : getenv('ORK_API_SESSION_MAX_AGE_DAYS')));
// Site-wide daily caps on paid upstreams.
define('ORK_API_GEOCODE_DAILY_GLOBAL', (int) (getenv('ORK_API_GEOCODE_DAILY_GLOBAL') === false || getenv('ORK_API_GEOCODE_DAILY_GLOBAL') === '' ? 500 : getenv('ORK_API_GEOCODE_DAILY_GLOBAL')));
define('ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL', (int) (getenv('ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL') === false || getenv('ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL') === '' ? 1000 : getenv('ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL')));
// Kill switch: 0 answers 503.
define('ORK_API_V2_ENABLED', (int) (getenv('ORK_API_V2_ENABLED') === false || getenv('ORK_API_V2_ENABLED') === '' ? 1 : getenv('ORK_API_V2_ENABLED')));
// Publishable docs key shown to the explorer; empty = keyless Try-it for public calls.
define('ORK_API_DOCS_KEY', getenv('ORK_API_DOCS_KEY') ?: '');
// Phase 5 Deprecation header on v1; empty = header off.
define('ORK_API_V1_DEPRECATION_DATE', getenv('ORK_API_V1_DEPRECATION_DATE') ?: '');
