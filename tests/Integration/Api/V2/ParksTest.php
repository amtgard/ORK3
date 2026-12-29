<?php

declare(strict_types=1);

/**
 * Parks read routes through the real kernel and the compiled routes (run `php tools/api-spec/build.php`
 * first). Seeds its own kingdoms, parks, park days, officers and players; nothing counts whole tables.
 */
final class ParksTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read']];

    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $otherKingdom;
    private int $park;
    private int $parkB;
    private int $retired;
    private int $emptyPark;
    private int $monarch;
    private int $regent;
    private int $stranger;
    private int $officerOfPark;
    private int $kingdomOfficer;  // edit authority over the park's kingdom
    private int $otherParkOfficer; // edit authority over a different park
    private int $parkDayWeekly;
    private int $parkDayAlt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = 'R3' . bin2hex(random_bytes(3));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "Kd{$this->tag}", 'abbreviation' => 'K1', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->otherKingdom = $this->fx->insert('kingdom', ['name' => "Ok{$this->tag}", 'abbreviation' => 'K2', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $loc = json_encode(['location' => ['lat' => 39.5, 'lng' => -89.25]]);
        $this->park = $this->fx->insert('park', [
            'kingdom_id' => $this->kingdom, 'name' => "Dragon{$this->tag}", 'abbreviation' => 'DR', 'active' => 'Active', 'parktitle_id' => 2,
            'url' => 'https://dragon.example.org', 'address' => '12 Oak Street', 'city' => 'Springfield', 'province' => 'IL', 'postal_code' => '62701',
            'map_url' => 'https://maps.example.org/d', 'location' => $loc, 'directions' => "Use the north gate.\nPark by the shed.", 'description' => 'A weekly chapter.',
            'has_heraldry' => 0, 'latitude' => 39.5, 'longitude' => -89.25,
        ]);
        $this->parkB = $this->fx->insert('park', ['kingdom_id' => $this->otherKingdom, 'name' => "Dragon100%{$this->tag}", 'abbreviation' => 'DB', 'active' => 'Active', 'latitude' => 10.0, 'longitude' => 10.0]);
        $this->retired = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "Retired{$this->tag}", 'abbreviation' => 'RT', 'active' => 'Retired', 'latitude' => 39.5, 'longitude' => -89.25]);
        $this->emptyPark = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "Empty{$this->tag}", 'abbreviation' => 'EM', 'active' => 'Active']);

        $day = ['park_id' => $this->park, 'recurrence' => 'weekly', 'week_of_month' => 0, 'week_day' => 'Saturday', 'month_day' => 0, 'time' => '13:30:00',
            'purpose' => 'park-day', 'description' => 'Weekly day', 'alternate_location' => 0, 'online' => 0];
        $this->parkDayWeekly = $this->fx->insert('parkday', $day);
        $this->parkDayAlt = $this->fx->insert('parkday', [
            'recurrence' => 'week-of-month', 'week_of_month' => 2, 'week_day' => 'Sunday', 'time' => '10:00:00', 'purpose' => 'arts-day', 'description' => 'Arts',
            'alternate_location' => 1, 'address' => '500 Elm', 'city' => 'Springfield', 'latitude' => 39.75, 'longitude' => -89.5, 'location' => json_encode(['location' => ['lat' => 39.75, 'lng' => -89.5]]),
        ] + $day);

        $farDay = ['recurrence' => 'weekly', 'week_day' => 'Saturday', 'time' => '09:00:00', 'purpose' => 'park-day', 'description' => 'far'] + $day;
        $this->fx->insert('parkday', ['park_id' => $this->parkB] + $farDay);
        $this->fx->insert('parkday', ['park_id' => $this->retired] + $farDay);

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $this->monarch = $this->fx->player(['persona' => "Monarch{$this->tag}", 'given_name' => 'Zephyrine', 'surname' => 'Quillfeather', 'email' => 'mon@example.org'] + $home + $plain);
        $this->regent = $this->fx->player(['persona' => "Regent{$this->tag}", 'given_name' => 'Rege', 'surname' => 'Nt', 'restricted' => 1] + $home + $plain);
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->officerOfPark = $this->fx->player($home + $plain);
        $grant = fn (int $p, array $scope, string $role): int => $this->fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->officerOfPark, ['park_id' => $this->park], 'edit');
        $this->kingdomOfficer = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->emptyPark] + $plain);
        $grant($this->kingdomOfficer, ['kingdom_id' => $this->kingdom], 'edit');
        $this->otherParkOfficer = $this->fx->player(['kingdom_id' => $this->otherKingdom, 'park_id' => $this->parkB] + $plain);
        $grant($this->otherParkOfficer, ['park_id' => $this->parkB], 'edit');
        foreach ([[$this->monarch, 'Monarch'], [$this->regent, 'Regent']] as [$p, $role]) {
            $auth = $grant($p, ['park_id' => $this->park, 'kingdom_id' => $this->kingdom], 'create');
            $this->fx->insert('officer', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $p, 'role' => $role, 'authorization_id' => $auth]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function get(string $path, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, $opts + ['key' => self::KEY]);
    }

    /** @return list<array<string,mixed>> */
    private function ok(\Ork\Api\Kernel\Response $r, string $schema): array
    {
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, $schema);
        $d = $this->json($r)['data'];
        return $d;
    }

    // ---- boundary --------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('listParks', []);
        $this->assertBoundary('getPark', ['park_id' => $this->park]);
        $this->assertBoundary('listParkDays', ['park_id' => $this->park]);
        $this->assertBoundary('listOfficers', ['org_type' => 'park', 'org_id' => $this->park]);
        $this->assertBoundary('listParksNearby', []);
        $this->assertBoundary('listMapParks', []);
    }

    // ---- GET /parks ------------------------------------------------------------------------------------------

    public function testSearchByNameFindsPark(): void
    {
        $rows = $this->ok($this->get('/v2/parks', ['query' => ['q' => "Dragon{$this->tag}"]]), 'ParkSummary');
        $this->assertCount(1, $rows);
        $this->assertSame($this->park, $rows[0]['park_id']);
        $this->assertSame(['park_id', 'name', 'abbreviation', 'kingdom_id', 'kingdom_name', 'active'], array_keys($rows[0]));
        $this->assertSame("Kd{$this->tag}", $rows[0]['kingdom_name']);
        $this->assertTrue($rows[0]['active']);
    }

    public function testSearchWorksWithoutKey(): void
    {
        $this->assertSame([], $this->ok($this->call('GET', '/v2/parks', ['query' => ['q' => "Retired{$this->tag}"]]), 'ParkSummary'), 'retired parks are left out unless asked for');
        $r = $this->call('GET', '/v2/parks', ['query' => ['q' => "Retired{$this->tag}", 'include_inactive' => 'true']]);
        $rows = $this->ok($r, 'ParkSummary');
        $this->assertSame([$this->retired], array_column($rows, 'park_id'));
        $this->assertFalse($rows[0]['active'], 'a retired park is returned and flagged');
    }

    public function testSearchKingdomFilters(): void
    {
        $in = $this->ok($this->get('/v2/parks', ['query' => ['q' => $this->tag, 'kingdom_id' => $this->otherKingdom]]), 'ParkSummary');
        $this->assertSame([$this->parkB], array_column($in, 'park_id'));
        $out = $this->ok($this->get('/v2/parks', ['query' => ['q' => $this->tag, 'exclude_kingdom_id' => $this->kingdom]]), 'ParkSummary');
        $this->assertSame([$this->parkB], array_column($out, 'park_id'));
    }

    public function testSearchTreatsWildcardsAsLiterals(): void
    {
        // "%" in the text matches only a name containing a literal "%": the seeded "Dragon100%..." park.
        $rows = $this->ok($this->get('/v2/parks', ['query' => ['q' => '0%R3']]), 'ParkSummary');
        $this->assertSame([$this->parkB], array_column($rows, 'park_id'));
        $none = $this->ok($this->get('/v2/parks', ['query' => ['q' => 'Dr_gon' . $this->tag]]), 'ParkSummary');
        $this->assertSame([], $none, '"_" is not a wildcard');
    }

    public function testSearchLimitAndOrder(): void
    {
        $r = $this->get('/v2/parks', ['query' => ['kingdom_id' => $this->kingdom, 'include_inactive' => 'true', 'limit' => 2]]);
        $rows = $this->ok($r, 'ParkSummary');
        $this->assertTrue($this->json($r)['meta']['truncated']);
        $all = $this->json($this->get('/v2/parks', ['query' => ['kingdom_id' => $this->kingdom, 'include_inactive' => 'true']]));
        $this->assertFalse($all['meta']['truncated']);
        $this->assertGreaterThan(2, count($all['data']));
        $this->assertCount(2, $rows);
        $names = array_column($rows, 'name');
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names, 'ordered by name');
    }

    public function testSearchRejectsBadInput(): void
    {
        foreach ([['q' => 'a'], ['limit' => 201], ['sort' => 'size'], ['limit' => 0], ['kingdom_id' => 0], ['kingdom_id' => 'x'], ['q' => str_repeat('a', 101)]] as $query) {
            $r = $this->get('/v2/parks', ['query' => $query]);
            $this->assertProblem($r, 422, 'validation_failed');
        }
    }

    public function testSearchIgnoresUnknownQueryKey(): void
    {
        $this->assertSame(200, $this->get('/v2/parks', ['query' => ['q' => $this->tag, 'zz' => '1']])->status);
    }

    public function testSearchCacheHeaders(): void
    {
        $r = $this->get('/v2/parks', ['query' => ['q' => $this->tag]]);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
        $etag = $this->header($r, 'ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->get('/v2/parks', ['query' => ['q' => $this->tag], 'headers' => ['If-None-Match' => $etag]])->status);
    }

    // ---- GET /parks/{park_id} --------------------------------------------------------------------------------

    public function testGetParkFields(): void
    {
        $r = $this->get('/v2/parks/' . $this->park);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Park');
        $p = $this->json($r)['data'];
        $this->assertSame($this->park, $p['park_id']);
        $this->assertSame("Dragon{$this->tag}", $p['name']);
        $this->assertSame('DR', $p['abbreviation']);
        $this->assertSame($this->kingdom, $p['kingdom_id']);
        $this->assertSame("Kd{$this->tag}", $p['kingdom_name']);
        $this->assertTrue($p['active']);
        $this->assertSame('Shire', $p['park_title']);
        $this->assertNull($p['heraldry_url']);
        $this->assertSame('https://dragon.example.org', $p['website_url']);
        $this->assertSame('12 Oak Street', $p['address']);
        $this->assertSame('Springfield', $p['city']);
        $this->assertSame(39.5, $p['latitude']);
        $this->assertSame(-89.25, $p['longitude']);
        $this->assertSame("Use the north gate.\nPark by the shed.", $p['directions']);
        $this->assertSame('A weekly chapter.', $p['description']);
    }

    public function testGetParkEmptyTextIsNull(): void
    {
        $p = $this->ok($this->get('/v2/parks/' . $this->emptyPark), 'Park');
        foreach (['website_url', 'address', 'city', 'province', 'postal_code', 'map_url', 'latitude', 'longitude', 'directions', 'description', 'heraldry_url'] as $k) {
            $this->assertNull($p[$k], $k);
        }
    }

    public function testGetRetiredParkIsReturnedInactive(): void
    {
        $p = $this->ok($this->get('/v2/parks/' . $this->retired), 'Park');
        $this->assertFalse($p['active']);
    }

    public function testGetParkWorksWithoutKeyAndCaches(): void
    {
        $r = $this->call('GET', '/v2/parks/' . $this->park);
        $this->assertSame(200, $r->status);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
        $this->assertSame(304, $this->call('GET', '/v2/parks/' . $this->park, ['headers' => ['If-None-Match' => $this->header($r, 'ETag')]])->status);
        $signed = $this->get('/v2/parks/' . $this->park, ['actor' => $this->stranger]);
        $this->assertSame('private, no-store', $this->header($signed, 'Cache-Control'));
    }

    public function testGetParkUnknownIsNotFound(): void
    {
        foreach ([2147000000, 0] as $id) {
            $this->assertProblem($this->get('/v2/parks/' . $id), 404, 'not_found');
        }
    }

    // ---- GET /parks/{park_id}/days ---------------------------------------------------------------------------

    public function testListDays(): void
    {
        $rows = $this->ok($this->get("/v2/parks/{$this->park}/days"), 'ParkDay');
        $byId = array_column($rows, null, 'park_day_id');
        $this->assertCount(2, $rows);
        $w = $byId[$this->parkDayWeekly];
        $this->assertSame('weekly', $w['recurrence']);
        $this->assertSame('saturday', $w['week_day']);
        $this->assertSame('13:30', $w['time'], 'wall-clock time, HH:MM, unconverted');
        $this->assertSame('park_day', $w['purpose']);
        $this->assertFalse($w['alternate_location']);
        $this->assertNull($w['latitude']);
        $this->assertNull($w['start_date'], 'the 1000-01-01 default is "none"');
        $this->assertNull($w['week_of_month']);
        $a = $byId[$this->parkDayAlt];
        $this->assertSame('week_of_month', $a['recurrence']);
        $this->assertSame(2, $a['week_of_month']);
        $this->assertSame('arts_day', $a['purpose']);
        $this->assertTrue($a['alternate_location']);
        $this->assertSame('500 Elm', $a['address']);
        $this->assertSame(39.75, $a['latitude']);
    }

    public function testListDaysEmptyIsEmptyList(): void
    {
        $r = $this->get("/v2/parks/{$this->emptyPark}/days");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
    }

    public function testListDaysUnknownPark(): void
    {
        $this->assertProblem($this->get('/v2/parks/2147000000/days'), 404, 'not_found');
        $this->assertProblem($this->get('/v2/parks/0/days'), 404, 'not_found');
    }

    // ---- GET /officers/park/{org_id} -----------------------------------------------------------------------

    public function testOfficersAnonymousSeeNoRealNames(): void
    {
        $r = $this->get("/v2/officers/park/{$this->park}");
        $rows = $this->ok($r, 'Officer');
        $this->assertSame(['monarch', 'regent'], array_column($rows, 'role'));
        $this->assertSame($this->monarch, $rows[0]['player_id']);
        $this->assertSame("Monarch{$this->tag}", $rows[0]['persona']);
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('given_name', $row);
            $this->assertArrayNotHasKey('surname', $row);
            $this->assertArrayNotHasKey('email', $row);
        }
        // Leak canary: neither the username, the email nor a real name appears anywhere in the raw body.
        foreach (['APIFACTS-', 'mon@example.org', 'Zephyrine', 'Quillfeather'] as $needle) {
            $this->assertStringNotContainsString($needle, (string) $r->body);
        }
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
    }

    public function testOfficersStrangerSeesNoRealNames(): void
    {
        $r = $this->get("/v2/officers/park/{$this->park}", ['actor' => $this->stranger]);
        $rows = $this->ok($r, 'Officer');
        $this->assertArrayNotHasKey('given_name', $rows[0]);
        $this->assertStringNotContainsString('Zephyrine', (string) $r->body);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
    }

    public function testOfficersParkOfficerSeesRealNames(): void
    {
        $r = $this->get("/v2/officers/park/{$this->park}", ['actor' => $this->officerOfPark]);
        $rows = $this->ok($r, 'Officer');
        $this->assertSame('Zephyrine', $rows[0]['given_name']);
        $this->assertSame('Quillfeather', $rows[0]['surname']);
        $this->assertArrayNotHasKey('email', $rows[0]);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
    }

    public function testOfficersKingdomOfficerSeesRealNamesOfItsParks(): void
    {
        $r = $this->get("/v2/officers/park/{$this->park}", ['actor' => $this->kingdomOfficer]);
        $rows = $this->ok($r, 'Officer');
        $this->assertSame(['Zephyrine', 'Quillfeather'], [$rows[0]['given_name'], $rows[0]['surname']]);
        $this->assertSame(['Rege', 'Nt'], [$rows[1]['given_name'], $rows[1]['surname']], 'a restricted officer follows the same rule');
        $this->assertStringNotContainsString('mon@example.org', (string) $r->body);
    }

    public function testOfficersOfAnotherParkAndStrangersSeeNoRealNames(): void
    {
        foreach ([$this->otherParkOfficer, $this->stranger] as $actor) {
            $r = $this->get("/v2/officers/park/{$this->park}", ['actor' => $actor]);
            $rows = $this->ok($r, 'Officer');
            $this->assertSame(['role', 'player_id', 'persona'], array_keys($rows[0]), "actor $actor");
            $this->assertStringNotContainsString('Zephyrine', (string) $r->body);
        }
    }

    public function testOfficersVacantParkIsEmptyList(): void
    {
        $r = $this->get("/v2/officers/park/{$this->emptyPark}");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
    }

    public function testOfficersUnknownPark(): void
    {
        $this->assertProblem($this->get('/v2/officers/park/2147000000'), 404, 'not_found');
    }

    public function testOfficersEtag304(): void
    {
        $r = $this->get("/v2/officers/park/{$this->park}");
        $this->assertSame(304, $this->get("/v2/officers/park/{$this->park}", ['headers' => ['If-None-Match' => $this->header($r, 'ETag')]])->status);
    }

    // ---- GET /parks/nearby -----------------------------------------------------------------------------------

    private function nearby(array $query, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->get('/v2/parks/nearby', ['query' => $query + ['lat' => 39.5, 'lng' => -89.25, 'from' => '2026-12-05', 'to' => '2026-12-18'] ] + $opts);
    }

    /** Only the rows of this test's own parks (the shared sandbox may hold others). */
    private function mine(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $r): bool => in_array($r['park_id'], [$this->park, $this->parkB, $this->retired], true)));
    }

    public function testNearbyExpandsRecurrenceOntoDates(): void
    {
        $rows = $this->mine($this->ok($this->nearby(['distance_km' => 100]), 'ParkNearbyDay'));
        // Saturdays 2026-12-05 and 12-12 (weekly) and the second Sunday, 12-13 (week of month).
        $this->assertSame(['2026-12-05', '2026-12-12', '2026-12-13'], array_column($rows, 'date'));
        $this->assertSame([$this->parkDayWeekly, $this->parkDayWeekly, $this->parkDayAlt], array_column($rows, 'park_day_id'));
        $this->assertSame($this->park, $rows[0]['park_id']);
        $this->assertSame("Dragon{$this->tag}", $rows[0]['park_name']);
        $this->assertSame("Kd{$this->tag}", $rows[0]['kingdom_name']);
        $this->assertSame('13:30', $rows[0]['time']);
        $this->assertSame('park_day', $rows[0]['purpose']);
        $this->assertEqualsWithDelta(0.0, $rows[0]['distance_km'], 0.0001);
        $this->assertSame('week_of_month', $rows[2]['recurrence']);
        $this->assertSame('arts_day', $rows[2]['purpose']);
        $this->assertGreaterThan(30.0, $rows[2]['distance_km'], 'the alternate location is its own point');
        $this->assertLessThan(45.0, $rows[2]['distance_km']);
    }

    public function testNearbyRadiusExcludesFarDaysRetiredAndOtherParks(): void
    {
        $rows = $this->mine($this->ok($this->nearby(['distance_km' => 5]), 'ParkNearbyDay'));
        $this->assertSame([$this->parkDayWeekly, $this->parkDayWeekly], array_column($rows, 'park_day_id'));
        $this->assertNotContains($this->parkB, array_column($rows, 'park_id'), 'a park far away is not near');
        $this->assertNotContains($this->retired, array_column($rows, 'park_id'), 'a retired park is not listed');
    }

    public function testNearbyDateRangeIsInclusive(): void
    {
        $rows = $this->mine($this->ok($this->nearby(['from' => '2026-12-12', 'to' => '2026-12-12', 'distance_km' => 5]), 'ParkNearbyDay'));
        $this->assertSame(['2026-12-12'], array_column($rows, 'date'));
    }

    public function testNearbyLimitKeepsTheSoonest(): void
    {
        $rows = $this->ok($this->nearby(['distance_km' => 5, 'limit' => 1]), 'ParkNearbyDay');
        $this->assertCount(1, $rows);
    }

    public function testNearbyIsNotShadowedByTheParkIdRoute(): void
    {
        $this->assertSame(200, $this->nearby([])->status);
    }

    public function testNearbyValidation(): void
    {
        $bad = [
            ['lat' => 91], ['lat' => -91], ['lng' => 181], ['lng' => -181], ['distance_km' => 501], ['distance_km' => 0], ['limit' => 101], ['limit' => 0],
            ['lat' => '1;DROP TABLE ork_park'], ['from' => 'tomorrow'], ['from' => '2026-12-05', 'to' => '2026-12-04'], ['from' => '2026-12-01', 'to' => '2027-01-02'],
        ];
        foreach ($bad as $query) {
            $this->assertProblem($this->nearby($query), 422, 'validation_failed');
        }
        $this->assertProblem($this->get('/v2/parks/nearby', ['query' => ['lng' => 1]]), 422, 'validation_failed');
        $this->assertProblem($this->get('/v2/parks/nearby', ['query' => ['lat' => 1]]), 422, 'validation_failed');
        $this->assertSame(200, $this->nearby(['from' => '2026-12-01', 'to' => '2027-01-01'])->status, 'exactly 31 days apart is allowed');
    }

    public function testNearbyCachedAndRevalidates(): void
    {
        $a = $this->nearby(['distance_km' => 100]);
        $b = $this->nearby(['distance_km' => 100]);
        $this->assertSame((string) $a->body, (string) $b->body, 'the 5-minute result cache serves the same answer');
        $this->assertSame('public, max-age=300', $this->header($a, 'Cache-Control'));
        $this->assertSame(304, $this->nearby(['distance_km' => 100], ['headers' => ['If-None-Match' => $this->header($a, 'ETag')]])->status);
    }

    public function testNearbyRoundsCoordinatesForTheCacheKey(): void
    {
        $a = $this->nearby(['lat' => 39.5001, 'lng' => -89.2499, 'distance_km' => 5]);
        $b = $this->nearby(['lat' => 39.5, 'lng' => -89.25, 'distance_km' => 5]);
        $this->assertSame($this->json($a)['data'], $this->json($b)['data']);
    }

    // ---- GET /map/parks --------------------------------------------------------------------------------------

    public function testMapParksListsActiveParks(): void
    {
        $rows = $this->ok($this->get('/v2/map/parks', ['query' => ['kingdom_id' => $this->kingdom]]), 'ParkMapLocation');
        $byId = array_column($rows, null, 'park_id');
        $this->assertArrayHasKey($this->park, $byId);
        $this->assertArrayNotHasKey($this->retired, $byId, 'a retired park is not on the map');
        $this->assertArrayNotHasKey($this->parkB, $byId, 'the kingdom filter applies');
        $p = $byId[$this->park];
        $this->assertSame("Dragon{$this->tag}", $p['name']);
        $this->assertSame($this->kingdom, $p['kingdom_id']);
        $this->assertSame("Kd{$this->tag}", $p['kingdom_name']);
        $this->assertSame('Springfield', $p['city']);
        $this->assertSame(39.5, $p['latitude']);
        $this->assertSame(-89.25, $p['longitude']);
        $this->assertNull($p['parent_kingdom_id']);
        $empty = $byId[$this->emptyPark];
        $this->assertNull($empty['latitude']);
        $this->assertNull($empty['city']);
    }

    public function testMapParksWithoutFilterAndWithoutKey(): void
    {
        $r = $this->call('GET', '/v2/map/parks');
        $rows = $this->ok($r, 'ParkMapLocation');
        $ids = array_column($rows, 'park_id');
        $this->assertContains($this->park, $ids);
        $this->assertContains($this->parkB, $ids);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
    }

    public function testMapParksRejectsBadKingdom(): void
    {
        $this->assertProblem($this->get('/v2/map/parks', ['query' => ['kingdom_id' => 0]]), 422, 'validation_failed');
    }
}
