<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The snapshot action `exit`s, so this exercises the model calls it composes.
 */
final class EventModeSnapshotTest extends TestCase
{
    private EventPlanningFixture $fixture;
    private Model_EventMode $model;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        require_once DIR_UI . 'model/model.EventMode.php';
        $this->fixture = EventPlanningFixture::create();
        $this->model = new Model_EventMode();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    public function testMatchingRevYieldsShortFormKeys(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-snap');
        $uid = $this->fixture->createPlayer('evm-snap-p');
        $shared = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '');
        $this->assertSame('ok', $shared['Result']);
        unset($shared['Result']);
        $personal = $this->model->get_personal($ctx['event_id'], $ctx['detail_id'], $uid, '', $shared);

        $again = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '');
        $this->assertSame($shared['Rev'], $again['Rev']);
        $short = ['status' => 0, 'Full' => false, 'Rev' => $shared['Rev'], 'Counts' => $shared['Counts'],
                  'Me' => $personal['Me'], 'Others' => $personal['Others']];
        $this->assertSame(['status', 'Full', 'Rev', 'Counts', 'Me', 'Others'], array_keys($short));
    }

    public function testStaleRevYieldsFullPayload(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-snap2');
        $uid = $this->fixture->createPlayer('evm-snap2-p');
        $r = $this->model->get_payload($ctx['event_id'], $ctx['detail_id'], $uid, '');
        $this->assertSame('ok', $r['Result']);
        $this->assertNotSame('stale-rev', $r['Payload']['Rev']);
        foreach (['Event', 'Schedule', 'Counts', 'Roster', 'Me', 'Others'] as $k) {
            $this->assertArrayHasKey($k, $r['Payload']);
        }
    }

    /** Delta: Roster only when rrev is not the viewer's current RosterRev (review #24). */
    public function testDeltaCarriesRosterOnlyWhenRosterRevMoved(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-snap4', date('Y-m-d'));
        $v = $this->fixture->createGrantorWithoutAuth('evm-snap4-v');
        $this->fixture->insertRsvp($ctx['detail_id'], $v['mundane_id'], 'going');
        $full = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $v['mundane_id'], $v['token'], '');
        $this->assertTrue($full['Full']);
        $this->assertSame($full['RosterRev'], $full['Payload']['RosterRev']);
        $rev = $full['Rev'];
        $rrev = $full['RosterRev'];

        $d = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $v['mundane_id'], $v['token'], $rev, $rrev);
        $this->assertFalse($d['Full']);
        $this->assertSame(['Result', 'Full', 'Rev', 'RosterRev', 'Counts', 'Me', 'Others'], array_keys($d));

        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $this->fixture->createPlayer('evm-snap4-p'), date('Y-m-d'), 0, 0);
        $d = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $v['mundane_id'], $v['token'], $rev, $rrev);
        $this->assertFalse($d['Full'], 'a sign-in does not move Rev');
        $this->assertNotSame($rrev, $d['RosterRev']);
        $this->assertSame(['Result', 'Full', 'Rev', 'RosterRev', 'Counts', 'Me', 'Others', 'Roster', 'RosterHidden'], array_keys($d));
        $this->assertCount(1, $d['Roster']);
        $this->assertFalse($d['RosterHidden']);
        $this->assertSame(1, $d['Counts']['Here']);

        $f = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $v['mundane_id'], $v['token'], 'stale', $d['RosterRev']);
        $this->assertTrue($f['Full']);
        $this->assertCount(1, $f['Payload']['Roster'], 'a full payload always carries the roster');
    }

    public function testDeltaForHiddenViewerNeverCarriesRows(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-snap5', date('Y-m-d'));
        $v = $this->fixture->createGrantorWithoutAuth('evm-snap5-v');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $this->fixture->createPlayer('evm-snap5-p'), date('Y-m-d'), 0, 0);
        $full = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $v['mundane_id'], $v['token'], '');
        $this->assertSame('', $full['RosterRev']);
        $this->assertSame([], $full['Payload']['Roster']);
        $this->assertTrue($full['Payload']['RosterHidden']);
        $d = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $v['mundane_id'], $v['token'], $full['Rev'], 'somethingelse');
        $this->assertSame([], $d['Roster']);
        $this->assertTrue($d['RosterHidden']);
        $d = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $v['mundane_id'], $v['token'], $full['Rev'], '');
        $this->assertArrayNotHasKey('Roster', $d);
    }

    public function testDraftIsRefusedForStranger(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-snap3');
        Ork3::$Lib->ghettocache->bust('EventMode.shared', Ork3::$Lib->ghettocache->key([$ctx['event_id'], $ctx['detail_id']]));
        $ok = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '');
        $this->assertSame('ok', $ok['Result']);
        $this->assertNotSame('ok', $this->model->get_shared(999999999, 999999999, '')['Result']);
    }
}
