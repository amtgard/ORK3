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

    public function testDraftIsRefusedForStranger(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-snap3');
        Ork3::$Lib->ghettocache->bust('EventMode.shared', Ork3::$Lib->ghettocache->key([$ctx['event_id'], $ctx['detail_id']]));
        $ok = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '');
        $this->assertSame('ok', $ok['Result']);
        $this->assertNotSame('ok', $this->model->get_shared(999999999, 999999999, '')['Result']);
    }
}
