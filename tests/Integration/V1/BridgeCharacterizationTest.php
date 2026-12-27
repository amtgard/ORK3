<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Support/V1Harness.php';

/**
 * Test double for the envelope rules: a whitelisted-for-the-test class whose
 * methods return each result shape JsonServer::run_call distinguishes. The
 * bridge only exposes methods whose first parameter is `$request`.
 */
final class V1EnvelopeProbe
{
    public function Scalar($request = [])
    {
        return 'plain';
    }

    public function Plain($request = [])
    {
        return ['Answer' => 42];
    }

    public function StatusAndCode($request = [])
    {
        return ['Status' => false, 'Code' => 3, 'Result' => 'domain'];
    }

    public function DomainStatus($request = [])
    {
        return ['Status' => ['Status' => 0, 'Error' => 'Success', 'Detail' => null], 'Thing' => 1];
    }

    public function FlatSuccess($request = [])
    {
        echo 'echoed-by-method; ';
        return ['Status' => 0, 'Error' => 'Success', 'Detail' => null];
    }

    public function FlatFailure($request = [])
    {
        return ['Status' => 5, 'Error' => 'Not authorized.', 'Detail' => null];
    }

    public function StatusFalse($request = [])
    {
        echo 'echoed-by-method; ';
        return ['Status' => false];
    }

    public function CodeOnly($request = [])
    {
        return ['Code' => (int)($request['code'] ?? 0)];
    }

    public function Echoes($request = [])
    {
        return ['Status' => ['Status' => 0], 'Value' => $request['value'] ?? null];
    }
}

/**
 * V-01: locks today's wire behaviour of the v1 JSON-RPC bridge
 * (orkservice/Json/index.php -> JsonServer::RunServer). Recorded envelopes are
 * in tests/fixtures/v1/bridge.*.json. A diff here means v1 changed: that is a
 * consumer-visible break unless the change is intended and re-recorded.
 */
final class BridgeCharacterizationTest extends TestCase
{
    private static ?V1CharacterizationWorld $world = null;

    /** Timestamps and other per-run values, masked wherever they appear. */
    private const VOLATILE = ['Timeout', 'PasswordExpires', 'TokenExpires', 'Expires', 'LastSeen', 'Created', 'EnteredAt', 'entered_at', 'Modified', 'modified', 'IsNew'];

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

    private function w(): V1CharacterizationWorld
    {
        return self::$world;
    }

    /** Record (or compare) one masked bridge exchange. */
    private function assertRecorded(string $name, array $params, array $opts = []): array
    {
        $r = V1Harness::bridge($params, $opts);
        $w = $this->w();
        if (isset($opts['after'])) {
            ($opts['after'])($w, $r['json']);
        }
        $subs = $w->subs(array_merge(self::VOLATILE, $opts['volatile'] ?? []));
        $response = $r['json'] ?? ['raw' => $r['body']];
        if (isset($opts['project'])) {
            $response = ($opts['project'])($response, $w);
        }
        $record = [
            'request' => ['method' => $opts['method'] ?? 'GET', 'params' => V1Harness::mask($params, $subs)],
            'response' => V1Harness::mask($response, $subs),
        ];
        if ($r['threw'] !== null) {
            $record['threw'] = $r['threw'];
        }
        [$expected, $actual] = V1Harness::fixture('bridge.' . $name, $record);
        $this->assertSame($expected, $actual, "v1 bridge response changed: $name");
        return $r;
    }

    // ------------------------------------------------------------------
    // Discovery: class list, ?list=, ?describe=
    // ------------------------------------------------------------------

    public function testNoArgumentsListsTheWhitelist(): void
    {
        $r = $this->assertRecorded('discovery.classes', []);
        $this->assertSame(V1Harness::whitelist(), $r['json']);
    }

    public function testListNamesPublicMethods(): void
    {
        $this->assertRecorded('discovery.list.Kingdom', ['list' => 'Kingdom']);
        $this->assertRecorded('discovery.list.Player', ['list' => 'Player']);
        // Oddity: the error text interpolates "{Ork3::$Lib->...}" wrongly and
        // prints "{Ork3::->list}" instead of the class name.
        $this->assertRecorded('discovery.list.unknown', ['list' => 'NoSuchClass']);
    }

