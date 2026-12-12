<?php

declare(strict_types=1);

/**
 * Shared bootstrap for ORK3 backend unit and integration tests.
 *
 * Loads the full ORK3 runtime via startup.php with ENVIRONMENT=TEST
 * (config/bootstrap.php). See docs/megiddo/refactor/06-test-framework.md.
 */

define('ORK3_ROOT', dirname(__DIR__));
$_SERVER['HTTP_HOST'] ??= 'localhost';

putenv('ENVIRONMENT=TEST');
$_ENV['ENVIRONMENT'] = 'TEST';
$_SERVER['ENVIRONMENT'] = 'TEST';

if (ork3_bootstrap_env_unset('ORK3_TEST_DB_HOST')) {
    putenv('ORK3_TEST_DB_HOST=127.0.0.1');
    $_ENV['ORK3_TEST_DB_HOST'] = '127.0.0.1';
    $_SERVER['ORK3_TEST_DB_HOST'] = '127.0.0.1';
}
if (ork3_bootstrap_env_unset('ORK3_TEST_DB_PORT')) {
    putenv('ORK3_TEST_DB_PORT=19307');
    $_ENV['ORK3_TEST_DB_PORT'] = '19307';
    $_SERVER['ORK3_TEST_DB_PORT'] = '19307';
}

function ork3_bootstrap_env_unset(string $key): bool
{
    $value = getenv($key);
    return $value === false || $value === '';
}

// Legacy ORK3 emits many dynamic-property deprecations on PHP 8.2+ during startup.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');
set_error_handler(static function (int $errno, string $errstr): bool {
    if ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED) {
        return true;
    }
    return false;
}, E_ALL);

// Host-side PHPUnit runs without the memcached extension or daemon. Production
// code constructs Ghettocache unconditionally during startup.
if (!class_exists('Memcached', false)) {
    class Memcached
    {
        public function addServer($host, $port): bool
        {
            return true;
        }

        public function get(string $key): mixed
        {
            return false;
        }

        public function set(string $key, mixed $value, int $expiration = 0): bool
        {
            return true;
        }

        public function delete(string $key): bool
        {
            return true;
        }

        // Mirrors the extension's result code for add() on an existing key.
        public const RES_NOTSTORED = 14;

        /** Nothing is ever stored here, so a key never exists already. */
        public function add(string $key, mixed $value, int $expiration = 0): bool
        {
            return true;
        }

        /** No counters: false, as the extension answers for a missing key. */
        public function increment(string $key, int $offset = 1): int|false
        {
            return false;
        }

        public function getResultCode(): int
        {
            return 0;
        }

        /** @return array<string, array<string, int>> */
        public function getStats(): array
        {
            return ['localhost:11211' => ['time' => time()]];
        }
    }
}

require_once ORK3_ROOT . '/startup.php';

// Survey image files written and unlinked by the tests live in their own folder
// (config.test.php: assets/survey-test/), never the dev site's assets/survey/.
// Refuse to run against the shared folder; create the test folder if missing.
if (defined('DIR_SURVEY_IMAGE')) {
    if (rtrim(DIR_SURVEY_IMAGE, '/') === rtrim(DIR_ASSETS, '/') . '/survey') {
        fwrite(STDERR, "config.test.php points DIR_SURVEY_IMAGE at the dev assets/survey/ folder; use assets/survey-test/.\n");
        exit(1);
    }
    if (!is_dir(DIR_SURVEY_IMAGE)) {
        mkdir(DIR_SURVEY_IMAGE, 0775, true);
    }
}

require_once __DIR__ . '/Support/EventRsvpFixture.php';
require_once __DIR__ . '/Support/AuthorizationAddFixture.php';
require_once __DIR__ . '/Support/BannerFixture.php';
require_once __DIR__ . '/Support/EventPlanningFixture.php';
require_once __DIR__ . '/Support/KingdomProfileFixture.php';
require_once __DIR__ . '/Support/ParkProfileFixture.php';
require_once __DIR__ . '/Support/AdminDashboardFixture.php';
require_once __DIR__ . '/Support/PlayerProfileFixture.php';
require_once __DIR__ . '/Support/ReportsFixture.php';
require_once __DIR__ . '/Support/SearchFixture.php';
require_once __DIR__ . '/Support/AttendanceFixture.php';
require_once __DIR__ . '/Support/LegendFixture.php';
require_once __DIR__ . '/Support/InfrastructureFixture.php';
require_once __DIR__ . '/Support/SurveyOrgFixture.php';
require_once __DIR__ . '/Support/CourtFixture.php';
require_once DIR_UI . 'model/model.Event.php';
require_once DIR_UI . 'model/model.Attendance.php';
require_once DIR_UI . 'model/model.Player.php';
require_once DIR_UI . 'model/model.Reports.php';
require_once DIR_UI . 'model/model.Award.php';
require_once DIR_UI . 'model/model.Scrollery.php';
require_once DIR_UI . 'controller/controller.PlayerAjax.php';
require_once DIR_SERVICE . 'Common.definitions.php';

/**
 * Whether the configured test database (sandbox) accepts connections.
 */
function ork3_test_db_available(): bool
{
    static $available = null;
    if ($available !== null) {
        return $available;
    }

    try {
        $host = getenv('ORK3_TEST_DB_HOST') ?: '127.0.0.1';
        $port = getenv('ORK3_TEST_DB_PORT') ?: '19307';
        $pdo = new PDO(
            "mysql:host={$host};port={$port};dbname=ork_test",
            'ork',
            'secret',
            [PDO::ATTR_TIMEOUT => 2]
        );
        $available = (bool) $pdo->query('SELECT 1')->fetchColumn();
    } catch (Throwable) {
        $available = false;
    }

    return $available;
}

/**
 * Whether the sandbox database used by ork-db tools accepts connections.
 */
function ork3_sandbox_db_available(): bool
{
    return ork3_test_db_available();
}
