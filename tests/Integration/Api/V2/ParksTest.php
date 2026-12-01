<?php

declare(strict_types=1);

/**
 * R-03: Parks read routes through the real kernel and the compiled routes (run `php tools/api-spec/build.php`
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
            'has_heraldry' => 0,
        ]);
        $this->parkB = $this->fx->insert('park', ['kingdom_id' => $this->otherKingdom, 'name' => "Dragon100%{$this->tag}", 'abbreviation' => 'DB', 'active' => 'Active']);
        $this->retired = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "Retired{$this->tag}", 'abbreviation' => 'RT', 'active' => 'Retired']);
        $this->emptyPark = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "Empty{$this->tag}", 'abbreviation' => 'EM', 'active' => 'Active']);

        $day = ['park_id' => $this->park, 'recurrence' => 'weekly', 'week_of_month' => 0, 'week_day' => 'Saturday', 'month_day' => 0, 'time' => '13:30:00',
            'purpose' => 'park-day', 'description' => 'Weekly day', 'alternate_location' => 0, 'online' => 0];
        $this->parkDayWeekly = $this->fx->insert('parkday', $day);
        $this->parkDayAlt = $this->fx->insert('parkday', [
            'recurrence' => 'week-of-month', 'week_of_month' => 2, 'week_day' => 'Sunday', 'time' => '10:00:00', 'purpose' => 'arts-day', 'description' => 'Arts',
            'alternate_location' => 1, 'address' => '500 Elm', 'city' => 'Springfield', 'location' => json_encode(['location' => ['lat' => 39.75, 'lng' => -89.5]]),
        ] + $day);

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $this->monarch = $this->fx->player(['persona' => "Monarch{$this->tag}", 'given_name' => 'Zephyrine', 'surname' => 'Quillfeather', 'email' => 'mon@example.org'] + $home + $plain);
        $this->regent = $this->fx->player(['persona' => "Regent{$this->tag}", 'given_name' => 'Rege', 'surname' => 'Nt', 'restricted' => 1] + $home + $plain);
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->officerOfPark = $this->fx->player($home + $plain);
        $grant = fn (int $p, array $scope, string $role): int => $this->fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->officerOfPark, ['park_id' => $this->park], 'edit');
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
        $this->assertBoundary('listParkOfficers', ['park_id' => $this->park]);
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
        $r = $this->call('GET', '/v2/parks', ['query' => ['q' => "Retired{$this->tag}"]]);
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
        $rows = $this->ok($this->get('/v2/parks', ['query' => ['kingdom_id' => $this->kingdom, 'limit' => 2]]), 'ParkSummary');
        $this->assertCount(2, $rows);
        $names = array_column($rows, 'name');
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names, 'ordered by name');
    }

    public function testSearchRejectsBadInput(): void
    {
        foreach ([['q' => 'a'], ['limit' => 101], ['limit' => 0], ['kingdom_id' => 0], ['kingdom_id' => 'x'], ['q' => str_repeat('a', 101)]] as $query) {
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

    // ---- GET /parks/{park_id}/officers -----------------------------------------------------------------------

    public function testOfficersAnonymousSeeNoRealNames(): void
    {
        $r = $this->get("/v2/parks/{$this->park}/officers");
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
        $r = $this->get("/v2/parks/{$this->park}/officers", ['actor' => $this->stranger]);
        $rows = $this->ok($r, 'Officer');
        $this->assertArrayNotHasKey('given_name', $rows[0]);
        $this->assertStringNotContainsString('Zephyrine', (string) $r->body);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
    }

    public function testOfficersParkOfficerSeesRealNames(): void
    {
        $r = $this->get("/v2/parks/{$this->park}/officers", ['actor' => $this->officerOfPark]);
        $rows = $this->ok($r, 'Officer');
        $this->assertSame('Zephyrine', $rows[0]['given_name']);
        $this->assertSame('Quillfeather', $rows[0]['surname']);
        $this->assertArrayNotHasKey('email', $rows[0]);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
    }

    public function testOfficersVacantParkIsEmptyList(): void
    {
        $r = $this->get("/v2/parks/{$this->emptyPark}/officers");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
    }

    public function testOfficersUnknownPark(): void
    {
        $this->assertProblem($this->get('/v2/parks/2147000000/officers'), 404, 'not_found');
    }

    public function testOfficersEtag304(): void
    {
        $r = $this->get("/v2/parks/{$this->park}/officers");
        $this->assertSame(304, $this->get("/v2/parks/{$this->park}/officers", ['headers' => ['If-None-Match' => $this->header($r, 'ETag')]])->status);
    }
}
