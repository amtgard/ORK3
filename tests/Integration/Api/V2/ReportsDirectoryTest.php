<?php

declare(strict_types=1);

/**
 * Corpora-qualified, closest-parks, unit-summary, player-awards (keyset) and custom-awards. Fixtures are the test's own kingdom, parks, units and players; every assertion filters on them.
 */
final class ReportsDirectoryTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['reports:read']];
    private const PUB = ['key_type' => 'publishable', 'scopes' => []];

    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $park;
    private int $park2;
    private int $viewer;
    private int $knight;
    private int $ladder;
    private int $custom;
    private int $corpora;
    private int $unit;
    /** @var list<int> */
    private array $awardIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->tag = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "RD$t Realm", 'abbreviation' => 'RD', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RD$t Grove", 'abbreviation' => 'RG', 'active' => 'Active', 'latitude' => 39.78, 'longitude' => -89.65]);
        $this->park2 = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RD$t Hollow", 'abbreviation' => 'RH', 'active' => 'Active', 'latitude' => 39.9, 'longitude' => -89.7]);
        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'active' => 1, 'suspended' => 0, 'is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0];
        $this->viewer = $this->fx->player(['persona' => "RD$t Viewer"] + $home);
        $this->knight = $this->fx->player(['persona' => "RD$t Knight"] + $home);
        $this->ladder = $this->fx->player(['persona' => "RD$t Ladder"] + $home);
        $this->custom = $this->fx->player(['persona' => "RD$t Custom"] + $home);
        $this->corpora = $this->fx->player(['persona' => "RD$t Corpora", 'corpora_qualified' => 1, 'corpora_qualified_until' => date('Y-m-d', strtotime('+1 year'))] + $home);
        $this->fx->updatePlayer($this->knight, ['username' => "rdu$t", 'email' => "rd.$t@example.org", 'given_name' => "Gn$t", 'surname' => "Sn$t"]);

        $knightAward = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE peerage = 'Knight' ORDER BY award_id LIMIT 1")->fetchColumn();
        $kaK = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $knightAward, 'name' => "RD$t Knight of Tests"]);
        $give = fn (int $ka, int $award, int $player, int $rank, string $date, array $extra = []) => $this->awardIds[] = $this->fx->insert('awards', $extra + [
            'kingdomaward_id' => $ka, 'award_id' => $award, 'mundane_id' => $player, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom,
            'rank' => $rank, 'date' => $date, 'revoked' => 0, 'by_whom_id' => $this->viewer, 'given_by_id' => $this->viewer,
        ]);
        $give($kaK, $knightAward, $this->knight, 0, '2020-01-01');
        $give($kaK, $knightAward, $this->knight, 0, '2020-01-02', ['revoked' => 1]);
        $kaL = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => 94, 'name' => "RD$t Order of Rungs", 'is_ladder' => 1]);
        $give($kaL, 94, $this->ladder, 8, '2021-02-02');
        $give($kaL, 94, $this->custom, 2, '2021-03-03');
        $kaC = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => 94, 'name' => "RD$t Custom"]);
        $give($kaC, 94, $this->custom, 0, '2022-04-04', ['custom_name' => "RD$t Golden Spoon", 'note' => "Note$t for the feast"]);
        $this->fx->insert('attendance', ['mundane_id' => $this->custom, 'class_id' => 2, 'date' => date('Y-m-d', strtotime('-3 day')), 'park_id' => $this->park, 'kingdom_id' => $this->kingdom]);

        $this->unit = $this->fx->insert('unit', ['name' => "RD$t Company", 'type' => 'Company', 'active' => 'Active']);
        $this->fx->insert('unit', ['name' => "RD$t Retired", 'type' => 'Household', 'active' => 'Retired']);
        $this->fx->insert('unit_mundane', ['unit_id' => $this->unit, 'mundane_id' => $this->knight, 'role' => 'captain', 'active' => 'Active']);
        $this->fx->insert('unit_mundane', ['unit_id' => $this->unit, 'mundane_id' => $this->ladder, 'role' => 'member', 'active' => 'Active']);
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
    private function rows(string $path, array $query, bool $actor = true, array $key = self::KEY): array
    {
        $r = $this->get($path, $query, $actor, $key);
        $this->assertSame(200, $r->status, (string) $r->body);
        return (array) $this->json($r)['data'];
    }

    public function testBoundary(): void
    {
        $this->assertBoundary('listReportsQualifiedPlayers', [], null, ['type' => 'corpora', 'kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsClosestParks', [], null, ['park_id' => $this->park]);
        $this->assertBoundary('listReportsUnitSummary', [], null, ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsPlayerAwards', [], null, ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsCustomAwards', [], null, ['kingdom_id' => $this->kingdom]);
    }

    public function testSignedInReportsRefuseAnonymousCallers(): void
    {
        foreach (['qualified-players', 'player-awards', 'custom-awards'] as $r) {
            $this->assertSame(401, $this->get('/v2/reports/' . $r, ['type' => 'corpora', 'kingdom_id' => $this->kingdom], false)->status, $r);
        }
    }

    public function testCorporaQualified(): void
    {
        $rows = $this->rows('/v2/reports/qualified-players', ['type' => 'corpora', 'kingdom_id' => $this->kingdom]);
        $this->assertSame([$this->corpora], array_column($rows, 'player_id'));
        $this->assertSame(date('Y-m-d', strtotime('+1 year')), $rows[0]['qualified_until']);
    }

    public function testClosestParksIsKeylessAndPublicCached(): void
    {
        $r = $this->call('GET', '/v2/reports/closest-parks', ['key' => self::PUB, 'query' => ['park_id' => $this->park]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $json = $this->json($r);
        $mine = array_values(array_filter($json['data'], fn (array $p): bool => $p['park_id'] === $this->park2));
        $this->assertCount(1, $mine);
        $this->assertSame("RD{$this->tag} Hollow", $mine[0]['park_name']);
        $this->assertGreaterThan(0, $mine[0]['miles']);
        $this->assertSame("RD{$this->tag} Grove", $json['meta']['origin_park']);
        $this->assertLessThanOrEqual(25, count($json['data']));
        $this->assertStringContainsString('public', (string) ($r->headers['Cache-Control'] ?? $r->headers['cache-control'] ?? ''));
        $this->assertSame(404, $this->call('GET', '/v2/reports/closest-parks', ['key' => self::PUB, 'query' => ['park_id' => 4294967290]])->status);
    }

    public function testUnitSummaryNamesNoOneButLeaders(): void
    {
        $rows = $this->rows('/v2/reports/unit-summary', ['kingdom_id' => $this->kingdom], false, self::PUB);
        $mine = array_values(array_filter($rows, fn (array $u): bool => $u['unit_id'] === $this->unit));
        $this->assertCount(1, $mine);
        $this->assertSame('company', $mine[0]['type']);
        $this->assertSame(2, $mine[0]['member_count']);
        $this->assertSame("RD{$this->tag} Knight", $mine[0]['leader_names']);
        $this->assertArrayNotHasKey('persona', $mine[0]);
        $this->assertCount(0, array_filter($rows, fn (array $u): bool => str_contains($u['name'], 'Retired')), 'retired units are left out');
        $none = $this->rows('/v2/reports/unit-summary', ['kingdom_id' => $this->kingdom, 'type' => 'household'], false, self::PUB);
        $this->assertSame([], array_values(array_filter($none, fn (array $u): bool => $u['unit_id'] === $this->unit)));
    }

    public function testPlayerAwardsFilterPaginateAndLeakNothing(): void
    {
        $q = ['kingdom_id' => $this->kingdom, 'include_titles' => 'false'];
        $all = $this->rows('/v2/reports/player-awards', $q);
        $this->assertEqualsCanonicalizing([$this->knight, $this->ladder], array_column($all, 'player_id'), 'knight and the rank 8 ladder award; the revoked one and the rank 2 ladder award are out');
        $this->assertSame('Knight', $all[0]['peerage'] === null ? '' : $all[array_search($this->knight, array_column($all, 'player_id'), true)]['peerage']);
        $body = (string) $this->get('/v2/reports/player-awards', $q)->body;
        foreach (["rdu{$this->tag}", 'example.org', "Gn{$this->tag}", "Sn{$this->tag}"] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }

        $first = $this->get('/v2/reports/player-awards', $q + ['limit' => 1]);
        $j1 = $this->json($first);
        $this->assertCount(1, $j1['data']);
        $this->assertNotEmpty($j1['meta']['next_cursor']);
        $second = $this->json($this->get('/v2/reports/player-awards', $q + ['limit' => 1, 'cursor' => $j1['meta']['next_cursor']]));
        $this->assertCount(1, $second['data']);
        $this->assertNotSame($j1['data'][0]['player_award_id'], $second['data'][0]['player_award_id']);
        $this->assertGreaterThan($j1['data'][0]['player_award_id'], $second['data'][0]['player_award_id']);
        $this->assertNull($second['meta']['next_cursor'] ?? null);

        $bad = $this->get('/v2/reports/player-awards', $q + ['limit' => 1, 'cursor' => 'x!' . $j1['meta']['next_cursor']]);
        $this->assertSame(400, $bad->status);
        $other = $this->get('/v2/reports/player-awards', ['kingdom_id' => $this->kingdom, 'limit' => 1, 'cursor' => $j1['meta']['next_cursor'], 'include_titles' => 'true']);
        $this->assertSame(400, $other->status, 'a cursor is bound to its filters');
        $this->assertSame(200, $this->get('/v2/reports/player-awards', ['kingdom_id' => $this->kingdom, 'limit' => 200])->status);
        $this->assertSame(422, $this->get('/v2/reports/player-awards', ['kingdom_id' => $this->kingdom, 'include_knights' => 'false', 'include_masters' => 'false', 'include_ladder' => 'false'])->status);

        $low = $this->rows('/v2/reports/player-awards', ['kingdom_id' => $this->kingdom, 'ladder_minimum' => 1, 'include_knights' => 'false']);
        $this->assertEqualsCanonicalizing([$this->ladder, $this->custom], array_column($low, 'player_id'));
    }

    public function testGlobalLadderFloorForNonAdmins(): void
    {
        $r = $this->get('/v2/reports/player-awards', ['ladder_minimum' => 3]);
        $this->assertSame(422, $r->status);
        $this->assertContains('query.ladder_minimum', array_column($this->json($r)['errors'] ?? [], 'field'));
    }

    public function testCustomAwards(): void
    {
        $rows = $this->rows('/v2/reports/custom-awards', ['kingdom_id' => $this->kingdom]);
        $this->assertCount(1, $rows);
        $this->assertSame($this->custom, $rows[0]['player_id']);
        $this->assertSame("RD{$this->tag} Golden Spoon", $rows[0]['custom_award_name']);
        $this->assertSame("Note{$this->tag} for the feast", $rows[0]['note']);
        $this->assertSame("RD{$this->tag} Viewer", $rows[0]['given_by']);
        $this->assertSame($rows, $this->rows('/v2/reports/custom-awards', ['kingdom_id' => $this->kingdom]), 'cached equals computed');
    }

    public function testAdminWithAdminReadPassesTheGlobalLadderFloor(): void
    {
        $admin = $this->fx->player(['persona' => "RD{$this->tag} Admin", 'kingdom_id' => 0, 'park_id' => 0, 'active' => 1, 'suspended' => 0, 'is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0]);
        $this->fx->insert('authorization', ['mundane_id' => $admin, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'admin']);
        $q = ['ladder_minimum' => 3, 'limit' => 1];
        $withScope = ['key_type' => 'secret', 'scopes' => ['reports:read', 'admin:read']];
        $ok = $this->call('GET', '/v2/reports/player-awards', ['key' => $withScope, 'actor' => $admin, 'query' => $q]);
        $this->assertSame(200, $ok->status, (string) $ok->body);
        $capped = $this->call('GET', '/v2/reports/player-awards', ['key' => self::KEY, 'actor' => $admin, 'query' => $q]);
        $this->assertSame(422, $capped->status, 'an admin on a key without admin:read is capped (G-17)');
    }
}
