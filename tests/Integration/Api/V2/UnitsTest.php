<?php

declare(strict_types=1);

/**
 * R-04: the Units read routes (catalog section 6) through the real kernel and the compiled routes. Run
 * `php tools/api-spec/build.php` first (assertBoundary reads the built spec).
 *
 * Fixtures: three active units and one retired unit under a private tag; members in two parks of one kingdom
 * and one other kingdom; sign-ins for the activity counts. Rows are removed in tearDown; no real account is used.
 */
final class UnitsTest extends ApiTestCase
{
    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $park;
    private int $otherPark;
    private int $farKingdom;
    private int $farPark;
    private int $alpha;     // active unit "<tag> Alpha": members m1 (captain), m2 (member, banned), m3 retired membership
    private int $beta;      // active unit "<tag> Beta": member far (other kingdom)
    private int $gamma;     // active unit "<tag> Gamma": no members
    private int $retired;   // retired unit "<tag> Zeta"
    private int $m1;
    private int $m2;
    private int $m3;
    private int $far;
    private int $legend;
    private int $officer;   // edit authority over $park
    private int $stranger;
    /** @var array<string,int> */
    private array $um = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = 'UT' . bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "UTK$t", 'abbreviation' => 'UK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "UTP$t", 'abbreviation' => 'UP', 'active' => 'Active']);
        $this->otherPark = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "UTQ$t", 'abbreviation' => 'UQ', 'active' => 'Active']);
        $this->farKingdom = $this->fx->insert('kingdom', ['name' => "UTF$t", 'abbreviation' => 'UF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "UTG$t", 'abbreviation' => 'UG', 'active' => 'Active']);

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $secret = ['given_name' => "Given$t", 'surname' => "Sur$t", 'email' => "mail$t@example.org"];
        $this->m1 = $this->fx->player(['persona' => "A-One$t"] + $secret + $home + $plain);
        $this->m2 = $this->fx->player(['persona' => "B-Two$t", 'penalty_box' => 1] + $secret + ['kingdom_id' => $this->kingdom, 'park_id' => $this->otherPark] + $plain);
        $this->m3 = $this->fx->player(['persona' => "C-Three$t"] + $secret + $home + $plain);
        $this->far = $this->fx->player(['persona' => "D-Far$t"] + $secret + ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark] + $plain);
        $this->legend = $this->fx->player(['persona' => "E-Legend$t", 'is_legend' => 1] + $secret + $home + array_diff_key($plain, ['is_legend' => 1]));
        $this->officer = $this->fx->player($home + $plain);
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->fx->insert('authorization', ['mundane_id' => $this->officer, 'park_id' => $this->park, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);

        $unit = fn (string $name, string $type, string $active = 'Active', string $url = '') => $this->fx->insert('unit', [
            'name' => $name, 'type' => $type, 'active' => $active, 'description' => "About $name", 'history' => '', 'url' => $url, 'has_heraldry' => 0,
        ]);
        $this->alpha = $unit("$t Alpha", 'Company', 'Active', 'https://example.org/alpha');
        $this->beta = $unit("$t Beta", 'Household');
        $this->gamma = $unit("$t Gamma", 'Company');
        $this->retired = $unit("$t Zeta", 'Company', 'Retired');

        $member = fn (string $k, int $unit, int $player, string $role, string $title = '', string $active = 'Active') =>
            $this->um[$k] = $this->fx->insert('unit_mundane', ['unit_id' => $unit, 'mundane_id' => $player, 'role' => $role, 'title' => $title, 'active' => $active]);
        $member('m1', $this->alpha, $this->m1, 'captain', 'Quartermaster');
        $member('m2', $this->alpha, $this->m2, 'member');
        $member('m3', $this->alpha, $this->m3, 'member', '', 'Retired');
        $member('legend', $this->alpha, $this->legend, 'member');
        $member('far', $this->beta, $this->far, 'owner');
        $member('retired', $this->retired, $this->m1, 'member');

        // Activity: m1 signs in twice recently, m2 once recently and once two years ago, m3 (retired member) once.
        $class = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id LIMIT 1')->fetchColumn();
        $recent = date('Y-m-d', strtotime('-10 days'));
        $old = date('Y-m-d', strtotime('-800 days'));
        foreach ([[$this->m1, $recent], [$this->m1, date('Y-m-d', strtotime('-20 days'))], [$this->m2, $recent], [$this->m2, $old], [$this->m3, $recent]] as [$p, $d]) {
            $this->fx->insert('attendance', [
                'mundane_id' => $p, 'class_id' => $class, 'date' => $d, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom,
                'event_id' => 0, 'event_calendardetail_id' => 0, 'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => '',
                'by_whom_id' => 0, 'entry_method' => 'manual', 'online' => 0, 'entered_at' => '2026-10-01 10:00:00',
            ]);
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

    private function names(array $data): array
    {
        return array_column($data, 'name');
    }

    // ---- boundary --------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('listUnits', []);
        $this->assertBoundary('getUnit', ['unit_id' => $this->alpha]);
        $this->assertBoundary('listUnitMembers', ['unit_id' => $this->alpha]);
        // ids is required: the credentials-in-query case answers 400 before validation, so the helper still applies.
        $this->assertBoundary('listUnitsActivity', []);
    }

    // ---- GET /units ------------------------------------------------------------------------------------------

    public function testListOrdersByNameHidesRetiredAndMatchesSchema(): void
    {
        $r = $this->call('GET', '/v2/units', ['query' => ['q' => $this->tag]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'UnitSummary');
        $data = $this->json($r)['data'];
        $this->assertSame(["{$this->tag} Alpha", "{$this->tag} Beta", "{$this->tag} Gamma"], $this->names($data));
        $this->assertSame(['unit_id', 'name', 'type'], array_keys($data[0]));
        $this->assertSame(['company', 'household', 'company'], array_column($data, 'type'));
    }

    public function testListFiltersByKingdomAndPark(): void
    {
        $byKingdom = $this->json($this->call('GET', '/v2/units', ['query' => ['q' => $this->tag, 'kingdom_id' => $this->kingdom]]))['data'];
        $this->assertSame(["{$this->tag} Alpha"], $this->names($byKingdom));
        $byFar = $this->json($this->call('GET', '/v2/units', ['query' => ['q' => $this->tag, 'kingdom_id' => $this->farKingdom]]))['data'];
        $this->assertSame(["{$this->tag} Beta"], $this->names($byFar));
        $byPark = $this->json($this->call('GET', '/v2/units', ['query' => ['q' => $this->tag, 'park_id' => $this->otherPark]]))['data'];
        $this->assertSame(["{$this->tag} Alpha"], $this->names($byPark));
        // Only an ACTIVE membership counts: the retired unit's own (active) membership is hidden with the unit,
        // and the retired member m3 does not make Alpha match a park only m3 lives in.
        $none = $this->json($this->call('GET', '/v2/units', ['query' => ['q' => $this->tag, 'park_id' => $this->farPark + 9_000_000]]))['data'];
        $this->assertSame([], $none);
    }

    public function testListSearchTermIsBoundAndWildcardsAreLiteral(): void
    {
        foreach (['%', '_', "' OR 1=1 -- ", '\\'] as $term) {
            $r = $this->call('GET', '/v2/units', ['query' => ['q' => $this->tag . $term]]);
            $this->assertSame(200, $r->status, $term . ' ' . $r->body);
            $this->assertSame([], $this->json($r)['data'], $term);
        }
        $r = $this->call('GET', '/v2/units', ['query' => ['q' => str_repeat('x', 101)]]);
        $this->assertSame(422, $r->status);
    }

    public function testListPagesWithCursor(): void
    {
        $first = $this->call('GET', '/v2/units', ['query' => ['q' => $this->tag, 'limit' => 2]]);
        $body = $this->json($first);
        $this->assertSame(["{$this->tag} Alpha", "{$this->tag} Beta"], $this->names($body['data']));
        $cursor = $body['meta']['next_cursor'];
        $this->assertNotEmpty($cursor);

        $second = $this->json($this->call('GET', '/v2/units', ['query' => ['q' => $this->tag, 'limit' => 2, 'cursor' => $cursor]]));
        $this->assertSame(["{$this->tag} Gamma"], $this->names($second['data']));
        $this->assertNull($second['meta']['next_cursor']);

        // A cursor is bound to its filters, and a tampered one is rejected.
        $this->assertProblem($this->call('GET', '/v2/units', ['query' => ['q' => 'other', 'limit' => 2, 'cursor' => $cursor]]), 400, 'invalid_cursor');
        $this->assertProblem($this->call('GET', '/v2/units', ['query' => ['q' => $this->tag, 'limit' => 2, 'cursor' => $cursor . 'x']]), 400, 'invalid_cursor');
        $this->assertSame(422, $this->call('GET', '/v2/units', ['query' => ['limit' => 201]])->status);
    }

    public function testListCacheHeadersAndConditionalGet(): void
    {
        $r = $this->call('GET', '/v2/units', ['query' => ['q' => $this->tag]]);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
        $etag = $this->header($r, 'ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->call('GET', '/v2/units', ['query' => ['q' => $this->tag], 'headers' => ['If-None-Match' => $etag]])->status);
        $keyed = $this->call('GET', '/v2/units', ['query' => ['q' => $this->tag], 'key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]);
        $this->assertSame(200, $keyed->status);
    }

    // ---- GET /units/activity ---------------------------------------------------------------------------------

    public function testActivityCountsDistinctRecentMembers(): void
    {
        $r = $this->call('GET', '/v2/units/activity', ['query' => ['ids' => "{$this->alpha},{$this->gamma},{$this->beta},2147000000"]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'UnitActivity');
        $body = $this->json($r);
        $byId = array_column($body['data'], 'active_member_count', 'unit_id');
        // m1, m2 and m3 signed in within a year (m3's membership is retired, which the website figure still counts).
        $this->assertSame([$this->alpha => 3, $this->beta => 0, $this->gamma => 0], $byId);
        $this->assertSame(3, $body['meta']['count']);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
        $this->assertSame(304, $this->call('GET', '/v2/units/activity', ['query' => ['ids' => "{$this->alpha},{$this->gamma},{$this->beta},2147000000"], 'headers' => ['If-None-Match' => $this->header($r, 'ETag')]])->status);
    }

    public function testActivityValidatesIds(): void
    {
        $missing = $this->call('GET', '/v2/units/activity');
        $this->assertSame(422, $missing->status);
        $this->assertContains('query.ids', array_column($this->json($missing)['errors'] ?? [], 'field'));
        $tooMany = implode(',', range(1, 26));
        $this->assertSame(422, $this->call('GET', '/v2/units/activity', ['query' => ['ids' => $tooMany]])->status);
        $this->assertSame(422, $this->call('GET', '/v2/units/activity', ['query' => ['ids' => '1,abc']])->status);
        $this->assertSame(200, $this->call('GET', '/v2/units/activity', ['query' => ['ids' => implode(',', range(1, 25))]])->status);
    }

    // ---- GET /units/{unit_id} --------------------------------------------------------------------------------

    public function testGetUnit(): void
    {
        $r = $this->call('GET', '/v2/units/' . $this->alpha);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Unit');
        $d = $this->json($r)['data'];
        $this->assertSame($this->alpha, $d['unit_id']);
        $this->assertSame("{$this->tag} Alpha", $d['name']);
        $this->assertSame('company', $d['type']);
        $this->assertTrue($d['active']);
        $this->assertSame("About {$this->tag} Alpha", $d['description']);
        $this->assertNull($d['history']);   // '' means none
        $this->assertSame('https://example.org/alpha', $d['url']);
        $this->assertNull($d['heraldry_url']);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
    }

    public function testGetRetiredUnitStillReadable(): void
    {
        $d = $this->json($this->call('GET', '/v2/units/' . $this->retired))['data'];
        $this->assertFalse($d['active']);
    }

    public function testGetUnitUnknownIs404(): void
    {
        $this->assertProblem($this->call('GET', '/v2/units/2147000000'), 404, 'not_found');
        $this->assertProblem($this->call('GET', '/v2/units/0'), 404, 'not_found');
        $this->assertProblem($this->call('GET', '/v2/units/4294967296'), 404, 'not_found');
    }

    // ---- GET /units/{unit_id}/members ------------------------------------------------------------------------

    private function members(?int $actor = null, ?int $unit = null): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', '/v2/units/' . ($unit ?? $this->alpha) . '/members', $actor !== null ? ['actor' => $actor, 'key' => ['key_type' => 'secret', 'scopes' => ['players:read']]] : []);
    }

    public function testMembersAnonymous(): void
    {
        $r = $this->members();
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'UnitMember');
        $body = $this->json($r);
        // Active memberships only (m3 is retired), ordered by persona, the Legend kept.
        $this->assertSame([$this->m1, $this->m2, $this->legend], array_column(array_column($body['data'], 'player'), 'player_id'));
        $this->assertSame(3, $body['meta']['count']);
        $first = $body['data'][0];
        $this->assertSame($this->um['m1'], $first['unit_member_id']);
        $this->assertSame('captain', $first['role']);
        $this->assertSame('Quartermaster', $first['title']);
        $this->assertNull($body['data'][1]['title']);
        $this->assertSame($this->park, $first['player']['park_id']);
        $this->assertSame("UTP{$this->tag}", $first['player']['park_name']);
        $this->assertSame($this->kingdom, $first['player']['kingdom_id']);
        $this->assertFalse($first['player']['is_legend']);
        $this->assertTrue($body['data'][2]['player']['is_legend']);
        // banned is officer tier: an anonymous caller never sees it.
        foreach ($body['data'] as $row) {
            $this->assertArrayNotHasKey('banned', $row['player']);
        }
    }

    public function testMembersLeakCanary(): void
    {
        foreach ([null, $this->stranger, $this->officer] as $actor) {
            $raw = (string) $this->members($actor)->body;
            foreach (["Given{$this->tag}", "Sur{$this->tag}", "mail{$this->tag}", 'APIFACTS-', '@example.org'] as $secret) {
                $this->assertStringNotContainsString($secret, $raw, 'actor ' . var_export($actor, true));
            }
        }
    }

    public function testMembersBannedFlagFollowsOfficerAuthorityPerMember(): void
    {
        $or = $this->members($this->officer);
        $this->assertSame(200, $or->status, (string) $or->body);
        $officer = $this->json($or)['data'];
        $banned = array_column(array_column($officer, 'player'), 'banned', 'player_id');
        // m1 and the Legend live in $park (the officer's park); m2 lives in another park of the kingdom, so the
        // park officer sees no flag for them: the tier is decided per person (P2-16).
        $this->assertSame(false, $banned[$this->m1]);
        $this->assertArrayNotHasKey($this->m2, $banned);
        $stranger = $this->json($this->members($this->stranger))['data'];
        foreach ($stranger as $row) {
            $this->assertArrayNotHasKey('banned', $row['player']);
        }
    }

    public function testMembersBannedFlagVisibleToTheMembersOwnOfficer(): void
    {
        $other = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->otherPark, 'suspended_at' => null, 'suspension' => '']);
        $this->fx->insert('authorization', ['mundane_id' => $other, 'park_id' => $this->otherPark, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $rows = $this->json($this->members($other))['data'];
        $banned = array_column(array_column($rows, 'player'), 'banned', 'player_id');
        $this->assertTrue($banned[$this->m2]);
    }

    public function testGetUnitWithHeraldryReturnsItsUrl(): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'unit SET has_heraldry = 1 WHERE unit_id = ?')->execute([$this->beta]);
        $d = $this->json($this->call('GET', '/v2/units/' . $this->beta))['data'];
        $this->assertMatchesRegularExpression('#/' . sprintf('%05d', $this->beta) . '\\.(png|jpg)#', (string) $d['heraldry_url']);
    }

    public function testMembersCacheHeadersWidenWithAnActor(): void
    {
        $anon = $this->members();
        $this->assertSame('public, max-age=300', $this->header($anon, 'Cache-Control'));
        $this->assertSame(304, $this->call('GET', '/v2/units/' . $this->alpha . '/members', ['headers' => ['If-None-Match' => $this->header($anon, 'ETag')]])->status);
        $with = $this->members($this->officer);
        $this->assertStringContainsString('no-store', $this->header($with, 'Cache-Control'));
        $this->assertStringNotContainsString('public', $this->header($with, 'Cache-Control'));
    }

    public function testMembersOfEmptyAndUnknownUnit(): void
    {
        $this->assertSame([], $this->json($this->members(null, $this->gamma))['data']);
        $this->assertProblem($this->members(null, 2147000000), 404, 'not_found');
        // A retired unit's roster is readable, like the unit.
        $this->assertSame(1, count($this->json($this->members(null, $this->retired))['data']));
    }

    public function testReadsLeaveTheFixtureRowsUnchanged(): void
    {
        $count = function (): array {
            $st = $this->pdo->prepare(
                'SELECT (SELECT COUNT(*) FROM ' . DB_PREFIX . 'unit WHERE unit_id IN (?,?,?,?)),'
                . ' (SELECT COUNT(*) FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_id IN (?,?,?,?)),'
                . ' (SELECT SUM(CRC32(CONCAT(unit_mundane_id, role, title, active))) FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_id IN (?,?,?,?)),'
                . ' (SELECT MAX(modified) FROM ' . DB_PREFIX . 'unit WHERE unit_id IN (?,?,?,?))'
            );
            $ids = [$this->alpha, $this->beta, $this->gamma, $this->retired];
            $st->execute([...$ids, ...$ids, ...$ids, ...$ids]);
            return $st->fetch(PDO::FETCH_NUM);
        };
        $before = $count();
        $this->call('GET', '/v2/units', ['query' => ['q' => $this->tag]]);
        $this->call('GET', '/v2/units/activity', ['query' => ['ids' => (string) $this->alpha]]);
        $this->call('GET', '/v2/units/' . $this->alpha);
        $this->members($this->officer);
        $this->assertSame($before, $count());
    }
}