    public function testDescribe(): void
    {
        $this->assertRecorded('discovery.describe.reflection', ['describe' => 'Kingdom/GetKingdomDetails']);
        $this->assertRecorded('discovery.describe.method0', ['describe' => 'Player/GetPlayer0']);
        $this->assertRecorded('discovery.describe.lowercase', ['describe' => 'Player/getPlayer']);
        $this->assertRecorded('discovery.describe.unknown-method', ['describe' => 'Player/NoSuchMethod']);
        // No slash, or an unknown class: falls through to the general error.
        $this->assertRecorded('discovery.describe.no-slash', ['describe' => 'Player']);
        $this->assertRecorded('discovery.describe.unknown-class', ['describe' => 'NoSuchClass/Foo']);
        // Describe does not check the whitelist, but the exposure gate hides the method.
        $this->assertRecorded('discovery.describe.not-whitelisted', ['describe' => 'Pronoun/GetPronounList']);
    }

    // ------------------------------------------------------------------
    // Envelope shapes (run_call) and Trace rules
    // ------------------------------------------------------------------

    /** @return array<string,array{string}> */
    public static function envelopeProbes(): array
    {
        $out = [];
        foreach (['Scalar', 'Plain', 'StatusAndCode', 'DomainStatus', 'FlatSuccess', 'FlatFailure', 'StatusFalse', 'CodeOnly'] as $m) {
            $out[$m] = [$m];
        }
        return $out;
    }

    #[DataProvider('envelopeProbes')]
    public function testEnvelopeShape(string $method): void
    {
        $opts = ['whitelist' => [...V1Harness::whitelist(), 'V1EnvelopeProbe']];
        $this->assertRecorded('envelope.' . $method, ['call' => "V1EnvelopeProbe/$method"], $opts);
    }

    public function testCodeOnlyNonZeroDerivesFalseStatus(): void
    {
        $opts = ['whitelist' => [...V1Harness::whitelist(), 'V1EnvelopeProbe']];
        $this->assertRecorded('envelope.CodeOnly.nonzero', ['call' => 'V1EnvelopeProbe/CodeOnly', 'request' => ['code' => 3]], $opts);
    }

    public function testTraceModes(): void
    {
        $opts = ['whitelist' => [...V1Harness::whitelist(), 'V1EnvelopeProbe']];
        $this->assertRecorded('trace.on.success', ['call' => 'V1EnvelopeProbe/DomainStatus'], $opts + ['trace' => JsonServer::TRACE_ON]);
        $this->assertRecorded('trace.off.failure', ['call' => 'V1EnvelopeProbe/StatusFalse'], $opts + ['trace' => JsonServer::TRACE_OFF]);
        // Default mode: Trace (the method's echoed output) only when Status is falsy.
        $this->assertRecorded('trace.default.failure', ['call' => 'V1EnvelopeProbe/StatusFalse'], $opts);
    }

    // ------------------------------------------------------------------
    // Bridge error codes 0..6
    // ------------------------------------------------------------------

    public function testErrorCode0BadArguments(): void
    {
        $r = $this->assertRecorded('error.0.missing-argument', ['call' => 'Kingdom/GetKingdomDetails']);
        $this->assertSame(0, $r['json']['ClassCode']);
    }

    public function testARestrictedClassIsReportedAsMissing(): void
    {
        // The exposure gate answers first, so code 1 no longer reaches the wire.
        $r = $this->assertRecorded('error.1.restricted-class', ['call' => 'Pronoun/GetPronounList']);
        $this->assertSame(3, $r['json']['ClassCode']);
    }

