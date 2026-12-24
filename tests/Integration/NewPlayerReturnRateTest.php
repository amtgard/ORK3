<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Report::GetNewPlayerReturnRate: of the people whose first-ever sign-in fell in
 * the range, who signed in again within the return window.
 *
 * Seeds a fixture park in an otherwise empty stretch so the figures are exact:
 *   A  first visit day 1, back 10 days later           -> new, came back
 *   B  first visit day 1, back 45 days later           -> new, did not (outside the window)
 *   C  first visit day 1, never again                  -> new, did not
 *   D  signed in months before the range, and on day 1 -> not new at all
 */
final class NewPlayerReturnRateTest extends TestCase
{
    private ?ReportsFixture $fixture = null;

    private Report $report;

    private int $parkId = 0;

    private string $day1 = '';

    private string $year = '';

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }

        $this->fixture = ReportsFixture::create();
        $this->report  = new Report();
        $this->parkId  = $this->fixture->firstParkId();
        $pdo           = $this->fixture->pdo();
        $kingdomId     = (int) $pdo->query('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->parkId)->fetchColumn();

        // A year in which this park has no attendance at all.
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance WHERE park_id = ? AND date BETWEEN ? AND ?');
        for ($year = 2003; $year > 1980; $year--) {
            $stmt->execute([$this->parkId, "$year-01-01", "$year-12-31"]);
            if ((int) $stmt->fetchColumn() === 0) {
                $this->year = (string) $year;
                $this->day1 = "$year-03-10";
                break;
            }
        }
        if ($this->day1 === '') {
            $this->fail('No empty year found for the fixture park.');
        }

        $ids = [];
        foreach (['a', 'b', 'c', 'd'] as $who) {
            $ids[$who] = (int) $this->fixture->createPlayer($this->parkId, 'nprr-' . $who)['mundane_id'];
            $this->fixture->insertAttendance($ids[$who], $this->parkId, $kingdomId, $this->day1);
        }
        $after = fn (int $days): string => date('Y-m-d', strtotime($this->day1 . " +$days days"));
        $this->fixture->insertAttendance($ids['a'], $this->parkId, $kingdomId, $after(10));
        $this->fixture->insertAttendance($ids['b'], $this->parkId, $kingdomId, $after(45));
        $this->fixture->insertAttendance($ids['d'], $this->parkId, $kingdomId, "{$this->year}-01-05");
    }

    protected function tearDown(): void
    {
        if ($this->fixture !== null) {
            $this->fixture->cleanup();
            $this->fixture = null;
        }
    }

    private function parkRow(array $response): ?array
    {
        foreach ($response['Parks'] as $row) {
            if ((int) $row['ParkId'] === $this->parkId) {
                return $row;
            }
        }
        return null;
    }

    public function testOnlyFirstTimersCountAndOnlyAReturnInsideTheWindowCounts(): void
    {
        $r = $this->report->GetNewPlayerReturnRate(['StartDate' => "{$this->year}-03-01", 'EndDate' => "{$this->year}-03-31"]);

        $this->assertSame(0, (int) $r['Status']['Status']);
        $this->assertSame(Report::RETURN_WINDOW_DAYS, $r['WindowDays']);
        $row = $this->parkRow($r);
        $this->assertNotNull($row, 'fixture park missing from the report');
        $this->assertSame(3, $row['Newcomers'], 'A, B and C are new; D signed in before the range');
        $this->assertSame(1, $row['Returned'], 'only A came back inside the window');
    }

    public function testEveryParkReturnsNoMoreThanItsNewcomers(): void
    {
        $r = $this->report->GetNewPlayerReturnRate(['StartDate' => "{$this->year}-01-01", 'EndDate' => "{$this->year}-12-31"]);
        foreach ($r['Parks'] as $row) {
            $this->assertGreaterThan(0, $row['ParkId']);
            $this->assertGreaterThan(0, $row['Newcomers']);
            $this->assertLessThanOrEqual($row['Newcomers'], $row['Returned']);
        }
    }

    public function testTheRangeNeverEndsInsideTheReturnWindow(): void
    {
        $latest = date('Y-m-d', strtotime('-' . Report::RETURN_WINDOW_DAYS . ' days'));

        $r = $this->report->GetNewPlayerReturnRate(['StartDate' => date('Y-m-d', strtotime('-90 days')), 'EndDate' => date('Y-m-d')]);
        $this->assertSame($latest, $r['EndDate'], 'an end date of today is pulled back so everyone has had the full window');

        $r = $this->report->GetNewPlayerReturnRate(['StartDate' => 'last spring', 'EndDate' => "x' OR 1=1"]);
        $this->assertSame($latest, $r['EndDate'], 'anything that is not a date falls back to the default range');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $r['StartDate']);
        $this->assertLessThanOrEqual($r['EndDate'], $r['StartDate']);
    }
}
