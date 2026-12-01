<?php

declare(strict_types=1);

/**
 * R-12: the attendance aggregate reports. Each test seeds its own kingdom, park and players (ids are asserted, never
 * whole-table counts: parallel worktrees share the database) and removes them in tearDown.
 */
final class ReportsAttendanceTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'publishable', 'scopes' => []];
    private const ADMIN_KEY = ['key_type' => 'secret', 'scopes' => ['admin:read']];
    private const READ_KEY = ['key_type' => 'secret', 'scopes' => ['reports:read']];

    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $park;
    private int $park2;
    private int $otherKingdom;
    /** @var array<string,int> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->tag = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "RA$t Realm", 'abbreviation' => 'RA', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RA$t Grove", 'abbreviation' => 'RG', 'active' => 'Active']);
        $this->park2 = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RA$t Glen", 'abbreviation' => 'RL', 'active' => 'Active']);
        $this->otherKingdom = $this->fx->insert('kingdom', ['name' => "RA$t Far", 'abbreviation' => 'RF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0, 'suspended' => 0, 'active' => 1];
        $mk = function (string $key, array $v) use ($t): void {
            $id = $this->fx->player($v);
            $this->p[$key] = $id;
            $this->fx->updatePlayer($id, ['username' => "ra$key$t", 'email' => "ra$key.$t@example.org"]);
        };
        $mk('alice', ['persona' => "RA$t Alice", 'given_name' => "Alis$t", 'surname' => "Quill$t"] + $home);
        $mk('bob', ['persona' => "RA$t Bob", 'given_name' => "Robb$t", 'surname' => "Stone$t"] + $home);
        $mk('stranger', ['persona' => "RA$t Stranger", 'kingdom_id' => 0, 'park_id' => 0] + $home);
        $mk('admin', ['persona' => "RA$t Admin", 'kingdom_id' => $this->otherKingdom, 'park_id' => 0] + $home);
        $this->fx->insert('authorization', ['mundane_id' => $this->p['admin'], 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'admin']);

        // Alice: three different weeks; Bob: one week. 3 + 1 = 4 player-weeks, 2 distinct players.
        $this->signIn('alice', $this->park, 14);
        $this->signIn('alice', $this->park, 21);
        $this->signIn('alice', $this->park, 28);
        $this->signIn('bob', $this->park, 14);
        $this->signIn('bob', $this->park2, 14, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function signIn(string $who, int $park, int $daysAgo, bool $online = false): int
    {
        $ts = strtotime("-$daysAgo days");
        return $this->fx->insert('attendance', [
            'mundane_id' => $this->p[$who], 'park_id' => $park, 'kingdom_id' => $this->kingdom, 'date' => date('Y-m-d', $ts),
            'date_year' => (int) date('Y', $ts), 'date_month' => (int) date('n', $ts), 'date_week3' => (int) date('W', $ts),
            'credits' => 1, 'online' => $online ? 1 : 0,
        ]);
    }

    private function get(string $path, array $query = [], ?string $viewer = null, array $key = self::KEY, bool $withKey = true): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, ($withKey ? ['key' => $key] : []) + ['query' => $query] + ($viewer !== null ? ['actor' => $this->p[$viewer]] : []));
    }

    /** @return array<string,mixed> the first data row whose $field equals $value */
    private function row(\Ork\Api\Kernel\Response $r, string $field, int $value): array
    {
        $this->assertSame(200, $r->status, (string) $r->body);
        foreach ($this->json($r)['data'] as $row) {
            if (($row[$field] ?? null) === $value) {
                return $row;
            }
        }
        $this->fail("no row with $field = $value in " . $r->body);
    }

    // ---- R-12.1 ---------------------------------------------------------------------------------------------------

    public function testBoundary121(): void
    {
        $this->assertBoundary('listReportActiveKingdoms', []);
        $this->assertBoundary('listReportTopParks', []);
        $this->assertBoundary('listReportKingdomParkAverages', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportKingdomParkMonthlyAverages', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('getReportKingdomExtendedParkAverages', ['kingdom_id' => $this->kingdom]);
    }

    public function testActiveKingdomsCountsPlayerWeeks(): void
    {
        $r = $this->get('/v2/reports/active-kingdoms');
        $row = $this->row($r, 'kingdom_id', $this->kingdom);
        $this->assertSame(4, $row['attendance'], 'alice 3 weeks, bob 1 week (his two sign-ins that week count once)');
        $this->assertFalse($row['is_principality']);
        $this->assertNull($row['parent_kingdom_id']);
        $this->assertSame(2, $row['park_count']);
        $this->assertStringNotContainsString("ra{$this->tag}", strtolower((string) $r->body));
    }

    public function testActiveKingdomsAttendanceTypeNarrows(): void
    {
        $online = $this->row($this->get('/v2/reports/active-kingdoms', ['attendance_type' => 'online']), 'kingdom_id', $this->kingdom);
        $this->assertSame(1, $online['attendance']);
        $inPerson = $this->row($this->get('/v2/reports/active-kingdoms', ['attendance_type' => 'in_person']), 'kingdom_id', $this->kingdom);
        $this->assertSame(4, $inPerson['attendance']);
        $this->assertSame(422, $this->get('/v2/reports/active-kingdoms', ['attendance_type' => 'bogus'])->status);
    }

    public function testTopParksRanksAndWindow(): void
    {
        $r = $this->get('/v2/reports/top-parks', ['limit' => 100, 'from' => date('Y-m-d', strtotime('-60 days')), 'to' => date('Y-m-d')]);
        $row = $this->row($r, 'park_id', $this->park);
        $this->assertSame(4, $row['attendance']);
        $this->assertSame($this->kingdom, $row['kingdom_id']);
        $this->assertIsString($row['park_title']);
        // a window that ends before the sign-ins does not count them
        $r = $this->get('/v2/reports/top-parks', ['limit' => 100, 'from' => date('Y-m-d', strtotime('-200 days')), 'to' => date('Y-m-d', strtotime('-100 days'))]);
        $this->assertSame(0, $this->row($r, 'park_id', $this->park)['attendance']);
    }

    public function testTopParksRejectsBadWindows(): void
    {
        foreach ([
            ['from' => '2026-05-01', 'to' => '2026-04-01'],
            ['from' => '2024-01-01', 'to' => '2026-01-01'],
            ['from' => '2026-02-30', 'to' => '2026-03-01'],
            ['limit' => 101],
            ['limit' => 0],
        ] as $q) {
            $r = $this->get('/v2/reports/top-parks', $q);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertNotEmpty($this->json($r)['errors'][0]['field'] ?? null);
        }
    }

    public function testParkAveragesAndMonthlyAverages(): void
    {
        $r = $this->get("/v2/reports/kingdoms/{$this->kingdom}/park-averages", ['weeks' => 8]);
        $this->assertSame(4, $this->row($r, 'park_id', $this->park)['attendance']);
        $this->assertSame(1, $this->row($r, 'park_id', $this->park2)['attendance']);
        $m = $this->get("/v2/reports/kingdoms/{$this->kingdom}/park-monthly-averages");
        $mrow = $this->row($m, 'park_id', $this->park);
        $this->assertGreaterThanOrEqual(1.0, $mrow['monthly_average']);
        $this->assertSame(422, $this->get("/v2/reports/kingdoms/{$this->kingdom}/park-averages", ['weeks' => 0])->status);
        $this->assertSame(404, $this->get('/v2/reports/kingdoms/4294967290/park-averages')->status);
        $this->assertSame(404, $this->get('/v2/reports/kingdoms/4294967290/park-monthly-averages')->status);
    }

    public function testExtendedAveragesAdminFieldsOnlyForAdminWithScope(): void
    {
        $path = "/v2/reports/kingdoms/{$this->kingdom}/extended-park-averages";
        $anon = $this->get($path);
        $this->assertSame(200, $anon->status, (string) $anon->body);
        $d = $this->json($anon)['data'];
        $this->assertSame($this->kingdom, $d['kingdom_id']);
        $byPark = array_column($d['parks'], null, 'park_id');
        $this->assertSame(4, $byPark[$this->park]['attendance']);
        $this->assertSame(2, $byPark[$this->park]['total_players']);
        $this->assertArrayNotHasKey('previous_attendance', $byPark[$this->park]);

        // an admin whose key lacks admin:read is capped below the admin tier
        $capped = $this->json($this->get($path, [], 'admin', self::READ_KEY))['data']['parks'];
        $this->assertArrayNotHasKey('previous_attendance', $capped[0]);
        $admin = $this->get($path, [], 'admin', self::ADMIN_KEY);
        $this->assertSame(200, $admin->status, (string) $admin->body);
        $this->assertArrayHasKey('previous_attendance', $this->json($admin)['data']['parks'][0]);
        // the admin answer is not served to the next anonymous caller
        $again = $this->json($this->get($path))['data']['parks'][0];
        $this->assertArrayNotHasKey('previous_attendance', $again);
    }

    public function testServerCacheKeepsAnswerAndHttpCacheHeaders(): void
    {
        $r1 = $this->get('/v2/reports/active-kingdoms');
        $first = $this->row($r1, 'kingdom_id', $this->kingdom)['attendance'];
        $this->signIn('bob', $this->park, 35);
        $second = $this->row($this->get('/v2/reports/active-kingdoms'), 'kingdom_id', $this->kingdom)['attendance'];
        $this->assertSame($first, $second, 'the second answer comes from the server cache');
        $this->assertStringContainsString('public', $this->header($r1, 'Cache-Control'));
        $withActor = $this->get('/v2/reports/active-kingdoms', [], 'stranger');
        $this->assertSame('private, no-store', $this->header($withActor, 'Cache-Control'));
        $etag = $this->header($r1, 'ETag');
        $this->assertNotSame('', $etag);
        $r304 = $this->call('GET', '/v2/reports/active-kingdoms', ['key' => self::KEY, 'headers' => ['If-None-Match' => $etag]]);
        $this->assertSame(304, $r304->status);
    }

    public function testBusyWhenNoReportSlotIsFree(): void
    {
        $sem = new \Ork\Api\RateLimit\Semaphore($this->store);
        $held = [];
        for ($i = 0; $i < \Ork\Api\RateLimit\Limits::REPORT_CONCURRENCY; $i++) {
            $held[] = $sem->acquire('report', \Ork\Api\RateLimit\Limits::REPORT_CONCURRENCY);
        }
        $this->assertProblem($this->get("/v2/reports/kingdoms/{$this->kingdom}/park-averages", ['weeks' => 3]), 503, 'busy');
        foreach ($held as $t) {
            $sem->release((string) $t);
        }
        $this->assertSame(200, $this->get("/v2/reports/kingdoms/{$this->kingdom}/park-averages", ['weeks' => 3])->status);
    }
}
