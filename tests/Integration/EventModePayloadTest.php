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
        $this->fixture->insertRsvp($ctx['detail_id'], $v['mundane_id'], 'going');

        $r = $this->get($ctx, $v);
        $this->assertSame('ok', $r['Result']);
        $p = $r['Payload'];
        $keys = array_keys($p);
        sort($keys);
        $want = ['Rev', 'Event', 'Venue', 'Schedule', 'Categories', 'Staff', 'Fees', 'Links', 'Counts', 'Roster', 'RosterHidden', 'RosterRev', 'SiteMap', 'Weather', 'Me', 'Others'];
        sort($want);
        $this->assertSame($want, $keys);

        $k = array_keys($p['Staff'][0]);
        sort($k);
        $this->assertSame(['LeadCategories', 'MundaneId', 'Persona', 'RoleName'], $k);

        $this->assertFalse($p['RosterHidden']);
        $this->assertSame(16, strlen($p['RosterRev']));
        $this->assertSame(
            ['MundaneId', 'Persona', 'ParkAbbr', 'ParkName', 'KingdomAbbr', 'ClassName', 'LastDate', 'Online', 'IsStaff'],
            array_keys($p['Roster'][0])
        );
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

    public function testNoSiteMapGivesNullAndNoPlaces(): void
    {
        [$ctx, $v] = $this->live('evm-m1');
        $this->fixture->insertScheduleAt($ctx['detail_id'], 'Court', 'Court', date('Y-m-d') . ' 18:00:00', date('Y-m-d') . ' 19:00:00');
        $p = $this->get($ctx, $v)['Payload'];
        $this->assertNull($p['SiteMap']);
        $this->assertSame('', $p['Schedule'][0]['Place']);
    }

    /** The server matches a schedule location to its map place, by any of the place's names. */
    public function testSiteMapMarkersAndScheduleItemPlaces(): void
    {
        [$ctx, $v] = $this->live('evm-m2');
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $detail = (int)$ctx['detail_id'];
        $pdo->exec('INSERT INTO ' . DB_PREFIX . "event_sitemap (event_calendardetail_id, ext, token, width, height, uploaded_by)
            VALUES ($detail, 'jpg', 'abcdefabcdefabcd', 800, 600, 1)");
        $pdo->exec('INSERT INTO ' . DB_PREFIX . "event_sitemap_poi (event_calendardetail_id, label, aliases, icon, color, x_pct, y_pct)
            VALUES ($detail, 'Main Field', 'Ditch Field', 'shape-pin', 'slate', 25.5, 60)");
        $a = $this->fixture->insertScheduleAt($detail, 'Ditch', 'Battlegame', date('Y-m-d') . ' 10:00:00', date('Y-m-d') . ' 11:00:00');
        $b = $this->fixture->insertScheduleAt($detail, 'Court', 'Court', date('Y-m-d') . ' 18:00:00', date('Y-m-d') . ' 19:00:00');
        $pdo->exec('UPDATE ' . DB_PREFIX . "event_schedule SET location = 'the ditch field' WHERE event_schedule_id = $a");
        $pdo->exec('UPDATE ' . DB_PREFIX . "event_schedule SET location = 'Somewhere else' WHERE event_schedule_id = $b");

        $p = $this->get($ctx, $v)['Payload'];
        $map = $p['SiteMap'];
        $this->assertSame(['Url', 'SmallUrl', 'Width', 'Height', 'Markers'], array_keys($map));
        $this->assertSame([800, 600], [$map['Width'], $map['Height']]);
        $this->assertSame('', $map['SmallUrl'], 'a small picture has no 1200px rendition');
        $this->assertStringContainsString('abcdefabcdefabcd', $map['Url']);
        $this->assertSame(
            ['Label' => 'Main Field', 'Place' => 'Main Field', 'X' => 25.5, 'Y' => 60.0, 'Fa' => 'fa-location-dot', 'Style' => 'glyph', 'Anchor' => 'bottom', 'Color' => '#546e7a'],
            array_diff_key($map['Markers'][0], ['Id' => 1])
        );
        $places = array_column($p['Schedule'], 'Place', 'EventScheduleId');
        $this->assertSame('Main Field', $places[$a]);
        $this->assertSame('', $places[$b]);
    }

    public function testLargeSiteMapCarriesItsSmallRendition(): void
    {
        [$ctx, $v] = $this->live('evm-m3');
        $this->exec('INSERT INTO ' . DB_PREFIX . "event_sitemap (event_calendardetail_id, ext, token, width, height, uploaded_by)
            VALUES ({$ctx['detail_id']}, 'jpg', 'abcdefabcdefabcd', 2400, 1600, 1)");
        $map = $this->get($ctx, $v)['Payload']['SiteMap'];
        $this->assertStringEndsWith('-abcdefabcdefabcd.jpg', $map['Url']);
        $this->assertStringEndsWith('-abcdefabcdefabcd-s.jpg', $map['SmallUrl']);
    }

    private function exec(string $sql): void
    {
        (new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        ))->exec($sql);
    }

    private function setDetail(array $ctx, string $set): void
    {
        $this->exec('UPDATE ' . DB_PREFIX . "event_calendardetail SET $set WHERE event_calendardetail_id = " . (int) $ctx['detail_id']);
    }

    /** Blank address: the "Held At" park's address, else the event's own park's (as on the event page). */
    public function testVenueUsesTheParkAddressWhenTheOccurrenceHasNone(): void
    {
        [$ctx, $v] = $this->live('evm-v1');
        $this->setDetail($ctx, "at_park_id = 1000002, address = '', city = '', province = '', country = 'United States', location = 'null'");
        $venue = $this->get($ctx, $v)['Payload']['Venue'];
        $this->assertSame(
            ['Iron Vale', '1 Test Lane', 'Testville', 'TS', '00000'],
            [$venue['AtParkName'], $venue['Address'], $venue['City'], $venue['Province'], $venue['PostalCode']]
        );

        [$ctx, $v] = $this->live('evm-v2');
        $this->setDetail($ctx, "at_park_id = NULL, address = '', city = '', province = ''");
        $venue = $this->get($ctx, $v)['Payload']['Venue'];
        $this->assertNotSame('', $venue['AtParkName']);
        $this->assertSame('1 Test Lane', $venue['Address']);
    }

    public function testVenueKeepsItsOwnAddressAndDoesNotNameTheHostParkAsTheSite(): void
    {
        [$ctx, $v] = $this->live('evm-v3');
        $this->setDetail($ctx, "at_park_id = NULL, address = '9 Camp Rd', city = 'Campton', province = 'KY'");
        $venue = $this->get($ctx, $v)['Payload']['Venue'];
        $this->assertSame(['', '9 Camp Rd', 'Campton'], [$venue['AtParkName'], $venue['Address'], $venue['City']]);

        [$ctx, $v] = $this->live('evm-v4');
        $this->setDetail($ctx, "at_park_id = 1000002, address = '9 Camp Rd', city = 'Campton', province = 'KY'");
        $venue = $this->get($ctx, $v)['Payload']['Venue'];
        $this->assertSame(['Iron Vale', '9 Camp Rd'], [$venue['AtParkName'], $venue['Address']]);
    }

    /** A link with no occurrence opens the running one, even when a later date exists. */
    public function testDefaultOccurrencePrefersTheRunningOne(): void
    {
        [$ctx] = $this->live('evm-o1');
        $this->fixture->createDetailOnEvent($ctx['event_id'], date('Y-m-d H:i:s', strtotime('+30 days')), date('Y-m-d H:i:s', strtotime('+31 days')));
        $this->assertSame($ctx['detail_id'], $this->model->default_occurrence_id($ctx['event_id']));
        $this->assertSame(0, $this->model->default_occurrence_id(999999999));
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

    public function testUnknownOccurrenceIsWrongDetail(): void
    {
        [, $v] = $this->live('evm-p5b');
        $this->assertSame('wrong_detail', $this->model->get_payload(2147483000, 2147483000, $v['mundane_id'], $v['token'])['Result']);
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

    /** A sign-in changes the roster and Counts but not the structural Rev (review #24). */
    public function testSignInChangesRosterRevNotRev(): void
    {
        [$ctx, $v] = $this->live('evm-p6b');
        $this->fixture->insertRsvp($ctx['detail_id'], $v['mundane_id'], 'going');
        $a = $this->get($ctx, $v)['Payload'];
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $this->fixture->createPlayer('evm-p6b-p'), date('Y-m-d'), 0, 0);
        $b = $this->get($ctx, $v)['Payload'];
        $this->assertSame($a['Rev'], $b['Rev']);
        $this->assertNotSame($a['RosterRev'], $b['RosterRev']);
        $this->assertSame($a['Counts']['Here'] + 1, $b['Counts']['Here']);
        $this->assertCount(count($a['Roster']) + 1, $b['Roster']);
    }

    /** Roster only for RSVP'd (going/interested), signed-in or staff viewers (review #5). */
    public function testRosterHiddenFromViewersWithNoTieToTheOccurrence(): void
    {
        [$ctx, $v] = $this->live('evm-p14');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $this->fixture->createPlayer('evm-p14-p'), date('Y-m-d'), 0, 0);
        $p = $this->get($ctx, $v)['Payload'];
        $this->assertSame([], $p['Roster']);
        $this->assertTrue($p['RosterHidden']);
        $this->assertSame('', $p['RosterRev']);
        $this->assertSame(1, $p['Counts']['Here'], 'aggregate counts stay public');
        $this->assertStringNotContainsString('evm-p14-p', (string) json_encode($p));

        $staff = $this->fixture->createGrantorWithoutAuth('evm-p14-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Herald', false);
        $signed = $this->fixture->createGrantorWithoutAuth('evm-p14-signed');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $signed['mundane_id'], date('Y-m-d', strtotime('-1 day')), 0, 0);
        $this->fixture->insertRsvp($ctx['detail_id'], $v['mundane_id'], 'interested');
        foreach ([$v, $staff, $signed] as $who) {
            $p = $this->get($ctx, $who)['Payload'];
            $this->assertFalse($p['RosterHidden']);
            $this->assertNotSame([], $p['Roster']);
            $this->assertNotSame('', $p['RosterRev']);
        }
    }

    /** The shared (cached, served to every attendee) part: exact key sets, nothing personal. */
    public function testSharedPayloadExactKeySetHasNothingPersonal(): void
    {
        [$ctx, $v] = $this->live('evm-p11');
        $staff = $this->fixture->createGrantorWithoutAuth('evm-p11-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Autocrat', true);
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $staff['mundane_id'], date('Y-m-d'), $this->fixture->firstClassId());
        $this->fixture->insertDietary($staff['mundane_id'], ['diet_vegan' => 1]);
        $shared = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], $v['token']);
        $this->assertSame('ok', $shared['Result']);
        unset($shared['Result']);
        $this->assertSame(
            ['Rev', 'Event', 'Venue', 'Schedule', 'Categories', 'Staff', 'Fees', 'Links', 'Counts', 'SiteMap', 'Weather'],
            array_keys($shared),
            'the roster is per-viewer, never in the shared part'
        );
        // HostName / HostHeraldryUrl (masthead identity) are public host-profile facts.
        $this->assertSame(
            ['EventId', 'DetailId', 'Name', 'EventType', 'Status', 'Start', 'End', 'Price', 'DescriptionHtml', 'HeraldryUrl', 'BannerUrl',
             'BannerOffsetX', 'BannerOffsetY', 'Url', 'UrlName', 'Kingdom', 'Park', 'HostName', 'HostHeraldryUrl', 'DetailUrl', 'ModeUrl'],
            array_keys($shared['Event'])
        );
        $this->assertIsString($shared['Event']['HostHeraldryUrl']);
        if ($shared['Event']['HostHeraldryUrl'] !== '') {
            $this->assertMatchesRegularExpression('~/heraldry/(park|kingdom)/\d+\.(png|jpg)\?v=\d+$~', $shared['Event']['HostHeraldryUrl']);
        }
        $this->assertSame(['Going', 'Interested', 'Here', 'Online'], array_keys($shared['Counts']));
        $this->assertSame(['MundaneId', 'Persona', 'RoleName', 'LeadCategories'], array_keys($shared['Staff'][0]));
        $json = strtolower((string) json_encode($shared));
        foreach (['"me"', '"managers"', 'email', '"dietary":{', '"labels"', 'notes', '"note"', 'canmanage', 'token', 'waiver'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, "shared payload leaks $needle");
        }
    }

    public function testHereCountsOnSitePlayersOnly(): void
    {
        [$ctx, $v] = $this->live('evm-p12');
        $site = $this->fixture->createPlayer('evm-p12-site');
        $online = $this->fixture->createPlayer('evm-p12-online');
        $both = $this->fixture->createPlayer('evm-p12-both');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $site, date('Y-m-d'), 0, 0);
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $online, date('Y-m-d'), 0, 1);
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $both, date('Y-m-d', strtotime('-1 day')), 0, 1);
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $both, date('Y-m-d'), 0, 0);
        $this->fixture->insertRsvp($ctx['detail_id'], $v['mundane_id'], 'going');
        $p = $this->get($ctx, $v)['Payload'];
        $this->assertCount(3, $p['Roster'], 'online-only rows stay in the roster, flagged');
        $this->assertSame(2, $p['Counts']['Here']);
        $this->assertSame(1, $p['Counts']['Online']);
    }

    public function testCanManageComesFromTheStaffRow(): void
    {
        [$ctx, $v] = $this->live('evm-p13');
        $mgr = $this->fixture->createGrantorWithoutAuth('evm-p13-mgr');
        $this->fixture->insertStaff($ctx['detail_id'], $mgr['mundane_id'], 'Autocrat', true);
        $this->fixture->insertStaff($ctx['detail_id'], $v['mundane_id'], 'Herald', false);
        $me = $this->get($ctx, $mgr)['Payload']['Me'];
        $this->assertTrue($me['CanManage']);
        $this->assertTrue($me['IsStaff']);
        $me = $this->get($ctx, $v)['Payload']['Me'];
        $this->assertFalse($me['CanManage']);
        $this->assertSame('Herald', $me['StaffRole']);
        $shared = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], $v['token']);
        unset($shared['Result']);
        $this->assertTrue($this->model->get_personal($ctx['event_id'], $ctx['detail_id'], $mgr['mundane_id'], $mgr['token'], $shared)['Me']['CanManage']);
    }
}
