<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.EventMode.php';

final class EventModeActiveOccurrencesTest extends TestCase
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

    private function today(int $offset = 0): string
    {
        return date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . $offset . ' days'));
    }

    /** Occurrence from $startOff to $endOff days relative to today. */
    private function occurrence(string $suffix, int $startOff, int $endOff, string $status = 'published'): array
    {
        $ctx = $this->fixture->createPublishedEvent($suffix, $status);
        $this->fixture->setDetailStart($ctx['detail_id'], $this->today($startOff) . ' 09:00:00');
        $this->fixture->setDetailEnd($ctx['detail_id'], $this->today($endOff) . ' 16:00:00');
        return $ctx;
    }

    private function find(array $rows, int $detailId): ?array
    {
        foreach ($rows as $r) {
            if ($r['DetailId'] === $detailId) {
                return $r;
            }
        }
        return null;
    }

    public function testRsvpGoingIsCandidate(): void
    {
        $ctx = $this->occurrence('evm-rsvp', 0, 1);
        $uid = $this->fixture->createPlayer('evm-rsvp-p');
        $this->fixture->insertRsvp($ctx['detail_id'], $uid, 'going');
        $row = $this->find($this->mode->active_occurrences_for_player(['MundaneId' => $uid]), $ctx['detail_id']);
        $this->assertNotNull($row);
        $this->assertTrue($row['Rsvp']);
        $this->assertFalse($row['SignedIn']);
        $this->assertSame('going', $row['RsvpStatus']);
        $this->assertSame($ctx['event_id'], $row['EventId']);
    }

    public function testRsvpInterestedIsCandidate(): void
    {
        $ctx = $this->occurrence('evm-int', 0, 1);
        $uid = $this->fixture->createPlayer('evm-int-p');
        $this->fixture->insertRsvp($ctx['detail_id'], $uid, 'interested');
        $row = $this->find($this->mode->active_occurrences_for_player(['MundaneId' => $uid]), $ctx['detail_id']);
        $this->assertSame('interested', $row['RsvpStatus']);
    }

    public function testSignedIn(): void
    {
        $ctx = $this->occurrence('evm-si', -1, 1);
        $uid = $this->fixture->createPlayer('evm-si-p');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $uid, $this->today());
        $row = $this->find($this->mode->active_occurrences_for_player(['MundaneId' => $uid]), $ctx['detail_id']);
        $this->assertTrue($row['SignedIn']);
        $this->assertFalse($row['Rsvp']);
        $this->assertSame('', $row['RsvpStatus']);
    }

    public function testSignedInAndRsvpIsOneRow(): void
    {
        $ctx = $this->occurrence('evm-both', 0, 1);
        $uid = $this->fixture->createPlayer('evm-both-p');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $uid, $this->today());
        $this->fixture->insertRsvp($ctx['detail_id'], $uid, 'going');
        $rows = $this->mode->active_occurrences_for_player(['MundaneId' => $uid]);
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]['SignedIn']);
        $this->assertTrue($rows[0]['Rsvp']);
        $this->assertSame('going', $rows[0]['RsvpStatus']);
    }

    public function testDraftEventExcluded(): void
    {
        $ctx = $this->occurrence('evm-draft', 0, 1, 'draft');
        $uid = $this->fixture->createPlayer('evm-draft-p');
        $this->fixture->insertRsvp($ctx['detail_id'], $uid, 'going');
        $this->assertSame([], $this->mode->active_occurrences_for_player(['MundaneId' => $uid]));
    }

    public function testEndedTwoDaysAgoExcluded(): void
    {
        $ctx = $this->occurrence('evm-ended', -4, -2);
        $uid = $this->fixture->createPlayer('evm-ended-p');
        $this->fixture->insertRsvp($ctx['detail_id'], $uid, 'going');
        $this->assertSame([], $this->mode->active_occurrences_for_player(['MundaneId' => $uid]));
    }

    public function testStartsTomorrowReturnedButNotRunning(): void
    {
        $ctx = $this->occurrence('evm-tmrw', 1, 2);
        $uid = $this->fixture->createPlayer('evm-tmrw-p');
        $this->fixture->insertRsvp($ctx['detail_id'], $uid, 'going');
        $row = $this->find($this->mode->active_occurrences_for_player(['MundaneId' => $uid]), $ctx['detail_id']);
        $this->assertNotNull($row);
        $this->assertFalse(EventMode::IsRunning($row['Start'], $row['End'], date('Y-m-d H:i')));
    }

    public function testParkDayAttendanceIgnored(): void
    {
        $ctx = $this->occurrence('evm-park', 0, 1);
        $uid = $this->fixture->createPlayer('evm-park-p');
        $this->fixture->insertEventAttendance(0, 0, $uid, $this->today());
        $this->assertSame([], $this->mode->active_occurrences_for_player(['MundaneId' => $uid]));
    }

    public function testOtherPlayersRowsIgnored(): void
    {
        $ctx = $this->occurrence('evm-other', 0, 1);
        $a = $this->fixture->createPlayer('evm-other-a');
        $b = $this->fixture->createPlayer('evm-other-b');
        $this->fixture->insertRsvp($ctx['detail_id'], $a, 'going');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $a, $this->today());
        $this->assertSame([], $this->mode->active_occurrences_for_player(['MundaneId' => $b]));
    }
}
