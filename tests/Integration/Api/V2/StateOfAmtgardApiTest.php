<?php

declare(strict_types=1);

/**
 * R-20.2: State of Amtgard bootstrap and sections (catalog section 13). Sections are limited to the test's own kingdom
 * through `kingdom_ids`, so counts are the fixture's.
 */
final class StateOfAmtgardApiTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['reports:read']];
    private const SECTIONS = ['kingdoms', 'classes', 'parks', 'players', 'cohorts', 'longevity', 'retention', 'awards'];

    private ApiFactsFixture $fx;
    private string $t;
    private int $kingdom;
    private int $park;
    private int $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->t = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "SA$t Realm", 'abbreviation' => 'SA', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "SA$t Glen", 'abbreviation' => 'SG', 'active' => 'Active']);
        $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "SA$t Old Glen", 'abbreviation' => 'SO', 'active' => 'Retired']);
        $home = ['is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0, 'kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $this->viewer = $this->fx->player(['persona' => "SA$t Viewer"] + $home);
        $player = $this->fx->player(['persona' => "SA$t Player"] + $home);
        $class = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id LIMIT 1')->fetchColumn();
        foreach (['2026-03-07', '2026-03-14', '2026-03-21'] as $d) {
            $this->fx->insert('attendance', ['mundane_id' => $player, 'class_id' => $class, 'date' => $d, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'credits' => 1, 'persona' => "SA$t Player"]);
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

    private function get(string $path, array $query = [], bool $actor = true): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, ['key' => self::KEY, 'query' => $query] + ($actor ? ['actor' => $this->viewer] : []));
    }

    private function window(array $extra = []): array
    {
        return $extra + ['from' => '2026-01-01', 'to' => '2026-11-30', 'kingdom_ids' => (string) $this->kingdom];
    }

    public function testBoundary(): void
    {
        $this->assertBoundary('getReportsStateOfAmtgardBootstrap', []);
        $this->assertBoundary('getReportsStateOfAmtgard', ['section' => 'kingdoms']);
    }

    public function testSignedInCallersOnly(): void
    {
        $this->assertProblem($this->get('/v2/reports/state-of-amtgard/bootstrap', [], false), 401, 'actor_required');
        $this->assertProblem($this->get('/v2/reports/state-of-amtgard/kingdoms', $this->window(), false), 401, 'actor_required');
    }

    public function testBootstrap(): void
    {
        $r = $this->get('/v2/reports/state-of-amtgard/bootstrap');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'StateOfAmtgardBootstrap');
        $d = $this->json($r)['data'];
        $this->assertContains($this->kingdom, array_column($d['kingdoms'], 'kingdom_id'));
        $this->assertSame(12, $d['range_limit_months']);
        $this->assertLessThanOrEqual('2026-03-07', $d['min_date']);
    }

    public function testEverySectionMatchesItsSchema(): void
    {
        foreach (self::SECTIONS as $section) {
            $r = $this->get('/v2/reports/state-of-amtgard/' . $section, $this->window());
            $this->assertSame(200, $r->status, $section . ': ' . $r->body);
            $this->assertMatchesSchema($r, 'StateOfAmtgardSection');
            $d = $this->json($r)['data'];
            $this->assertSame([$section, '2026-01-01', '2026-11-30', [$this->kingdom], 'all'], [$d['section'], $d['from'], $d['to'], $d['kingdom_ids'], $d['attendance_type']]);
            foreach (['parks', 'players', 'cohorts', 'retention', 'awards'] as $object) {
                $object === $section ? $this->assertIsArray($d[$object], $section) : $this->assertNull($d[$object], "$section: $object");
            }
            foreach (['kingdoms', 'classes', 'longevity'] as $list) {
                if ($list !== $section) {
                    $this->assertSame([], $d[$list], "$section: $list");
                }
            }
        }
    }

    public function testAKingdomWithNoComparablePriorWindowReportsNullNotZero(): void
    {
        $map = new ReflectionMethod(\Ork\Api\V2\Resources\StateOfAmtgardResource::class, 'map');
        $row = ['kingdom_id' => 1, 'kingdom_name' => 'K', 'sign_in_count' => 5, 'percentage' => 100.0, 'rank' => 1];
        $change = StateOfAmtgard::PriorChange(5, null);
        $k = $map->invoke(null, ['section' => 'kingdoms'], [$row + ['prior_period_count' => $change['prior'], 'yoy_change' => $change['change'], 'yoy_pct_change' => $change['pct']]])['kingdoms'][0];
        $this->assertSame([null, null, null], [$k['prior_period_count'], $k['yoy_change'], $k['yoy_pct_change']]);
    }

    public function testSectionFigures(): void
    {
        $k = $this->json($this->get('/v2/reports/state-of-amtgard/kingdoms', $this->window()))['data']['kingdoms'];
        $this->assertSame([[$this->kingdom, 3, 100.0, 1]], array_map(static fn (array $r): array => [$r['kingdom_id'], $r['sign_in_count'], (float) $r['percentage'], $r['rank']], $k));
        $this->assertNull($k[0]['yoy_pct_change'], 'no sign-ins in the prior window');

        $parks = $this->json($this->get('/v2/reports/state-of-amtgard/parks', $this->window()))['data']['parks'];
        $mine = array_column($parks['parks_by_kingdom'], null, 'kingdom_id')[$this->kingdom];
        $this->assertSame([1, 1, 1.0, 3.0], [$mine['active_parks'], $mine['retired_parks'], (float) $mine['active_per_retired'], (float) $mine['sign_ins_per_park']]);

        $players = $this->json($this->get('/v2/reports/state-of-amtgard/players', $this->window()))['data']['players'];
        $this->assertSame([1, 3], [$players['all']['players'], $players['all']['total_sign_ins']]);
        $this->assertNull($players['all']['avg_lifespan_years']);

        $online = $this->json($this->get('/v2/reports/state-of-amtgard/kingdoms', $this->window(['attendance_type' => 'online'])))['data'];
        $this->assertSame('online', $online['attendance_type']);
        $this->assertSame([], array_column(array_filter($online['kingdoms'], fn (array $r): bool => $r['sign_in_count'] > 0), 'kingdom_id'), 'the fixture sign-ins are in person');
    }

    public function testWindowRules(): void
    {
        $r = $this->get('/v2/reports/state-of-amtgard/kingdoms', $this->window(['from' => '2025-01-01', 'to' => '2026-06-30']));
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('query.to', $this->json($r)['errors'][0]['field']);
        $r = $this->get('/v2/reports/state-of-amtgard/kingdoms', $this->window(['from' => '2026-06-01', 'to' => '2026-01-01']));
        $this->assertSame('query.from', $this->json($r)['errors'][0]['field']);
        $this->assertProblem($this->get('/v2/reports/state-of-amtgard/kingdoms', ['from' => 'soon']), 422, 'validation_failed');
        $d = $this->json($this->get('/v2/reports/state-of-amtgard/cohorts'))['data'];
        $this->assertSame([gmdate('Y') . '-01-01', gmdate('Y') . '-12-31', []], [$d['from'], $d['to'], $d['kingdom_ids']], 'defaults: this calendar year, every kingdom');
        $this->assertContains($this->get('/v2/reports/state-of-amtgard/nope')->status, [404, 422]);
    }
}
