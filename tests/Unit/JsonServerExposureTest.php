<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The JSON gateway may only dispatch service methods: public methods whose
 * first parameter is the $request array, the positional service classes, and
 * the handful of positional read helpers clients already call. Internal
 * helpers such as Authorization::CreateSession() must be refused (2026-12-17).
 */
final class JsonServerExposureTest extends TestCase
{
    /** Every distinct endpoint recorded in prod ork_api_tally 2026-09-25..2026-12-17 (unregistered classes removed). */
    private const OBSERVED_IN_PRODUCTION = array(
            'Attendance/AddAttendance',
            'Attendance/CreateAttendanceLink',
            'Attendance/RemoveAttendance',
            'Attendance/SetAttendance',
            'Authorization/Authorize',
            'Authorization/DestroySession',
            'Authorization/GetAuthorizations',
            'Authorization/WhoAmI',
            'Award/GetAwardList',
            'Award/GetClassParagonMap',
            'Award/GetKnightAwardMap',
            'Award/GetMasterAwardIds',
            'Award/GetParagonAwardIds',
            'Event/CreateEvent',
            'Event/CreateEventDetails',
            'Event/DeleteEvent',
            'Event/DeleteEventDetail',
            'Event/GetEvent',
            'Event/GetEventDetails',
            'Event/GetEvents',
            'Event/GetRsvpCounts',
            'Event/GetRsvpStatus',
            'Event/GetUpcomingRsvps',
            'Event/PlayAmtgard',
            'Heraldry/GetHeraldryUrl',
            'IdpIntegration/BeginClaimOrkMail',
            'IdpIntegration/ValidateClaimOrkCode',
            'Kingdom/GetAwardList',
            'Kingdom/GetFamilyKingdomIds',
            'Kingdom/GetKingdomByAbbreviation',
            'Kingdom/GetKingdomDetails',
            'Kingdom/GetKingdomParkTitles',
            'Kingdom/GetKingdoms',
            'Kingdom/GetKingdomShortInfo',
            'Kingdom/GetOfficers',
            'Kingdom/GetParks',
            'Kingdom/GetPrincipalities',
            'Map/Geocode',
            'Map/GetParkLocations',
            'Park/GetOfficers',
            'Park/GetParkDays',
            'Park/GetParkDetails',
            'Park/GetParkShortInfo',
            'Park/PlayAmtgard',
            'Player/AddAward',
            'Player/AddAwardRecommendation',
            'Player/AttendanceForPlayer',
            'Player/AwardsForPlayer',
            'Player/CreatePlayer',
            'Player/GetBeltlineForPlayer',
            'Player/GetLadderProgress',
            'Player/GetPeerAwardRecommendations',
            'Player/GetPlayer',
            'Player/GetPlayerClasses',
            'Player/SetImage',
            'Player/UpdatePlayer',
            'Report/AttendanceForDate',
            'Report/AttendanceForEvent',
            'Report/AttendanceSummary',
            'Report/ClassMasters',
            'Report/GetActivePlayers',
            'Report/GetAuthorizations',
            'Report/GetKingdomParkAverages',
            'Report/GetLadderAwardGrid',
            'Report/GetPlayerRoster',
            'Report/GetReeveQualified',
            'Report/GetVotingEligible',
            'Report/GetVotingEligibleForPlayer',
            'Report/GetVotingRules',
            'Report/Guilds',
            'Report/PlayerAwardRecommendations',
            'Report/PlayerAwardRecommendationsPage',
            'Report/PlayerAwards',
            'Report/RecentParkAttendees',
            'Report/UnitSummary',
            'SearchService/Event',
            'SearchService/Kingdom',
            'SearchService/Park',
            'SearchService/Player',
            'SearchService/Unit',
            'Unit/GetUnit',
    );

    private const GATEWAY_CLASSES = array(
        'Administration', 'Attendance', 'Authorization', 'AuthorizationGate', 'Banner', 'Award', 'Calendar',
        'DataSet', 'EraPhoeniceService', 'Event', 'Game', 'Heraldry', 'IdpIntegration', 'Kingdom', 'LiveService',
        'Map', 'Park', 'Player', 'Principality', 'Report', 'SearchService', 'Tournament', 'Treasury', 'Unit',
        'WeatherService',
    );

    public static function setUpBeforeClass(): void
    {
        if (!class_exists('JsonServer')) {
            require_once ORK3_ROOT . '/system/lib/system/class.JsonServer.php';
        }
    }

    public function testInternalHelpersAreHidden(): void
    {
        $hidden = array(
            'Authorization/CreateSession', 'Authorization/RotateSession', 'Authorization/ValidateSessionByToken',
            'Authorization/ListSessionsForToken', 'Authorization/HasAuthority', 'Authorization/HasUnitOfficerAuthority',
            'Authorization/IsAuthorized', 'Player/SaveDietaryPreferences', 'Player/GetDietaryPreferences',
            'Player/DismissWhatsNew', 'Player/CheckUsernameAvailable', 'Administration/PurgeLogs',
            'Kingdom/FlushAllCaches',
            // Beltline self-service + handshake (spec §12): internal domain/lib helpers.
            'Beltline/request', 'Beltline/confirm', 'Beltline/decline', 'Beltline/withdraw', 'Beltline/end',
            'Beltline/options', 'Beltline/forPlayer', 'Beltline/pendingFor', 'Beltline/onMerge',
            'Beltline/sponsorRanks', 'Beltline/pendingIncomingCount',
            'Notification/AddWithId', 'Notification/Retire',
            'Award/sqlProtegePredicate', 'Award/sqlProtegePeerage', 'Award/sqlProtegeOrder', 'Award/ProtegePeerageLabels',
            'Award/BeltlineSponsorMatrix', 'Award/BeltlineSelfServiceRanks', 'Award/BeltlineSponsorRanksFor',
            'Award/BeltlineSponsorIneligibleText',
        );
        foreach ($hidden as $call) {
            [$class, $method] = explode('/', $call);
            $this->assertTrue(method_exists($class, $method), "$call should exist (test is stale otherwise)");
            $this->assertFalse(JsonServer::IsExposed($class, $method), "$call must not be reachable through the gateway");
        }
    }

    public function testServiceMethodsStayExposed(): void
    {
        foreach (self::OBSERVED_IN_PRODUCTION as $call) {
            [$class, $method] = explode('/', $call);
            $this->assertTrue(JsonServer::IsExposed($class, $method), "$call is used by live clients and must stay exposed");
        }
    }

    public function testNonMethodsAndMagicAreRefused(): void
    {
        $this->assertFalse(JsonServer::IsExposed('Player', '__construct'));
        $this->assertFalse(JsonServer::IsExposed('Player', 'NoSuchMethod'));
        $this->assertFalse(JsonServer::IsExposed('NoSuchClass', 'GetPlayer'));
        $this->assertFalse(JsonServer::IsExposed('', ''));
    }

    public function testEveryHiddenMethodLacksARequestArray(): void
    {
        // Sanity check on the convention: nothing with a $request first parameter is hidden.
        foreach (self::GATEWAY_CLASSES as $class) {
            if (!class_exists($class)) {
                continue;
            }
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $rm) {
                $params = $rm->getParameters();
                if (count($params) > 0 && $params[0]->getName() === 'request') {
                    $this->assertTrue(JsonServer::IsExposed($class, $rm->getName()), "$class/{$rm->getName()} takes \$request and must be exposed");
                }
            }
        }
    }
}
