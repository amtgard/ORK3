<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * AddAttendance / SetAttendance never write a zero or pre-Amtgard date, and an
 * event sign-in is credited to a day the event ran even when the event detail
 * was saved without a date (event_start 0000-00-00).
 */
final class AttendanceDateGuardTest extends TestCase
{
    private AttendanceFixture $fixture;

    private Attendance $attendanceDomain;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }

        unset($_SESSION['is_authorized_mundane_id']);

        $this->fixture = AttendanceFixture::create();
        $this->attendanceDomain = new Attendance();
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);

        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function add(array $request): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $r = $this->attendanceDomain->AddAttendance($request + ['Credits' => 1, 'ClassId' => $this->fixture->firstClassId()]);
        if (($r['Status'] ?? 1) === 0) {
            $this->fixture->trackAttendance((int) $r['Detail']);
        }

        return $r;
    }

    public function testEventSavedWithoutADateCreditsThePostedDay(): void
    {
        $parkId = $this->fixture->firstParkId();
        $ctx = $this->fixture->createPublishedEventAt($parkId, '0000-00-00 00:00:00', '0000-00-00 00:00:00', 'zero');
        $officer = $this->fixture->createEventOfficer($parkId, $ctx['event_id'], 'zero-o');
        $player = $this->fixture->createPlayer($parkId, 'zero-p');

        $r = $this->add([
            'Token' => $officer['token'],
            'EventCalendarDetailId' => $ctx['detail_id'],
            'MundaneId' => $player['mundane_id'],
            'Date' => date('Y-m-d'),
        ]);

        $this->assertSame(0, $r['Status'], json_encode($r));
        $row = $this->fixture->fetchDate((int) $r['Detail']);
        $this->assertSame(date('Y-m-d'), $row['date']);
        $this->assertSame((int) date('Y'), $row['date_year']);
    }

    public function testEventSignInIsClampedToTheEventDays(): void
    {
        $parkId = $this->fixture->firstParkId();
        $first = date('Y-m-d', strtotime('-10 days'));
        $second = date('Y-m-d', strtotime('-9 days'));
        $ctx = $this->fixture->createPublishedEventAt($parkId, $first . ' 10:00:00', date('Y-m-d', strtotime('-8 days')) . ' 18:00:00', 'span');
        $officer = $this->fixture->createEventOfficer($parkId, $ctx['event_id'], 'span-o');

        // A late entry posted with today's date lands on the event's first day.
        $late = $this->fixture->createPlayer($parkId, 'span-late');
        $r = $this->add([
            'Token' => $officer['token'],
            'EventCalendarDetailId' => $ctx['detail_id'],
            'MundaneId' => $late['mundane_id'],
            'Date' => date('Y-m-d'),
        ]);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame($first, $this->fixture->fetchDate((int) $r['Detail'])['date']);

        // A day inside the event is kept as posted.
        $onTime = $this->fixture->createPlayer($parkId, 'span-day2');
        $r = $this->add([
            'Token' => $officer['token'],
            'EventCalendarDetailId' => $ctx['detail_id'],
            'MundaneId' => $onTime['mundane_id'],
            'Date' => $second,
        ]);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame($second, $this->fixture->fetchDate((int) $r['Detail'])['date']);
    }

    public function testParkAttendanceRefusesZeroEmptyAndPreAmtgardDates(): void
    {
        $parkId = $this->fixture->firstParkId();
        $officer = $this->fixture->createParkOfficer($parkId, 'bad-o');
        $player = $this->fixture->createPlayer($parkId, 'bad-p');

        foreach (['0000-00-00', '', '1975-06-01', 'not a date'] as $bad) {
            $r = $this->add([
                'Token' => $officer['token'],
                'ParkId' => $parkId,
                'MundaneId' => $player['mundane_id'],
                'Date' => $bad,
            ]);
            $this->assertNotSame(0, $r['Status'], "Date '{$bad}' was accepted");
        }
    }

    public function testParkAttendanceDateIsStoredAsYmd(): void
    {
        $parkId = $this->fixture->firstParkId();
        $officer = $this->fixture->createParkOfficer($parkId, 'fmt-o');
        $player = $this->fixture->createPlayer($parkId, 'fmt-p');

        $r = $this->add([
            'Token' => $officer['token'],
            'ParkId' => $parkId,
            'MundaneId' => $player['mundane_id'],
            'Date' => '7/6/2024',
        ]);

        $this->assertSame(0, $r['Status'], json_encode($r));
        $row = $this->fixture->fetchDate((int) $r['Detail']);
        $this->assertSame('2024-07-06', $row['date']);
        $this->assertSame(2024, $row['date_year']);
    }

    public function testSetAttendanceRefusesZeroDate(): void
    {
        $parkId = $this->fixture->firstParkId();
        $officer = $this->fixture->createParkOfficer($parkId, 'set-o');
        $player = $this->fixture->createPlayer($parkId, 'set-p');
        $today = date('Y-m-d');

        $r = $this->add([
            'Token' => $officer['token'],
            'ParkId' => $parkId,
            'MundaneId' => $player['mundane_id'],
            'Date' => $today,
        ]);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $id = (int) $r['Detail'];

        unset($_SESSION['is_authorized_mundane_id']);
        $s = $this->attendanceDomain->SetAttendance([
            'Token' => $officer['token'],
            'ParkId' => $parkId,
            'AttendanceId' => $id,
            'MundaneId' => $player['mundane_id'],
            'ClassId' => $this->fixture->firstClassId(),
            'Credits' => 1,
            'Date' => '0000-00-00',
        ]);
        $this->assertNotSame(0, $s['Status']);
        $this->assertSame($today, $this->fixture->fetchDate($id)['date']);
    }
}
