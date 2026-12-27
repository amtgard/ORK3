<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Support/V1Harness.php';

/**
 * V-01: locks today's wire behaviour of the JSONService endpoints
 * (orkservice/{Search,Live,Weather,EraPhoenice}/<Svc>Service.php?Action=...).
 * Cases are generated from the registration files, so a newly registered
 * operation fails here until its payload case is added.
 *
 * JSONService has no envelope: the payload is the method's raw return value,
 * json_encode()d without flags. A missing or mistyped parameter does not stop
 * the call: each problem is echoed as its own {"Success":false,...} document
 * and the method still runs with null, so the body is several JSON documents
 * back to back.
 */
final class JsonServiceCharacterizationTest extends TestCase
{
    private static ?V1CharacterizationWorld $world = null;

    public static function setUpBeforeClass(): void
    {
        if (ork3_test_db_available()) {
            self::$world = V1CharacterizationWorld::create();
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$world?->cleanup();
        self::$world = null;
    }

    protected function setUp(): void
    {
        if (self::$world === null) {
            $this->markTestSkipped('Test database is not available.');
        }
    }

    /** @return array<string,array{string,string}> service => every registered action */
    public static function operations(): array
    {
        $out = [];
        foreach (V1Harness::SERVICES as $service => $file) {
            $server = V1Harness::registered(dirname(__DIR__, 3) . '/' . $file);
            foreach (array_keys($server->calls) as $action) {
                $out[$action] = [$service, $action];
            }
        }
        return $out;
    }

    /**
     * Payload cases: the parameters a working caller sends, and how the
     * payload is recorded: `exact` (fixture rows only), `outline` (keys and
     * value types; for data the fixture world does not own) or `type` (the JSON
     * type only, where even the key set follows shared data).
     *
     * @return array<string,array{params:array<string,mixed>, mode:string}>
     */
    private static function payloads(V1CharacterizationWorld $w): array
    {
        $tag = $w->tag;
        $date = V1CharacterizationWorld::DATE;
        return [
            'Search/Unit' => ['params' => ['name' => $tag], 'mode' => 'exact'],
            'Search/PlayerAward' => ['params' => ['awards_id' => $w->award], 'mode' => 'exact'],
            'Search/Location' => ['params' => ['name' => "$tag Kingdom", 'date' => $date], 'mode' => 'exact'],
            'Search/Event' => ['params' => ['name' => $tag], 'mode' => 'exact'],
            'Search/CalendarDetail' => ['params' => ['event_calendardetail_id' => $w->detail], 'mode' => 'exact'],
            'Search/Player' => ['params' => ['type' => 'PERSONA', 'search' => $tag], 'mode' => 'exact'],
            'Search/Park' => ['params' => ['name' => "$tag Park"], 'mode' => 'exact'],
            'Search/Kingdom' => ['params' => ['name' => "$tag Kingdom"], 'mode' => 'exact'],
            'Live/GetStats' => ['params' => ['Token' => ''], 'mode' => 'outline'],
            'Live/GetRecent' => ['params' => ['Token' => ''], 'mode' => 'outline'],
            // Its keys depend on whether any park in the shared database plays that day.
            'Weather/GetDailySummary' => ['params' => ['Token' => '', 'date' => $date], 'mode' => 'type'],
            'Weather/GetPlayForDate' => ['params' => ['Token' => '', 'date' => $date], 'mode' => 'outline'],
            'Weather/GetUpcomingEventsWithForecast' => ['params' => ['Token' => '', 'days' => 3], 'mode' => 'outline'],
            'Weather/GetFreshnessPhrase' => ['params' => ['Token' => ''], 'mode' => 'outline'],
            'Weather/GetStripSeverities' => ['params' => ['Token' => '', 'dates' => json_encode([$date])], 'mode' => 'outline'],
            // Tokenless: refused before any upstream fetch.
            'Weather/GetForecastForPark' => ['params' => ['Token' => '', 'parkId' => $w->park, 'date' => $date], 'mode' => 'exact'],
            'Weather/GetArchiveForPark' => ['params' => ['Token' => '', 'parkId' => $w->park, 'date' => $date], 'mode' => 'exact'],
            'EraPhoenice/GetToday' => ['params' => [], 'mode' => 'outline'],
            'EraPhoenice/GetDate' => ['params' => ['date' => $date], 'mode' => 'exact'],
            'EraPhoenice/GetHolidays' => ['params' => [], 'mode' => 'exact'],
        ];
    }

    /**
     * Split a JSONService body into its leading {"Success":false,...} problem
     * documents and the trailing payload.
     *
     * @return array{problems:list<array>, payload:string}
     */
    private static function split(string $body): array
    {
        $problems = [];
        while (preg_match('/^(\{"Success":false,"Detail":"(?:[^"\\\\]|\\\\.)*"\})/', $body, $m)) {
            $problems[] = json_decode($m[1], true);
            $body = substr($body, strlen($m[1]));
        }
        return ['problems' => $problems, 'payload' => $body];
    }

    private function record(string $name, string $service, array $get, string $mode): array
    {
        $w = self::$world;
        $r = V1Harness::service($service, $get);
        $parts = self::split($r['body']);
        $decoded = json_decode($parts['payload'], true);
        $isJson = $parts['payload'] !== '' && json_last_error() === JSON_ERROR_NONE;
        $payload = $isJson ? $decoded : ['raw' => $parts['payload']];
        if (isset($payload['holiday'])) {
            $payload['holiday'] = null; // a name on some days of the year, null on the rest
        }
        $payload = match ($mode) {
            'outline' => V1Harness::outline($payload, 2),
            'omit' => '<not recorded: follows shared data>',
            'type' => '<' . (is_array($payload) ? (array_is_list($payload) ? 'list' : 'object') : get_debug_type($payload)) . '>',
            'top' => is_array($payload) ? (array_is_list($payload) ? '<list>' : array_map(static fn ($x) => '<' . (is_array($x) ? (array_is_list($x) ? 'list' : 'object') : get_debug_type($x)) . '>', $payload)) : '<' . get_debug_type($payload) . '>',
            default => $payload,
        };
        $subs = $w->subs(['now']);
        $record = [
            'request' => V1Harness::mask($get, $subs),
            'problems' => V1Harness::mask($parts['problems'], $subs),
            'payload' => V1Harness::mask($payload, $subs),
        ];
        if ($r['threw'] !== null) {
            $record['threw'] = $r['threw'];
        }
        [$expected, $actual] = V1Harness::fixture('jsonservice.' . $name, $record);
        $this->assertSame($expected, $actual, "v1 JSONService response changed: $name");
        return $r;
    }

    #[DataProvider('operations')]
    public function testPayload(string $service, string $action): void
    {
        $cases = self::payloads(self::$world);
        $this->assertArrayHasKey($action, $cases, "New JSONService operation $action: add its payload case to V-01 (JsonServiceCharacterizationTest::payloads).");
        $case = $cases[$action];
        $this->record(str_replace('/', '.', $action) . '.payload', $service, ['Action' => $action] + $case['params'], $case['mode']);
    }

    /** No parameters at all: one problem document per required parameter, then the payload of a call with nulls. */
    #[DataProvider('operations')]
    public function testMissingParameters(string $service, string $action): void
    {
        // Search/PlayerAward(null) returns the first award row with mundane_id 0
        // in the shared database, or null: only its problem documents are stable.
        $mode = $action === 'Search/PlayerAward' ? 'omit' : 'top';
        $this->record(str_replace('/', '.', $action) . '.missing', $service, ['Action' => $action], $mode);
    }

    /** Action=Reflection/Parameters&Method=<action>: [[name, type], ...] from the registration. */
    #[DataProvider('operations')]
    public function testReflection(string $service, string $action): void
    {
        $this->record(str_replace('/', '.', $action) . '.reflection', $service, ['Action' => 'Reflection/Parameters', 'Method' => $action], 'exact');
    }

    public function testUnknownActionAndReflectionMisses(): void
    {
        $this->record('unknown-action', 'Search', ['Action' => 'Search/Nope'], 'exact');
        // Reflection is answered by every entry file, for its own registrations only.
        $this->record('reflection.unknown-method', 'Search', ['Action' => 'Reflection/Parameters', 'Method' => 'Live/GetStats'], 'exact');
        $this->record('reflection.no-method', 'Live', ['Action' => 'Reflection/Parameters'], 'exact');
    }

    public function testParametersAreNotTypeChecked(): void
    {
        $w = self::$world;
        // An `int` parameter is never validated; a string goes through as given.
        $this->record('Search.CalendarDetail.non-numeric', 'Search', ['Action' => 'Search/CalendarDetail', 'event_calendardetail_id' => $w->detail . 'abc'], 'exact');
        // POST is read for `request` parameters too.
        $r = V1Harness::service('Search', ['Action' => 'Search/Kingdom'], ['name' => $w->tag . ' Kingdom']);
        $this->assertSame([['KingdomId' => $w->kingdom, 'Name' => "{$w->tag} Kingdom"]], json_decode($r['body'], true));
    }

    public function testHttpStatusAndHeaders(): void
    {
        if (!V1Harness::cgiAvailable()) {
            $this->markTestSkipped('php-cgi is not available (set V1_PHP_CGI).');
        }
        $w = self::$world;
        $q = http_build_query(['Action' => 'Search/Kingdom', 'name' => $w->tag . ' Kingdom']);
        $http = V1Harness::http('orkservice/Search/SearchService.php', $q);
        $inProcess = V1Harness::service('Search', ['Action' => 'Search/Kingdom', 'name' => $w->tag . ' Kingdom']);
        $this->assertSame($inProcess['body'], $http['body'], 'in-process body equals the wire body');

        $cases = [
            'search' => $http,
            'unknown-action' => V1Harness::http('orkservice/Search/SearchService.php', 'Action=Search/Nope'),
            'eraphoenice-missing-date' => V1Harness::http('orkservice/EraPhoenice/EraPhoeniceService.php', 'Action=EraPhoenice/GetDate'),
            'live-no-action' => V1Harness::http('orkservice/Live/LiveService.php', ''),
            'weather-reflection' => V1Harness::http('orkservice/Weather/WeatherService.php', 'Action=Reflection/Parameters&Method=Weather/GetForecastForPark'),
        ];
        $record = [];
        foreach ($cases as $name => $r) {
            $record[$name] = ['status' => $r['status'], 'headers' => $r['headers'], 'body' => $name === 'search' ? json_decode($r['body'], true) : $r['body']];
        }
        [$expected, $actual] = V1Harness::fixture('jsonservice.http', V1Harness::mask($record, $w->subs()));
        $this->assertSame($expected, $actual);
    }
}
