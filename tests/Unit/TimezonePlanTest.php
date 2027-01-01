<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The rules that decide each row's timezone. No database. */
final class TimezonePlanTest extends TestCase
{
    private const DENVER  = ['address' => 'Somewhere', 'latitude' => 39.7392, 'longitude' => -104.9903];
    private const EL_PASO = ['address' => 'Somewhere', 'latitude' => 31.7619, 'longitude' => -106.4850];
    private const DALLAS  = ['address' => 'Somewhere', 'latitude' => 32.7767, 'longitude' => -96.7970];

    private function row(array $with = []): array
    {
        return $with + [
            'name' => 'Test', 'kingdom_id' => 0, 'park_id' => 0, 'at_park_id' => 0,
            'address' => '', 'city' => '', 'province' => '', 'country' => '',
            'latitude' => 0, 'longitude' => 0, 'geometry' => '',
            'timezone' => null, 'timezone_source' => null,
        ];
    }

    private function plan(array $parks = [], array $parkdays = [], array $events = [], array $refresh = [], array $kingdoms = []): array
    {
        $kingdoms += [17 => $this->row(['name' => 'The Kingdom of Crystal Groves'])];
        return (new Timezone())->plan($kingdoms, $parks, $parkdays, $events, $refresh);
    }

    public function testKingdomComesFromItsSeat(): void
    {
        $plan = $this->plan();
        $this->assertSame(['America/New_York', 'seat'], $plan['changes']['kingdom'][17]);
    }

    public function testKingdomIdWithAnotherNameIsSkipped(): void
    {
        $plan = $this->plan(kingdoms: [17 => $this->row(['name' => 'Someone Else'])]);
        $this->assertSame([], $plan['changes']['kingdom']);
        $this->assertCount(1, $plan['skipped']);
    }

    public function testParkUsesCoordinatesThenSingleZoneStateThenKingdom(): void
    {
        $changes = $this->plan([
            1 => $this->row(['kingdom_id' => 17] + self::DENVER),
            2 => $this->row(['kingdom_id' => 17, 'province' => 'california']),
            3 => $this->row(['kingdom_id' => 17, 'province' => 'TX']),
        ])['changes']['park'];
        $this->assertSame(['America/Denver', 'site'], $changes[1]);
        $this->assertSame(['America/Los_Angeles', 'state'], $changes[2]);
        $this->assertSame(['America/New_York', 'kingdom'], $changes[3], 'Texas has two timezones');
    }

    public function testEventUsesSiteThenParkThenKingdom(): void
    {
        $parks = [5 => $this->row(['kingdom_id' => 17] + self::DALLAS), 6 => $this->row(['kingdom_id' => 17] + self::DENVER)];
        $plan = $this->plan($parks, [], [
            1 => $this->row(['park_id' => 5, 'city' => 'El Paso', 'province' => 'Texas'] + self::EL_PASO),
            2 => $this->row(['park_id' => 5]),
            3 => $this->row(['park_id' => 5, 'at_park_id' => 6]),
            4 => $this->row(['kingdom_id' => 17]),
            5 => $this->row(),
        ]);
        $this->assertSame([
            1 => ['America/Denver', 'site'],
            2 => ['America/Chicago', 'park'],
            3 => ['America/Denver', 'park'],
            4 => ['America/New_York', 'kingdom'],
        ], $plan['changes']['event']);
        $this->assertSame([['event', 5, 'Test']], $plan['unresolved']);
    }

    public function testParkDayIsStoredOnlyWhenAwayFromThePark(): void
    {
        $park = [5 => $this->row(['kingdom_id' => 17] + self::DALLAS)];
        $changes = $this->plan($park, [
            1 => $this->row(['park_id' => 5] + self::DALLAS),
            2 => $this->row(['park_id' => 5, 'latitude' => 32.7812] + self::DALLAS),
            3 => $this->row(['park_id' => 5, 'latitude' => 32.8000] + self::DALLAS),
            4 => $this->row(['park_id' => 5, 'city' => 'El Paso'] + self::EL_PASO),
            5 => $this->row(['park_id' => 5]),
        ])['changes']['parkday'];
        $this->assertSame([
            3 => ['America/Chicago', 'site'],   // 2.6 km away: stored although it matches the park
            4 => ['America/Denver', 'site'],
        ], $changes);
    }

    public function testParkDayMovedBackToTheParkIsClearedOnRefresh(): void
    {
        $park = [5 => $this->row(self::DALLAS)];
        $day  = [1 => $this->row(['park_id' => 5, 'timezone' => 'America/Denver', 'timezone_source' => 'site'] + self::DALLAS)];
        $this->assertSame([], $this->plan($park, $day)['changes']['parkday']);
        $this->assertSame([1 => [null, null]], $this->plan($park, $day, [], Timezone::EVERY_KIND)['changes']['parkday']);
    }

    public function testUntrustworthyCoordinatesAreRejected(): void
    {
        $montgomery = ['latitude' => 32.3182314, 'longitude' => -86.902298];
        $this->assertNull(Timezone::siteTimezone($this->row(['address' => '1', 'province' => '1'] + $montgomery))[0]);
        $this->assertNull(Timezone::siteTimezone($this->row(['province' => 'Nevada'] + $montgomery))[0]);
        $this->assertNull(Timezone::siteTimezone($this->row($montgomery))[0], 'left over from a removed address');
        $this->assertSame('America/Chicago', Timezone::siteTimezone($this->row($montgomery), true)[0], 'a park keeps its last known place');
        $this->assertSame('America/Chicago', Timezone::siteTimezone($this->row(['province' => 'Alabama'] + $montgomery))[0]);
        $this->assertSame(
            'Australia/Perth',
            Timezone::siteTimezone($this->row(['province' => 'WA', 'country' => 'Australia', 'latitude' => -31.9523, 'longitude' => 115.8613]))[0],
            'WA is Washington only in the US'
        );
    }

    public function testCoordinatesAreReadFromTheSavedGoogleGeometry(): void
    {
        $geometry = '{"location":{"lat":31.7619,"lng":-106.485},"location_type":"APPROXIMATE"}';
        $response = '{\n "results" : [ { "geometry" : ' . str_replace('"', '\\"', $geometry) . ' } ] }';
        $this->assertSame([31.7619, -106.485], Timezone::coordinates($this->row(['geometry' => $geometry])));
        $this->assertSame([31.7619, -106.485], Timezone::coordinates($this->row(['geometry' => str_replace('"results"', '\\"results\\"', str_replace('"geometry"', '\\"geometry\\"', $response))])));
        $this->assertNull(Timezone::coordinates($this->row(['geometry' => 'null'])));
    }

    public function testStoredTimezonesAreKept(): void
    {
        $manual   = ['timezone' => 'America/Phoenix', 'timezone_source' => 'manual', 'kingdom_id' => 17];
        $fallback = ['timezone' => 'America/New_York', 'timezone_source' => 'kingdom', 'kingdom_id' => 17];
        $parks = [1 => $this->row($manual + self::DENVER), 2 => $this->row($fallback + self::DENVER)];
        $events = [9 => $this->row(['park_id' => 1])];

        $plan = $this->plan($parks, [], $events);
        $this->assertSame([], $plan['changes']['park']);
        $this->assertSame(['America/Phoenix', 'park'], $plan['changes']['event'][9]);

        $this->assertSame([2 => ['America/Denver', 'site']], $this->plan($parks, [], [], Timezone::EVERY_KIND)['changes']['park']);
    }
}
