<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.EventMode.php';

final class EventModeViewerStatusTest extends TestCase
{
    private EventPlanningFixture $fixture;
    private EventMode $mode;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = EventPlanningFixture::create();
        $this->mode = new EventMode();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    public function testNotSignedIn(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-vs-none');
        $uid = $this->fixture->createPlayer('evm-vs-none-p');
        $s = $this->mode->GetViewerStatus(['MundaneId' => $uid, 'EventCalendarDetailId' => $ctx['detail_id']]);
        $this->assertFalse($s['SignedIn']);
        $this->assertSame([], $s['SignedInDates']);
    }

    public function testTwoDaysDescending(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-vs-two');
        $uid = $this->fixture->createPlayer('evm-vs-two-p');
        $d1 = date('Y-m-d', strtotime('-1 day'));
        $d0 = date('Y-m-d');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $uid, $d1, $this->fixture->firstClassId());
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $uid, $d0, $this->fixture->firstClassId());
        $s = $this->mode->GetViewerStatus(['MundaneId' => $uid, 'EventCalendarDetailId' => $ctx['detail_id']]);
        $this->assertTrue($s['SignedIn']);
        $this->assertSame([$d0, $d1], $s['SignedInDates']);
        $this->assertNotSame('', $s['ClassName']);
    }

    public function testWaiveredAndAbbreviations(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-vs-wv');
        $uid = $this->fixture->createPlayer('evm-vs-wv-p');
        $this->fixture->setPlayerWaivered($uid, true);
        $s = $this->mode->GetViewerStatus(['MundaneId' => $uid, 'EventCalendarDetailId' => $ctx['detail_id']]);
        $this->assertTrue($s['Waivered']);
        $this->assertNotSame('', $s['Persona']);
        $this->assertIsString($s['ParkAbbr']);
        $this->assertIsString($s['KingdomAbbr']);
        $this->fixture->setPlayerWaivered($uid, false);
        $s = $this->mode->GetViewerStatus(['MundaneId' => $uid, 'EventCalendarDetailId' => $ctx['detail_id']]);
        $this->assertFalse($s['Waivered']);
    }
}
