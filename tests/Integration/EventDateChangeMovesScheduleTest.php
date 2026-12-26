<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Editing an occurrence's dates (Event::SetEventDetails) must carry its
 * schedule items along: same weekday where the new window has it, else the
 * nearest day. 2026-12-03 is a Thursday.
 */
final class EventDateChangeMovesScheduleTest extends TestCase
{
    private EventPlanningFixture $fixture;

    private Event $eventDomain;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = EventPlanningFixture::create();
        $this->eventDomain = new Event();
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /** @return array{ctx: array<string,int>, token: string} */
    private function occurrence(string $suffix): array
    {
        // Thu 09:00 -> Sat 16:00.
        $ctx = $this->fixture->createPublishedEventOn($suffix, '2026-12-03');
        $mgr = $this->fixture->createGrantorWithoutAuth($suffix . '-mgr');
        $this->fixture->insertStaff($ctx['detail_id'], $mgr['mundane_id'], 'Mgr', canManage: true);

        return ['ctx' => $ctx, 'token' => $mgr['token']];
    }

    private function edit(array $o, string $start, string $end): array
    {
        unset($_SESSION['is_authorized_mundane_id']);

        return $this->eventDomain->SetEventDetails([
            'Token' => $o['token'],
            'EventId' => $o['ctx']['event_id'],
            'EventCalendarDetailId' => $o['ctx']['detail_id'],
            'Current' => 0,
            'Price' => 0,
            'EventStart' => $start,
            'EventEnd' => $end,
            'Description' => 'moved',
            'Url' => '', 'UrlName' => '', 'MapUrl' => '', 'MapUrlName' => '',
            'Address' => '', 'City' => '', 'Province' => '', 'PostalCode' => '', 'Country' => '',
            'EventType' => '',
        ]);
    }

    public function testWeekLaterKeepsWeekdaysAndTimes(): void
    {
        $o = $this->occurrence('shift-week');
        $d = $o['ctx']['detail_id'];
        $thu = $this->fixture->insertScheduleAt($d, 'Thu', 'Other', '2026-12-03 10:00:00', '2026-12-03 11:00:00');
        $fri = $this->fixture->insertScheduleAt($d, 'Fri late', 'Other', '2026-12-04 19:00:00', '2026-12-05 01:00:00');

        $r = $this->edit($o, '2026-12-10 09:00:00', '2026-12-12 16:00:00');
        $this->assertSame(0, $r['Status']);

        $row = $this->fixture->fetchScheduleRow($thu);
        $this->assertSame('2026-12-10 10:00:00', $row['start_time']);
        $this->assertSame('2026-12-10 11:00:00', $row['end_time']);
        $row = $this->fixture->fetchScheduleRow($fri);
        $this->assertSame('2026-12-11 19:00:00', $row['start_time']);
        $this->assertSame('2026-12-12 01:00:00', $row['end_time']);
    }

    public function testDroppedThursdayMovesToFridayRestStay(): void
    {
        $o = $this->occurrence('shift-drop');
        $d = $o['ctx']['detail_id'];
        $thu = $this->fixture->insertScheduleAt($d, 'Thu', 'Other', '2026-12-03 10:00:00', '2026-12-03 11:00:00');
        $fri = $this->fixture->insertScheduleAt($d, 'Fri', 'Other', '2026-12-04 10:00:00', '2026-12-04 11:00:00');
        $sat = $this->fixture->insertScheduleAt($d, 'Sat', 'Other', '2026-12-05 10:00:00', '2026-12-05 11:00:00');

        // Thu-Sat becomes Fri-Sat; Sunday isn't involved.
        $r = $this->edit($o, '2026-12-04 09:00:00', '2026-12-05 16:00:00');
        $this->assertSame(0, $r['Status']);

        $this->assertSame('2026-12-04 10:00:00', $this->fixture->fetchScheduleRow($thu)['start_time']);
        $this->assertSame('2026-12-04 11:00:00', $this->fixture->fetchScheduleRow($thu)['end_time']);
        $this->assertSame('2026-12-04 10:00:00', $this->fixture->fetchScheduleRow($fri)['start_time']);
        $this->assertSame('2026-12-05 10:00:00', $this->fixture->fetchScheduleRow($sat)['start_time']);
    }

    public function testTimeOnlyEditMovesNothing(): void
    {
        $o = $this->occurrence('shift-none');
        $d = $o['ctx']['detail_id'];
        $a = $this->fixture->insertScheduleAt($d, 'A', 'Other', '2026-12-03 10:00:00', '2026-12-03 11:00:00');

        $r = $this->edit($o, '2026-12-03 08:00:00', '2026-12-05 18:00:00');
        $this->assertSame(0, $r['Status']);
        $this->assertSame('2026-12-03 10:00:00', $this->fixture->fetchScheduleRow($a)['start_time']);
    }
}
