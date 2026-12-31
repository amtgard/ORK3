<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.Admin.php';
require_once DIR_UI . 'controller/controller.Event.php';
require_once DIR_MODEL . 'model.Event.php';

/** Session stand-in: unset names read as null, like Session::__get. */
final class DraftAccessSession extends stdClass
{
    public function __get(string $name): mixed
    {
        return null;
    }
}

/** Who may see an unpublished event, at the domain rule and through every action of the event page. */
final class EventDraftAccessTest extends TestCase
{
    private EventPlanningFixture $fixture;
    private EventPlanning $planning;
    private PDO $pdo;
    private array $savedGlobals = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = EventPlanningFixture::create();
        $this->planning = new EventPlanning();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        foreach (['Session', 'Request', 'Settings'] as $g) {
            $this->savedGlobals[$g] = $GLOBALS[$g] ?? null;
        }
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        foreach ($this->savedGlobals as $g => $v) {
            $GLOBALS[$g] = $v;
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /** A draft with no creator (mundane_id 0), as every park and kingdom event is stored. */
    private function draft(string $suffix, bool $ownerless = true): array
    {
        $ctx = $this->fixture->createPublishedEvent($suffix, 'draft');
        if ($ownerless) {
            $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event SET mundane_id = 0 WHERE event_id = ' . (int) $ctx['event_id']);
        }
        return $ctx;
    }

    private function access(array $ctx, string $token = '', ?int $detail = null): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        return $this->planning->GetDraftAccess([
            'Token' => $token, 'EventId' => $ctx['event_id'], 'EventCalendarDetailId' => $detail ?? $ctx['detail_id'],
        ]);
    }

