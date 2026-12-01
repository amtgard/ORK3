<?php

declare(strict_types=1);

/**
 * R-13.3: beltline, tournaments and park-distance-matrix (U-P2-1, P2-21, P2-35, P2-01d). Fixtures are the test's
 * own kingdom, parks, event and players; every assertion filters on them.
 */
final class ReportsSpecialTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['reports:read']];

    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $park;
    private int $park2;
    private int $viewer;
    private int $knight;
    private int $squire;
    private int $event;
    private int $draftOcc;
    private int $pubOcc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->tag = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "RS$t Realm", 'abbreviation' => 'RS', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RS$t Alder", 'abbreviation' => 'RA', 'active' => 'Active', 'latitude' => 39.78, 'longitude' => -89.65]);
        $this->park2 = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RS$t Birch", 'abbreviation' => 'RB', 'active' => 'Active', 'latitude' => 39.9, 'longitude' => -89.7]);
        $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RS$t Nowhere", 'abbreviation' => 'RN', 'active' => 'Active', 'latitude' => 0, 'longitude' => 0]);
        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'active' => 1, 'suspended' => 0, 'is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0];
        $this->viewer = $this->fx->player(['persona' => "RS$t Viewer"] + $home);
        $this->knight = $this->fx->player(['persona' => "RS$t Knight"] + $home);
        $this->squire = $this->fx->player(['persona' => "RS$t Squire"] + $home);
        $this->fx->updatePlayer($this->squire, ['username' => "rsu$t", 'email' => "rs.$t@example.org", 'given_name' => "Gn$t", 'surname' => "Sn$t"]);

        $knightAward = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE peerage = 'Knight' ORDER BY award_id LIMIT 1")->fetchColumn();
        $squireAward = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE peerage = 'Squire' ORDER BY award_id LIMIT 1")->fetchColumn();
        $kk = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $knightAward, 'name' => "RS$t Knight of Tests"]);
        $ks = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $squireAward, 'name' => "RS$t Squire of Tests"]);
        $base = ['park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'rank' => 0, 'revoked' => 0, 'by_whom_id' => $this->viewer];
        $this->fx->insert('awards', $base + ['kingdomaward_id' => $kk, 'award_id' => $knightAward, 'mundane_id' => $this->knight, 'date' => '2020-01-01', 'given_by_id' => $this->viewer]);
        $this->fx->insert('awards', $base + ['kingdomaward_id' => $ks, 'award_id' => $squireAward, 'mundane_id' => $this->squire, 'date' => '2022-06-18', 'given_by_id' => $this->knight]);
        $this->fx->insert('awards', ['revoked' => 1] + $base + ['kingdomaward_id' => $ks, 'award_id' => $squireAward, 'mundane_id' => $this->viewer, 'date' => '2022-06-19', 'given_by_id' => $this->knight]);

        $mk = fn (string $name, string $status) => $this->fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'unit_id' => 0, 'mundane_id' => $this->viewer, 'name' => $name, 'status' => $status]);
        $this->event = $mk("RS$t Melee", 'published');
        $draft = $mk("RS$t Secret Melee", 'draft');
        $this->pubOcc = $this->fx->insert('event_calendardetail', ['event_id' => $this->event, 'event_start' => '2031-06-14 09:00:00', 'event_end' => '2031-06-15 17:00:00', 'current' => 1]);
        $this->draftOcc = $this->fx->insert('event_calendardetail', ['event_id' => $draft, 'event_start' => '2031-06-14 09:00:00', 'event_end' => '2031-06-14 17:00:00', 'current' => 1]);
        $tour = fn (string $name, int $occ, string $when) => $this->fx->insert('tournament', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'event_calendardetail_id' => $occ, 'name' => $name, 'date_time' => $when, 'url' => 'https://example.org/t', 'description' => 'Open bouts']);
        $tour("RS$t Pub Cup", $this->pubOcc, '2031-06-14 10:00:00');
        $tour("RS$t Draft Cup", $this->draftOcc, '2031-06-14 11:00:00');
        $tour("RS$t Zero Cup", 0, '0000-00-00 00:00:00');
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function get(string $path, array $query, bool $actor = true): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, ['key' => self::KEY, 'query' => $query] + ($actor ? ['actor' => $this->viewer] : []));
    }

    public function testBoundary(): void
    {
        $this->assertBoundary('getReportsBeltline', [], null, ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsTournaments', [], null, ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('getReportsParkDistanceMatrix', [], null, ['kingdom_id' => $this->kingdom]);
    }

    public function testAnonymousCallersAreRefused(): void
    {
        foreach (['beltline', 'tournaments', 'park-distance-matrix'] as $r) {
            $this->assertSame(401, $this->get('/v2/reports/' . $r, ['kingdom_id' => $this->kingdom], false)->status, $r);
        }
    }

    public function testBeltline(): void
    {
        $r = $this->get('/v2/reports/beltline', ['kingdom_id' => $this->kingdom]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'ReportBeltline');
        $d = $this->json($r)['data'];
        $mine = array_values(array_filter($d['relationships'], fn (array $l): bool => str_starts_with($l['recipient_persona'], "RS{$this->tag}")));
        $this->assertSame([$this->squire], array_column($mine, 'recipient_id'), 'the revoked squire award is not listed');
        $this->assertSame($this->knight, $mine[0]['giver_id']);
        $this->assertSame('Squire', $mine[0]['peerage']);
        $this->assertContains($this->knight, array_column($d['knights'], 'player_id'));
        $this->assertContains($this->knight, array_column($d['knight_types'], 'player_id'));
        $this->assertFalse($d['truncated']);
        foreach (["rsu{$this->tag}", 'example.org', "Gn{$this->tag}", "Sn{$this->tag}"] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $r->body);
        }
    }

    public function testTournamentsHideDraftEventNamesAndFilterTogether(): void
    {
        $r = $this->get('/v2/reports/tournaments', ['kingdom_id' => $this->kingdom]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = $this->json($r)['data'];
        $byName = array_column($rows, null, 'name');
        $this->assertCount(3, $rows);
        $pub = $byName["RS{$this->tag} Pub Cup"];
        $this->assertSame("RS{$this->tag} Melee", $pub['event_name']);
        $this->assertSame('2031-06-14T10:00:00', $pub['date_time']);
        $this->assertNull($byName["RS{$this->tag} Draft Cup"]['event_name'], 'the draft event\'s name is never shown');
        $this->assertStringNotContainsString('Secret Melee', (string) $r->body);
        $this->assertNull($byName["RS{$this->tag} Zero Cup"]['date_time']);
        $this->assertNull($byName["RS{$this->tag} Zero Cup"]['occurrence_id']);
        $this->assertSame(array_values(array_column($rows, 'name'))[0], "RS{$this->tag} Draft Cup", 'newest first');

        $one = $this->json($this->get('/v2/reports/tournaments', ['kingdom_id' => $this->kingdom, 'event_id' => $this->event]))['data'];
        $this->assertSame(["RS{$this->tag} Pub Cup"], array_column($one, 'name'), 'filters combine with AND');
        $occ = $this->json($this->get('/v2/reports/tournaments', ['occurrence_id' => $this->pubOcc]))['data'];
        $this->assertSame(["RS{$this->tag} Pub Cup"], array_column($occ, 'name'));
        $this->assertCount(1, $this->json($this->get('/v2/reports/tournaments', ['kingdom_id' => $this->kingdom, 'limit' => 1]))['data']);
        $this->assertSame(422, $this->get('/v2/reports/tournaments', ['limit' => 500])->status);
    }

    public function testParkDistanceMatrix(): void
    {
        $r = $this->get('/v2/reports/park-distance-matrix', ['kingdom_id' => $this->kingdom]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'ReportParkDistanceMatrix');
        $d = $this->json($r)['data'];
        $this->assertSame([$this->park, $this->park2], array_column($d['parks'], 'park_id'), 'the park with no location is left out, by name');
        $this->assertNull($d['miles'][0][0]);
        $this->assertNull($d['miles'][1][1]);
        $this->assertGreaterThan(5, $d['miles'][0][1]);
        $this->assertEqualsWithDelta($d['miles'][0][1], $d['miles'][1][0], 0.2);
        $this->assertSame(404, $this->get('/v2/reports/park-distance-matrix', ['kingdom_id' => 4294967290])->status);
    }

    public function testParkDistanceMatrixPerActorAllowance(): void
    {
        $this->assertSame(200, $this->get('/v2/reports/park-distance-matrix', ['kingdom_id' => $this->kingdom])->status);
        $this->assertSame(1, (int) $this->store->get('rl:distance_matrix:' . $this->viewer . ':d' . gmdate('Ymd')));
        $this->store->set('rl:distance_matrix:' . $this->viewer . ':d' . gmdate('Ymd'), \Ork\Api\RateLimit\Limits::DISTANCE_MATRIX_PER_ACTOR_DAY, 3600);
        $r = $this->get('/v2/reports/park-distance-matrix', ['kingdom_id' => $this->kingdom]);
        $this->assertProblem($r, 429, 'rate_limited');
        $this->assertNotSame('', $this->header($r, 'Retry-After'));
    }
}
