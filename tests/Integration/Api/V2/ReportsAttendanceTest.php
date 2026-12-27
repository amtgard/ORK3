<?php

declare(strict_types=1);

/**
 * The attendance aggregate reports. Each test seeds its own kingdom, park and players (ids are asserted, never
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
        // The attendance reports share one time budget per request, kept in a static; this process is many requests.
        (new ReflectionProperty(Report::class, 'attendance_deadline'))->setValue(null, null);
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

    /** The fixture players' stored-case secrets (username, email, given name, surname) must not appear in a body. */
    private function assertNoPlayerSecrets(string $body): void
    {
        $t = $this->tag;
        $needles = [];
        foreach (['alice', 'bob', 'stranger', 'admin'] as $key) {
            $needles[] = "ra$key$t";
            $needles[] = "ra$key.$t@example.org";
        }
        array_push($needles, "Alis$t", "Quill$t", "Robb$t", "Stone$t");
        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, $body, "player secret $needle leaked");
        }
    }

    // ---- R-12.1 ---------------------------------------------------------------------------------------------------

    public function testBoundary121(): void
    {
        $this->assertBoundary('listReportsActiveKingdoms', []);
        $this->assertBoundary('listReportsTopParks', []);
        $this->assertBoundary('listReportsKingdomParkAverages', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsKingdomParkMonthlyAverages', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('getReportsKingdomExtendedParkAverages', ['kingdom_id' => $this->kingdom]);
    }

    public function testActiveKingdomsCountsPlayerWeeks(): void
    {
        $r = $this->get('/v2/reports/active-kingdoms');
        $row = $this->row($r, 'kingdom_id', $this->kingdom);
        $this->assertSame(4, $row['attendance'], 'alice 3 weeks, bob 1 week (his two sign-ins that week count once)');
        $this->assertFalse($row['is_principality']);
        $this->assertNull($row['parent_kingdom_id']);
        $this->assertSame(2, $row['park_count']);
        $this->assertNoPlayerSecrets((string) $r->body);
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
        // A window that ends before the sign-ins does not count them. The park then ranks among every active park with nothing
        // in the window, in no set order, so it may fall past the 100-row page once other tests' parks exist:
        // assert only that it is never listed with attendance.
        $r = $this->get('/v2/reports/top-parks', ['limit' => 100, 'from' => date('Y-m-d', strtotime('-200 days')), 'to' => date('Y-m-d', strtotime('-100 days'))]);
        $this->assertSame(200, $r->status, (string) $r->body);
        foreach ($this->json($r)['data'] as $row) {
            if ($row['park_id'] === $this->park) {
                $this->assertSame(0, $row['attendance']);
            }
        }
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

    // ---- R-12.2 ---------------------------------------------------------------------------------------------------

    /** @return array{pub:int,draft:int,occPub:int,occDraft:int} */
    private function events(): array
    {
        $ev = fn (string $name, string $status): int => $this->fx->insert('event', [
            'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'unit_id' => 0, 'mundane_id' => $this->p['alice'], 'name' => "RA{$this->tag} $name", 'status' => $status,
        ]);
        $pub = $ev('Melee', 'published');
        $draft = $ev('Secret', 'draft');
        $start = date('Y-m-d 09:00:00', strtotime('-10 days'));
        $end = date('Y-m-d 17:00:00', strtotime('-10 days'));
        $occPub = $this->fx->insert('event_calendardetail', ['event_id' => $pub, 'event_start' => $start, 'event_end' => $end, 'current' => 1, 'price' => 12.5, 'city' => 'Springfield', 'province' => 'IL']);
        $occDraft = $this->fx->insert('event_calendardetail', ['event_id' => $draft, 'event_start' => $start, 'event_end' => $end, 'current' => 1]);
        $a = $this->signIn('alice', $this->park, 10);
        $b = $this->signIn('bob', $this->park, 10);
        $c = $this->signIn('bob', $this->park, 9);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'attendance SET event_id = ?, event_calendardetail_id = ? WHERE attendance_id IN (?, ?)')->execute([$pub, $occPub, $a, $b]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'attendance SET event_id = ?, event_calendardetail_id = ? WHERE attendance_id = ?')->execute([$draft, $occDraft, $c]);
        $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $occPub, 'mundane_id' => $this->p['alice']]);
        return ['pub' => $pub, 'draft' => $draft, 'occPub' => $occPub, 'occDraft' => $occDraft];
    }

    private function window(int $days = 60): array
    {
        return ['from' => date('Y-m-d', strtotime("-$days days")), 'to' => date('Y-m-d')];
    }

    public function testBoundary122(): void
    {
        $w = $this->window();
        $this->assertBoundary('getReportsDistinctPlayerStats', [], null, $w);
        $this->assertBoundary('listReportsMonthlyChart', [], null, $w);
        $this->assertBoundary('listReportsAttendanceSummary', [], null, $w + ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsEventAttendance', [], null, ['kingdom_id' => $this->kingdom]);
    }

    public function testDistinctPlayerStats(): void
    {
        $r = $this->get('/v2/reports/distinct-player-stats', $this->window() + ['kingdom_id' => $this->kingdom]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame(2, $d['total_players']);
        $this->assertSame(1, $d['total_players_online']);
        $this->assertSame(2, $d['total_players_in_person']);
        $this->assertSame(1, $this->json($this->get('/v2/reports/distinct-player-stats', $this->window() + ['park_id' => $this->park2]))['data']['total_players']);
        // a window before the sign-ins
        $none = $this->get('/v2/reports/distinct-player-stats', ['from' => date('Y-m-d', strtotime('-300 days')), 'to' => date('Y-m-d', strtotime('-200 days')), 'kingdom_id' => $this->kingdom]);
        $this->assertSame(0, $this->json($none)['data']['total_players']);
    }

    public function testRangeAndScopeValidation(): void
    {
        $w = $this->window();
        foreach ([
            ['/v2/reports/distinct-player-stats', ['to' => $w['to']]],
            ['/v2/reports/distinct-player-stats', ['from' => $w['to'], 'to' => $w['from']]],
            ['/v2/reports/monthly-chart', ['from' => '2020-01-01', 'to' => '2026-01-01']],
            ['/v2/reports/distinct-player-stats', $w + ['kingdom_id' => $this->kingdom, 'park_id' => $this->park]],
            ['/v2/reports/attendance-summary', $w],
            ['/v2/reports/event-attendance', []],
            ['/v2/reports/event-attendance', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park]],
        ] as [$path, $q]) {
            $r = $this->get($path, $q);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertNotEmpty($this->json($r)['errors'][0]['field'] ?? null, $path);
        }
        $this->assertSame(404, $this->get('/v2/reports/distinct-player-stats', $w + ['kingdom_id' => 4294967290])->status);
        $this->assertSame(404, $this->get('/v2/reports/monthly-chart', $w + ['park_id' => 4294967290])->status);
    }

    public function testAWindowOverAClockChangeKeepsEveryDay(): void
    {
        $this->assertSame(32, \Ork\Api\V2\Support\ReportSupport::days('2026-03-01', '2026-04-01'));
        $this->assertSame(32, \Ork\Api\V2\Support\ReportSupport::days('2026-10-15', '2026-11-15'));
        $this->assertSame(1, \Ork\Api\V2\Support\ReportSupport::days('2026-03-08', '2026-03-08'));
    }

    public function testMonthlyChart(): void
    {
        $r = $this->get('/v2/reports/monthly-chart', $this->window(120) + ['kingdom_id' => $this->kingdom]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = $this->json($r)['data'];
        $this->assertNotEmpty($rows);
        $this->assertSame(2, max(array_column($rows, 'total')));
        $keys = array_map(static fn (array $m): int => $m['year'] * 100 + $m['month'], $rows);
        $sorted = $keys;
        sort($sorted);
        $this->assertSame($sorted, $keys, 'oldest month first');
    }

    public function testAttendanceSummaryByDateAndWeek(): void
    {
        $ev = $this->events();
        $w = $this->window(30);
        $r = $this->get('/v2/reports/attendance-summary', $w + ['park_id' => $this->park]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = $this->json($r)['data'];
        $this->assertNotEmpty($rows);
        $eventRows = array_values(array_filter($rows, static fn (array $x): bool => $x['event_id'] !== null));
        $this->assertCount(1, $eventRows, 'the published event shows once; the draft one never');
        $this->assertSame($ev['pub'], $eventRows[0]['event_id']);
        $this->assertSame($ev['occPub'], $eventRows[0]['occurrence_id']);
        $this->assertSame(2, $eventRows[0]['attendees']);
        $this->assertStringNotContainsString("Secret", (string) $r->body);
        $dates = array_column($rows, 'date');
        $desc = $dates;
        rsort($desc);
        $this->assertSame($desc, $dates, 'newest first');

        $weekly = $this->get('/v2/reports/attendance-summary', $w + ['kingdom_id' => $this->kingdom, 'by' => 'week']);
        $this->assertSame(200, $weekly->status, (string) $weekly->body);
        foreach ($this->json($weekly)['data'] as $row) {
            $this->assertNull($row['event_id']);
        }
        $this->assertSame(422, $this->get('/v2/reports/attendance-summary', $w + ['kingdom_id' => $this->kingdom, 'by' => 'month'])->status);
    }

    public function testAttendanceSummaryEventScopeAndDraft404(): void
    {
        $ev = $this->events();
        $w = $this->window(30);
        $this->assertSame(404, $this->get('/v2/reports/attendance-summary', $w + ['event_id' => $ev['draft']])->status);
        $this->assertSame(404, $this->get('/v2/reports/distinct-player-stats', $w + ['event_id' => $ev['draft']])->status);
        $r = $this->get('/v2/reports/attendance-summary', $w + ['event_id' => $ev['pub']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(2, $this->json($r)['data'][0]['attendees']);
        $d = $this->get('/v2/reports/distinct-player-stats', $w + ['event_id' => $ev['pub']]);
        $this->assertSame(2, $this->json($d)['data']['total_players']);
    }

    public function testAnEmptyLegacyAnswerIsNotCached(): void
    {
        $q = ['from' => date('Y-m-d', strtotime('-300 days')), 'to' => date('Y-m-d', strtotime('-250 days')), 'kingdom_id' => $this->kingdom];
        $this->assertSame([], $this->json($this->get('/v2/reports/attendance-summary', $q, null, self::READ_KEY))['data']);
        $this->signIn('bob', $this->park, 260); // inside that window, after the empty answer
        $rows = $this->json($this->get('/v2/reports/attendance-summary', $q, null, self::READ_KEY))['data'];
        $this->assertNotSame([], $rows, 'the earlier empty answer was not served from the server cache');
    }

    public function testWindowAndOneOfRulesAndCodes(): void
    {
        $to = date('Y-m-d');
        $ok = $this->get('/v2/reports/distinct-player-stats', ['from' => date('Y-m-d', strtotime('-365 days')), 'to' => $to, 'kingdom_id' => $this->kingdom]);
        $this->assertSame(200, $ok->status, (string) $ok->body);
        $r = $this->get('/v2/reports/distinct-player-stats', ['from' => date('Y-m-d', strtotime('-366 days')), 'to' => $to, 'kingdom_id' => $this->kingdom]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['query.to', 'range'], [$this->json($r)['errors'][0]['field'], $this->json($r)['errors'][0]['code']]);
        $r = $this->get('/v2/reports/event-attendance', []);
        $this->assertSame(['query.kingdom_id', 'one_of'], [$this->json($r)['errors'][0]['field'], $this->json($r)['errors'][0]['code']]);
    }

    public function testEmptySummaryIsEmptyAndLeaksNothing(): void
    {
        // No sign-in in the window: the domain method answers a failure status holding the SQL and the request.
        $r = $this->get('/v2/reports/attendance-summary', ['from' => date('Y-m-d', strtotime('-300 days')), 'to' => date('Y-m-d', strtotime('-250 days')), 'kingdom_id' => $this->kingdom], null, self::READ_KEY);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
        $this->assertStringNotContainsStringIgnoringCase('select', (string) $r->body);
        $this->assertStringNotContainsString('ork_', (string) $r->body);
        $this->assertStringNotContainsString('Bearer', (string) $r->body);
    }

    public function testEventAttendanceListsPublishedOnly(): void
    {
        $ev = $this->events();
        $r = $this->get('/v2/reports/event-attendance', ['kingdom_id' => $this->kingdom]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = $this->json($r)['data'];
        $this->assertCount(1, $rows, (string) $r->body);
        $this->assertSame($ev['pub'], $rows[0]['event_id']);
        $this->assertSame($ev['occPub'], $rows[0]['occurrence_id']);
        $this->assertSame(2, $rows[0]['attendance_count']);
        $this->assertSame(1, $rows[0]['rsvp_count']);
        $this->assertSame($this->park, $rows[0]['park_id']);
        $this->assertSame(12.5, $rows[0]['price']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T09:00:00$/', $rows[0]['start']);
        $this->assertStringNotContainsString("RA{$this->tag} Secret", (string) $r->body);
        $byPark = $this->json($this->get('/v2/reports/event-attendance', ['park_id' => $this->park]))['data'];
        $this->assertCount(1, $byPark);
        $this->assertSame([], $this->json($this->get('/v2/reports/event-attendance', ['park_id' => $this->park2]))['data']);
        $this->assertSame(404, $this->get('/v2/reports/event-attendance', ['kingdom_id' => 4294967290])->status);
    }

    public function testReadPurity(): void
    {
        $before = $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance WHERE kingdom_id = ' . $this->kingdom)->fetchColumn();
        $this->get('/v2/reports/attendance-summary', $this->window() + ['kingdom_id' => $this->kingdom]);
        $this->get('/v2/reports/monthly-chart', $this->window() + ['kingdom_id' => $this->kingdom]);
        $after = $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance WHERE kingdom_id = ' . $this->kingdom)->fetchColumn();
        $this->assertSame($before, $after);
    }

    // ---- R-12.3 ---------------------------------------------------------------------------------------------------

    /** A park officer (edit) of $this->park, plus dues and a waiver for alice, who is the player the reports show. */
    private function officerAndDues(): void
    {
        $this->p['officer'] = $this->fx->player(['persona' => "RA{$this->tag} Officer", 'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0, 'suspended' => 0, 'active' => 1]);
        $this->fx->insert('authorization', ['mundane_id' => $this->p['officer'], 'park_id' => $this->park, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $this->fx->updatePlayer($this->p['alice'], ['waivered' => 1]);
        $this->fx->updatePlayer($this->p['bob'], ['waivered' => 0]);
        $this->fx->insert('dues', ['mundane_id' => $this->p['alice'], 'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'dues_from' => date('Y-m-d', strtotime('-100 days')), 'dues_until' => date('Y-m-d', strtotime('+100 days')), 'dues_for_life' => 0, 'revoked' => 0]);
    }

    private function parkAttendance(array $extra, ?string $viewer = null, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->get('/v2/reports/park-attendance', $this->window() + $extra, $viewer, $key);
    }

    public function testBoundary123(): void
    {
        $w = $this->window();
        $this->assertBoundary('getReportsParkAttendance', [], null, $w + ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('getReportsNewPlayerAttendance', [], null, $w + ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listReportsActivePlayers', [], null, ['kingdom_id' => $this->kingdom]);
    }

    public function testParkAttendanceAllParksIsKeylessAndNamesNoOne(): void
    {
        $r = $this->parkAttendance(['kingdom_id' => $this->kingdom, 'period' => 'annually']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame(2, $d['unique_players']);
        $this->assertSame([], $d['players']);
        $this->assertNotContains(0, array_column($d['parks'], 'park_id'), 'no empty trailing row');
        $byPark = array_column($d['parks'], null, 'park_id');
        $this->assertSame(4, $byPark[$this->park]['total_sign_ins']);
        $this->assertSame(2, $byPark[$this->park]['unique_players']);
        $this->assertSame(1, $byPark[$this->park2]['total_sign_ins']);
        $this->assertSame(date('Y'), $byPark[$this->park]['period']);
        $this->assertStringNotContainsString("RA{$this->tag} Alice", (string) $r->body);
        $this->assertSame(200, $this->parkAttendance(['kingdom_id' => $this->kingdom], null, self::KEY)->status);
        $this->assertSame(200, $this->get('/v2/reports/park-attendance', $this->window() + ['kingdom_id' => $this->kingdom], null, [], false)->status);
        $this->assertStringContainsString('public', $this->header($r, 'Cache-Control'));
    }

    public function testParkAttendanceNeedsAKingdomOrAPark(): void
    {
        $this->assertProblem($this->parkAttendance([]), 422, 'validation_failed');
        $this->assertSame(404, $this->parkAttendance(['kingdom_id' => 4294967290])->status);
        $this->assertSame(422, $this->parkAttendance(['kingdom_id' => $this->kingdom, 'period' => 'daily'])->status);
    }

    public function testSinglePark401WithoutActorAndNeverFromCache(): void
    {
        $this->officerAndDues();
        $q = ['park_id' => $this->park, 'period' => 'annually'];
        $this->assertProblem($this->parkAttendance($q), 401, 'actor_required');
        $this->assertProblem($this->parkAttendance($q, null, self::READ_KEY), 401, 'actor_required');
        $warm = $this->parkAttendance($q, 'stranger');
        $this->assertSame(200, $warm->status, (string) $warm->body);
        // the answer is now in the server cache: an anonymous caller must still be refused, not served it
        $this->assertProblem($this->parkAttendance($q), 401, 'actor_required');
        $this->assertSame('private, no-store', $this->header($warm, 'Cache-Control'));
        $this->assertProblem($this->parkAttendance(['park_id' => 4294967290], 'stranger'), 404, 'not_found');
    }

    public function testSingleParkTiersAndLeakCanary(): void
    {
        $this->officerAndDues();
        $q = ['park_id' => $this->park, 'period' => 'annually'];
        $stranger = $this->parkAttendance($q, 'stranger');
        $this->assertSame(200, $stranger->status, (string) $stranger->body);
        $d = $this->json($stranger)['data'];
        $this->assertSame($this->park, $d['park_id']);
        $this->assertSame([], $d['parks']);
        $byPlayer = array_column($d['players'], null, 'player_id');
        $this->assertSame(3, $byPlayer[$this->p['alice']]['sign_in_count']);
        $this->assertArrayNotHasKey('waivered', $byPlayer[$this->p['alice']]);
        $this->assertArrayNotHasKey('dues_paid', $byPlayer[$this->p['alice']]);
        foreach (['alice', 'bob'] as $who) {
            foreach (["ra$who{$this->tag}", "ra$who.{$this->tag}@example.org"] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $stranger->body);
            }
        }
        foreach (["Alis{$this->tag}", "Quill{$this->tag}"] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $stranger->body);
        }

        $officer = $this->json($this->parkAttendance($q, 'officer'))['data'];
        $row = array_column($officer['players'], null, 'player_id')[$this->p['alice']];
        $this->assertTrue($row['waivered']);
        $this->assertSame(date('Y-m-d', strtotime('+100 days')), $row['dues_paid']);
        $bob = array_column($officer['players'], null, 'player_id')[$this->p['bob']];
        $this->assertFalse($bob['waivered']);
        $this->assertNull($bob['dues_paid']);
        // an officer of another park sees neither
        $far = $this->fx->player(['persona' => "RA{$this->tag} Far", 'kingdom_id' => $this->otherKingdom, 'park_id' => 0, 'is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0, 'suspended' => 0, 'active' => 1]);
        $this->p['far'] = $far;
        $this->fx->insert('authorization', ['mundane_id' => $far, 'park_id' => 0, 'kingdom_id' => $this->otherKingdom, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $farRow = array_column($this->json($this->parkAttendance($q, 'far'))['data']['players'], null, 'player_id')[$this->p['alice']];
        $this->assertArrayNotHasKey('waivered', $farRow);
        // min_sign_ins and local_players_only
        $min = $this->json($this->parkAttendance($q + ['min_sign_ins' => 3], 'stranger'))['data']['players'];
        $this->assertSame([$this->p['alice']], array_column($min, 'player_id'));
    }

    public function testNewPlayerAttendanceSummaryIsKeyless(): void
    {
        $q = ['from' => date('Y-m-d', strtotime('-30 days')), 'to' => date('Y-m-d')];
        $r = $this->get('/v2/reports/new-player-attendance', $q + ['kingdom_id' => $this->kingdom]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame([], $d['players']);
        $byPark = array_column($d['summary'], null, 'park_id');
        $this->assertSame(2, $byPark[$this->park]['new_players']);
        $this->assertSame(0, $byPark[$this->park2]['new_players']);
        $this->assertNull($byPark[$this->park]['kingdom_id']);
        $this->assertStringNotContainsString("RA{$this->tag} Alice", (string) $r->body);
        $one = $this->json($this->get('/v2/reports/new-player-attendance', $q + ['park_id' => $this->park]))['data']['summary'];
        $this->assertSame([$this->park], array_column($one, 'park_id'));
        // no scope: one row per active kingdom
        $all = $this->json($this->get('/v2/reports/new-player-attendance', $q))['data']['summary'];
        $mine = array_column($all, null, 'kingdom_id')[$this->kingdom];
        $this->assertSame(2, $mine['new_players']);
        $this->assertNull($mine['park_id']);
    }

    public function testNewPlayerDetailsNeedAnActor(): void
    {
        $q = ['from' => date('Y-m-d', strtotime('-30 days')), 'to' => date('Y-m-d'), 'kingdom_id' => $this->kingdom, 'include_player_details' => 'true'];
        $this->assertProblem($this->get('/v2/reports/new-player-attendance', $q), 401, 'actor_required');
        $r = $this->get('/v2/reports/new-player-attendance', $q, 'stranger');
        $this->assertSame(200, $r->status, (string) $r->body);
        $players = array_column($this->json($r)['data']['players'], null, 'player_id');
        $this->assertSame(3, $players[$this->p['alice']]['visits_in_period']);
        $this->assertSame($this->park, $players[$this->p['alice']]['park_id']);
        $this->assertSame(date('Y-m-d', strtotime('-28 days')), $players[$this->p['alice']]['first_sign_in']);
        $this->assertStringNotContainsString("Quill{$this->tag}", (string) $r->body);
        $this->assertStringNotContainsString("ralice{$this->tag}", (string) $r->body);
        // not from the cache for an anonymous caller after it was warmed
        $this->assertProblem($this->get('/v2/reports/new-player-attendance', $q), 401, 'actor_required');
        // details without a scope
        unset($q['kingdom_id']);
        $this->assertProblem($this->get('/v2/reports/new-player-attendance', $q, 'stranger'), 422, 'validation_failed');
        $this->assertProblem($this->get('/v2/reports/new-player-attendance', $q + ['kingdom_id' => $this->kingdom, 'park_id' => $this->park], 'stranger'), 422, 'validation_failed');
    }

    public function testActivePlayersNeedsAnActorAndTiersDuesAndWaiver(): void
    {
        $this->officerAndDues();
        $q = ['kingdom_id' => $this->kingdom, 'minimum_days' => 1, 'minimum_credits' => 1];
        $this->assertProblem($this->get('/v2/reports/active-players', $q, null, self::KEY, false), 401, 'key_required');
        $this->assertProblem($this->get('/v2/reports/active-players', $q, null, self::READ_KEY), 401, 'actor_required');
        $r = $this->get('/v2/reports/active-players', $q, 'stranger', self::READ_KEY);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = array_column($this->json($r)['data'], null, 'player_id');
        $this->assertSame(3, $rows[$this->p['alice']]['days_attended']);
        $this->assertSame($this->park, $rows[$this->p['alice']]['park_id']);
        $this->assertArrayNotHasKey('dues_paid', $rows[$this->p['alice']]);
        $this->assertArrayNotHasKey('waivered', $rows[$this->p['alice']]);
        $this->assertStringNotContainsString("Quill{$this->tag}", (string) $r->body);
        $this->assertStringNotContainsString("ralice.{$this->tag}@example.org", (string) $r->body);
        // a key without reports:read is refused
        $this->assertProblem($this->get('/v2/reports/active-players', $q, 'officer', self::KEY), 403, 'insufficient_scope');

        $officer = array_column($this->json($this->get('/v2/reports/active-players', $q, 'officer', self::READ_KEY))['data'], null, 'player_id');
        $this->assertTrue($officer[$this->p['alice']]['dues_paid']);
        $this->assertTrue($officer[$this->p['alice']]['waivered']);
        $this->assertFalse($officer[$this->p['bob']]['dues_paid']);
        // the officer answer is not served to the stranger afterwards
        $again = array_column($this->json($this->get('/v2/reports/active-players', $q, 'stranger', self::READ_KEY))['data'], null, 'player_id');
        $this->assertArrayNotHasKey('dues_paid', $again[$this->p['alice']]);
        // park scope and minimums
        $byPark = $this->json($this->get('/v2/reports/active-players', ['park_id' => $this->park, 'minimum_days' => 3, 'minimum_credits' => 1], 'stranger', self::READ_KEY))['data'];
        $this->assertSame([$this->p['alice']], array_column($byPark, 'player_id'));
    }

    public function testActivePlayersValidation(): void
    {
        foreach ([[], ['kingdom_id' => $this->kingdom, 'park_id' => $this->park], ['kingdom_id' => $this->kingdom, 'months' => 3, 'weeks' => 5]] as $q) {
            $this->assertProblem($this->get('/v2/reports/active-players', $q, 'stranger', self::READ_KEY), 422, 'validation_failed');
        }
        $this->assertSame(404, $this->get('/v2/reports/active-players', ['kingdom_id' => 4294967290], 'stranger', self::READ_KEY)->status);
        $this->assertSame(422, $this->get('/v2/reports/active-players', ['kingdom_id' => $this->kingdom, 'months' => 99], 'stranger', self::READ_KEY)->status);
    }
}
