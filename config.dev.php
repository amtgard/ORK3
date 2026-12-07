<?php

date_default_timezone_set('America/Chicago');
define('CONFIG', true);

error_reporting(E_ALL);
ini_set('display_errors', '1');

// HTTP
define('ORK_DIST_NAME', '');

// Scheme-aware so the same dev config serves plain-http localhost AND the
// TLS-terminated staging host (Cloudflare/nginx set X-Forwarded-Proto);
// hardcoded http:// there would put http links, og:url and canonicals on
// an https page.
$_scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';

define('HTTP_SERVICE', $_scheme . '://' . $_SERVER['HTTP_HOST'] . '/orkservice/');
define('HTTP_UI', $_scheme . '://' . $_SERVER['HTTP_HOST'] . '/orkui/');
define('HTTP_UI_REMOTE', $_scheme . '://' . $_SERVER['HTTP_HOST'] . '/orkui/');
define('HTTP_TEMPLATE', HTTP_UI . 'template/');
define('HTTP_ASSETS', $_scheme . '://' . $_SERVER['HTTP_HOST'] . '/assets/');
define('HTTP_WAIVERS', $_scheme . '://' . $_SERVER['HTTP_HOST'] . '/assets/waivers/');
define('HTTP_HERALDRY', $_scheme . '://' . $_SERVER['HTTP_HOST'] . '/assets/heraldry/');
define('HTTP_SURVEY_IMAGE', HTTP_ASSETS . 'survey/');
define('HTTP_PLAYER_IMAGE', $_scheme . '://' . $_SERVER['HTTP_HOST'] . '/assets/players/');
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
define('HTTPS_SERVICE', "https://{$_SERVER['HTTP_HOST']}/orkservice/");
define('HTTPS_UI', "https://{$_SERVER['HTTP_HOST']}/orkui/");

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

// DB — profile switching via bin/ork-db use prod|dev (.ork3-db.local)
$ork3DbProfileFile = dirname(__FILE__) . '/.ork3-db.local';
if (is_readable($ork3DbProfileFile)) {
    foreach (file($ork3DbProfileFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (str_contains($line, '=')) {
            [$name, $value] = explode('=', $line, 2);
            putenv(trim($name) . '=' . trim($value));
        }
    }
}

$ork3DbProfile = getenv('ORK3_DB_PROFILE') ?: 'prod';

// Env-overridable so the same config serves a local checkout (defaults
// match docker-compose.php8.yml) and the staging stack (real password,
// ork3-stage-* container names — see docker-compose.staging.yml).
define('DB_DRIVER', 'mysql');
define('DB_USERNAME', getenv('ORK3_DB_USER') ?: 'ork');
define('DB_PASSWORD', getenv('ORK3_DB_PASSWORD') ?: 'secret');
define('DB_PREFIX', 'ork_');

if ($ork3DbProfile === 'dev') {
    define('DB_HOSTNAME', 'ork3-php8-test-db');
    define('DB_DATABASE', 'ork_test');
} else {
    define('DB_HOSTNAME', getenv('ORK3_DB_HOST') ?: 'ork3-php8-db');
    define('DB_DATABASE', getenv('ORK3_DB_DATABASE') ?: 'ork');
}
define('CACHE_HOST', 'ork-dev');
define('CUSTOM_CSS', HTTP_TEMPLATE . 'default/style/custom.css');

// System Config
define('LOGIN_TIMEOUT', 30 * 24 * 60 * 60);
define('APP_STAGE', 'DEV');
define('UI_LOCALITY', 'LOCAL'); // REMOTE
define('ORK3_SERVICE_URL', HTTP_SERVICE);

define('SETUP_ADMIN_EMAIL', 'youremail@example.com');
define('DO_SETUP', false);

define('TRACE', false);
define('DUMPTRACE', false);

define('GOOGLE_MAPS_API_KEY', '');
define('GOOGLE_MAPS_ACCESS_API_KEY', '');
define('SENDGRID_API_KEY', '');
define('BEHOLD_KEY', '');
// Cloudflare analytics — keep empty in committed config.dev.php. For local
// testing pass via docker (-e CF_API_TOKEN=… -e CF_ZONE_ID=…) — the recap
// code falls back to getenv() when the constants are empty.
define('CF_API_TOKEN', '');
define('CF_ZONE_ID', '');

// Amazon SES SMTP — same env var names as Amtgard IDP (.env / ORK .dev.env).
// heartbeat.sh passes these into php-fpm when set on the container.
//
// This is the outbound mail path for password reset (Authorization::ResetPassword).
// Leave empty here; the real values live in prod config.php. With these empty a
// reset request fails cleanly and is logged instead of sending mail.
//
// Defined ONCE, here. A second plain-empty block added above these on 2026-10-09
// re-declared HOST/USERNAME/PASSWORD; PHP keeps the FIRST define() and warns, so
// the earlier block won and these getenv() reads were dead for those three.
define('AMAZON_SES_HOST', getenv('AMAZON_SES_HOST') ?: '');
define('AMAZON_SES_USERNAME', getenv('AMAZON_SES_USERNAME') ?: '');
define('AMAZON_SES_PASSWORD', getenv('AMAZON_SES_PASSWORD') ?: '');
define('AMAZON_SES_FROM_EMAIL', getenv('AMAZON_SES_FROM_EMAIL') ?: '');
$amazonSesPort = getenv('AMAZON_SES_PORT');
define('AMAZON_SES_PORT', ($amazonSesPort !== false && trim((string) $amazonSesPort) !== '')
    ? (int) $amazonSesPort
    : 587);

// CARTO basemap tile key (Live Attendance + Weather maps). Never committed:
// set CARTO_API_KEY in the environment (staging: .stage.env) for real tiles.
// Without it the maps still work and the tiles read "API KEY REQUIRED".
// The production key is restricted to *.amtgard.com; localhost needs a key
// of its own.
define('CARTO_API_KEY', getenv('CARTO_API_KEY') ?: '');

// INCLUDE
require_once(DIR_LIB . 'mail.php');
require_once(DIR_LIB . 'Yapo2/class.Yapo.php');

require_once(DIR_SYSTEMLIB . 'class.Log.php');

define('CACHE_ENABLED', true);

// For development purposes due to containerization, the frontend (browser) and backend need different endpoints
// In production, the same endpoint will suffice (https://idp.amtgard.com)
// Who the ORK is when it calls another service. Not destination-specific --
// reuse this for any future outbound integration.
define('ORK_CLIENT_NAME', 'AmtgardORK');

// Key the IDP accepts from the ORK. Per-relationship, so it lives with the
// other IDP_* settings. idp.amtgard.com is behind the same Cloudflare zone as
// the ORK, and a server-side POST is challenged without a skip rule matching
// this key. Empty locally (no Cloudflare in front of a local IDP).
define('IDP_API_KEY', getenv('IDP_API_KEY') ?: '');
define('IDP_BASE_URL', 'http://localhost:37080');
define('IDP_API_URL', 'http://host.docker.internal:37080');
define('IDP_CLIENT_ID', 'ork3_dev');
define('IDP_CLIENT_SECRET', 'tt8TTMfSkVUf9fwCdmi8b6G6BCnwVUgB');

// Survey edit links (see config.dist.php). Dev-only value.
define('SURVEY_EDIT_SECRET', getenv('SURVEY_EDIT_SECRET') ?: 'dev-only-survey-edit-secret-0123456789abcdef');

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