    public function testErrorCode2RestrictedMethodIsUnreachable(): void
    {
        // valid_method() only refuses __construct and "_"-prefixed names, and the
        // exposure gate refuses both earlier with code 3. Code 2 therefore never
        // reaches the wire; its text is pinned through run_call directly.
        $r = $this->assertRecorded('error.2.underscore-name', ['call' => 'Kingdom/_Hidden']);
        $this->assertSame(3, $r['json']['ClassCode']);
        $run = new ReflectionMethod(JsonServer::class, 'run_call');
        $direct = $run->invoke(new JsonServer(V1Harness::whitelist()), 'Kingdom', '_Hidden', []);
        $this->assertSame(
            ['Result' => null, 'Status' => false, 'Code' => 2, 'ClassCode' => 2, 'ErrorMessage' => 'The method _Hidden is not a callable method at this endpoint.', 'Trace' => null],
            $direct
        );
    }

    public function testErrorCode3NoClassOrMethod(): void
    {
        $r = $this->assertRecorded('error.3.unknown-method', ['call' => 'Kingdom/NoSuchMethod']);
        $this->assertSame(3, $r['json']['ClassCode']);
    }

    public function testErrorCode4IsNeverEmitted(): void
    {
        $this->assertSame(4, JsonServer::NO_METHOD);
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/system/lib/system/class.JsonServer.php');
        $this->assertSame(1, substr_count($src, 'NO_METHOD'), 'NO_METHOD is declared and never used');
    }

    public function testErrorCode5BadCall(): void
    {
        $this->assertRecorded('error.5.no-slash', ['call' => 'Kingdom']);
        $this->assertRecorded('error.5.three-parts', ['call' => 'Kingdom/GetKingdoms/Extra']);
    }

    public function testErrorCode6InvalidHttpMethod(): void
    {
        // Under METHOD_ANY the only trigger is the name rule: a lower-case first
        // letter. The text still blames the HTTP method. An underscore name is not
        // an exposed method, so it reads as missing.
        $this->assertRecorded('error.6.lowercase', ['call' => 'Kingdom/getKingdoms']);
        $this->assertRecorded('error.6.underscore', ['call' => 'Kingdom/Get_Kingdoms']);
        $this->assertRecorded('error.6.construct', ['call' => 'Kingdom/__construct']);
    }

    public function testUnknownClassIsAFatalError(): void
    {
        // `new $class()` runs before any check: an unknown class is an
        // uncaught Error (HTTP 500, empty body; see the http test below).
        $r = $this->assertRecorded('error.unknown-class', ['call' => 'NoSuchClass/Foo']);
        $this->assertSame('', $r['body']);
        $this->assertNotNull($r['threw']);
    }

    /**
     * HTTP status and headers through the real entry file (php-cgi), and proof
     * that the in-process harness produces the same bytes.
     */
    public function testHttpStatusHeadersAndBytes(): void
    {
        if (!V1Harness::cgiAvailable()) {
            $this->markTestSkipped('php-cgi is not available (set V1_PHP_CGI).');
        }
        $w = $this->w();
        $entry = 'orkservice/Json/index.php';
        $ok = ['call' => 'Kingdom/GetKingdomDetails', 'request' => ['KingdomId' => $w->kingdom]];
        $http = V1Harness::http($entry, http_build_query($ok));
        $this->assertSame(V1Harness::bridge($ok)['body'], $http['body'], 'in-process body equals the wire body');
        $post = V1Harness::http($entry, '', 'POST', http_build_query($ok));
        $this->assertSame($http['body'], $post['body'], 'POST body equals GET body');

        $cases = [
            'success' => $http,
            'success.post' => $post,
            'bridge-error' => V1Harness::http($entry, 'call=Kingdom'),
            'class-list' => V1Harness::http($entry, ''),
            'unknown-class' => V1Harness::http($entry, 'call=NoSuchClass/Foo'),
            // Attendance::attendance_authority_h calls logtrace() with one argument.
            'remove-attendance-id-0' => V1Harness::http($entry, http_build_query(['call' => 'Attendance/RemoveAttendance', 'request' => ['Token' => $w->clerkToken, 'AttendanceId' => 0]])),
        ];
        $record = [];
        foreach ($cases as $name => $r) {
            $record[$name] = ['status' => $r['status'], 'headers' => $r['headers']];
            if (!str_starts_with($name, 'success')) {
                $record[$name]['body'] = $r['body'];
            }
        }
        [$expected, $actual] = V1Harness::fixture('bridge.http', V1Harness::mask($record, $w->subs()));
        $this->assertSame($expected, $actual);
    }

