<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Park::NearbyParks (the front door's park finder): input is forced to bounded
 * numbers, and the answer is whole parks, nearest first, inside the radius.
 */
final class ParkNearbyParksTest extends TestCase
{
    private Park $park;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->park = new Park();
    }

    private function refused(array $r): bool
    {
        return (int) ($r['Status']['Status'] ?? 0) !== 0 && ($r['Parks'] ?? null) === [];
    }

    public function testCoordinatesMustBeNumbersOnTheGlobe(): void
    {
        $this->assertTrue($this->refused($this->park->NearbyParks([])));
        $this->assertTrue($this->refused($this->park->NearbyParks(['latitude' => 'north', 'longitude' => -75])));
        $this->assertTrue($this->refused($this->park->NearbyParks(['latitude' => 45, 'longitude' => '-75 or so'])));
        $this->assertTrue($this->refused($this->park->NearbyParks(['latitude' => 95, 'longitude' => -75])));
        $this->assertTrue($this->refused($this->park->NearbyParks(['latitude' => 45, 'longitude' => 200])));
    }

    public function testDistanceAndLimitMustBeNumbers(): void
    {
        $this->assertTrue($this->refused($this->park->NearbyParks(['latitude' => 45, 'longitude' => -75, 'distance' => 'far'])));
        $this->assertTrue($this->refused($this->park->NearbyParks(['latitude' => 45, 'longitude' => -75, 'limit' => 'all'])));
    }

    public function testParksComeBackNearestFirstInsideTheRadiusAndBounded(): void
    {
        // Somewhere central, with the widest reach and an oversized limit.
        $r = $this->park->NearbyParks(['latitude' => 39.5, 'longitude' => -98.35, 'distance' => 999999, 'limit' => 999999]);
        $this->assertSame(0, (int) $r['Status']['Status']);
        $this->assertLessThanOrEqual(Park::NEARBY_LIMIT_MAX, count($r['Parks']));

        $miles = array_column($r['Parks'], 'DistanceMiles');
        $sorted = $miles;
        sort($sorted);
        $this->assertSame($sorted, $miles, 'nearest first');
        foreach ($r['Parks'] as $p) {
            $this->assertLessThanOrEqual(Park::NEARBY_DISTANCE_MAX, $p['DistanceMiles']);
            $this->assertGreaterThan(0, $p['ParkId']);
            $this->assertArrayHasKey('Next', $p);
            $this->assertArrayHasKey('Weather', $p);
            $this->assertArrayNotHasKey('HasHeraldry', $p);
            // A figure only from FINDER_MIN_PLAYERS up, and a figure means somebody signed in.
            $this->assertTrue($p['RecentPlayers'] === null || $p['RecentPlayers'] >= Park::FINDER_MIN_PLAYERS);
            $this->assertIsBool($p['RecentSignIns']);
            $this->assertTrue($p['RecentPlayers'] === null || $p['RecentSignIns']);
        }
        $this->assertSame(count($r['Parks']), count(array_unique(array_column($r['Parks'], 'ParkId'))), 'one row per park');
    }

    public function testAPointWithNothingNearbyIsAnEmptyAnswerNotAnError(): void
    {
        // The middle of the South Pacific.
        $r = $this->park->NearbyParks(['latitude' => -48.8, 'longitude' => -123.4, 'distance' => 5]);
        $this->assertSame(0, (int) $r['Status']['Status']);
        $this->assertSame([], $r['Parks']);
    }
}
