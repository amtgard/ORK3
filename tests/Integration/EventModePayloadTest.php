<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.EventMode.php';

final class EventModePayloadTest extends TestCase
{
    private EventPlanningFixture $fixture;
    private Model_EventMode $model;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = EventPlanningFixture::create();
        $this->model = new Model_EventMode();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /** @return array{0:array,1:array} [ctx, viewer] */
    private function live(string $suffix, string $status = 'published'): array
    {
        $ctx = $this->fixture->createPublishedEventOn($suffix, date('Y-m-d'), $status);
        return [$ctx, $this->fixture->createGrantorWithoutAuth($suffix . '-v')];
    }

    private function get(array $ctx, array $viewer): array
    {
        return $this->model->get_payload($ctx['event_id'], $ctx['detail_id'], $viewer['mundane_id'], $viewer['token']);
    }

    public function testTopLevelKeysAndRowShapes(): void
    {
        [$ctx, $v] = $this->live('evm-p1');
        $staff = $this->fixture->createGrantorWithoutAuth('evm-p1-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Feastocrat', false);
        $sid = $this->fixture->insertScheduleAt($ctx['detail_id'], 'Feast', 'Feast and Food', date('Y-m-d') . ' 18:00:00', date('Y-m-d') . ' 20:00:00');
        $this->fixture->setScheduleMeal($sid, 'Roast boar', 10.0);
        $this->fixture->insertScheduleLead($sid, $staff['mundane_id']);
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $staff['mundane_id'], date('Y-m-d'), $this->fixture->firstClassId());

        $r = $this->get($ctx, $v);
        $this->assertSame('ok', $r['Result']);
        $p = $r['Payload'];
        $keys = array_keys($p);
        sort($keys);
        $want = ['Rev', 'Event', 'Venue', 'Schedule', 'Categories', 'Staff', 'Fees', 'Links', 'Counts', 'Roster', 'Weather', 'Me', 'Others'];
        sort($want);
        $this->assertSame($want, $keys);

        $k = array_keys($p['Staff'][0]);
        sort($k);
        $this->assertSame(['LeadCategories', 'MundaneId', 'Persona', 'RoleName'], $k);

        $k = array_keys($p['Roster'][0]);
        sort($k);
        $this->assertSame(['ClassName', 'IsStaff', 'KingdomAbbr', 'LastDate', 'MundaneId', 'Online', 'ParkAbbr', 'ParkName', 'Persona'], $k);
        $this->assertTrue($p['Roster'][0]['IsStaff']);

        $it = $p['Schedule'][0];
        $this->assertArrayNotHasKey('Modified', $it);
        $k = array_keys($it['Leads'][0]);
        sort($k);
        $this->assertSame(['MundaneId', 'Persona'], $k);
        $this->assertSame('Roast boar', $it['Menu']);
        $this->assertSame(10.0, $it['Cost']);
        foreach (['Dietary', 'Allergens'] as $f) {
            $this->assertArrayHasKey($f, $it);
        }
    }

    public function testDraftRefusedForStrangerOkForCreator(): void
    {
        [$ctx, $stranger] = $this->live('evm-p5', 'draft');
        $this->assertSame('refused', $this->get($ctx, $stranger)['Result']);
        $creator = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_EDIT, 'evm-p5-creator');
        $r = $this->get($ctx, $creator);
        $this->assertSame('ok', $r['Result']);
        $this->assertSame('draft', $r['Payload']['Event']['Status']);
    }

    public function testUnknownEventIsNotFound(): void
    {
        [, $v] = $this->live('evm-p5b');
        $this->assertSame('not_found', $this->model->get_payload(2147483000, 2147483000, $v['mundane_id'], $v['token'])['Result']);
    }

    public function testRevStableChangesWithSharedNotPersonal(): void
    {
        [$ctx, $v] = $this->live('evm-p6');
        $rev1 = $this->get($ctx, $v)['Payload']['Rev'];
        $this->assertSame($rev1, $this->get($ctx, $v)['Payload']['Rev']);
        $this->fixture->insertDietary($v['mundane_id'], ['diet_vegan' => 1]);
        $this->assertSame($rev1, $this->get($ctx, $v)['Payload']['Rev']);
        $this->fixture->insertScheduleAt($ctx['detail_id'], 'New thing', 'Class', date('Y-m-d') . ' 10:00:00', date('Y-m-d') . ' 11:00:00');
        $this->assertNotSame($rev1, $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], $v['token'])['Rev']);
    }

    public function testUnsafeLinkDropped(): void
    {
        [$ctx, $v] = $this->live('evm-p7');
        $this->fixture->insertLink($ctx['detail_id'], 'Bad', 'javascript:alert(1)', 'fa-link');
        $this->fixture->insertLink($ctx['detail_id'], 'Good', 'https://example.org/x', 'fa-scroll');
        $p = $this->get($ctx, $v)['Payload'];
        $this->assertCount(1, $p['Links']);
        $this->assertSame('Good', $p['Links'][0]['Title']);
    }

    public function testDietaryLabelsOrder(): void
    {
        [$ctx, $v] = $this->live('evm-p9');
        $this->fixture->insertDietary($v['mundane_id'], ['diet_vegan' => 1, 'allergen_peanuts' => 2]);
        $this->assertSame(['Vegan', 'Peanuts (severe)'], $this->get($ctx, $v)['Payload']['Me']['Dietary']['Labels']);
    }

    public function testOthersExcludesCurrentAndNonRunning(): void
    {
        [$ctx, $v] = $this->live('evm-p10');
        $this->fixture->insertRsvp($ctx['detail_id'], $v['mundane_id'], 'going');
        $past = $this->fixture->createPublishedEventOn('evm-p10b', date('Y-m-d', strtotime('-30 days')));
        $this->fixture->insertRsvp($past['detail_id'], $v['mundane_id'], 'going');
        $other = $this->fixture->createPublishedEventOn('evm-p10c', date('Y-m-d'));
        $this->fixture->insertRsvp($other['detail_id'], $v['mundane_id'], 'interested');
        $ids = array_column($this->get($ctx, $v)['Payload']['Others'], 'DetailId');
        $this->assertSame([$other['detail_id']], $ids);
    }
}
