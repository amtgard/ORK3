<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * FinderStats: the park finder's demand tally. A search is reduced to a coarse
 * map cell and a nearest-park band before anything is stored, crawlers are not
 * counted, and the summary reads back what was recorded.
 */
final class FinderStatsTest extends TestCase
{
    // A cell in the South Pacific that no other test or real search will touch.
    private const LAT = -48.83;
    private const LNG = -123.42;

    private ?PDO $pdo = null;

    private $agent;

    protected function setUp(): void
    {
        $this->agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Safari/605.1.15';
    }

    protected function tearDown(): void
    {
        if ($this->agent === null) {
            unset($_SERVER['HTTP_USER_AGENT']);
        } else {
            $_SERVER['HTTP_USER_AGENT'] = $this->agent;
        }
        if ($this->pdo !== null) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'finder_search WHERE cell_lat = -49.0 AND cell_lng = -123.5');
        }
    }

    private function useDatabase(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->pdo = ReportsFixture::create()->pdo();
        $this->pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/db-migrations/2026-11-28-finder-search-tally.sql'));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'finder_search WHERE cell_lat = -49.0 AND cell_lng = -123.5');
    }

    private function stored(): array
    {
        return $this->pdo->query(
            'SELECT method, nearest, searches, cell_lat, cell_lng, `day` FROM ' . DB_PREFIX . 'finder_search'
            . ' WHERE cell_lat = -49.0 AND cell_lng = -123.5 ORDER BY method, nearest'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testAPointIsReducedToTheCornerOfItsHalfDegreeCell(): void
    {
        $this->assertSame(['lat' => 45.0, 'lng' => -76.0], FinderStats::Cell(45.4215, -75.6972));
        $this->assertSame(['lat' => 45.5, 'lng' => -75.5], FinderStats::Cell(45.5, -75.5));
        $this->assertSame(['lat' => -49.0, 'lng' => -123.5], FinderStats::Cell(self::LAT, self::LNG));
        // Two people a few miles apart are the same cell: nothing finer survives.
        $this->assertSame(FinderStats::Cell(45.41, -75.71), FinderStats::Cell(45.49, -75.52));
    }

    public function testTheNearestParkIsKeptOnlyAsABand(): void
    {
        $this->assertSame('25', FinderStats::Band(0.0));
        $this->assertSame('25', FinderStats::Band(25));
        $this->assertSame('50', FinderStats::Band(25.1));
        $this->assertSame('100', FinderStats::Band(99.9));
        $this->assertSame('none', FinderStats::Band(100.1), 'a park beyond the far limit is not near');
        $this->assertSame('none', FinderStats::Band(null));
        $this->assertSame('none', FinderStats::Band('far'));
    }

    public function testSearchesAreCountedPerCellMethodAndBand(): void
    {
        $this->useDatabase();
        $stats = new FinderStats();

        $stats->Record('locate', self::LAT, self::LNG, null);
        $stats->Record('locate', self::LAT + 0.1, self::LNG - 0.05, 340.0);
        $stats->Record('typed', self::LAT, self::LNG, 12.0);
        $stats->Record('anything else', self::LAT, self::LNG, null);

        $rows = $this->stored();
        $this->assertCount(2, $rows, 'one row per method and band; the same cell twice is one counter');
        $this->assertSame(['locate', 'none', 3], [$rows[0]['method'], $rows[0]['nearest'], (int) $rows[0]['searches']]);
        $this->assertSame(['typed', '25', 1], [$rows[1]['method'], $rows[1]['nearest'], (int) $rows[1]['searches']]);
        $this->assertSame(date('Y-m-d'), $rows[0]['day']);
    }

    public function testCrawlersAndImpossiblePointsAreNotCounted(): void
    {
        $this->useDatabase();
        $stats = new FinderStats();

        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
        $stats->Record('locate', self::LAT, self::LNG, null);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Safari/605.1.15';
        $stats->Record('locate', 'north', self::LNG, null);
        $stats->Record('locate', 95, self::LNG, null);

        $this->assertSame([], $this->stored());
    }

    public function testTheSummaryReportsTotalsAndWhereNobodyWasNearby(): void
    {
        $this->useDatabase();
        $stats  = new FinderStats();
        $before = $stats->Summary(30, 100);
        $this->assertTrue($before['Installed']);

        $stats->Record('locate', self::LAT, self::LNG, null);
        $stats->Record('typed', self::LAT, self::LNG, null);
        $stats->Record('typed', self::LAT, self::LNG, 30.0);

        $after = $stats->Summary(30, 100);
        $this->assertSame($before['Total'] + 3, $after['Total']);
        $this->assertSame($before['ByMethod']['typed'] + 2, $after['ByMethod']['typed']);
        $this->assertSame($before['ByBand']['none'] + 2, $after['ByBand']['none']);
        $this->assertSame($before['ByBand']['50'] + 1, $after['ByBand']['50']);

        $mine = array_values(array_filter($after['Unserved'], fn ($u) => $u['Lat'] === -48.75 && $u['Lng'] === -123.25));
        $this->assertCount(1, $mine, 'the empty searches appear once, at the centre of their cell');
        $this->assertSame(2, $mine[0]['Searches'], 'only the searches that found nobody');
        $this->assertNotSame('', $mine[0]['NearestPark']);
        $this->assertGreaterThan(FinderStats::FAR_MILES, $mine[0]['NearestMiles']);
    }
}