    /** Runs the real controller action as the viewer (null: logged out) and returns it. */
    private function page(string $action, string $path, ?array $viewer, string $class = Controller_Event::class): Controller
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $session = new DraftAccessSession();
        if ($viewer !== null) {
            $session->user_id = $viewer['mundane_id'];
            $session->token = $viewer['token'];
        }
        $GLOBALS['Session'] = $session;
        $GLOBALS['Request'] = $GLOBALS['Request'] ?? new class () {
            public function exists($n): bool
            {
                return false;
            }
        };
        $GLOBALS['Settings'] = $GLOBALS['Settings'] ?? new stdClass();
        $c = new $class($action, $path);
        $c->$action($path);
        return $c;
    }

    private function assertNothingLeaks(Controller $c, array $ctx, string $what): void
    {
        $this->assertTrue($c->data['DraftBlocked'] ?? false, $what);
        $this->assertSame('../revised-frontend/Eventnew_index.tpl', $c->template, $what);
        $this->assertTrue($c->data['no_index'], $what);
        $this->assertSame([], $c->data['og'], $what);
        $this->assertNull($c->data['jsonld'], $what);
        $json = (string) json_encode($c->data, JSON_PARTIAL_OUTPUT_ON_ERROR);
        $this->assertStringNotContainsString($this->nameOf($ctx), $json, $what);
        foreach (['EventInfo', 'EventDetails', 'EventDetail', 'ScheduleList', 'StaffList', 'SiteMap'] as $key) {
            $this->assertArrayNotHasKey($key, $c->data, $what);
        }
    }

    public function testRuleForEachKindOfViewer(): void
    {
        $ctx = $this->draft('dr-rule', false);
        $stranger = $this->fixture->createGrantorWithoutAuth('dr-stranger');
        $editor = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_EDIT, 'dr-editor');
        $plain = $this->fixture->createGrantorWithoutAuth('dr-nocaps');
        $this->fixture->insertStaff($ctx['detail_id'], $plain['mundane_id'], 'Greeter');

        $this->assertTrue($this->access($ctx)['Blocked'], 'logged out');
        $this->assertTrue($this->access($ctx, str_repeat('x', 32))['Blocked'], 'bad token');
        $this->assertTrue($this->access($ctx, $stranger['token'])['Blocked'], 'stranger');
        $this->assertTrue($this->access($ctx, $plain['token'])['Blocked'], 'staff with no capability');
        $this->assertFalse($this->access($ctx, $editor['token'])['Blocked'], 'event editor');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event SET mundane_id = ' . $stranger['mundane_id'] . ' WHERE event_id = ' . $ctx['event_id']);
        $this->assertFalse($this->access($ctx, $stranger['token'])['Blocked'], 'creator');
        $this->assertSame('draft', $this->access($ctx, $stranger['token'])['EventStatus']);
    }

    /** @dataProvider capabilities */
    public function testStaffWithAnyCapabilitySeeTheirOwnDraftOnly(string $cap): void
    {
        $ctx = $this->draft('dr-staff');
        $other = $this->draft('dr-other');
        $staff = $this->fixture->createGrantorWithoutAuth('dr-staffer');
        $id = $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Staff');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_staff SET $cap = 1 WHERE event_staff_id = " . (int) $id);

        $this->assertFalse($this->access($ctx, $staff['token'])['Blocked']);
        $this->assertFalse($this->access($ctx, $staff['token'], 0)['Blocked'], 'no occurrence named');
        $this->assertTrue($this->access($other, $staff['token'])['Blocked']);
        $this->assertTrue($this->access($other, $staff['token'], $ctx['detail_id'])['Blocked'], 'own occurrence id under another draft');
    }

    public static function capabilities(): array
    {
        return [['can_manage'], ['can_attendance'], ['can_schedule'], ['can_feast']];
    }

    public function testPublishedIsNeverBlocked(): void
    {
        $r = $this->access($this->fixture->createPublishedEvent('dr-pub'));
        $this->assertFalse($r['Blocked']);
        $this->assertSame('published', $r['EventStatus']);
    }

    /** Creator 0 is "nobody", not the logged-out visitor. */
    public function testNoCreatorDoesNotMatchTheLoggedOutVisitor(): void
    {
        $ctx = $this->draft('dr-zero');
        $r = $this->planning->IsDraftBlockedForViewer([
            'EventStatus' => 'draft', 'CreatorId' => 0, 'MundaneId' => 0, 'CanManageEvent' => 0, 'StaffCaps' => [],
        ]);
        $this->assertTrue($r['Blocked']);
        $this->assertTrue($this->access($ctx)['Blocked']);
        $p = $this->planning->GetEventPreview(['EventId' => $ctx['event_id'], 'EventCalendarDetailId' => $ctx['detail_id'], 'MundaneId' => 0]);
        $this->assertArrayNotHasKey('Preview', $p);
        $this->assertSame(ServiceErrorIds::NoAuthorization, $p['Status']);
    }

    /** The calendar preview opens a draft for the token's owner, never for a claimed MundaneId. */
    public function testPreviewOfADraftNeedsTheViewersToken(): void
    {
        $ctx = $this->draft('dr-prev');
        $staff = $this->fixture->createGrantorWithoutAuth('dr-prev-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Sched', canSchedule: true);
        $req = ['EventId' => $ctx['event_id'], 'EventCalendarDetailId' => $ctx['detail_id'], 'MundaneId' => $staff['mundane_id']];
        $this->assertArrayNotHasKey('Preview', $this->planning->GetEventPreview($req));
        $this->assertTrue($this->planning->GetEventPreview($req + ['Token' => $staff['token']])['Preview']['is_draft']);
    }

    public function testLegacyRedirectDoesNotNameADraft(): void
    {
        $ctx = $this->draft('dr-redir');
        $this->assertSame(['Name' => '', 'KingdomId' => 0], (new Event())->GetEventSummaryForRedirect($ctx['event_id']));
    }

    public function testEveryPageActionHidesTheDraftFromLoggedOutAndStrangers(): void
    {
        $ctx = $this->draft('dr-page');
        $stranger = $this->fixture->createGrantorWithoutAuth('dr-page-s');
        $path = $ctx['event_id'] . '/' . $ctx['detail_id'];
        foreach (['logged out' => null, 'stranger' => $stranger] as $who => $viewer) {
            $this->assertNothingLeaks($this->page('detail', $path, $viewer), $ctx, "detail, $who");
            $this->assertNothingLeaks($this->page('index', (string) $ctx['event_id'], $viewer), $ctx, "index, $who");
            $this->assertNothingLeaks($this->page('template', (string) $ctx['event_id'], $viewer), $ctx, "template, $who");
            // The id is read the same way by the gate and by the action.
            $this->assertNothingLeaks($this->page('detail', 'x' . $path, $viewer), $ctx, "odd id, $who");
        }
    }

    public function testBlockedViewerCannotRsvpThroughThePage(): void
    {
        $ctx = $this->draft('dr-rsvp');
        $stranger = $this->fixture->createGrantorWithoutAuth('dr-rsvp-s');
        $_POST['status'] = 'going';
        try {
            $this->page('detail', $ctx['event_id'] . '/' . $ctx['detail_id'] . '/rsvp', $stranger);
        } finally {
            unset($_POST['status']);
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_rsvp WHERE event_calendardetail_id = ' . $ctx['detail_id'])->fetchColumn());
    }

    public function testStaffCreatorAndPublishedViewersSeeThePage(): void
    {
        $ctx = $this->draft('dr-ok');
        $path = $ctx['event_id'] . '/' . $ctx['detail_id'];
        $staff = $this->fixture->createGrantorWithoutAuth('dr-ok-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Sched', canSchedule: true);
        $creator = $this->fixture->createGrantorWithoutAuth('dr-ok-creator');

        $c = $this->page('detail', $path, $staff);
        $this->assertArrayNotHasKey('DraftBlocked', $c->data);
        $this->assertSame('draft', $c->data['EventStatus']);
        $this->assertSame($ctx['event_id'], (int) $c->data['EventInfo']['EventId']);

        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event SET mundane_id = ' . $creator['mundane_id'] . ' WHERE event_id = ' . $ctx['event_id']);
        $c = $this->page('detail', $path, $creator);
        $this->assertArrayNotHasKey('DraftBlocked', $c->data);
        $this->assertSame('draft', $c->data['EventStatus']);

        $pub = $this->fixture->createPublishedEvent('dr-ok-pub');
        $c = $this->page('detail', $pub['event_id'] . '/' . $pub['detail_id'], null);
        $this->assertArrayNotHasKey('DraftBlocked', $c->data);
        $this->assertSame('published', $c->data['EventStatus']);
        $this->assertNotSame([], $c->data['og']);
    }

    /** The Admin edit form opens for any logged-in player, so it has the event page's gate. */
    public function testAdminEventPageHidesTheDraftFromStrangersOnly(): void
    {
        $ctx = $this->draft('dr-admin');
        $id = (string) $ctx['event_id'];
        $stranger = $this->fixture->createGrantorWithoutAuth('dr-admin-s');
        $this->assertNothingLeaks($this->page('event', $id, $stranger, Controller_Admin::class), $ctx, 'view');
        $_POST['Name'] = 'Hijacked';
        try {
            $this->assertNothingLeaks($this->page('event', $id . '/update', $stranger, Controller_Admin::class), $ctx, 'post');
        } finally {
            unset($_POST['Name']);
        }

        $staff = $this->fixture->createGrantorWithoutAuth('dr-admin-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Sched', canSchedule: true);
        $c = $this->page('event', $id, $staff, Controller_Admin::class);
        $this->assertArrayNotHasKey('DraftBlocked', $c->data);
        $this->assertSame($this->nameOf($ctx), $c->data['EventDetails']['Name']);

        $pub = $this->fixture->createPublishedEvent('dr-admin-pub');
        $c = $this->page('event', (string) $pub['event_id'], $stranger, Controller_Admin::class);
        $this->assertArrayNotHasKey('DraftBlocked', $c->data);
        $this->assertSame($this->nameOf($pub), $c->data['EventDetails']['Name']);
    }

    // ---- The service API (JSON and SOAP call these domain methods directly) ---------------

    private function nameOf(array $ctx): string
    {
        return (string) $this->pdo->query('SELECT name FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $ctx['event_id'])->fetchColumn();
    }

    /** Every read that takes an event or occurrence id, called with $token. */
    private function reads(array $ctx, ?string $token): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $t = $token === null ? [] : ['Token' => $token];
        $e = new Event();
        $s = new SearchService();
        $id = $ctx['event_id'];
        $d = $ctx['detail_id'];
        return [
            'GetEvent' => $e->GetEvent(['EventId' => $id] + $t),
            'GetEventDetail' => $e->GetEventDetail(['EventCalendarDetailId' => $d] + $t),
            'GetEventDetails' => $e->GetEventDetails(['EventId' => $id, 'Current' => 0] + $t),
            'GetSchedule' => $this->planning->GetSchedule(['EventCalendarDetailId' => $d] + $t),
            'CalendarDetail' => $s->CalendarDetail($d, $token),
            'SearchEvent' => $s->Event(null, null, null, null, null, 10, $id, null, null, 1, 0, true, $token),
        ];
    }

    public function testApiReadsAnswerAsIfAHiddenDraftDidNotExist(): void
    {
        $ctx = $this->draft('dr-api');
        $this->fixture->insertSchedule($ctx['detail_id'], 'Secret Court');
        $none = ['event_id' => 999999998, 'detail_id' => 999999998];
        $stranger = $this->fixture->createGrantorWithoutAuth('dr-api-s');
        foreach ([null, '', 'garbage', $stranger['token']] as $token) {
            $hidden = $this->reads($ctx, $token);
            $missing = $this->reads($none, $token);
            unset($hidden['GetSchedule'], $missing['GetSchedule']);
            $this->assertSame($missing, $hidden);
            $this->assertArrayNotHasKey('ScheduleList', $this->reads($ctx, $token)['GetSchedule']);
        }
    }

    public function testApiReadsStillServeStaffAndCreator(): void
    {
        $ctx = $this->draft('dr-api-ok');
        $staff = $this->fixture->createGrantorWithoutAuth('dr-api-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Gate', canAttendance: true);
        $creator = $this->fixture->createGrantorWithoutAuth('dr-api-creator');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event SET mundane_id = ' . $creator['mundane_id'] . ' WHERE event_id = ' . $ctx['event_id']);
        // The stranger's refusal first: a cached answer must not carry from one viewer to the next.
        $this->reads($ctx, null);
        foreach ([$staff, $creator] as $viewer) {
            $r = $this->reads($ctx, $viewer['token']);
            $this->assertSame($this->nameOf($ctx), $r['GetEvent']['Name']);
            $this->assertCount(1, $r['GetEventDetail']['CalendarEventDetails']);
            $this->assertCount(1, $r['GetEventDetails']['CalendarEventDetails']);
            $this->assertSame([], $r['GetSchedule']['ScheduleList']);
            $this->assertSame($ctx['event_id'], (int) $r['CalendarDetail']['EventId']);
            $this->assertSame($ctx['event_id'], (int) $r['SearchEvent'][0]['EventId']);
        }
    }

    /** Clients that send no token keep getting exactly what a privileged caller gets for a published event. */
    public function testPublishedApiReadsNeedNoToken(): void
    {
        $ctx = $this->fixture->createPublishedEvent('dr-api-pub');
        $owner = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_EDIT, 'dr-api-pub-o');
        $r = $this->reads($ctx, null);
        $this->assertSame($this->reads($ctx, $owner['token']), $r);
        $this->assertSame($this->nameOf($ctx), $r['GetEvent']['Name']);
        $this->assertSame(
            ['KingdomId', 'ParkId', 'MundaneId', 'Name', 'HasHeraldry', 'HeraldryUrl', 'HasBanner', 'BannerShowLogo', 'BannerVignette', 'BannerOffsetX', 'BannerOffsetY', 'Status'],
            array_keys($r['GetEvent'])
        );
        $this->assertSame(0, $r['GetEvent']['Status']['Status']);
    }

    /** Listings: a hidden draft is left out, its published neighbour is not. */
    public function testApiListingsLeaveHiddenDraftsOut(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('dr-hid-list', date('Y-m-d'));
        $pub = $this->fixture->createPublishedEventOn('dr-pub-list', date('Y-m-d'));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event SET status = 'draft', mundane_id = 0 WHERE event_id = " . $ctx['event_id']);
        $staff = $this->fixture->createGrantorWithoutAuth('dr-list-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Boss', canManage: true);
        $park = $ctx['park_id'];
        $player = $this->fixture->createPlayer('dr-list-p');
        $this->fixture->insertRsvp($ctx['detail_id'], $player, 'going');
        $this->fixture->insertRsvp($pub['detail_id'], $player, 'going');

        $lists = fn (string $token): array => [
            'GetEvents' => (new Event())->GetEvents(['ParkId' => $park, 'Token' => $token]),
            'GetUpcomingRsvps' => (new Event())->GetUpcomingRsvps(['MundaneId' => $player, 'Token' => $token]),
            'EventAttendanceReport' => (new Report())->EventAttendanceReport(['ParkId' => $park, 'Token' => $token]),
        ];
        $always = [
            'Calendar' => (new Calendar())->Next(['Type' => 'Week', 'Date' => date('Y-m-d')]),
            'Location' => (new SearchService())->Location('', date('Y-m-d')),
            'Weather' => (new WeatherService())->GetUpcomingEventsWithForecast(null, 7),
        ];
        [$draftName, $pubName] = [$this->nameOf($ctx), $this->nameOf($pub)];
        foreach ($lists('') + $always as $what => $r) {
            $json = (string) json_encode($r, JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->assertStringNotContainsString($draftName, $json, $what);
            if ($what !== 'Location') { // capped at four events
                $this->assertStringContainsString($pubName, $json, $what);
            }
        }
        foreach ($lists($staff['token']) as $what => $r) {
            $this->assertStringContainsString($draftName, (string) json_encode($r, JSON_PARTIAL_OUTPUT_ON_ERROR), $what);
        }
    }

    /** The public Live feeds name the events people are signing in at. */
    public function testLiveFeedsDoNotNameADraft(): void
    {
        $ctx = $this->draft('dr-live');
        $pub = $this->fixture->createPublishedEvent('dr-live-pub');
        $player = $this->fixture->createPlayer('dr-live-p');
        $ids = [];
        foreach ([$ctx, $pub] as $c) {
            $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "attendance (mundane_id, class_id, date, park_id, kingdom_id, event_id, event_calendardetail_id, credits, persona, flavor, note, by_whom_id, entered_at)
                VALUES ($player, 1, CURDATE(), 0, 0, {$c['event_id']}, {$c['detail_id']}, 1, '', '', '', 0, '" . date('Y-m-d H:i:s') . "')");
            $ids[] = (int) $this->pdo->lastInsertId();
        }
        try {
            foreach (['GetStats', 'GetRecent'] as $m) {
                $r = (new LiveService())->$m();
                $this->assertArrayNotHasKey($ctx['event_id'], $r['events'], $m);
                $this->assertSame($this->nameOf($pub), $r['events'][$pub['event_id']]['name'], $m);
            }
        } finally {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'attendance WHERE attendance_id IN (' . implode(',', $ids) . ')');
        }
    }

    // ---- RSVPs ------------------------------------------------------------------------------

    private function rsvpOf(array $ctx, int $player): string
    {
        return (string) $this->pdo->query('SELECT status FROM ' . DB_PREFIX . "event_rsvp WHERE event_calendardetail_id = {$ctx['detail_id']} AND mundane_id = $player")->fetchColumn();
    }

    public function testNobodyWhoCannotSeeADraftCanRsvpToItOrReadItsCounts(): void
    {
        $ctx = $this->draft('dr-rs');
        $going = $this->fixture->createPlayer('dr-rs-going');
        $this->fixture->insertRsvp($ctx['detail_id'], $going, 'going');
        $stranger = $this->fixture->createGrantorWithoutAuth('dr-rs-s');
        $me = $stranger['mundane_id'];
        $d = $ctx['detail_id'];
        $e = new Event();
        $model = new Model_Event();

        $r = $model->set_rsvp_dated($d, $me, 'going', $stranger['token']); // EventRsvpAjax/set
        $this->assertFalse($model->event_api_ok($r));
        $this->assertArrayNotHasKey('Going', $r);
        $this->assertFalse($model->set_rsvp($d, $me, 'interested', $stranger['token']));
        $this->assertSame('', $this->rsvpOf($ctx, $me));

        foreach (['', $stranger['token']] as $token) {
            $zero = ['Going' => 0, 'Interested' => 0, 'Total' => 0];
            $this->assertSame($zero + ['Status' => Success()], $e->GetRsvpCounts(['EventCalendarDetailId' => $d, 'Token' => $token]));
            $this->assertSame([['EventCalendarDetailId' => $d] + $zero], $e->GetRsvpCountsBatch(['EventCalendarDetailIds' => [$d], 'Token' => $token])['Items']);
            $this->assertSame([['EventCalendarDetailId' => $d] + $zero + ['RsvpStatus' => '']], $e->GetRsvpSummaryBatch(['EventCalendarDetailIds' => [$d], 'MundaneId' => $going, 'Token' => $token])['Items']);
            $this->assertSame('', $e->GetRsvpStatus(['EventCalendarDetailId' => $d, 'MundaneId' => $going, 'Token' => $token])['RsvpStatus']);
            $this->assertSame('', $e->GetUserRsvpStatusesBatch(['EventCalendarDetailIds' => [$d], 'MundaneId' => $going, 'Token' => $token])['Items'][0]['RsvpStatus']);
            $this->assertArrayNotHasKey('RsvpCount', $this->planning->GetDetailDependencyCounts(['EventCalendarDetailId' => $d, 'Token' => $token]));
        }
    }

    /** An event unpublished after a player said yes: they can still take it back, without being told the counts. */
    public function testAnRsvpMadeBeforeTheEventBecameADraftCanBeWithdrawn(): void
    {
        $ctx = $this->draft('dr-back');
        $this->fixture->insertRsvp($ctx['detail_id'], $this->fixture->createPlayer('dr-back-o'), 'going');
        $p = $this->fixture->createGrantorWithoutAuth('dr-back-p');
        $this->fixture->insertRsvp($ctx['detail_id'], $p['mundane_id'], 'going');
        $r = (new Model_Event())->withdraw_rsvp_self($ctx['detail_id'], $p['mundane_id'], $p['token']);
        $this->assertSame(0, $r['Status']['Status']);
        $this->assertSame([0, 0, 0], [$r['Going'], $r['Interested'], $r['Total']]);
        $this->assertSame('', $this->rsvpOf($ctx, $p['mundane_id']));
    }

    public function testStaffOfADraftCanRsvpAndReadItsCounts(): void
    {
        $ctx = $this->draft('dr-rs-ok');
        $staff = $this->fixture->createGrantorWithoutAuth('dr-rs-ok-s');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Feast', canFeast: true);
        $r = (new Model_Event())->set_rsvp_dated($ctx['detail_id'], $staff['mundane_id'], 'going', $staff['token']);
        $this->assertSame([1, 'going'], [$r['Going'] ?? null, $r['MyStatus'] ?? null], (string) json_encode($r));
        $this->assertSame(1, (new Event())->GetRsvpCounts(['EventCalendarDetailId' => $ctx['detail_id'], 'Token' => $staff['token']])['Going']);
    }

    /** A refused count is not "no RSVPs": Delete occurrence reads these to decide it is safe. */
    public function testRefusedDependencyCountsNeverReadAsZero(): void
    {
        $GLOBALS['Session'] = new DraftAccessSession();
        $ctx = $this->draft('dr-dep');
        $counts = (new Model_Event())->get_detail_dependency_counts($ctx['detail_id']);
        $this->assertNotSame(0, $counts['rsvp']);
        $this->assertNotSame(0, $counts['attendance']);
    }

    /** Sign-in links and attendance work on a draft without anyone's token: trusted code reads past the gate. */
    public function testTrustedReadsAreNotReachableThroughTheGateway(): void
    {
        if (!class_exists('JsonServer')) {
            require_once ORK3_ROOT . '/system/lib/system/class.JsonServer.php';
        }
        $ctx = $this->draft('dr-trust');
        $this->assertSame($this->nameOf($ctx), (new Event())->read_event($ctx['event_id'])['Name']);
        $this->assertCount(1, (new Event())->read_event_detail($ctx['detail_id'])['CalendarEventDetails']);
        foreach (['read_event', 'read_event_detail'] as $m) {
            $this->assertFalse(JsonServer::IsExposed('Event', $m));
        }
    }
}
