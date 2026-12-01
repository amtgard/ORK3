<?php

declare(strict_types=1);

use Ork\Api\RateLimit\Limits;

/**
 * R-20.2: Award Explorer registry and query (catalog section 13; P2-24, P2-01d). Every query filters on the test's own
 * kingdom (the award's `kingdom` rule), so the shared sandbox's other grants never enter a result.
 */
final class ExplorersAwardsTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['explorers:run']];

    private ApiFactsFixture $fx;
    private string $t;
    private int $kingdom;
    /** @var array<string,int> */
    private array $p = [];
    /** @var array<string,int> */
    private array $grant = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->t = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "AX$t Realm", 'abbreviation' => 'AX', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "AX$t Glen", 'abbreviation' => 'AG', 'active' => 'Active']);
        $home = ['is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0, 'kingdom_id' => $this->kingdom, 'park_id' => $park];
        $this->p['viewer'] = $this->fx->player(['persona' => "AX$t Viewer"] + $home);
        $this->p['knight'] = $this->fx->player(['persona' => "AX$t Knight", 'restricted' => 1] + $home);
        $this->p['squire'] = $this->fx->player(['persona' => "AX$t Squire"] + $home);
        $this->fx->updatePlayer($this->p['knight'], ['username' => "axu$t", 'email' => "ax.$t@example.org", 'given_name' => "Gn$t", 'surname' => "Sn$t"]);

        $award = fn (string $peerage): int => (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE peerage = '$peerage' ORDER BY award_id LIMIT 1")->fetchColumn();
        $kk = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $award('Knight'), 'name' => "AX$t Knight of Tests"]);
        $ks = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $award('Squire'), 'name' => "AX$t Squire of Tests"]);
        $base = ['park_id' => $park, 'kingdom_id' => $this->kingdom, 'rank' => 0, 'revoked' => 0, 'by_whom_id' => $this->p['viewer'], 'given_by_id' => $this->p['viewer']];
        $this->grant['knight'] = $this->fx->insert('awards', $base + ['kingdomaward_id' => $kk, 'award_id' => $award('Knight'), 'mundane_id' => $this->p['knight'], 'date' => '2026-06-01']);
        $this->grant['squire'] = $this->fx->insert('awards', $base + ['kingdomaward_id' => $ks, 'award_id' => $award('Squire'), 'mundane_id' => $this->p['squire'], 'date' => '0000-00-00']);
        $this->grant['revoked'] = $this->fx->insert('awards', ['revoked' => 1] + $base + ['kingdomaward_id' => $ks, 'award_id' => $award('Squire'), 'mundane_id' => $this->p['viewer'], 'date' => '2026-07-01']);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function mine(array $extra = [], array $more = []): array
    {
        return $extra + ['criteria' => [
            ['node_id' => 1, 'parent_id' => null, 'kind' => 'leaf', 'field' => 'kingdom', 'operator' => 'in', 'values' => [(string) $this->kingdom]],
            ...$more,
        ]];
    }

    private function query(array $body, string $who = 'viewer'): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', '/v2/reports/awards/query', ['key' => self::KEY, 'body' => $body, 'actor' => $this->p[$who]]);
    }

    public function testBoundary(): void
    {
        $this->assertBoundary('getReportsAwardsRegistry', []);
        $this->assertBoundary('queryReportsAwards', [], $this->mine());
    }

    public function testRegistry(): void
    {
        $r = $this->call('GET', '/v2/reports/awards/registry', ['key' => self::KEY, 'actor' => $this->p['viewer']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'ExplorerRegistry');
        $d = $this->json($r)['data'];
        $this->assertSame(['awards', null, null, false], [$d['explorer'], $d['scope_type'], $d['scope_id'], $d['officer']]);
        $criteria = array_column($d['criteria'], null, 'key');
        $this->assertSame('peerage', $criteria['peerage']['option_set']);
        $this->assertSame('mundane', $criteria['recipient']['option_set']);
        $this->assertTrue($criteria['months_ago']['hidden']);
        $this->assertTrue($criteria['months_ago']['takes_months']);
        $columns = array_column($d['columns'], null, 'key');
        $this->assertTrue($columns['recipient']['default']);
        $this->assertFalse($columns['note']['default']);
        $this->assertSame(['date', 'number', 'bool'], [$columns['date']['type'], $columns['rank']['type'], $columns['revoked']['type']]);
        $peerages = array_column(array_filter($d['options'], static fn (array $o): bool => $o['set'] === 'peerage'), 'value');
        $this->assertContains('Knight', $peerages);
        $kingdoms = array_column(array_filter($d['options'], static fn (array $o): bool => $o['set'] === 'kingdom'), 'value');
        $this->assertContains((string) $this->kingdom, $kingdoms);
        $this->assertSame(401, $this->call('GET', '/v2/reports/awards/registry', ['key' => self::KEY])->status);
    }

    public function testQueryRowsPerGrantNewestFirst(): void
    {
        $r = $this->query($this->mine(['columns' => ['revoked', 'date', 'recipient', 'award_name', 'rank'], 'with_total' => true]));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'ExplorerResult');
        $d = $this->json($r)['data'];
        $this->assertSame(['date', 'recipient', 'award_name', 'rank', 'revoked'], array_column($d['columns'], 'key'), 'registry order');
        $this->assertSame([$this->grant['knight'], $this->grant['squire']], array_column($d['rows'], 'player_award_id'), 'revoked left out; undated last');
        $this->assertSame([$this->p['knight'], $this->p['squire']], array_column($d['rows'], 'player_id'));
        $this->assertSame(['2026-06-01', "AX{$this->t} Knight", "AX{$this->t} Knight of Tests", '0', 'false'], $d['rows'][0]['cells']);
        $this->assertNull($d['rows'][1]['cells'][0], 'an unknown date is null');
        $this->assertSame([2, null, false, null], [$d['total'], $d['scope_total'], $d['truncated'], $d['next_offset']]);
        // Leak canary: the restricted recipient is listed by persona only.
        foreach (["axu{$this->t}", 'example.org', "Gn{$this->t}", "Sn{$this->t}"] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $r->body);
        }

        $all = $this->json($this->query($this->mine(['include_revoked' => true])))['data'];
        $this->assertCount(3, $all['rows']);
        $this->assertNull($all['total'], 'counted only when asked');
        $this->assertSame($this->p['viewer'], $all['rows'][0]['player_id'], 'the revoked grant is newest; no columns asked: the defaults, recipient among them');
        $plain = $this->json($this->query($this->mine(['columns' => ['award_name']])))['data'];
        $this->assertNull($plain['rows'][0]['player_id'], 'no recipient column: no player id');
    }

    public function testPaging(): void
    {
        $one = $this->json($this->query($this->mine(['limit' => 1])))['data'];
        $this->assertSame([[$this->grant['knight']], true, 1], [array_column($one['rows'], 'player_award_id'), $one['truncated'], $one['next_offset']]);
        $two = $this->json($this->query($this->mine(['limit' => 1, 'offset' => 1])))['data'];
        $this->assertSame([[$this->grant['squire']], false, null], [array_column($two['rows'], 'player_award_id'), $two['truncated'], $two['next_offset']]);
        $this->assertProblem($this->query($this->mine(['limit' => 5001])), 422, 'validation_failed');
    }

    public function testRulesAndSearch(): void
    {
        $knights = $this->query($this->mine([], [['node_id' => 2, 'parent_id' => null, 'kind' => 'leaf', 'field' => 'peerage', 'operator' => 'in', 'values' => ['Knight']]]));
        $this->assertSame([$this->grant['knight']], array_column($this->json($knights)['data']['rows'], 'player_award_id'));
        $search = $this->query($this->mine(['search' => "Squire of Tests'; DROP TABLE x; --"]));
        $this->assertSame(200, $search->status, (string) $search->body);
        $this->assertSame([], $this->json($search)['data']['rows'], 'the whitelisted text still has to match');
        $this->assertSame([$this->grant['squire']], array_column($this->json($this->query($this->mine(['search' => "AX{$this->t} Squire"])))['data']['rows'], 'player_award_id'));

        $bad = $this->query($this->mine([], [['node_id' => 2, 'parent_id' => null, 'kind' => 'leaf', 'field' => 'peerage', 'operator' => 'in', 'values' => ['Duke']]]));
        $this->assertProblem($bad, 422, 'validation_failed');
        $this->assertSame(['body.criteria[1]', 'invalid_rule'], [$this->json($bad)['errors'][0]['field'], $this->json($bad)['errors'][0]['code']]);
        $this->assertProblem($this->query($this->mine(['columns' => ['shoe_size']])), 422, 'validation_failed');
    }

    public function testSingleFlightLockIs429(): void
    {
        $name = (new AwardExplorer())->RunLockName($this->p['viewer']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT GET_LOCK('$name', 0)")->fetchColumn());
        try {
            $r = $this->query($this->mine());
            $this->assertProblem($r, 429, 'rate_limited');
            $this->assertSame('5', $this->header($r, 'Retry-After'));
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('$name')");
        }
    }

    public function testSiteSlotsAndTheSharedDailyAllowance(): void
    {
        $this->store->set('rl:explorer:' . $this->p['viewer'] . ':d' . gmdate('Ymd'), Limits::EXPLORER_PER_ACTOR_DAY, 3600);
        $this->assertProblem($this->query($this->mine()), 429, 'rate_limited');
        for ($i = 0; $i < Limits::EXPLORER_CONCURRENCY; $i++) {
            $this->store->add('sem:explorer:' . $i, 'held', 30);
        }
        $this->assertProblem($this->query($this->mine(), 'squire'), 503, 'busy');
    }
}
