<?php

declare(strict_types=1);

/**
 * The signed-in player reports (class-masters, crown-qualified, guilds, qualified-players) and heraldry. Fixtures are the test's own kingdom, park and players; every assertion filters on them.
 */
final class ReportsAwardsTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['reports:read']];
    private const PUB = ['key_type' => 'publishable', 'scopes' => []];

    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $park;
    private int $viewer;
    private int $master;
    private int $crown;
    private int $guilder;
    private int $reeve;
    private int $suspended;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->tag = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "RW$t Realm", 'abbreviation' => 'RW', 'parent_kingdom_id' => 0, 'active' => 'Active', 'has_heraldry' => 1]);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RW$t Grove", 'abbreviation' => 'RG', 'active' => 'Active', 'has_heraldry' => 1]);
        $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RW$t Retired", 'abbreviation' => 'RR', 'active' => 'Retired', 'has_heraldry' => 1]);
        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'active' => 1, 'suspended' => 0, 'is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0, 'has_heraldry' => 1];
        $this->viewer = $this->fx->player(['persona' => "RW$t Viewer"] + $home);
        $this->master = $this->fx->player(['persona' => "RW$t Master"] + $home);
        $this->crown = $this->fx->player(['persona' => "RW$t Crown"] + $home);
        $this->guilder = $this->fx->player(['persona' => "RW$t Guilder"] + $home);
        $this->reeve = $this->fx->player(['persona' => "RW$t Reeve", 'reeve_qualified' => 1, 'reeve_qualified_until' => date('Y-m-d', strtotime('+1 year'))] + $home);
        $this->suspended = $this->fx->player(['persona' => "RW$t Susp", 'suspended' => 1, 'reeve_qualified' => 1, 'reeve_qualified_until' => date('Y-m-d', strtotime('+1 year'))] + $home);
        foreach ([$this->master, $this->reeve] as $i => $pl) {
            $this->fx->updatePlayer($pl, ['username' => "rwu$i$t", 'email' => "rw$i.$t@example.org", 'given_name' => "Given$i$t", 'surname' => "Sur$i$t"]);
        }

        // A Paragon award (the Class Masters report lists the Paragon peerage) of the master player.
        $paragon = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE peerage = 'Paragon' ORDER BY award_id LIMIT 1")->fetchColumn();
        $ka = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $paragon, 'name' => "RW$t Paragon Rose"]);
        $this->fx->insert('awards', ['kingdomaward_id' => $ka, 'award_id' => $paragon, 'mundane_id' => $this->master, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'rank' => 0, 'date' => '2024-05-04', 'revoked' => 0]);

        // A ducal crown award worth 6 points: crown qualified.
        $aw = $this->fx->insert('award', ['name' => "RW$t Crown Order", 'peerage' => 'None', 'crown_points' => 6, 'crown_limit' => 0]);
        $kc = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $aw, 'name' => "RW$t Crown Order"]);
        $this->fx->insert('awards', ['kingdomaward_id' => $kc, 'award_id' => $aw, 'mundane_id' => $this->crown, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'rank' => 0, 'date' => '2025-01-01', 'revoked' => 0]);

        // Three sign-ins as an Archer (class 2) this month.
        for ($i = 0; $i < 3; $i++) {
            $this->fx->insert('attendance', ['mundane_id' => $this->guilder, 'class_id' => 2, 'date' => date('Y-m-d', strtotime("-$i day")), 'park_id' => $this->park, 'kingdom_id' => $this->kingdom]);
        }

        $this->fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'unit_id' => 0, 'mundane_id' => $this->viewer, 'name' => "RW$t Melee", 'status' => 'published', 'has_heraldry' => 1]);
        $this->fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'unit_id' => 0, 'mundane_id' => $this->viewer, 'name' => "RW$t Secret", 'status' => 'draft', 'has_heraldry' => 1]);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function get(string $path, array $query, bool $actor = true, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, ['key' => $key, 'query' => $query] + ($actor ? ['actor' => $this->viewer] : []));
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $path, array $query, array $key = self::KEY): array
    {
        $r = $this->get($path, $query, true, $key);
        $this->assertSame(200, $r->status, (string) $r->body);
        return (array) $this->json($r)['data'];
    }

    private function ids(array $rows, string $col = 'player_id'): array
    {
        return array_map('intval', array_column($rows, $col));
    }

    public function testBoundary(): void
    {
        $this->assertBoundary('listReportsClassMasters', [], null, ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsCrownQualified', [], null, ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsGuilds', [], null, ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsQualifiedPlayers', [], null, ['type' => 'reeve', 'kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsHeraldry', [], null, ['type' => 'park', 'kingdom_id' => $this->kingdom]);
    }

    public function testSignedInReportsRefuseAnonymousCallers(): void
    {
        foreach (['class-masters', 'crown-qualified', 'guilds', 'qualified-players'] as $r) {
            $res = $this->get('/v2/reports/' . $r, ['type' => 'reeve', 'kingdom_id' => $this->kingdom], false);
            $this->assertSame(401, $res->status, $r);
        }
    }

    public function testClassMasters(): void
    {
        $rows = $this->rows('/v2/reports/class-masters', ['kingdom_id' => $this->kingdom]);
        $this->assertSame([$this->master], $this->ids($rows));
        $this->assertSame("RW{$this->tag} Master", $rows[0]['persona']);
        $this->assertSame($this->park, $rows[0]['park_id']);
        $this->assertSame(0, $rows[0]['rank']);
        $this->assertSame([], $this->rows('/v2/reports/class-masters', ['park_id' => $this->park + 1000000]));
        $again = $this->rows('/v2/reports/class-masters', ['kingdom_id' => $this->kingdom]);
        $this->assertSame($rows, $again, 'a cached answer equals the computed one');
        $res = $this->get('/v2/reports/class-masters', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park]);
        $this->assertSame(422, $res->status);
        $this->assertContains('query.park_id', array_column($this->json($res)['errors'] ?? [], 'field'));
    }

    public function testLeakCanary(): void
    {
        foreach (['/v2/reports/class-masters', '/v2/reports/qualified-players'] as $path) {
            $body = (string) $this->get($path, ['type' => 'reeve', 'kingdom_id' => $this->kingdom])->body;
            $this->assertStringContainsString('player_id', $body, $path);
            foreach (['rwu0', 'rwu1', 'example.org', 'Given0', 'Sur1'] as $secret) {
                $this->assertStringNotContainsString($secret, $body, $path);
            }
        }
    }

    public function testCrownQualified(): void
    {
        $rows = $this->rows('/v2/reports/crown-qualified', ['kingdom_id' => $this->kingdom]);
        $this->assertSame([$this->crown], $this->ids($rows));
        $this->assertSame(6, $rows[0]['ducal_points'] + $rows[0]['kingdom_points']);
        $this->assertSame([], $this->rows('/v2/reports/crown-qualified', ['kingdom_id' => $this->kingdom + 1000000]));
    }

    public function testGuilds(): void
    {
        $rows = $this->rows('/v2/reports/guilds', ['kingdom_id' => $this->kingdom]);
        $this->assertSame([$this->guilder], $this->ids($rows));
        $this->assertSame(3, $rows[0]['attendance_count']);
        $this->assertSame('Archer', $rows[0]['class_name']);
        $this->assertSame([], $this->rows('/v2/reports/guilds', ['kingdom_id' => $this->kingdom, 'min_attendance' => 4]));
        $this->assertSame(422, $this->get('/v2/reports/guilds', [])->status, 'a scope is required');
        $this->assertSame(422, $this->get('/v2/reports/guilds', ['kingdom_id' => $this->kingdom, 'months' => 99])->status);
    }

    public function testReeveQualified(): void
    {
        $rows = $this->rows('/v2/reports/qualified-players', ['type' => 'reeve', 'park_id' => $this->park]);
        $this->assertSame([$this->reeve], $this->ids($rows), 'a suspended player is not listed');
        $this->assertSame(date('Y-m-d', strtotime('+1 year')), $rows[0]['qualified_until']);
    }

    public function testHeraldryAggregateFormsAreKeyless(): void
    {
        $r = $this->call('GET', '/v2/reports/heraldry', ['key' => self::PUB, 'query' => ['type' => 'park', 'kingdom_id' => $this->kingdom]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = (array) $this->json($r)['data'];
        $this->assertSame(["RW{$this->tag} Grove"], array_column($rows, 'name'), 'the retired park is left out');
        $this->assertTrue($rows[0]['has_heraldry']);

        $ev = $this->call('GET', '/v2/reports/heraldry', ['key' => self::PUB, 'query' => ['type' => 'event', 'kingdom_id' => $this->kingdom]]);
        $this->assertSame(["RW{$this->tag} Melee"], array_column((array) $this->json($ev)['data'], 'name'), 'a draft event is not listed');

        $kg = $this->call('GET', '/v2/reports/heraldry', ['key' => self::PUB, 'query' => ['type' => 'kingdom', 'kingdom_id' => $this->kingdom]]);
        $this->assertSame([$this->kingdom], $this->ids((array) $this->json($kg)['data'], 'id'));
    }

    public function testHeraldryPlayersNeedAnActor(): void
    {
        $q = ['type' => 'player', 'kingdom_id' => $this->kingdom];
        $rows = $this->rows('/v2/reports/heraldry', $q, self::PUB);
        // The result is now in the server cache; an anonymous caller must still be refused (authorize runs before cached()).
        $this->assertSame(401, $this->call('GET', '/v2/reports/heraldry', ['key' => self::PUB, 'query' => $q])->status);
        $this->assertContains($this->master, $this->ids($rows, 'id'));
        $this->assertNotContains($this->suspended, $this->ids($rows, 'id'));
        $this->assertSame(422, $this->get('/v2/reports/heraldry', ['type' => 'player'], true, self::PUB)->status, 'a player list needs a scope');
    }

    public function testHeraldryScopeRules(): void
    {
        $this->assertSame(422, $this->get('/v2/reports/heraldry', ['type' => 'unit', 'kingdom_id' => $this->kingdom], false, self::PUB)->status);
        $this->assertSame(422, $this->get('/v2/reports/heraldry', ['type' => 'kingdom', 'park_id' => $this->park], false, self::PUB)->status);
        $this->assertSame(422, $this->get('/v2/reports/heraldry', ['type' => 'bogus'], false, self::PUB)->status);
    }

    public function testAnAmbiguousEmptyLegacyResultIsNotCachedButRealRowsAre(): void
    {
        $k = $this->fx->insert('kingdom', ['name' => "RW{$this->tag} Empty", 'abbreviation' => 'RE', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $q = ['kingdom_id' => $k];
        $this->assertSame([], $this->rows('/v2/reports/class-masters', $q), 'empty, and the legacy status cannot tell no rows from a failed query');
        // A player appears after that first answer. Had the empty answer been cached for 600 s, this call would still be empty.
        $paragon = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE peerage = 'Paragon' ORDER BY award_id LIMIT 1")->fetchColumn();
        $pl = $this->fx->player(['persona' => "RW{$this->tag} Late", 'kingdom_id' => $k, 'park_id' => 0, 'active' => 1, 'suspended' => 0, 'is_legend' => 0]);
        $ka = $this->fx->insert('kingdomaward', ['kingdom_id' => $k, 'award_id' => $paragon, 'name' => "RW{$this->tag} Late Paragon"]);
        $this->fx->insert('awards', ['kingdomaward_id' => $ka, 'award_id' => $paragon, 'mundane_id' => $pl, 'kingdom_id' => $k, 'rank' => 0, 'date' => '2024-01-01', 'revoked' => 0]);
        $this->assertSame([$pl], $this->ids($this->rows('/v2/reports/class-masters', $q)));
        // Real rows are cached: a second player added now is not seen until the entry expires.
        $pl2 = $this->fx->player(['persona' => "RW{$this->tag} Later", 'kingdom_id' => $k, 'park_id' => 0, 'active' => 1, 'suspended' => 0, 'is_legend' => 0]);
        $this->fx->insert('awards', ['kingdomaward_id' => $ka, 'award_id' => $paragon, 'mundane_id' => $pl2, 'kingdom_id' => $k, 'rank' => 0, 'date' => '2024-01-02', 'revoked' => 0]);
        $this->assertSame([$pl], $this->ids($this->rows('/v2/reports/class-masters', $q)), 'a non-empty answer is served from the cache');
    }
}
