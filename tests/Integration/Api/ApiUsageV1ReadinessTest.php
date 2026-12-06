<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ApiUsage::v1_readiness / v1_criteria (V-10) against fixture rows in ork_api_usage.
 * Fixture days sit in 2031 so no real or parallel-agent row falls inside the windows; every
 * number is also reconciled with a direct SQL SUM over the same days.
 */
final class ApiUsageV1ReadinessTest extends TestCase
{
    private const DAY = '2031-06-30';
    private PDO $pdo;

    private const MAP = [
        'Search/Player' => ['searchPlayers'],
        'Player/GetPlayer' => ['getPlayer'],
        'Player/UpdatePlayer' => ['updatePlayer'],
        'Player/CreatePlayer' => [],
    ];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->wipe();
        // version, key, client, endpoint, calls, 4xx
        $rows = [
            [1, 0, 'ORK-Web', 'Search/Player', 100, 0],
            [1, 5, 'mORK on iOS', 'Player/GetPlayer', 40, 4],
            [1, 0, 'mORK on iOS', 'Player/UpdatePlayer', 10, 0],
            [1, 0, 'SomeBot', 'Zzz/NoSuchMethod', 5, 1],
            [1, 0, 'SomeBot', 'Player/CreatePlayer', 3, 0],
            [2, 5, 'mORK on iOS', 'getPlayer', 50, 0],
            [2, 5, 'mORK on iOS', 'updatePlayer', 20, 0],
            [2, 7, 'jsork', 'searchPlayers', 30, 0],
        ];
        foreach ($rows as [$v, $k, $c, $e, $n, $e4]) {
            $this->put(self::DAY, $v, $k, $c, $e, $n, $e4);
        }
        // an older v1 web call, ten days earlier
        $this->put('2031-06-20', 1, 0, 'ORK-Web', 'Search/Player', 7, 0);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->wipe();
        }
    }

    private function wipe(): void
    {
        $this->pdo->exec("DELETE FROM " . DB_PREFIX . "api_usage WHERE day >= '2031-01-01' AND day < '2032-01-01'");
    }

    private function put(string $day, int $v, int $key, string $client, string $endpoint, int $calls, int $e4): void
    {
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'api_usage (day, api_version, api_key_id, client, endpoint, calls, errors_4xx) VALUES (?,?,?,?,?,?,?)');
        $st->execute([$day, $v, $key, $client, $endpoint, $calls, $e4]);
    }

    private function sql(string $where): int
    {
        return (int)$this->pdo->query('SELECT COALESCE(SUM(calls),0) FROM ' . DB_PREFIX . "api_usage WHERE day >= '2031-01-01' AND day < '2032-01-01' AND $where")->fetchColumn();
    }

    private function now(string $day = self::DAY): int
    {
        return strtotime($day . ' 12:00:00 UTC');
    }

    public function testTotalsClientsKeysReconcileWithSql(): void
    {
        $r = (new ApiUsage())->v1_readiness(30, self::MAP, $this->now());
        $this->assertSame('2031-06-01', $r['from']);
        $v1 = $this->sql('api_version = 1');
        $v2 = $this->sql('api_version = 2');
        $this->assertSame(165, $v1);
        $this->assertSame($v1, $r['totals']['v1']);
        $this->assertSame($v2, $r['totals']['v2']);
        $this->assertSame($v1 + $v2, $r['totals']['all']);
        $this->assertSame(round($v1 / ($v1 + $v2) * 100, 2), $r['totals']['v1_share']);

        $byClient = array_column($r['by_client'], null, 'client');
        $this->assertSame($this->sql("api_version = 1 AND client = 'ORK-Web'"), $byClient['ORK-Web']['calls']);
        $this->assertTrue($byClient['ORK-Web']['first_party']);
        $this->assertFalse($byClient['SomeBot']['first_party']);
        $this->assertSame(50, $byClient['mORK on iOS']['calls']);
        $this->assertSame(4, $byClient['mORK on iOS']['errors']);
        $this->assertSame(40, $byClient['mORK on iOS']['keyed_calls']);
        $this->assertSame('ORK-Web', $r['by_client'][0]['client'], 'busiest first');
        $this->assertSame(array_sum(array_column($r['by_client'], 'calls')), $v1);
        $this->assertSame(array_sum(array_column($r['by_key'], 'calls')), $v1);

        $byKey = array_column($r['by_key'], null, 'api_key_id');
        $this->assertSame($this->sql('api_version = 1 AND api_key_id = 5'), $byKey[5]['calls']);
        $this->assertSame($this->sql('api_version = 1 AND api_key_id = 0'), $byKey[0]['calls']);
    }

    public function testWindowExcludesOlderDays(): void
    {
        $r = (new ApiUsage())->v1_readiness(5, self::MAP, $this->now());
        $this->assertSame(158, $r['totals']['v1']);
        $r = (new ApiUsage())->v1_readiness(30, self::MAP, $this->now('2031-07-05'));
        $this->assertSame(165, $r['totals']['v1'], 'the 20 June row is inside 30 days of 5 July');
        $r = (new ApiUsage())->v1_readiness(5, self::MAP, $this->now('2031-07-05'));
        $this->assertSame(0, $r['totals']['v1']);
        $this->assertSame(0.0, $r['totals']['v1_share']);
    }

    public function testPartiesAndConsumers(): void
    {
        $r = (new ApiUsage())->v1_readiness(30, self::MAP, $this->now());
        $this->assertSame(107, $r['party']['first_party']);
        $this->assertSame(58, $r['party']['third_party']);
        $this->assertSame(round(58 / 165 * 100, 2), $r['party']['third_party_share_of_v1']);
        $this->assertSame(round(58 / 265 * 100, 2), $r['party']['third_party_share_of_total']);
        $c = array_column($r['consumers'], null, 'name');
        $this->assertSame(50, $c['mORK']['v1_calls']);
        $this->assertSame(70, $c['mORK']['v2_calls']);
        $this->assertSame(round(70 / 120 * 100, 2), $c['mORK']['v2_percent']);
        $this->assertSame(80.0, $c['mORK']['keyed_percent']);
        $this->assertSame(100.0, $c['jsork']['v2_percent']);
        $this->assertSame(0.0, $c['Listmancer']['v2_percent']);
    }

    public function testMethodsWithTrafficButNoSuccessor(): void
    {
        $r = (new ApiUsage())->v1_readiness(30, self::MAP, $this->now());
        $got = array_column($r['no_successor'], null, 'endpoint');
        $this->assertSame(['Zzz/NoSuchMethod', 'Player/CreatePlayer'], array_keys($got));
        $this->assertSame(5, $got['Zzz/NoSuchMethod']['calls']);
        $this->assertFalse($got['Zzz/NoSuchMethod']['mutating']);
        $this->assertTrue($got['Player/CreatePlayer']['mutating']);
        // matching is case-insensitive
        $lc = (new ApiUsage())->v1_readiness(30, ['search/player' => ['x'], 'player/getplayer' => ['y'], 'player/updateplayer' => ['z']], $this->now());
        $this->assertCount(2, $lc['no_successor']);
    }

    public function testCriteriaCarryTheMeasuredNumbers(): void
    {
        $crit = array_column((new ApiUsage())->v1_criteria(self::MAP, $this->now()), null, 'id');
        $this->assertSame(['Keyed', 'Keyed', 'Keyed', 'Read-only', 'Read-only', 'Sunset', 'Sunset', 'Sunset', 'Sunset', 'Sunset', 'Sunset'], array_column(array_values($crit), 'stage'));
        // unkeyed non-browser: SomeBot 8 + mORK key-0 10 = 18 of 165
        $this->assertSame(round(18 / 165 * 100, 2) . '% (18 of 165 calls, last 14 days)', $crit['keyed_unkeyed']['value']);
        $this->assertFalse($crit['keyed_unkeyed']['met']);
        // v1 writes: UpdatePlayer 10 + CreatePlayer 3 of v2 writes 20
        $this->assertSame(round(13 / 33 * 100, 2) . '% (13 v1 of 33, 30-day total)', $crit['ro_mutations']['value']);
        $this->assertFalse($crit['ro_mutations']['met']);
        $this->assertSame('1', $crit['ro_orphans']['value']);
        $this->assertSame('2', $crit['sunset_orphans']['value']);
        $this->assertFalse($crit['sunset_consumers']['met']);
        $this->assertNull($crit['keyed_outreach']['met']);
        $this->assertNull($crit['sunset_brownouts']['met']);
        $this->assertStringContainsString('0 day(s) with none in a row', $crit['sunset_first_party']['value']);
    }

    public function testStreaksCountDaysSinceTheLastOffence(): void
    {
        $crit = array_column((new ApiUsage())->v1_criteria(self::MAP, $this->now('2031-07-10')), null, 'id');
        $this->assertStringContainsString('10 day(s) with none in a row', $crit['sunset_first_party']['value']);
        $this->assertStringContainsString('10 day(s) in a row under the line', $crit['sunset_third_party']['value']);
        $this->assertFalse($crit['sunset_first_party']['met']);
        $crit = array_column((new ApiUsage())->v1_criteria(self::MAP, $this->now('2031-08-20')), null, 'id');
        $this->assertTrue($crit['sunset_first_party']['met']);
        $this->assertTrue($crit['sunset_third_party']['met']);
    }

    public function testBundledMapLoadsAndCountsAsSuccessor(): void
    {
        $r = (new ApiUsage())->v1_readiness(30, null, $this->now());
        $got = array_column($r['no_successor'], 'endpoint');
        $this->assertContains('Zzz/NoSuchMethod', $got);
        $this->assertNotContains('Search/Player', $got, 'generated/v1-map.json maps Search/Player');
        $this->assertNotContains('Player/GetPlayer', $got);
    }
}