    public function testPostIsAcceptedLikeGet(): void
    {
        $w = $this->w();
        $this->assertRecorded('transport.post', ['call' => 'Kingdom/GetKingdomDetails', 'request' => ['KingdomId' => $w->kingdom]], ['method' => 'POST']);
    }

    public function testCallIsStripTagged(): void
    {
        $w = $this->w();
        $this->assertRecorded('transport.strip-tags', ['call' => 'Kingdom/<b>GetKingdomDetails</b>', 'request' => ['KingdomId' => $w->kingdom]]);
    }

    // ------------------------------------------------------------------
    // Method0 flat form and JSON_NUMERIC_CHECK
    // ------------------------------------------------------------------

    public function testMethod0FlatForm(): void
    {
        $w = $this->w();
        $this->assertRecorded('method0.ok', ['call' => 'Kingdom/GetKingdomDetails0', 'KingdomId' => $w->kingdom]);
        // Every statically found $request key is required, Token included.
        $this->assertRecorded('method0.all-keys-required', ['call' => 'Player/GetPlayer0', 'MundaneId' => $w->member]);
        // A method that reads $request only through a helper gets an empty request.
        $this->assertRecorded('method0.no-static-keys', ['call' => 'Player/GetPlayerClasses0', 'MundaneId' => $w->member]);
    }

    public function testNumericCheckEncodesDigitStrings(): void
    {
        $w = $this->w();
        $id = $w->player('Numeric', ['persona' => '007', 'username' => strtolower($w->tag) . 'numeric', 'park_id' => $w->writePark, 'kingdom_id' => $w->writeKingdom]);
        $w->extraIds[$id] = 'numeric.player';
        $r = $this->assertRecorded('numeric-check', ['call' => 'Player/GetPlayer', 'request' => ['MundaneId' => $id]], [
            'project' => static fn (array $j) => ['Persona' => $j['Player']['Persona'] ?? null],
        ]);
        $this->assertSame(7, $r['json']['Player']['Persona']);

        // JSON_NUMERIC_CHECK applies to every string in the envelope.
        $opts = ['whitelist' => [...V1Harness::whitelist(), 'V1EnvelopeProbe']];
        $this->assertRecorded('numeric-check.values', ['call' => 'V1EnvelopeProbe/Echoes', 'request' => ['value' => ['007', '1e3', '12.50', '0x1A', ' 42', '-0', '12345678901234567890', 'abc']]], $opts);
    }

    // ------------------------------------------------------------------
    // Catalog section 21: one success and one failure per method
    // ------------------------------------------------------------------

    /** @return array<string,array{string}> */
    public static function catalogCases(): array
    {
        $names = [];
        foreach (array_keys(self::catalog(null)) as $name) {
            $names[$name] = [$name];
        }
        return $names;
    }

    #[DataProvider('catalogCases')]
    public function testCatalogMethod(string $name): void
    {
        $case = self::catalog($this->w())[$name];
        if (isset($case['skip'])) {
            $this->markTestSkipped($case['skip']);
        }
        if (isset($case['before'])) {
            $case['params'] = ($case['before'])($this->w(), $case['params']);
        }
        $this->assertRecorded('method.' . $name, $case['params'], $case);
    }

