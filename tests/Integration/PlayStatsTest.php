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
        if ($r === false || $r->size() < 3) {
            $this->markTestSkipped('The play search tally migration is not applied.');
        }
        $this->clean();
        $DB->Execute("INSERT INTO " . DB_PREFIX . "park (park_id, name, active, latitude, longitude) VALUES (" . self::PARK_ID . ", 'Play Test Park', 'Active', 10.0, 10.0)");
        $this->stats = new PlayStats();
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
        foreach (['play_search_tally', 'play_click_tally', 'play_gap_tally'] as $t) {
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
