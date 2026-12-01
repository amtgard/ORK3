<?php

declare(strict_types=1);

use Ork\Api\RateLimit\Limits;

/**
 * R-20.1: Population Explorer registry, query and .xlsx export (catalog section 13; P2-14, P2-24, P2-01d). Fixtures
 * are the test's own kingdom, park and players; every assertion is on that scope, so the shared sandbox's other rows
 * never enter a result.
 */
final class ExplorersTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['explorers:run']];

    private ApiFactsFixture $fx;
    private string $t;
    private int $kingdom;
    private int $park;
    private int $otherKingdom;
    /** @var array<string,int> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->t = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "PX$t Realm", 'abbreviation' => 'PX', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "PX$t Glen", 'abbreviation' => 'PG', 'active' => 'Active']);
        $this->otherKingdom = $this->fx->insert('kingdom', ['name' => "PX$t Elsewhere", 'abbreviation' => 'PE', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $otherPark = $this->fx->insert('park', ['kingdom_id' => $this->otherKingdom, 'name' => "PX$t Far Glen", 'abbreviation' => 'PF', 'active' => 'Active']);
        $base = ['is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0, 'waivered' => 0, 'kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $mk = function (string $k, array $o) use ($base): void {
            $this->p[$k] = $this->fx->player($o + $base);
        };
        $mk('alpha', ['persona' => "PX$t Alpha", 'waivered' => 1]);
        $mk('beta', ['persona' => "PX$t Beta"]);
        $mk('quiet', ['persona' => "PX$t Quiet", 'restricted' => 1]);
        $this->fx->updatePlayer($this->p['quiet'], ['username' => "pxu$t", 'email' => "px.$t@example.org", 'given_name' => "Gn$t", 'surname' => "Sn$t"]);
        $mk('far', ['persona' => "PX$t Far", 'kingdom_id' => $this->otherKingdom, 'park_id' => $otherPark]);
        $none = ['kingdom_id' => 0, 'park_id' => 0];
        $mk('stranger', ['persona' => "VW$t Stranger"] + $none);
        $mk('officer', ['persona' => "VW$t Officer"] + $none);
        $mk('farOfficer', ['persona' => "VW$t FarOfficer"] + $none);
        $grant = fn (int $pl, array $scope) => $this->fx->insert('authorization', $scope + ['mundane_id' => $pl, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $grant($this->p['officer'], ['kingdom_id' => $this->kingdom]);
        $grant($this->p['farOfficer'], ['kingdom_id' => $this->otherKingdom]);

        $class = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id LIMIT 1')->fetchColumn();
        foreach (['2026-11-01', '2026-11-08'] as $d) {
            $this->fx->insert('attendance', ['mundane_id' => $this->p['alpha'], 'class_id' => $class, 'date' => $d, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'credits' => 1, 'persona' => "PX$t Alpha"]);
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

    private function body(array $extra = []): array
    {
        return $extra + ['scope_type' => 'park', 'scope_id' => $this->park];
    }

    private function query(array $body, string $who = 'stranger', string $path = '/v2/reports/population/query'): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', $path, ['key' => self::KEY, 'body' => $body, 'actor' => $this->p[$who]]);
    }

    private function registry(string $who, string $type = 'park', ?int $id = null): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', '/v2/reports/population/registry', ['key' => self::KEY, 'actor' => $this->p[$who], 'query' => ['scope_type' => $type, 'scope_id' => $id ?? $this->park]]);
    }

    private static function leaf(int $id, ?int $parent, string $field, string $operator, array $values, array $extra = []): array
    {
        return $extra + ['node_id' => $id, 'parent_id' => $parent, 'kind' => 'leaf', 'field' => $field, 'operator' => $operator, 'values' => $values];
    }

    private function personas(\Ork\Api\Kernel\Response $r): array
    {
        return array_map(static fn (array $row): ?string => $row['cells'][0], $this->json($r)['data']['rows']);
    }

    public function testBoundary(): void
    {
        $this->assertBoundary('getReportsPopulationRegistry', [], null, ['scope_type' => 'park', 'scope_id' => $this->park]);
        $this->assertBoundary('queryReportsPopulation', [], $this->body());
        $this->assertBoundary('createReportsPopulationExport', [], $this->body());
    }

    public function testRegistryForAStrangerLeavesOutOfficerData(): void
    {
        $r = $this->registry('stranger');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'ExplorerRegistry');
        $d = $this->json($r)['data'];
        $this->assertSame(['population', 'park', $this->park, false], [$d['explorer'], $d['scope_type'], $d['scope_id'], $d['officer']]);
        $criteria = array_column($d['criteria'], null, 'key');
        foreach (['dues_paid', 'dues_through', 'waivered', 'suspended', 'banned'] as $k) {
            $this->assertArrayNotHasKey($k, $criteria, "criterion $k is officer data (P2-14)");
        }
        $columns = array_column($d['columns'], 'key');
        $this->assertSame([], array_intersect(['dues_paid', 'dues_through', 'waivered'], $columns));
        $this->assertContains('persona', $columns);
        $this->assertTrue($criteria['signins_last_n_months']['takes_months']);
        $this->assertSame('award', $criteria['knighthood']['option_set']);
        $this->assertSame(['Knight'], $criteria['knighthood']['peerages']);
        $this->assertSame('park', $criteria['home_park']['option_set']);
        $parks = array_values(array_filter($d['options'], static fn (array $o): bool => $o['set'] === 'park'));
        $this->assertSame([(string) $this->park], array_column($parks, 'value'), 'a park scope offers only its own park');
        $this->assertNotEmpty(array_filter($d['options'], static fn (array $o): bool => $o['set'] === 'class'));
    }

    public function testRegistryForAnOfficerOfTheScopeIncludesOfficerData(): void
    {
        $d = $this->json($this->registry('officer'))['data'];
        $this->assertTrue($d['officer']);
        $criteria = array_column($d['criteria'], null, 'key');
        foreach (['dues_paid', 'dues_through', 'waivered', 'suspended', 'banned'] as $k) {
            $this->assertTrue($criteria[$k]['officer_only'], $k);
        }
        $this->assertFalse($criteria['active']['officer_only']);
        $this->assertContains('waivered', array_column($d['columns'], 'key'));
        $this->assertFalse($this->json($this->registry('farOfficer'))['data']['officer'], 'an officer of another kingdom is not an officer here');
    }

    public function testRegistryScopeErrors(): void
    {
        $this->assertProblem($this->registry('stranger', 'park', 2147000000), 404, 'not_found');
        $this->assertProblem($this->registry('stranger', 'kingdom', 2147000000), 404, 'not_found');
        $this->assertProblem($this->registry('stranger', 'unit'), 422, 'validation_failed');
        $this->assertSame(200, $this->registry('stranger', 'kingdom', $this->kingdom)->status);
    }

    public function testQueryListsTheScopeOnly(): void
    {
        $r = $this->query($this->body(['columns' => ['home_park', 'total_signins', 'last_signin']]));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'ExplorerResult');
        $d = $this->json($r)['data'];
        $this->assertSame(['persona', 'home_park', 'total_signins', 'last_signin'], array_column($d['columns'], 'key'), 'persona is always first');
        $this->assertSame(['text', 'text', 'number', 'date'], array_column($d['columns'], 'type'));
        $this->assertSame(["PX{$this->t} Alpha", "PX{$this->t} Beta", "PX{$this->t} Quiet"], $this->personas($r), 'only the park\'s players, by persona');
        $this->assertSame([$this->p['alpha'], $this->p['beta'], $this->p['quiet']], array_column($d['rows'], 'player_id'));
        $this->assertSame([3, 3, false, null], [$d['total'], $d['scope_total'], $d['truncated'], $d['next_offset']]);
        $this->assertSame(["PX{$this->t} Alpha", "PX{$this->t} Glen", '2', '2026-11-08'], $d['rows'][0]['cells']);
        $this->assertNull($d['rows'][1]['cells'][3], 'never signed in: null date');
        $this->assertSame('0', $d['rows'][1]['cells'][2]);
        // Leak canary: the restricted player is listed (never hidden) by persona only.
        foreach (["pxu{$this->t}", 'example.org', "Gn{$this->t}", "Sn{$this->t}"] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $r->body);
        }
        $this->assertStringNotContainsString("PX{$this->t} Far", (string) $r->body);
    }

    public function testQueryFilterTree(): void
    {
        $nodes = [
            ['node_id' => 1, 'parent_id' => null, 'kind' => 'group', 'op' => 'or'],
            self::leaf(2, 1, 'total_signins', 'gte', ['2']),
            ['node_id' => 3, 'parent_id' => 1, 'kind' => 'group', 'op' => 'and'],
            self::leaf(4, 3, 'last_signin', 'between', ['2020-01-01', '2030-01-01']),
            self::leaf(5, 3, 'signins_last_n_months', 'eq', ['0'], ['months' => 6]),
        ];
        $r = $this->query($this->body(['criteria' => $nodes]));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(["PX{$this->t} Alpha"], $this->personas($r));
        $this->assertSame(3, $this->json($r)['data']['scope_total']);

        $none = $this->query($this->body(['criteria' => [self::leaf(1, null, 'total_signins', 'gt', ['5'])]]));
        $this->assertSame([], $this->json($none)['data']['rows']);
        $this->assertSame(0, $this->json($none)['data']['total']);

        $k = $this->query(['scope_type' => 'kingdom', 'scope_id' => $this->kingdom, 'criteria' => [self::leaf(1, null, 'home_park', 'in', [(string) $this->park])]]);
        $this->assertSame(3, $this->json($k)['data']['total']);
    }

    public function testQueryRefusals(): void
    {
        // the domain's own rule check, mapped to the node
        $r = $this->query($this->body(['criteria' => [['node_id' => 7, 'parent_id' => null, 'kind' => 'group', 'op' => 'and'], self::leaf(8, 7, 'no_such_rule', 'is', ['yes'])]]));
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.criteria[1]', 'invalid_rule', 'Unknown criterion'], array_values(array_intersect_key($this->json($r)['errors'][0], array_flip(['field', 'code', 'message']))));
        $r = $this->query($this->body(['criteria' => [self::leaf(1, null, 'signins_last_n_months', 'gte', ['2'])]]));
        $this->assertSame('body.criteria[0]', $this->json($r)['errors'][0]['field'], 'months missing');
        // the flat list's own checks
        $r = $this->query($this->body(['criteria' => [self::leaf(1, 4, 'active', 'is', ['yes'])]]));
        $this->assertSame('body.criteria[0].parent_id', $this->json($r)['errors'][0]['field']);
        $this->assertProblem($this->query($this->body(['criteria' => [['node_id' => 1, 'kind' => 'leaf', 'field' => 'active', 'operator' => 'nope', 'values' => []]]])), 422, 'validation_failed');
        $this->assertProblem($this->query($this->body(['columns' => ['shoe_size']])), 422, 'validation_failed');
        $this->assertProblem($this->query(['scope_type' => 'park', 'scope_id' => 2147000000]), 404, 'not_found');
    }

    public function testOfficerDataIsRefusedToOthersAsCriteriaAndColumns(): void
    {
        $message = fn (\Ork\Api\Kernel\Response $r): array => [$r->status, $this->json($r)['errors'][0]['field'] ?? null, $this->json($r)['errors'][0]['code'] ?? null];
        foreach (['waivered', 'dues_paid', 'suspended'] as $rule) {
            $r = $this->query($this->body(['criteria' => [self::leaf(1, null, $rule, 'is', ['yes'])]]));
            $this->assertSame([422, 'body.criteria[0].field', 'restricted'], $message($r), $rule);
        }
        $r = $this->query($this->body(['columns' => ['home_park', 'dues_through']]));
        $this->assertSame([422, 'body.columns[1]', 'restricted'], $message($r));
        $this->assertSame(422, $this->query($this->body(['columns' => ['waivered']]), 'farOfficer')->status, 'cross-tenant officer');

        // the officer of the scope may filter and see them
        $r = $this->query($this->body(['criteria' => [self::leaf(1, null, 'waivered', 'is', ['yes'])], 'columns' => ['waivered', 'dues_paid']]), 'officer');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([["PX{$this->t} Alpha", 'true', 'false']], array_column($this->json($r)['data']['rows'], 'cells'));
    }

    public function testExportStreamsAnXlsxAndRemovesTheTempFile(): void
    {
        $before = glob(sys_get_temp_dir() . '/population-explorer-*') ?: [];
        $r = $this->query($this->body(['columns' => ['home_park']]), 'stranger', '/v2/reports/population/exports');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertStringStartsWith('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $this->header($r, 'Content-Type'));
        $this->assertMatchesRegularExpression('/^attachment; filename="population-explorer-\d{4}-\d{2}-\d{2}\.xlsx"$/', $this->header($r, 'Content-Disposition'));
        ob_start();
        ($r->emit)();
        $bytes = (string) ob_get_clean();
        $this->assertStringStartsWith("PK\x03\x04", $bytes, 'a zip container');
        $this->assertSame($before, glob(sys_get_temp_dir() . '/population-explorer-*') ?: [], 'the temp file is unlinked after streaming');

        $refused = $this->query($this->body(['columns' => ['waivered']]), 'stranger', '/v2/reports/population/exports');
        $this->assertProblem($refused, 422, 'validation_failed');
    }

    public function testSingleFlightLockIs429(): void
    {
        $name = PopulationExplorer::RunLockName(DB_DATABASE, $this->p['stranger']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT GET_LOCK('$name', 0)")->fetchColumn());
        try {
            $r = $this->query($this->body());
            $this->assertProblem($r, 429, 'rate_limited');
            $this->assertSame((string) \Ork\Api\V2\Support\ExplorerSupport::BUSY_RETRY_AFTER, $this->header($r, 'Retry-After'));
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('$name')");
        }
        $this->assertSame(200, $this->query($this->body())->status);
    }

    public function testNoFreeSiteWideSlotIs503Busy(): void
    {
        for ($i = 0; $i < Limits::EXPLORER_CONCURRENCY; $i++) {
            $this->store->add('sem:explorer:' . $i, 'held', 30);
        }
        $this->assertProblem($this->query($this->body()), 503, 'busy');
    }

    public function testDailyAllowanceIsSharedByQueryAndExport(): void
    {
        $key = 'rl:explorer:' . $this->p['stranger'] . ':d' . gmdate('Ymd');
        $this->store->set($key, Limits::EXPLORER_PER_ACTOR_DAY - 1, 3600);
        $this->assertSame(200, $this->query($this->body())->status, 'the last unit');
        $r = $this->query($this->body(), 'stranger', '/v2/reports/population/exports');
        $this->assertProblem($r, 429, 'rate_limited');
        $this->assertNotSame('', $this->header($r, 'Retry-After'));
        $this->assertSame(200, $this->query($this->body(), 'beta')->status, 'per caller');
    }

    public function testQueryIsAuditedAsAWrite(): void
    {
        $this->query($this->body());
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($rows, 'event'));
        $this->assertSame('queryReportsPopulation', $rows[0]['operation']);
    }
}
