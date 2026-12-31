<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The profile event lists and calendar feeds show a draft to exactly those who may open it (EventPlanning's rule). */
final class EventDraftListsTest extends TestCase
{
    private EventPlanningFixture $fixture;
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = EventPlanningFixture::create();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /** A draft with no creator (mundane_id 0), as every park and kingdom event is stored. */
    private function draft(string $suffix, bool $kingdomLevel = false): array
    {
        $ctx = $this->fixture->createPublishedEvent($suffix, 'draft');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event SET mundane_id = 0' . ($kingdomLevel ? ', park_id = 0' : '') . ' WHERE event_id = ' . $ctx['event_id']);
        return $ctx;
    }

    /**
     * Which of the lists show the occurrence. The far list is the profile's "Load more": it needs
     * the occurrence moved past the first year, so it is read last.
     *
     * @return array<string, bool>
     */
    private function lists(array $ctx, int $viewer, bool $isAdmin = false): array
    {
        $d = $ctx['detail_id'];
        $kp = new KingdomProfile();
        $kingdom = $kp->buildProfileEventBundle($ctx['kingdom_id'], $viewer, $isAdmin);
        $park = (new ParkProfile())->buildProfileEventBundle($ctx['park_id'], $ctx['kingdom_id'], $viewer, $isAdmin);
        $feed = $kp->GetKingdomCalendarFeed($ctx['kingdom_id'], date('Y-m-d'), date('Y-m-d', strtotime('+30 days')), $viewer, $isAdmin);
        $out = [
            'kingdom list' => in_array($d, array_column($kingdom['event_summary'], 'NextDetailId'), true),
            'park list' => in_array($d, array_column($park['event_summary'], 'NextDetailId'), true),
            'calendar feed' => in_array($d, array_column(array_column($feed, 'extendedProps'), 'detailId'), true),
        ];
        $start = $this->pdo->query('SELECT event_start FROM ' . DB_PREFIX . "event_calendardetail WHERE event_calendardetail_id = $d")->fetchColumn();
        $this->fixture->setDetailStart($d, date('Y-m-d H:i:s', strtotime('+18 months')));
        $more = $kp->GetPaginatedKingdomEvents($ctx['kingdom_id'], 1, $viewer, $isAdmin);
        $this->fixture->setDetailStart($d, (string) $start);
        $out['load more'] = in_array($d, array_column($more['Events'], 'NextDetailId'), true);
        return $out;
    }

    private function assertSeen(bool $expected, array $ctx, int $viewer, string $who, bool $isAdmin = false, bool $atPark = true): void
    {
        $this->assertSame(
            ['kingdom list' => $expected, 'park list' => $expected && $atPark, 'calendar feed' => $expected, 'load more' => $expected],
            $this->lists($ctx, $viewer, $isAdmin),
            $who
        );
    }

    /** Officers of the kingdom (or of the park) that owns the event: neither its creator nor its staff. */
    public function testOfficersSeeTheirOwnDrafts(): void
    {
        $park = $this->draft('dl-park');
        $kingdom = $this->draft('dl-kingdom', true);
        foreach ([AUTH_EDIT, AUTH_CREATE] as $role) {
            $ko = $this->fixture->createGrantorWithAuth(AUTH_KINGDOM, $park['kingdom_id'], $role, 'dl-ko-' . $role);
            $this->assertSeen(true, $park, $ko['mundane_id'], "kingdom $role, park event");
            $this->assertSeen(true, $kingdom, $ko['mundane_id'], "kingdom $role, kingdom event", false, false);
            $po = $this->fixture->createGrantorWithAuth(AUTH_PARK, $park['park_id'], $role, 'dl-po-' . $role);
            $this->assertSeen(true, $park, $po['mundane_id'], "park $role, park event");
            $this->assertSeen(false, $kingdom, $po['mundane_id'], "park $role, kingdom event");
        }
    }

    public function testStrangersAndOtherOfficersSeeNothing(): void
    {
        $ctx = $this->draft('dl-hidden');
        $family = 'SELECT ' . $ctx['kingdom_id'] . ' UNION SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $ctx['park_id'];
        $otherKingdom = (int) $this->pdo->query(
            'SELECT kingdom_id FROM ' . DB_PREFIX . "kingdom WHERE kingdom_id NOT IN ($family)
             AND kingdom_id NOT IN (SELECT parent_kingdom_id FROM " . DB_PREFIX . "kingdom WHERE kingdom_id IN ($family)) ORDER BY kingdom_id LIMIT 1"
        )->fetchColumn();
        $otherPark = (int) $this->pdo->query('SELECT park_id FROM ' . DB_PREFIX . 'park WHERE park_id <> ' . $ctx['park_id'] . ' ORDER BY park_id LIMIT 1')->fetchColumn();
        $this->assertGreaterThan(0, $otherKingdom, 'sandbox needs a second kingdom');
        $this->assertGreaterThan(0, $otherPark, 'sandbox needs a second park');

        $this->assertSeen(false, $ctx, 0, 'logged out');
        $this->assertSeen(false, $ctx, $this->fixture->createGrantorWithoutAuth('dl-member')['mundane_id'], 'plain member');
        $this->assertSeen(false, $ctx, $this->fixture->createGrantorWithAuth(AUTH_KINGDOM, $otherKingdom, AUTH_CREATE, 'dl-ok')['mundane_id'], 'other kingdom');
        $this->assertSeen(false, $ctx, $this->fixture->createGrantorWithAuth(AUTH_PARK, $otherPark, AUTH_CREATE, 'dl-op')['mundane_id'], 'other park');
    }

    public function testStaffNeedAPowerOnThatOccurrence(): void
    {
        $ctx = $this->draft('dl-staff');
        $plain = $this->fixture->createGrantorWithoutAuth('dl-noflag');
        $this->fixture->insertStaff($ctx['detail_id'], $plain['mundane_id'], 'Greeter');
        $this->assertSeen(false, $ctx, $plain['mundane_id'], 'staff with no power');
        $sched = $this->fixture->createGrantorWithoutAuth('dl-sched');
        $this->fixture->insertStaff($ctx['detail_id'], $sched['mundane_id'], 'Schedule', canSchedule: true);
        $this->assertSeen(true, $ctx, $sched['mundane_id'], 'schedule staff');
        $other = $this->draft('dl-staff-other');
        $this->assertSeen(false, $other, $sched['mundane_id'], 'staff of another draft');
    }

    public function testCreatorAndAdminSeeDraftsAndEveryoneSeesPublished(): void
    {
        $ctx = $this->draft('dl-owned');
        $creator = $this->fixture->createGrantorWithoutAuth('dl-creator');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event SET mundane_id = ' . $creator['mundane_id'] . ' WHERE event_id = ' . $ctx['event_id']);
        $this->assertSeen(true, $ctx, $creator['mundane_id'], 'creator');
        $admin = $this->fixture->createGrantorWithAuth(AUTH_ADMIN, 0, AUTH_ADMIN, 'dl-admin');
        $this->assertSeen(true, $ctx, $admin['mundane_id'], 'admin', true);

        $pub = $this->fixture->createPublishedEvent('dl-pub');
        $this->assertSeen(true, $pub, 0, 'published, logged out');
        $this->assertSeen(true, $pub, $creator['mundane_id'], 'published, member');
    }

    /** One viewer's answer must never be served to the next, in either order. */
    public function testAnOfficersListIsNotServedToAMember(): void
    {
        $ctx = $this->draft('dl-order');
        $officer = $this->fixture->createGrantorWithAuth(AUTH_KINGDOM, $ctx['kingdom_id'], AUTH_EDIT, 'dl-order-o');
        $member = $this->fixture->createGrantorWithoutAuth('dl-order-m');
        foreach ([[true, $officer], [false, $member], [true, $officer]] as [$seen, $viewer]) {
            $this->assertSeen($seen, $ctx, $viewer['mundane_id'], $seen ? 'officer' : 'member');
        }
        $this->assertSeen(false, $ctx, 0, 'logged out');
    }

    /** The subscription file is public and has no viewer. */
    public function testTheSubscriptionFileNeverHasADraft(): void
    {
        $draft = $this->draft('dl-ics');
        $pub = $this->fixture->createPublishedEvent('dl-ics-pub');
        $ics = (new KingdomProfile())->ExportKingdomEventsIcs($draft['kingdom_id'], 'Test');
        $this->assertStringContainsString("UID:event-{$pub['event_id']}-", $ics);
        $this->assertStringNotContainsString("UID:event-{$draft['event_id']}-", $ics);
    }

    /** "Load more" is offered only for something the viewer will be shown. */
    public function testHasMoreDoesNotRevealADraft(): void
    {
        $ctx = $this->draft('dl-more');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event_calendardetail SET event_start = DATE_ADD(NOW(), INTERVAL 110 MONTH) WHERE event_calendardetail_id = ' . $ctx['detail_id']);
        $officer = $this->fixture->createGrantorWithAuth(AUTH_KINGDOM, $ctx['kingdom_id'], AUTH_EDIT, 'dl-more-o')['mundane_id'];
        $kp = new KingdomProfile();
        // Window 8 ends at month 108; nothing else in the sandbox is that far out.
        $this->assertFalse($kp->GetPaginatedKingdomEvents($ctx['kingdom_id'], 8, 0)['HasMore']);
        $this->assertTrue($kp->GetPaginatedKingdomEvents($ctx['kingdom_id'], 8, $officer)['HasMore']);
        $this->assertTrue($kp->buildProfileEventBundle($ctx['kingdom_id'], $officer, false)['HasMoreEvents']);
    }

    public function testTheProfileModelPassesTheViewerToLoadMore(): void
    {
        require_once DIR_MODEL . 'model.KingdomProfile.php';
        $ctx = $this->draft('dl-model');
        $this->fixture->setDetailStart($ctx['detail_id'], date('Y-m-d H:i:s', strtotime('+18 months')));
        $officer = $this->fixture->createGrantorWithAuth(AUTH_KINGDOM, $ctx['kingdom_id'], AUTH_EDIT, 'dl-model-o')['mundane_id'];
        $model = new Model_KingdomProfile();
        $row = static fn (int $uid): array => array_values(array_filter(
            $model->paginated_events($ctx['kingdom_id'], 1, $uid, false)['Events'],
            static fn (array $e): bool => $e['EventId'] === $ctx['event_id']
        ));
        $this->assertSame([], $row(0));
        $this->assertTrue($row($officer)[0]['IsDraft']);
    }
}
