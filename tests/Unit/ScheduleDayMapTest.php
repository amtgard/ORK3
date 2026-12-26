<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ork_schedule_day_map(): where schedule days land when an occurrence's date
 * window is edited. 2026-12-03 is a Thursday.
 */
final class ScheduleDayMapTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../system/lib/ork3/common.php';
    }

    public function testWholeWeekShiftKeepsEveryWeekday(): void
    {
        // Thu-Sun -> Thu-Sun a week later.
        $m = ork_schedule_day_map('2026-12-03', '2026-12-06', '2026-12-10', '2026-12-13', ['2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06']);
        $this->assertSame(['2026-12-03' => '2026-12-10', '2026-12-04' => '2026-12-11', '2026-12-05' => '2026-12-12', '2026-12-06' => '2026-12-13'], $m);
    }

    public function testSaturdayLandsOnSaturdayWhenWindowSlides(): void
    {
        // Thu-Sun -> Sat-Tue: the Saturday item must stay a Saturday.
        $m = ork_schedule_day_map('2026-12-03', '2026-12-06', '2026-12-05', '2026-12-08', ['2026-12-05']);
        $this->assertSame(['2026-12-05' => '2026-12-05'], $m);
    }

    public function testDroppedThursdayMovesToNearestDay(): void
    {
        // Thu-Sun -> Fri-Sun: Thursday's items go to Friday, the rest hold.
        $m = ork_schedule_day_map('2026-12-03', '2026-12-06', '2026-12-04', '2026-12-06', ['2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06']);
        $this->assertSame(['2026-12-03' => '2026-12-04', '2026-12-04' => '2026-12-04', '2026-12-05' => '2026-12-05', '2026-12-06' => '2026-12-06'], $m);
    }

    public function testDroppedLaterDayMovesBackToNearest(): void
    {
        // Fri-Mon -> Fri-Sun: Monday has no day; Sunday is one away.
        $m = ork_schedule_day_map('2026-12-04', '2026-12-07', '2026-12-04', '2026-12-06', ['2026-12-07']);
        $this->assertSame(['2026-12-07' => '2026-12-06'], $m);
    }

    public function testMissingWeekdayChoosesNearestByWeekdayDistance(): void
    {
        // Old Saturday, new window Mon-Wed: Monday is 2 days on, Wednesday 3 back.
        $m = ork_schedule_day_map('2026-12-05', '2026-12-05', '2026-12-07', '2026-12-09', ['2026-12-05']);
        $this->assertSame(['2026-12-05' => '2026-12-07'], $m);
        // Old Monday, new window Thu only: nothing closer exists.
        $m = ork_schedule_day_map('2026-12-07', '2026-12-07', '2026-12-10', '2026-12-10', ['2026-12-07']);
        $this->assertSame(['2026-12-07' => '2026-12-10'], $m);
    }

    public function testLongWindowPicksOccurrenceNearestPlainShift(): void
    {
        // Old Sat-Sun, new window Fri..next-Sun (10 days) holds two Saturdays; shift of 0 picks the first.
        $m = ork_schedule_day_map('2026-12-05', '2026-12-06', '2026-12-04', '2026-12-13', ['2026-12-05']);
        $this->assertSame(['2026-12-05' => '2026-12-05'], $m);
    }

    public function testVeryLongWindowStillMaps(): void
    {
        // A window over a year long still moves items (no silent give-up).
        $m = ork_schedule_day_map('2026-12-03', '2026-12-06', '2026-12-10', '2028-01-30', ['2026-12-03']);
        $this->assertSame(['2026-12-03' => '2026-12-10'], $m);
    }

    public function testUnchangedOrBadWindowMovesNothing(): void
    {
        $this->assertNull(ork_schedule_day_map('2026-12-03 09:00:00', '2026-12-06 17:00:00', '2026-12-03 10:00', '2026-12-06 18:00', ['2026-12-03']));
        $this->assertNull(ork_schedule_day_map('2026-12-03', '2026-12-06', '2026-12-10', '2026-12-08', ['2026-12-03']));
        $this->assertNull(ork_schedule_day_map('', '', '2026-12-10', '2026-12-12', ['2026-12-03']));
    }
}
