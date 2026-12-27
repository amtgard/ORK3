<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PlayStats: the public counter behind the Park Search Activity report. */
final class PlayStatsTest extends TestCase
{
    private const PARK_ID = 990271;
    private PlayStats $stats;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        global $DB;
        $r = $DB->query("SHOW TABLES LIKE '" . DB_PREFIX . "play_%_tally'");
        if ($r === false || $r->size() < 3 || $DB->query("SHOW TABLES LIKE '" . DB_PREFIX . "play_area'")->size() < 1) {
            $this->markTestSkipped('The play search tally migration is not applied.');
        }
        $this->clean();
        $DB->Execute("INSERT INTO " . DB_PREFIX . "park (park_id, name, active, latitude, longitude) VALUES (" . self::PARK_ID . ", 'Play Test Park', 'Active', 10.0, 10.0)");
        // Stands in for Google; each test sets what it answers.
        $this->stats = new class () extends PlayStats {
            public string $reply = '';
            public int $lookups = 0;

            protected function reverseGeocode(float $latitude, float $longitude): string
            {
                $this->lookups++;
                return $this->reply;
            }
        };
    }

    protected function tearDown(): void
    {
        if (isset($this->stats)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        global $DB;
        $DB->Clear();
        foreach (['play_search_tally', 'play_click_tally', 'play_gap_tally', 'play_area'] as $t) {
            $DB->Execute('DELETE FROM ' . DB_PREFIX . $t);
        }
        $DB->Execute('DELETE FROM ' . DB_PREFIX . 'park WHERE park_id = ' . self::PARK_ID);
    }

    private function step(string $step, string $method = 'typed', array $more = []): array
    {
        return $this->stats->Record($more + ['step' => $step, 'method' => $method]);
    }

    public function testSearchesAreSortedIntoOutcomes(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->step('started');
        }
        $this->step('success');
        $this->step('success');
        $this->step('success');
        $this->step('clicked');
        $this->step('place_not_found');
        $this->step('started', 'geolocation');
        $this->step('location_denied', 'geolocation');

        $s = $this->stats->Summary(7);
        $this->assertSame([7, 3, 1, 2, 2, 2], array_map(fn ($k) => $s['Total'][$k], ['started', 'success', 'clicked', 'no_click', 'failed', 'left_early']));
        $this->assertSame(1, $s['Methods']['geolocation']['location_denied']);
        $this->assertCount(1, $s['Daily']);
    }

    public function testEmptyAreasAreRoundedAndNamedByNearestPark(): void
    {
        $this->step('no_results', 'typed', ['latitude' => '10.5123', 'longitude' => '10.0444']);
        $this->step('no_results', 'typed', ['latitude' => '10.4912', 'longitude' => '9.9801']);
        $gaps = $this->stats->Summary(7)['Gaps'];
        $this->assertCount(1, $gaps);
        $this->assertSame([10.5, 10.0, 2, 'Play Test Park'], [$gaps[0]['Latitude'], $gaps[0]['Longitude'], $gaps[0]['Searches'], $gaps[0]['ParkName']]);
        $this->assertEqualsWithDelta(34.5, $gaps[0]['Miles'], 0.5);
    }

    private static function reply(array ...$results): string
    {
        $out = [];
        foreach ($results as $parts) {
            $components = [];
            foreach ($parts as $type => $name) {
                $components[] = ['long_name' => $name, 'short_name' => $name, 'types' => [$type, 'political']];
            }
            $out[] = ['address_components' => $components];
        }
        return json_encode(['status' => $out ? 'OK' : 'ZERO_RESULTS', 'results' => $out]);
    }

    public function testEmptyAreasAreNamedOnceAndSamePlacesJoined(): void
    {
        $this->stats->reply = self::reply(
            ['route' => 'Forest Road', 'administrative_area_level_2' => 'Teton County', 'administrative_area_level_1' => 'Wyoming'],
            ['postal_code' => '83001', 'locality' => 'Jackson', 'administrative_area_level_1' => 'Wyoming']
        );
        $this->step('no_results', 'typed', ['latitude' => '43.5', 'longitude' => '-110.8']);
        $this->step('no_results', 'typed', ['latitude' => '43.4', 'longitude' => '-110.8']);
        $this->stats->Summary(7);
        $gaps = $this->stats->Summary(7)['Gaps'];
        $this->assertCount(1, $gaps);
        $this->assertSame(['Jackson', 'Wyoming', '83001', 2], [$gaps[0]['City'], $gaps[0]['Province'], $gaps[0]['PostalCode'], $gaps[0]['Searches']]);
        $this->assertSame(2, $this->stats->lookups, 'each area is looked up once, then remembered');
    }

    public function testAFailedLookupIsTriedAgainAndAnUnnamedPlaceIsNot(): void
    {
        $this->step('no_results', 'typed', ['latitude' => '0.1', 'longitude' => '0.1']);
        $this->step('no_results', 'typed', ['latitude' => '0.2', 'longitude' => '0.1']);
        $this->stats->reply = '{"status":"OVER_QUERY_LIMIT"}';
        $this->assertNull($this->stats->Summary(7)['Gaps'][0]['City']);
        $this->assertSame(1, $this->stats->lookups, 'stops asking once Google refuses');
        $this->stats->reply = self::reply();
        $this->assertCount(2, $this->stats->Summary(7)['Gaps'], 'unnamed areas are not joined together');
        $this->stats->Summary(7);
        $this->assertSame(3, $this->stats->lookups);
    }

    public function testACountyStandsInWhereThereIsNoCity(): void
    {
        $this->assertSame(
            ['City' => 'Teton County', 'Province' => 'Wyoming', 'PostalCode' => ''],
            PlayStats::PlaceFromGeocode(self::reply(['administrative_area_level_2' => 'Teton County', 'administrative_area_level_1' => 'Wyoming']))
        );
        $this->assertNull(PlayStats::PlaceFromGeocode(''));
    }

    public function testLocationIsNotKeptWhenParksAreFound(): void
    {
        $this->step('success', 'typed', ['latitude' => '10.5', 'longitude' => '10.0']);
        $this->assertSame([], $this->stats->Summary(7)['Gaps']);
    }

    public function testClicksAreCountedPerParkAndUnknownParksIgnored(): void
    {
        foreach (['map_pin', 'directions', 'directions'] as $type) {
            $this->stats->Record(['step' => 'park_click', 'click' => $type, 'park' => (string) self::PARK_ID]);
        }
        $this->stats->Record(['step' => 'park_click', 'click' => 'map_pin', 'park' => '990272']);
        $parks = $this->stats->Summary(7)['Parks'];
        $this->assertCount(1, $parks);
        $this->assertSame([3, 1, 2], [$parks[0]['Total'], $parks[0]['map_pin'], $parks[0]['directions']]);
    }

    public function testTheJsonServicePassesEveryValueThrough(): void
    {
        if (!class_exists('JsonServer')) {
            require_once ORK3_ROOT . '/system/lib/system/class.JsonServer.php';
        }
        $sent = array_keys((new JsonServer(['PlayStats']))->GetCallDefinition('PlayStats', 'Record0'));
        sort($sent);
        $this->assertSame(['click', 'latitude', 'longitude', 'method', 'park', 'step'], $sent);
    }

    #[DataProvider('badRequests')]
    public function testAnythingUnexpectedIsRefused(array $request): void
    {
        $this->assertNotSame(0, $this->stats->Record($request)['Status']);
        $this->assertSame(0, $this->stats->Summary(7)['Total']['started']);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badRequests(): array
    {
        return [
            'nothing'      => [[]],
            'step'         => [['step' => 'other', 'method' => 'typed']],
            'method'       => [['step' => 'started', 'method' => "x' OR 1"]],
            'step list'    => [['step' => ['started'], 'method' => 'typed']],
            'click type'   => [['step' => 'park_click', 'click' => 'other', 'park' => '1']],
            'park id'      => [['step' => 'park_click', 'click' => 'map_pin', 'park' => '1 or 1']],
        ];
    }
}
