<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * StateOfAmtgard prior-period helpers: the window immediately before the start
 * date, whether it overlaps the data, and the per-row change figures.
 */
final class StateOfAmtgardPriorWindowTest extends TestCase
{
    public function testCalendarYearGivesPreviousYear(): void
    {
        $this->assertSame(
            ['start' => '2022-01-01', 'end' => '2022-12-31', 'days' => 365],
            StateOfAmtgard::PriorWindow('2023-01-01', '2023-12-31')
        );
    }

    public function testLeapYearWindowIsOneDayLonger(): void
    {
        // 366 days before 2024-01-01 reach back into 2022: the window is a day count, not a calendar year.
        $this->assertSame(
            ['start' => '2022-12-31', 'end' => '2023-12-31', 'days' => 366],
            StateOfAmtgard::PriorWindow('2024-01-01', '2024-12-31')
        );
    }

    public function testSingleDayGivesTheDayBefore(): void
    {
        $this->assertSame(
            ['start' => '2026-03-01', 'end' => '2026-03-01', 'days' => 1],
            StateOfAmtgard::PriorWindow('2026-03-02', '2026-03-02')
        );
    }

    public function testBadDatesGiveNull(): void
    {
        $this->assertNull(StateOfAmtgard::PriorWindow('not a date', '2026-01-01'));
        $this->assertNull(StateOfAmtgard::PriorWindow('2026-02-01', '2026-01-01'), 'end before start');
    }

    public function testAllTimeWindowPredatesTheData(): void
    {
        $win = StateOfAmtgard::PriorWindow('1983-03-12', '2026-11-22');
        $this->assertSame('1983-03-11', $win['end']);
        $this->assertFalse(StateOfAmtgard::PriorWindowHasData($win, '1983-03-12'));
    }

    public function testWindowStraddlingTheFirstRecordDoesNotCount(): void
    {
        // The "All Time" button starts at 1990; the 37-year window before it is mostly empty.
        $win = StateOfAmtgard::PriorWindow('1990-01-01', '2026-11-22');
        $this->assertSame('1953-02-09', $win['start']);
        $this->assertFalse(StateOfAmtgard::PriorWindowHasData($win, '1983-03-12'));
        $this->assertFalse(StateOfAmtgard::PriorWindowHasData($win, null), 'no data at all');
    }

    public function testWindowInsideTheDataCounts(): void
    {
        $win = StateOfAmtgard::PriorWindow('2026-01-01', '2026-12-16');
        $this->assertSame(['start' => '2025-01-16', 'end' => '2025-12-31'], ['start' => $win['start'], 'end' => $win['end']]);
        $this->assertTrue(StateOfAmtgard::PriorWindowHasData($win, '1983-03-12'));
        $this->assertTrue(StateOfAmtgard::PriorWindowHasData($win, '2025-01-16'), 'window may start on the first record');
    }

    public function testNoPriorPeriodBlanksEverything(): void
    {
        $this->assertSame(['prior' => null, 'change' => null, 'pct' => null], StateOfAmtgard::PriorChange(313608, null));
    }

    public function testTinyPriorKeepsCountAndDeltaButNotPercent(): void
    {
        $this->assertSame(['prior' => 2, 'change' => 313606, 'pct' => null], StateOfAmtgard::PriorChange(313608, 2));
        $this->assertSame(['prior' => 0, 'change' => 40, 'pct' => null], StateOfAmtgard::PriorChange(40, 0));
    }

    public function testOrdinaryPriorGivesPercent(): void
    {
        $this->assertSame(['prior' => 10, 'change' => 2, 'pct' => 20.0], StateOfAmtgard::PriorChange(12, 10));
        $this->assertSame(['prior' => 200, 'change' => -50, 'pct' => -25.0], StateOfAmtgard::PriorChange(150, 200));
    }
}
