<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Event::DefaultAttendanceDate / ClampAttendanceDate: a sign-in is credited to a
 * day the event ran, never to the day the officer got around to entering it.
 */
final class EventAttendanceDateTest extends TestCase
{
    public function testSingleDayEventEnteredWeeksLaterUsesTheEventDay(): void
    {
        $this->assertSame('2026-11-21', Event::DefaultAttendanceDate('2026-11-21 11:00:00', '2026-11-21 17:00:00', '2026-12-04'));
    }

    public function testDuringAMultiDayEventTodayWins(): void
    {
        $this->assertSame('2026-07-25', Event::DefaultAttendanceDate('2026-07-24 12:00:00', '2026-07-27 12:00:00', '2026-07-25'));
    }

    public function testBeforeTheEventUsesDayOne(): void
    {
        $this->assertSame('2026-07-24', Event::DefaultAttendanceDate('2026-07-24 12:00:00', '2026-07-27 12:00:00', '2026-07-23'));
    }

    public function testMissingOrInvertedEndMeansSingleDay(): void
    {
        $this->assertSame('2026-11-03', Event::DefaultAttendanceDate('2026-11-03 09:00:00', null, '2026-11-05'));
        $this->assertSame('2026-11-03', Event::DefaultAttendanceDate('2026-11-03 09:00:00', '0000-00-00 00:00:00', '2026-11-05'));
        $this->assertSame('2026-11-03', Event::DefaultAttendanceDate('2026-11-03 09:00:00', '2024-12-02 09:00:00', '2026-11-05'));
    }

    public function testNoStartFallsBackToToday(): void
    {
        $this->assertSame('2026-12-07', Event::DefaultAttendanceDate(null, null, '2026-12-07'));
    }

    public function testClampKeepsADateInsideTheEvent(): void
    {
        $this->assertSame('2026-07-26', Event::ClampAttendanceDate('2026-07-26', '2026-07-24 12:00:00', '2026-07-27 12:00:00', '2026-08-01'));
    }

    public function testClampRejectsOutsideMalformedAndMissingDates(): void
    {
        $start = '2026-11-21 11:00:00';
        $end = '2026-11-21 17:00:00';
        $this->assertSame('2026-11-21', Event::ClampAttendanceDate('2026-12-05', $start, $end, '2026-12-04'));
        $this->assertSame('2026-11-21', Event::ClampAttendanceDate('2026-11-20', $start, $end, '2026-12-04'));
        $this->assertSame('2026-11-21', Event::ClampAttendanceDate('2026-13-40', $start, $end, '2026-12-04'));
        $this->assertSame('2026-11-21', Event::ClampAttendanceDate('', $start, $end, '2026-12-04'));
        $this->assertSame('2026-11-21', Event::ClampAttendanceDate(null, $start, $end, '2026-12-04'));
    }
}
