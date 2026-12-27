<?php

declare(strict_types=1);

/**
 * R-14: the stored recap routes through the real kernel (run `php tools/api-spec/build.php` first). Seeds its own
 * ork_weekly_recap rows in far-future weeks (the table's primary key is the week) and its own signin_tally days;
 * assertions on the series look only at those rows, never whole tables.
 */
final class RecapTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read']];
    private const WEEK = '2099-01-05'; // a Monday far past every real week
    private const WEEK_B = '2098-12-29';
    private const DAY = '2099-01-02';

    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = 'R14' . bin2hex(random_bytes(3));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "Kd{$this->tag}", 'abbreviation' => 'K1', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $payload = [
            'WeekStart' => self::WEEK, 'WeekEnd' => '2099-01-11',
            'Knightings' => [['AwardsId' => '9', 'Date' => '2099-01-06', 'MundaneId' => '12', 'Persona' => "Sir {$this->tag}", 'AwardName' => 'Knight of the Flame', 'Peerage' => 'Knight', 'ParkId' => '0', 'ParkName' => null, 'KingdomId' => (string) $this->kingdom, 'KingdomName' => "Kd{$this->tag}"]],
            'Masterhoods' => [], 'Paragons' => [],
            'TopEvents' => [['EventId' => '4', 'EventName' => 'War', 'EventStart' => '2099-01-07 10:00:00', 'EventCalendarDetailId' => '8', 'ParkId' => '0', 'ParkName' => null, 'KingdomId' => '3', 'KingdomName' => 'K', 'Attendance' => 20]],
            'TopParks' => [['ParkId' => '7', 'ParkName' => 'Dragonspire', 'HasHeraldry' => '1', 'KingdomId' => '3', 'KingdomName' => 'K', 'Attendance' => 9]],
            'NewPlayers' => ['Count' => 1, 'Players' => [['MundaneId' => '55', 'Persona' => 'Fresh', 'FirstDate' => '2099-01-06', 'ParkId' => '7', 'ParkName' => 'P', 'KingdomId' => '3', 'KingdomName' => 'K']]],
            'ReturningPlayers' => [['MundaneId' => '56', 'Persona' => 'Back', 'ReturnDate' => '2099-01-06', 'LastPriorDate' => '2098-01-01', 'DaysAway' => 370, 'ParkId' => '7', 'ParkName' => 'P', 'KingdomId' => '3', 'KingdomName' => 'K']],
            'MilestoneEvents' => [['EventId' => '4', 'EventCalendarDetailId' => '8', 'EventName' => 'Practice', 'EventStart' => '2099-01-07 10:00:00', 'EventNumber' => 25, 'ParkId' => '7', 'ParkName' => 'P', 'KingdomId' => '3', 'KingdomName' => 'K']],
            'PlatformStats' => ['Requests' => 1000, 'Bytes' => 2.5e9, 'CacheHits' => 800, 'BlockedOrChallenged' => 12, 'RequestsGlobal' => null, 'TopOtherHost' => ['Host' => 'wiki.example.org', 'Requests' => 50, 'Stopped' => 5], 'StatsVersion' => 2],
            'HumanUsers' => 321,
        ];
        $ins = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'weekly_recap (week_start, computed_at, payload_json) VALUES (?, ?, ?)');
        $ins->execute([self::WEEK, '2099-01-12 06:00:04', json_encode($payload)]);
        $ins->execute([self::WEEK_B, '2099-01-05 06:00:04', json_encode(['WeekStart' => self::WEEK_B, 'WeekEnd' => '2099-01-04', 'PlatformStats' => null, 'HumanUsers' => null])]);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'signin_tally (day, client, signins) VALUES (?, ?, ?), (?, ?, ?)')
            ->execute([self::DAY, 'mORK/1.0', 3, self::DAY, 'Firefox', 4]);
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'weekly_recap WHERE week_start IN (?, ?)')->execute([self::WEEK, self::WEEK_B]);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'signin_tally WHERE day = ?')->execute([self::DAY]);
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

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('listRecapWeeks', []);
        $this->assertBoundary('getRecap', ['week_start' => self::WEEK]);
        $this->assertBoundary('listRecapKingdoms', ['week_start' => self::WEEK]);
        $this->assertBoundary('getRecapKingdom', ['week_start' => self::WEEK, 'kingdom_id' => $this->kingdom]);
        $this->assertBoundary('getRecapTrend', [], null, ['series' => 'traffic']);
    }

    public function testWeeksListsNewestFirstWithWeekEnd(): void
    {
        $r = $this->get('/v2/recap/weeks');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RecapWeekRef');
        $rows = $this->json($r)['data'];
        $this->assertLessThanOrEqual(260, count($rows));
        $this->assertSame(['week_start' => self::WEEK, 'week_end' => '2099-01-11'], $rows[0]);
        $this->assertSame(self::WEEK_B, $rows[1]['week_start']);
    }

    public function testWeekMapsStoredPayload(): void
    {
        $r = $this->call('GET', '/v2/recap/' . self::WEEK);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RecapWeek');
        $d = $this->json($r)['data'];
        $this->assertSame(self::WEEK, $d['week_start']);
        $this->assertSame(9, $d['knightings'][0]['player_award_id']);
        $this->assertNull($d['knightings'][0]['park_id'], 'a stored 0 id is null');
        $this->assertSame($this->kingdom, $d['knightings'][0]['kingdom_id']);
        $this->assertSame("Sir {$this->tag}", $d['knightings'][0]['persona']);
        $this->assertSame('2099-01-07T10:00:00', $d['top_events'][0]['start']);
        $this->assertTrue($d['top_parks'][0]['has_heraldry']);
        $this->assertSame(1, $d['new_players']['count']);
        $this->assertSame(55, $d['new_players']['players'][0]['player_id']);
        $this->assertSame(370, $d['returning_players'][0]['days_away']);
        $this->assertSame(25, $d['milestone_events'][0]['event_number']);
        $this->assertSame(1000, $d['platform_stats']['requests']);
        $this->assertNull($d['platform_stats']['requests_global']);
        $this->assertSame('wiki.example.org', $d['platform_stats']['top_other_host']['host']);
        $this->assertSame(321, $d['human_users']);
        $this->assertSame('2099-01-12T06:00:04Z', $d['computed_at']);
    }

    public function testWeekWithoutTrafficHasNulls(): void
    {
        $r = $this->get('/v2/recap/' . self::WEEK_B);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RecapWeek');
        $d = $this->json($r)['data'];
        $this->assertNull($d['platform_stats']);
        $this->assertNull($d['human_users']);
        $this->assertSame([], $d['knightings']);
    }

    public function testUnknownWeekAndBadDateAnswerProblems(): void
    {
        $this->assertProblem($this->get('/v2/recap/2099-02-02'), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recap/2099-02-02/kingdoms'), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recap/2099-02-02/kingdoms/' . $this->kingdom), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recap/not-a-date'), 422, 'validation_failed');
    }

    public function testKingdomsListIncludesFixtureKingdom(): void
    {
        $r = $this->get('/v2/recap/' . self::WEEK . '/kingdoms');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RecapKingdomRef');
        $row = array_values(array_filter($this->json($r)['data'], fn (array $k): bool => $k['kingdom_id'] === $this->kingdom));
        $this->assertSame("Kd{$this->tag}", $row[0]['name']);
    }

    public function testKingdomRecapComputesFromStoredWeek(): void
    {
        $r = $this->get('/v2/recap/' . self::WEEK . '/kingdoms/' . $this->kingdom);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RecapKingdom');
        $d = $this->json($r)['data'];
        $this->assertSame($this->kingdom, $d['kingdom_id']);
        $this->assertSame(self::WEEK, $d['week_start']);
        $this->assertSame([], $d['knightings'], 'a far-future week has no live rows');
        $this->assertSame(1000, $d['platform_stats']['requests'], 'traffic figures are the stored global ones');
        $this->assertSame(321, $d['human_users']);
    }

    public function testKingdomRecapUnknownKingdomIs404(): void
    {
        $this->assertProblem($this->get('/v2/recap/' . self::WEEK . '/kingdoms/4294967290'), 404, 'not_found');
    }

    public function testSeriesTrafficSigninsAndPlayers(): void
    {
        $r = $this->get('/v2/recap/trends', ['query' => ['series' => 'traffic']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'TrendSeries');
        $d = $this->json($r)['data'];
        $this->assertSame('traffic', $d['series']);
        $byDate = array_column($d['points'], null, 'date');
        $this->assertArrayHasKey(self::WEEK_B, $byDate);
        $this->assertNull($byDate[self::WEEK_B]['visitors'], 'a week with no analytics is a gap');
        $this->assertNull($byDate[self::WEEK_B]['requests']);
        $this->assertSame(1000, $byDate[self::WEEK]['requests']);
        $this->assertSame(321, $byDate[self::WEEK]['visitors']);

        $s = $this->json($this->get('/v2/recap/trends', ['query' => ['series' => 'signins']]))['data'];
        $this->assertMatchesSchema($this->get('/v2/recap/trends', ['query' => ['series' => 'signins']]), 'TrendSeries');
        $day = array_column($s['points'], null, 'date')[self::DAY];
        $this->assertSame([3, 4, 0, 7], [$day['apps'], $day['browsers'], $day['in_app'], $day['total']]);
        $this->assertNull($day['players']);

        $p = $this->get('/v2/recap/trends', ['query' => ['series' => 'weekly_active_players']]);
        $this->assertSame(200, $p->status, (string) $p->body);
        $this->assertMatchesSchema($p, 'TrendSeries');
        $this->assertSame('weekly_active_players', $this->json($p)['data']['series']);
    }

    public function testUnknownOrMissingSeriesIs422(): void
    {
        $this->assertProblem($this->get('/v2/recap/trends', ['query' => ['series' => 'nope']]), 422, 'validation_failed');
        $this->assertProblem($this->get('/v2/recap/trends'), 422, 'validation_failed');
    }

    public function testTrendsLiteralBeatsWeekTemplate(): void
    {
        $r = $this->get('/v2/recap/trends', ['query' => ['series' => 'traffic']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('traffic', $this->json($r)['data']['series'], 'reached the trend handler, not getRecap');
    }

    public function testCacheHeadersAndNotModified(): void
    {
        $r = $this->call('GET', '/v2/recap/weeks');
        $this->assertSame('public, max-age=900', $this->header($r, 'Cache-Control'));
        $etag = $this->header($r, 'ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->call('GET', '/v2/recap/weeks', ['headers' => ['If-None-Match' => $etag]])->status);
    }

    public function testReadIsPure(): void
    {
        $count = fn (): int => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "weekly_recap WHERE week_start IN ('" . self::WEEK . "','" . self::WEEK_B . "')")->fetchColumn();
        $before = $this->pdo->query('SELECT payload_json FROM ' . DB_PREFIX . "weekly_recap WHERE week_start = '" . self::WEEK . "'")->fetchColumn();
        $this->get('/v2/recap/' . self::WEEK);
        $this->get('/v2/recap/' . self::WEEK . '/kingdoms/' . $this->kingdom);
        $this->assertSame(2, $count());
        $this->assertSame($before, $this->pdo->query('SELECT payload_json FROM ' . DB_PREFIX . "weekly_recap WHERE week_start = '" . self::WEEK . "'")->fetchColumn());
    }
}