    /**
     * The section 21 calls. Keys are "<Class>.<Method>.<ok|fail>"; `params`
     * is the query string as an array.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function catalog(?V1CharacterizationWorld $w): array
    {
        $k = $w?->kingdom ?? 0;
        $p = $w?->park ?? 0;
        $m = $w?->member ?? 0;
        $s = $w?->subject ?? 0;
        $o = $w?->officer ?? 0;
        $wp = $w?->writePark ?? 0;
        $ct = $w?->clerkToken ?? '';
        $shape = static fn (array $j) => V1Harness::outline($j, 3, true);
        $tag = $w?->tag ?? '';
        $ot = $w?->officerToken ?? '';
        $mt = $w?->memberToken ?? '';
        $bad = str_repeat('0', 32);
        $date = V1CharacterizationWorld::DATE;
        $call = static fn (string $c, array $req = []) => ['call' => $c, 'request' => $req];
        $focus = static function (string $listKey) use ($k) {
            return static function (array $j) use ($listKey, $k): array {
                $list = $j[$listKey] ?? [];
                $ours = $list[$k] ?? null;
                return ['Status' => $j['Status'] ?? null, 'Code' => $j['Code'] ?? null, 'Details' => $j['Details'] ?? null, 'Ours' => $ours, 'Shape' => V1Harness::outline($j)];
            };
        };

        return [
            // Authorization
            'Authorization.Authorize.ok' => [
                'params' => $call('Authorization/Authorize', ['UserName' => $w?->memberUser ?? '', 'Password' => V1CharacterizationWorld::PASSWORD]),
                'after' => static function (V1CharacterizationWorld $w, $j): void {
                    if (is_string($j['Token'] ?? null)) {
                        $w->extraStrings[$j['Token']] = '{token:minted}';
                    }
                },
            ],
            'Authorization.Authorize.fail' => ['params' => $call('Authorization/Authorize', ['UserName' => $w?->memberUser ?? '', 'Password' => 'wrong'])],
            'Authorization.Authorize.bad-token' => ['params' => $call('Authorization/Authorize', ['Token' => $bad])],
            'Authorization.WhoAmI.ok' => ['params' => $call('Authorization/WhoAmI', ['Token' => $mt])],
            'Authorization.WhoAmI.fail' => ['params' => $call('Authorization/WhoAmI', ['Token' => $bad])],
            'Authorization.DestroySession.ok' => [
                'params' => $call('Authorization/DestroySession', ['Token' => '{fresh}']),
                'before' => static function (V1CharacterizationWorld $w, array $params): array {
                    $token = $w->token($w->subject);
                    $w->extraStrings[$token] = '{token:destroyed}';
                    $params['request']['Token'] = $token;
                    return $params;
                },
            ],
            'Authorization.DestroySession.fail' => ['params' => $call('Authorization/DestroySession', ['Token' => 'short'])],
            'Authorization.GetAuthorizations.ok' => ['params' => $call('Authorization/GetAuthorizations', ['MundaneId' => $o])],
            // Lists the authorization rows stored with mundane_id 0 (shared data, may be none).
            'Authorization.GetAuthorizations.fail' => ['params' => $call('Authorization/GetAuthorizations', ['MundaneId' => 0]), 'project' => static fn (array $j) => V1Harness::outline($j)],

            // Player
            'Player.GetPlayer.ok' => ['params' => $call('Player/GetPlayer', ['MundaneId' => $m, 'Token' => $mt])],
            'Player.GetPlayer.anonymous' => ['params' => $call('Player/GetPlayer', ['MundaneId' => $m])],
            'Player.GetPlayer.fail' => ['params' => $call('Player/GetPlayer', ['MundaneId' => 0])],
            'Player.GetPlayerClasses.ok' => ['params' => $call('Player/GetPlayerClasses', ['MundaneId' => $m])],
            'Player.GetPlayerClasses.fail' => ['params' => $call('Player/GetPlayerClasses', ['MundaneId' => 0])],
            'Player.AttendanceForPlayer.ok' => ['params' => $call('Player/AttendanceForPlayer', ['MundaneId' => $m])],
            'Player.AttendanceForPlayer.fail' => ['params' => $call('Player/AttendanceForPlayer', ['MundaneId' => 0])],
            'Player.AwardsForPlayer.ok' => ['params' => $call('Player/AwardsForPlayer', ['MundaneId' => $m])],
            // MundaneId 0 would list every award row with mundane_id 0 (shared data).
            'Player.AwardsForPlayer.fail' => ['params' => $call('Player/AwardsForPlayer', ['MundaneId' => -1])],
            'Player.UpdatePlayer.ok' => ['params' => $call('Player/UpdatePlayer', ['MundaneId' => $s, 'Token' => $ct, 'OtherName' => 'Characterized'])],
            'Player.UpdatePlayer.fail' => ['params' => $call('Player/UpdatePlayer', ['MundaneId' => $s, 'Token' => $bad, 'OtherName' => 'Refused'])],
            'Player.CreatePlayer.ok' => [
                'params' => $call('Player/CreatePlayer', ['Token' => $ct, 'ParkId' => $wp, 'UserName' => strtolower($tag) . 'created', 'Persona' => "$tag Created", 'GivenName' => 'Fixture', 'Surname' => 'Created', 'Email' => strtolower($tag) . '.created@example.invalid']),
                'after' => static function (V1CharacterizationWorld $w, $j): void {
                    $id = (int)($j['Detail'] ?? $j['Result'] ?? $j['MundaneId'] ?? 0);
                    if ($id > 0) {
                        $w->extraIds[$id] = 'created.player';
                    }
                },
            ],
            'Player.CreatePlayer.fail' => ['params' => $call('Player/CreatePlayer', ['Token' => $bad, 'ParkId' => $wp, 'UserName' => strtolower($tag) . 'refused', 'Persona' => "$tag Refused"])],
            'Player.SetImage.ok' => ['params' => $call('Player/SetImage', ['MundaneId' => $s, 'Token' => $ct])],
            'Player.SetImage.fail' => ['params' => $call('Player/SetImage', ['MundaneId' => $s, 'Token' => $bad])],

            // Search (bridge form; the JSONService form is in JsonServiceCharacterizationTest)
            'SearchService.Player.ok' => ['params' => ['call' => 'SearchService/Player', 'type' => 'PERSONA', 'search' => $tag]],
            'SearchService.Player.fail' => ['params' => ['call' => 'SearchService/Player', 'search' => $tag]],
            'SearchService.Event.ok' => ['params' => ['call' => 'SearchService/Event', 'name' => $tag]],
            'SearchService.Event.fail' => ['params' => ['call' => 'SearchService/Event', 'name' => $tag . 'nothing']],
            'SearchService.CalendarDetail.ok' => ['params' => ['call' => 'SearchService/CalendarDetail', 'event_calendardetail_id' => $w?->detail ?? 0]],
            'SearchService.CalendarDetail.fail' => ['params' => ['call' => 'SearchService/CalendarDetail']],
            'SearchService.Kingdom.ok' => ['params' => ['call' => 'SearchService/Kingdom', 'name' => "$tag Kingdom"]],
            'SearchService.Kingdom.fail' => ['params' => ['call' => 'SearchService/Kingdom']],
            'SearchService.Park.ok' => ['params' => ['call' => 'SearchService/Park', 'name' => "$tag Park"]],
            'SearchService.Park.fail' => ['params' => ['call' => 'SearchService/Park']],
            'SearchService.Unit.ok' => ['params' => ['call' => 'SearchService/Unit', 'name' => $tag]],
            'SearchService.Unit.fail' => ['params' => ['call' => 'SearchService/Unit']],
            'SearchService.Location.ok' => ['params' => ['call' => 'SearchService/Location', 'name' => "$tag Kingdom", 'date' => $date]],
            'SearchService.Location.fail' => ['params' => ['call' => 'SearchService/Location', 'name' => $tag]],

            // Events
            'Event.GetEventDetails.ok' => ['params' => $call('Event/GetEventDetails', ['EventId' => $w?->event ?? 0])],
            'Event.GetEventDetails.fail' => ['params' => $call('Event/GetEventDetails', ['EventId' => 0])],

            // Attendance
            'Attendance.AddAttendance.ok' => [
                'params' => $call('Attendance/AddAttendance', ['Token' => $ct, 'MundaneId' => $s, 'ClassId' => 2, 'Date' => '2025-03-22', 'Credits' => 1, 'ParkId' => $wp]),
                'after' => static function (V1CharacterizationWorld $w, $j): void {
                    $id = (int)($j['Detail'] ?? 0);
                    if ($id > 0) {
                        $w->extraIds[$id] = 'created.attendance';
                    }
                },
            ],
            'Attendance.AddAttendance.fail' => ['params' => $call('Attendance/AddAttendance', ['Token' => $bad, 'MundaneId' => $s, 'ClassId' => 2, 'Date' => '2025-03-22', 'Credits' => 1, 'ParkId' => $wp])],
            'Attendance.RemoveAttendance.ok' => [
                'params' => $call('Attendance/RemoveAttendance', ['Token' => $ct, 'AttendanceId' => 0]),
                'before' => static function (V1CharacterizationWorld $w, array $params): array {
                    $id = $w->attend($w->subject, '2025-03-29', 3, 0, 0, $w->writePark);
                    $w->extraIds[$id] = 'removed.attendance';
                    $params['request']['AttendanceId'] = $id;
                    return $params;
                },
            ],
            'Attendance.RemoveAttendance.fail' => ['params' => $call('Attendance/RemoveAttendance', ['Token' => $ct, 'AttendanceId' => 0])],

            // Reports
            'Report.AttendanceForDate.ok' => ['params' => $call('Report/AttendanceForDate', ['ParkId' => $p, 'Date' => $date])],
            'Report.AttendanceForDate.fail' => ['params' => $call('Report/AttendanceForDate', ['ParkId' => $p])],
            'Report.AttendanceForEvent.ok' => ['params' => $call('Report/AttendanceForEvent', ['EventId' => $w?->event ?? 0, 'EventCalendarDetailId' => $w?->detail ?? 0])],
            'Report.AttendanceForEvent.fail' => ['params' => $call('Report/AttendanceForEvent', []), 'project' => $shape],
            'Report.RecentParkAttendees.ok' => ['params' => $call('Report/RecentParkAttendees', ['ParkId' => $p]), 'volatile' => ['LastSignIn']],
            'Report.RecentParkAttendees.fail' => ['params' => $call('Report/RecentParkAttendees', ['ParkId' => 0])],
            'Report.GetPlayerRoster.ok' => ['params' => $call('Report/GetPlayerRoster', ['Type' => 'Park', 'Id' => $p, 'Token' => $ot]), 'volatile' => ['LastSignIn']],
            'Report.GetPlayerRoster.fail' => ['params' => $call('Report/GetPlayerRoster', ['Type' => 'Nonsense', 'Id' => $p]), 'project' => $shape],
            'Report.Guilds.ok' => ['params' => $call('Report/Guilds', ['KingdomId' => $k])],
            'Report.Guilds.fail' => ['params' => $call('Report/Guilds', []), 'project' => $shape],
            'Report.UnitSummary.ok' => ['params' => $call('Report/UnitSummary', ['KingdomId' => $k, 'IncludeCompanies' => 1])],
            'Report.UnitSummary.fail' => ['params' => $call('Report/UnitSummary', ['KingdomId' => 0, 'ParkId' => 0])],
            'Report.ClassMasters.ok' => ['params' => $call('Report/ClassMasters', ['KingdomId' => $k])],
            'Report.ClassMasters.fail' => ['params' => $call('Report/ClassMasters', ['KingdomId' => $w?->writeKingdom ?? 0])],

            // Kingdoms and parks
            'Kingdom.GetKingdoms.ok' => ['params' => $call('Kingdom/GetKingdoms', []), 'project' => $focus('Kingdoms')],
            'Kingdom.GetKingdoms.fail' => ['params' => ['call' => 'Kingdom/GetKingdoms']],
            'Kingdom.GetKingdomDetails.ok' => ['params' => $call('Kingdom/GetKingdomDetails', ['KingdomId' => $k])],
            'Kingdom.GetKingdomDetails.fail' => ['params' => $call('Kingdom/GetKingdomDetails', ['KingdomId' => 0])],
            'Kingdom.GetParks.ok' => ['params' => $call('Kingdom/GetParks', ['KingdomId' => $k])],
            'Kingdom.GetParks.fail' => ['params' => $call('Kingdom/GetParks', ['KingdomId' => 0])],
            'Kingdom.GetOfficers.ok' => ['params' => $call('Kingdom/GetOfficers', ['KingdomId' => $k, 'Token' => $ot])],
            'Kingdom.GetOfficers.fail' => ['params' => $call('Kingdom/GetOfficers', ['KingdomId' => 0])],
            'Park.GetOfficers.ok' => ['params' => $call('Park/GetOfficers', ['ParkId' => $p, 'Token' => $ot])],
            'Park.GetOfficers.fail' => ['params' => $call('Park/GetOfficers', ['ParkId' => 0]), 'project' => $shape],
            'Park.GetParkShortInfo.ok' => ['params' => $call('Park/GetParkShortInfo', ['ParkId' => $p])],
            'Park.GetParkShortInfo.fail' => ['params' => $call('Park/GetParkShortInfo', ['ParkId' => 0])],
            'Park.GetParkDetails.ok' => ['params' => $call('Park/GetParkDetails', ['ParkId' => $p])],
            'Park.GetParkDetails.fail' => ['params' => $call('Park/GetParkDetails', ['ParkId' => 0])],
            'Park.GetParkDays.ok' => ['params' => $call('Park/GetParkDays', ['ParkId' => $p])],
            'Park.GetParkDays.fail' => ['params' => $call('Park/GetParkDays', ['ParkId' => 0])],
            'Park.PlayAmtgard.ok' => ['params' => $call('Park/PlayAmtgard', ['latitude' => -54.28, 'longitude' => -36.5, 'start' => '2025-03-10', 'end' => '2025-03-17', 'distance' => 5])],
            'Park.PlayAmtgard.fail' => ['params' => $call('Park/PlayAmtgard', ['end' => '2025-03-17'])],

            // Map, heraldry, IdP
            'Map.Geocode.ok' => ['params' => $call('Map/Geocode', ['address' => '1 Main St']), 'skip' => 'Map/Geocode calls maps.googleapis.com on every request; not characterized in-process (network-bound).'],
            'Map.Geocode.fail' => ['params' => $call('Map/Geocode', []), 'skip' => 'Map/Geocode calls maps.googleapis.com on every request; not characterized in-process (network-bound).'],
            'Heraldry.GetHeraldryUrl.ok' => ['params' => $call('Heraldry/GetHeraldryUrl', ['Type' => 'Park', 'Id' => $p])],
            'Heraldry.GetHeraldryUrl.fail' => ['params' => $call('Heraldry/GetHeraldryUrl', ['Type' => 'Nonsense', 'Id' => $p])],
            'IdpIntegration.BeginClaimOrkMail.ok' => ['params' => $call('IdpIntegration/BeginClaimOrkMail', ['SendNonce' => 'n']), 'skip' => 'BeginClaimOrkMail validates the nonce with the live IdP over HTTP and then sends mail; only the refusal is characterized.'],
            'IdpIntegration.BeginClaimOrkMail.fail' => ['params' => $call('IdpIntegration/BeginClaimOrkMail', [])],
            'IdpIntegration.ValidateClaimOrkCode.ok' => [
                'params' => $call('IdpIntegration/ValidateClaimOrkCode', ['IdpUserId' => '', 'MundaneId' => $s, 'Code' => 'ABCDEFGH23456789']),
                'before' => static function (V1CharacterizationWorld $w, array $params): array {
                    $idp = strtolower($w->tag) . '-idp';
                    $w->fx->insert('idp_mailbox_challenge', [
                        'id' => sprintf('%08s-0000-4000-8000-%012s', substr(bin2hex(random_bytes(4)), 0, 8), bin2hex(random_bytes(6))),
                        'purpose' => 'claim_ork', 'idp_user_id' => $idp, 'mundane_id' => $w->subject,
                        'code_hash' => password_hash('ABCDEFGH23456789', PASSWORD_DEFAULT), 'sent_to_hash' => str_repeat('a', 64),
                        'send_count' => 1, 'attempts' => 0, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'created_at' => gmdate('Y-m-d H:i:s'),
                    ]);
                    $params['request']['IdpUserId'] = $idp;
                    return $params;
                },
            ],
            'IdpIntegration.ValidateClaimOrkCode.fail' => ['params' => $call('IdpIntegration/ValidateClaimOrkCode', ['IdpUserId' => 'x', 'MundaneId' => $s, 'Code' => 'nope'])],
        ];
    }
}
