<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Planner's suite provider facade (ImpPlan, spec §4.2 / §5.7, Ruling
 * R30): This week rows with the hub's coarse channel, Mark posted from the
 * hub, the handoff context, planned-event ids, Recently made, and the
 * takedown and park-transfer hooks reaching the Planner through the shell.
 *
 * Every test runs with ImpSuite::setProviders(['planner' => Ork3::$Lib->impplan])
 * and the other providers pinned "not shipped", except the go-live test,
 * which uses the real class lookup: the facade declares SUITE_MODULE and
 * SUITE_PAGES (Task 64), so the Planner ships for real.
 *
 * Org tree: kingdom K (IMP on) with park Y and park Z; kingdom K2 (IMP on).
 * memberY is a member at Y; yOfficer officer of Y; an ORK admin.
 */
final class ImpPlanSuiteTest extends TestCase
{
    use ImpPlanFixture;

    private const OTHERS_OFF = ['print' => null, 'press' => null, 'brand' => null];

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $K2 = 0;
    private int $memberY = 0;
    private int $yOfficer = 0;
    private int $admin = 0;
    private int $outsider = 0;

    private int $ig = 0;
    private int $fbGroup = 0;
    private int $discord = 0;

    private int $fbGroupPost = 0;
    private int $printItem = 0;
    private int $pressItem = 0;
    private int $discordPost = 0;
    private int $post = 0;

    private int $prevAccessActor = 0;
    private int $prevSuiteActor = 0;
    private int $prevPlanActor = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('plsK');
        $this->Y = $this->park($this->K, 'plsY');
        $this->Z = $this->park($this->K, 'plsZ');
        $this->K2 = $this->kingdom('plsK2');
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
        $this->memberY = $this->player('plsYMem', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->yOfficer = $this->player('plsYOff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->admin = $this->player('plsAdmin', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->outsider = $this->player('plsOut', $this->Y, $this->K);

        $this->prevAccessActor = Ork3::$Lib->impaccess->actor();
        $this->prevSuiteActor = Ork3::$Lib->impsuite->actor();
        $this->prevPlanActor = Ork3::$Lib->impplan->actor();
        ImpSuite::setProviders(['planner' => Ork3::$Lib->impplan] + self::OTHERS_OFF);

        $this->ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Y Insta');
        $this->fbGroup = $this->planChannel($this->K, $this->Y, 'facebook_group', 'Y Group');
        $this->discord = $this->planChannel($this->K, $this->Y, 'discord', 'Y Discord');

        $this->fbGroupPost = $this->item('Group post', '2026-12-08', 'draft', [], [$this->fbGroup]);
        $this->printItem = $this->item('Flyers', '2026-12-09', 'todo', ['type' => 'print']);
        $this->pressItem = $this->item('Press letter', '2026-12-09', 'todo', ['type' => 'press']);
        $this->discordPost = $this->item('Discord post', '2026-12-10', 'draft', [], [$this->discord]);
        $this->post = $this->item('Instagram post', '2026-12-11', 'draft', [], [$this->ig]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            Ork3::$Lib->impaccess->setActor($this->prevAccessActor);
            Ork3::$Lib->impsuite->setActor($this->prevSuiteActor);
            Ork3::$Lib->impplan->setActor($this->prevPlanActor);
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // suiteWeek
    // -----------------------------------------------------------------------

    public function testSuiteWeekShapeAndChannelMapping(): void
    {
        $w = $this->planAs($this->memberY)->suiteWeek($this->K, $this->Y, '2026-12-07', 7);
        $this->assertSame(['Overdue', 'Week'], array_keys($w));
        $row = $w['Week'][0];
        $keys = ['ItemId', 'Date', 'Time', 'Channel', 'ChannelLabel', 'Title', 'OwnerPersona', 'Status', 'StatusLabel', 'Next', 'MarkPosted', 'EventId', 'PhotoId', 'SizeKey', 'OpenRoute', 'KitRoute'];
        foreach ($keys as $k) {
            $this->assertArrayHasKey($k, $row);
        }
        $this->assertSame('facebook', $this->rowFor($w, $this->fbGroupPost)['Channel']);
        $this->assertSame('Y Group', $this->rowFor($w, $this->fbGroupPost)['ChannelLabel']);
        $this->assertSame('print', $this->rowFor($w, $this->printItem)['Channel']);
        $this->assertSame('press', $this->rowFor($w, $this->pressItem)['Channel']);
        $this->assertSame('other', $this->rowFor($w, $this->discordPost)['Channel']);
        $ig = $this->rowFor($w, $this->post);
        $this->assertSame('instagram', $ig['Channel']);
        $this->assertSame('make_image', $ig['Next']);
        $this->assertSame('ImpPlan/index/p' . $this->Y . '&item=' . $this->post, $ig['OpenRoute']);
        $this->assertSame('ImpPlan/item/p' . $this->Y . '&id=' . $this->post . '&kit=1', $ig['KitRoute']);
    }

    public function testSuiteWeekDaysNarrowsTheWeekAndAnOutsiderGetsNothing(): void
    {
        $w = $this->planAs($this->memberY)->suiteWeek($this->K, $this->Y, '2026-12-07', 3);
        $this->assertSame([$this->fbGroupPost, $this->printItem, $this->pressItem], array_column($w['Week'], 'ItemId'));
        $this->assertSame(['Overdue' => [], 'Week' => []], $this->planAs($this->outsider)->suiteWeek($this->K, $this->Y, '2026-12-07', 7));
    }

    public function testAnItemNearMidnightIsListedOnceOnTheServersDay(): void
    {
        $id = $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Late night', 'plan_date' => '2026-12-07', 'has_time' => 1, 'plan_time' => '23:30:00',
            'tz' => 'America/Chicago', 'due_utc' => '2026-12-08 05:30:00', 'overdue_utc' => '2026-12-08 05:30:00',
        ]);
        $plan = $this->planAs($this->memberY);

        $w = $plan->suiteWeek($this->K, $this->Y, '2026-12-07', 7);
        $row = $this->rowFor($w, $id);
        $this->assertSame('2026-12-07', $row['Date']);
        $this->assertSame('23:30', $row['Time']);
        $this->assertSame(1, $this->timesListed($w, $id));
        $this->assertNotContains($id, array_column($w['Overdue'], 'ItemId'));

        $w = $plan->suiteWeek($this->K, $this->Y, '2026-12-08', 7);
        $this->assertSame(1, $this->timesListed($w, $id));
        $this->assertContains($id, array_column($w['Overdue'], 'ItemId'));

        // Half an hour after midnight on the next day: still the server's day it was typed for.
        $early = $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Early morning', 'plan_date' => '2026-12-08', 'has_time' => 1, 'plan_time' => '00:30:00',
            'tz' => 'America/Chicago', 'due_utc' => '2026-12-08 06:30:00', 'overdue_utc' => '2026-12-08 06:30:00',
        ]);
        $w = $plan->suiteWeek($this->K, $this->Y, '2026-12-07', 7);
        $this->assertSame('2026-12-08', $this->rowFor($w, $early)['Date']);
        $this->assertSame(1, $this->timesListed($w, $early));
        $w = $plan->suiteWeek($this->K, $this->Y, '2026-12-08', 7);
        $this->assertSame(1, $this->timesListed($w, $early));
        $this->assertNotContains($early, array_column($w['Overdue'], 'ItemId'));
    }

    // -----------------------------------------------------------------------
    // The hub, rendered from the real Planner
    // -----------------------------------------------------------------------

    public function testHubThisWeekRendersFromTheRealPlanner(): void
    {
        $imageless = $this->item('Needs a picture', $this->localDay(1), 'draft', [], [$this->ig]);
        $hub = $this->suiteAs($this->memberY)->hub($this->K, $this->Y);
        $this->assertSame(0, $hub['Status'], (string) $hub['Error']);
        $this->assertNotNull($hub['Week']);
        $row = $this->hubRow($hub, $imageless);
        $this->assertSame('Make the image', $row['Action']['Label']);
        $this->assertStringStartsWith('Imp/studio/p' . $this->Y . '&plan=' . $imageless . '&size=', $row['Action']['Route']);
        $this->assertSame('instagram', $row['Channel']);
    }

    public function testHubOffersPostNowForADuePostAndMarkPostedOnlyWhenOverdue(): void
    {
        $due = $this->item('Ready today', $this->localDay(0), 'ready', ['image_elsewhere' => 1], [$this->ig]);
        $hub = $this->suiteAs($this->memberY)->hub($this->K, $this->Y);
        $row = $this->hubRow($hub, $due);
        $this->assertSame('Post now', $row['Action']['Label']);
        $this->assertSame('ImpPlan/item/p' . $this->Y . '&id=' . $due . '&kit=1', $row['Action']['Route']);
        $this->assertNull($row['Secondary']);

        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_plan_item SET plan_date = ? WHERE imp_plan_item_id = ?')
            ->execute([$this->localDay(-2), $due]);
        $hub = $this->suiteAs($this->memberY)->hub($this->K, $this->Y);
        $this->assertContains($due, array_column($hub['Week']['Overdue'], 'ItemId'));
        $row = $this->hubRow($hub, $due);
        $this->assertSame('Did this go out? Mark posted', $row['Secondary']['Label']);
        $this->assertSame('Post now', $row['Action']['Label']);
    }

    public function testNavCountIsTheActorsBadge(): void
    {
        $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Mine soon', 'assignee_id' => $this->memberY, 'plan_date' => gmdate('Y-m-d'),
            'due_utc' => gmdate('Y-m-d H:i:s', time() + 3600), 'overdue_utc' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);
        $this->assertSame(1, $this->planAs($this->memberY)->suiteNavCount($this->K, $this->Y));
        $this->assertSame(0, $this->planAs($this->outsider)->suiteNavCount($this->K, $this->Y));
        $page = $this->suiteAs($this->memberY)->page(
            ['kingdom_id' => $this->K, 'park_id' => $this->Y, 'name' => 'plsY', 'token' => 'p' . $this->Y, 'enabled' => true],
            'member',
            false,
            'home',
            ''
        );
        $planner = array_values(array_filter($page['Nav'], static fn (array $n): bool => $n['key'] === 'planner'));
        $this->assertSame(1, $planner[0]['count']);
    }

    // -----------------------------------------------------------------------
    // suiteMarkPosted
    // -----------------------------------------------------------------------

    public function testSuiteMarkPostedMarksASingleChannelPostAndRefusesTwo(): void
    {
        $one = $this->item('One place', '2026-12-05', 'ready', ['image_elsewhere' => 1], [$this->ig]);
        $two = $this->item('Two places', '2026-12-05', 'ready', ['image_elsewhere' => 1], [$this->ig, $this->fbGroup]);
        $plan = $this->planAs($this->memberY);

        $r = $plan->suiteMarkPosted($one, $this->K, $this->Y);
        $this->assertSame(['Status' => 0, 'Error' => '', 'StatusLabel' => 'Posted'], $r);
        $this->assertSame('posted', $this->itemRow($one)['status']);
        $this->assertSame('posted', $this->channelState($one, $this->ig));

        $r = $plan->suiteMarkPosted($two, $this->K, $this->Y);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('This post goes to more than one place. Open it to mark each one.', $r['Error']);
        $this->assertSame('ready', $this->itemRow($two)['status']);

        // Through the hub: the same answer, and nothing for another scope or an outsider.
        $this->assertSame(1, $this->suiteAs($this->memberY)->markPosted($this->K, $this->Y, $two)['Status']);
        $this->assertNotSame(0, $plan->suiteMarkPosted($two, $this->K, $this->Z)['Status']);
        $this->assertNotSame(0, $this->planAs($this->outsider)->suiteMarkPosted($two, $this->K, $this->Y)['Status']);
        $this->assertSame('ready', $this->itemRow($two)['status']);
    }

    public function testSuiteMarkPostedClosesAnItemWithNoChannels(): void
    {
        $bare = $this->item('No channels', '2026-12-05', 'ready', ['image_elsewhere' => 1]);
        $r = $this->planAs($this->memberY)->suiteMarkPosted($bare, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], $r['Error']);
        $this->assertSame('Posted', $r['StatusLabel']);
        $this->assertSame('posted', $this->itemRow($bare)['status']);
    }

    // -----------------------------------------------------------------------
    // Context, planned events, recent
    // -----------------------------------------------------------------------

    public function testSuiteContextShape(): void
    {
        $c = $this->planAs($this->memberY)->suiteContext($this->post, $this->K, $this->Y);
        $this->assertIsArray($c);
        $this->assertSame(['ItemId', 'Title', 'Date', 'Channel', 'ChannelLabel', 'Origin', 'SourceName', 'EventId', 'PhotoId', 'SizeKey', 'OpenRoute'], array_keys($c));
        $this->assertSame($this->post, $c['ItemId']);
        $this->assertSame('Instagram post', $c['Title']);
        $this->assertSame('2026-12-11', $c['Date']);
        $this->assertSame('instagram', $c['Channel']);
        $this->assertSame('Y Insta', $c['ChannelLabel']);
        $this->assertSame('own', $c['Origin']);
        $this->assertSame('', $c['SourceName']);
        $this->assertSame('ig_portrait', $c['SizeKey']);
        $this->assertSame('ImpPlan/index/p' . $this->Y . '&item=' . $this->post, $c['OpenRoute']);

        $chip = $this->suiteAs($this->memberY)->context($this->K, $this->Y, 'image', ['plan' => $this->post]);
        $this->assertSame('plan', $chip['Kind']);
        $this->assertSame('Making the image for', $chip['Verb']);
        $this->assertSame($c['OpenRoute'], $chip['BackRoute']);

        $print = $this->planAs($this->memberY)->suiteContext($this->printItem, $this->K, $this->Y);
        $this->assertSame('print', $print['Channel']);
        $this->assertSame('Flyers or posters', $print['ChannelLabel']);
    }

    public function testSuiteContextIsNullOutsideTheScope(): void
    {
        $this->assertNull($this->planAs($this->memberY)->suiteContext($this->post, $this->K, $this->Z));
        $this->assertNull($this->planAs($this->outsider)->suiteContext($this->post, $this->K, $this->Y));
        $this->assertNull($this->planAs($this->memberY)->suiteContext(0, $this->K, $this->Y));
    }

    public function testSuiteContextNamesAnActivePhotoOfTheItem(): void
    {
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $a = new ImpPlanAsset();
        $a->setActor($this->memberY);
        $r = $a->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame($photo, $this->planAs($this->memberY)->suiteContext($this->post, $this->K, $this->Y)['PhotoId']);
    }

    public function testSuitePlannedEventIds(): void
    {
        [$planned] = $this->planEvent($this->K, $this->Y, 'Planned event', '2026-12-20', '2026-12-20');
        [$unplanned] = $this->planEvent($this->K, $this->Y, 'Quiet event', '2026-12-21', '2026-12-21');
        $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Promo', 'event_id' => $planned]);
        $plan = $this->planAs($this->memberY);
        $this->assertSame([$planned], $plan->suitePlannedEventIds($this->K, $this->Y, [$unplanned, $planned, 0]));
        $this->assertSame([], $plan->suitePlannedEventIds($this->K, $this->Z, [$planned]));
        $this->assertSame([], $this->planAs($this->outsider)->suitePlannedEventIds($this->K, $this->Y, [$planned]));
    }

    public function testSuiteRecentListsTheActorsLatestSavedItems(): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_plan_item SET updated_by = ?, updated_at = ? WHERE imp_plan_item_id = ?')
            ->execute([$this->memberY, '2026-12-01 10:00:00', $this->post]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_plan_item SET updated_by = ?, updated_at = ? WHERE imp_plan_item_id = ?')
            ->execute([$this->memberY, '2026-12-02 10:00:00', $this->printItem]);
        $rows = $this->planAs($this->memberY)->suiteRecent($this->K, $this->Y, 10);
        $this->assertCount(2, $rows);
        $this->assertSame(['Title', 'UpdatedAt', 'Route'], array_keys($rows[0]));
        $this->assertSame('Flyers', $rows[0]['Title']);
        $this->assertSame('ImpPlan/index/p' . $this->Y . '&item=' . $this->printItem, $rows[0]['Route']);
        $this->assertSame(date('Y-m-d H:i:s', (int) strtotime('2026-12-02 10:00:00 UTC')), $rows[0]['UpdatedAt']);
        $this->assertCount(1, $this->planAs($this->memberY)->suiteRecent($this->K, $this->Y, 1));
        $this->assertSame([], $this->planAs($this->outsider)->suiteRecent($this->K, $this->Y, 10));
        $officers = array_column($this->planAs($this->yOfficer)->suiteRecent($this->K, $this->Y, 10), 'Route');
        $this->assertNotContains($rows[0]['Route'], $officers, 'only the actor\'s own saves');
        $this->assertNotContains($rows[1]['Route'], $officers);
        $this->assertCount(3, $officers);
    }

    // -----------------------------------------------------------------------
    // Hooks through the shell
    // -----------------------------------------------------------------------

    public function testTakedownAndParkTransferReachThePlannerThroughTheShell(): void
    {
        Ork3::$Lib->impaccess->setActor($this->admin);
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $post = $this->newPost('Shell takedown', [$this->ig]);
        $a = new ImpPlanAsset();
        $a->setActor($this->memberY);
        $r = $a->attachFile($post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $item = new ImpPlanItem();
        $item->setActor($this->memberY);
        $this->assertSame(0, $item->setStatus($post, 'ready')['Status']);

        $t = new ImpTakedown();
        $t->setActor($this->memberY);
        $this->assertSame(0, $t->request($photo, 'minor', '')['Status']);
        $this->assertSame('draft', $this->itemRow($post)['status']);
        $this->assertTrue((new ImpPlanAsset())->forItem($post)[0]['Blocked']);

        // A facade that answers false rolls every Marketing row of the park back.
        ImpSuite::setProviders(['planner' => new class () extends ImpPlan {
            public function suiteParkTransferred(int $parkId, int $newKingdomId): bool
            {
                parent::suiteParkTransferred($parkId, $newKingdomId);
                return false;
            }
        }] + self::OTHERS_OFF);
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertNotSame(0, $r['Status']);
        $this->assertSame($this->K, (int) $this->itemRow($post)['kingdom_id']);
        $this->assertSame($this->K, (int) $this->channelRow($this->ig)['kingdom_id']);

        // The real facade moves the plan rows.
        ImpSuite::setProviders(['planner' => Ork3::$Lib->impplan] + self::OTHERS_OFF);
        $this->assertGreaterThan(0, Ork3::$Lib->impsuite->parkRows($this->Y, $this->K2));
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertGreaterThan(0, $r['Modules']);
        $this->assertSame($this->K2, (int) $this->itemRow($post)['kingdom_id']);
        $this->assertSame($this->K2, (int) $this->channelRow($this->ig)['kingdom_id']);
        $this->assertSame(0, Ork3::$Lib->impplan->suiteParkRows($this->Y, $this->K2));
    }

    public function testSuitePhotoStatusAndParkHooksRefuseNonsenseQuietly(): void
    {
        $plan = $this->planAs($this->memberY);
        $plan->suitePhotoStatus(0, 'hidden');
        $plan->suitePhotoStatus(123456789, 'bogus');
        $this->assertSame(0, $plan->suiteParkRows(0, $this->K2));
        $this->assertFalse($plan->suiteParkTransferred(0, $this->K2));
    }

    // -----------------------------------------------------------------------
    // Second wave: sign-off in Needs you, shared-down asks (Task 82)
    // -----------------------------------------------------------------------

    public function testItemsAwaitingAnOkReachTheOnePendingCountAndNeedsYou(): void
    {
        $c = new ImpPlanChannel();
        $c->setActor($this->yOfficer);
        $this->assertSame(0, $c->saveSettings($this->K, $this->Y, ['NeedsOk' => true])['Status']);
        $post = $this->newPost('Needs an OK', [$this->discord]);
        $i = new ImpPlanItem();
        $i->setActor($this->memberY);
        $this->assertSame('awaiting_ok', $i->setStatus($post, 'ready')['ItemStatus']);

        $this->assertSame(1, $this->impModelAs($this->yOfficer)->queue_counts($this->K, $this->Y)['Modules']['planner'] ?? 0);
        $this->assertSame(0, $this->impModelAs($this->memberY)->queue_counts($this->K, $this->Y)['Modules']['planner'] ?? 0);
        $this->assertSame(1, $this->planAs($this->yOfficer)->suitePendingCount($this->K, $this->Y));
        $this->assertSame(0, $this->planAs($this->memberY)->suitePendingCount($this->K, $this->Y));
        $this->assertSame(0, $this->planAs($this->yOfficer)->suitePendingCount($this->K, $this->Z));

        $rows = $this->planAs($this->yOfficer)->suitePendingItems($this->K, $this->Y, 10);
        $this->assertCount(1, $rows);
        $this->assertSame(['Id', 'What', 'Who', 'Since', 'Urgent', 'UrgentLabel', 'Route'], array_keys($rows[0]));
        $this->assertSame($post, $rows[0]['Id']);
        $this->assertStringContainsString('Needs an OK', $rows[0]['What']);
        $this->assertNotSame('', $rows[0]['Who']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $rows[0]['Since']);
        // On the database's clock, like the other providers': asked a moment ago is not "6 hours" where PHP's zone differs.
        $this->assertLessThan(120, abs(strtotime($rows[0]['Since'] . ' UTC') - strtotime($this->pdo->query('SELECT NOW()')->fetchColumn() . ' UTC')));
        $this->assertFalse($rows[0]['Urgent']);                              // a week out
        $this->assertSame('ImpPlan/item/p' . $this->Y . '&id=' . $post, $rows[0]['Route']);
        $this->assertSame([], $this->planAs($this->memberY)->suitePendingItems($this->K, $this->Y, 10));

        $needs = $this->suiteAs($this->yOfficer)->needsYou($this->K, $this->Y);
        $this->assertSame(0, $needs['Status']);
        $this->assertContains($post, array_column(array_filter($needs['Items'], static fn (array $r): bool => $r['Kind'] === 'planner'), 'Id'));

        // Given the OK, it leaves the queue.
        $o = new ImpPlanItem();
        $o->setActor($this->yOfficer);
        $this->assertSame(0, $o->approve($post)['Status']);
        $this->assertSame(0, $this->planAs($this->yOfficer)->suitePendingCount($this->K, $this->Y));
    }

    public function testASharedItemsContextCannotAttach(): void
    {
        $kOfficer = $this->player('plsKOff', $this->Y, $this->K);
        $this->officer($kOfficer, AUTH_KINGDOM, $this->K);
        $ask = $this->planItem($this->K, 0, $kOfficer, [
            'title' => 'Kingdom war post', 'plan_date' => $this->localDay(2), 'ask_share' => 1,
        ]);
        $notAsk = $this->planItem($this->K, 0, $kOfficer, ['title' => 'Kingdom only', 'plan_date' => $this->localDay(2)]);

        $c = $this->planAs($this->memberY)->suiteContext($ask, $this->K, $this->Y);
        $this->assertIsArray($c);
        $this->assertSame('shared', $c['Origin']);
        $this->assertStringContainsString('plsK', $c['SourceName']);
        $this->assertSame('Kingdom war post', $c['Title']);
        $this->assertNull($this->planAs($this->memberY)->suiteContext($notAsk, $this->K, $this->Y));
        $this->assertNull($this->planAs($this->outsider)->suiteContext($ask, $this->K, $this->Y));

        $chip = $this->suiteAs($this->memberY)->context($this->K, $this->Y, 'image', ['plan' => $ask]);
        $this->assertFalse($chip['CanAttach']);
        $this->assertSame('Back to Marketing home', $chip['BackLabel']);
        $this->assertSame('shared', $chip['Origin']);

        // Declined by the park: no longer offered down.
        $i = new ImpPlanItem();
        $i->setActor($this->memberY);
        $this->assertSame(0, $i->dismissAsk($ask, $this->K, $this->Y)['Status']);
        $this->assertNull($this->planAs($this->memberY)->suiteContext($ask, $this->K, $this->Y));
    }

    public function testSuiteSharedDownListsTheAncestorsAsksInRange(): void
    {
        $kOfficer = $this->player('plsKOff2', $this->Y, $this->K);
        $this->officer($kOfficer, AUTH_KINGDOM, $this->K);
        $post = $this->planItem($this->K, 0, $kOfficer, ['title' => 'Share this', 'plan_date' => $this->localDay(1), 'ask_share' => 1]);
        $kIg = $this->planChannel($this->K, 0, 'instagram', 'K Insta');
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state)
                              VALUES (?, ?, '', 'pending')")->execute([$post, $kIg]);
        $flyer = $this->planItem($this->K, 0, $kOfficer, ['title' => 'Print this', 'type' => 'print', 'status' => 'todo', 'plan_date' => $this->localDay(3), 'ask_share' => 1]);
        $this->planItem($this->K, 0, $kOfficer, ['title' => 'Too far', 'plan_date' => $this->localDay(30), 'ask_share' => 1]);

        $rows = $this->planAs($this->memberY)->suiteSharedDown($this->K, $this->Y, $this->localDay(0), $this->localDay(6), 10);
        $this->assertSame([$post, $flyer], array_column($rows, 'ItemId'));
        $this->assertSame(['ItemId', 'Date', 'Title', 'Channel', 'SourceName', 'Kind'], array_keys($rows[0]));
        $this->assertSame(['instagram', 'image'], [$rows[0]['Channel'], $rows[0]['Kind']]);
        $this->assertStringContainsString('plsK', $rows[0]['SourceName']);
        $this->assertSame(['print', 'print'], [$rows[1]['Channel'], $rows[1]['Kind']]);
        $this->assertCount(1, $this->planAs($this->memberY)->suiteSharedDown($this->K, $this->Y, $this->localDay(0), $this->localDay(6), 1));
        $this->assertSame([], $this->planAs($this->outsider)->suiteSharedDown($this->K, $this->Y, $this->localDay(0), $this->localDay(6), 10));
        $this->assertSame([], $this->planAs($this->memberY)->suiteSharedDown($this->K, $this->Y, 'bad', $this->localDay(6), 10));

        $hub = $this->suiteAs($this->memberY)->hub($this->K, $this->Y);
        $this->assertSame('From your kingdom', $hub['FromAbove']['Heading']);
        $this->assertContains($post, array_column($hub['FromAbove']['Items'], 'ItemId'));
    }

    // -----------------------------------------------------------------------
    // Go-live (Task 64)
    // -----------------------------------------------------------------------

    public function testPlannerIsShippedAndMembersSeeNoChannelsPage(): void
    {
        ImpSuite::setProviders(null);   // the real class lookup, not the seam
        $this->assertTrue(ImpSuite::shipped('planner'));
        $this->assertSame('planner', ImpPlan::SUITE_MODULE);
        $this->assertSame([
            'plan' => ['label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index'],
            'campaigns' => ['label' => 'Campaigns', 'icon' => 'fa-bullhorn', 'route' => 'ImpPlan/campaigns'],
            'mine' => ['label' => 'My items', 'icon' => 'fa-user-check', 'route' => 'ImpPlan/mine'],
            'channels' => ['label' => 'Channels & settings', 'icon' => 'fa-share-nodes', 'route' => 'ImpPlan/channels', 'manager' => true],
        ], ImpPlan::SUITE_PAGES);
        $this->assertSame('ImpPlan/index/p7&event=5', ImpSuite::route('planner', 'p7', ['event' => 5]));

        $nav = ImpSuite::buildNav(['token' => 'p7', 'enabled' => true], 'member', false, ImpSuite::shippedKeys(), [], 'planner', 'plan');
        $this->assertSame(['plan', 'campaigns', 'mine'], array_column($nav['Subnav'], 'key'));
        $this->assertSame('planner', $nav['Nav'][1]['key']);                         // second in the suite nav, after Home
        $this->assertSame('ImpPlan/index/p7', $nav['Nav'][1]['route']);

        $mgr = ImpSuite::buildNav(['token' => 'p7', 'enabled' => true], 'manager', false, ImpSuite::shippedKeys(), [], 'planner', 'channels');
        $this->assertSame(['plan', 'campaigns', 'mine', 'channels'], array_column($mgr['Subnav'], 'key'));
        $this->assertSame('ImpPlan/channels/p7', $mgr['Subnav'][3]['route']);

        $off = ImpSuite::buildNav(['token' => 'p7', 'enabled' => false], 'member', false, ImpSuite::shippedKeys(), [], 'planner', 'plan');
        $this->assertNotContains('planner', array_column($off['Nav'], 'key'), 'a turned-off scope shows no Planner');
    }

    // -----------------------------------------------------------------------
    // My items in the sub-nav (Task 86, Plan Ruling P10)
    // -----------------------------------------------------------------------

    public function testMyItemsJoinsTheSubNavForEveryone(): void
    {
        $nav = ImpSuite::buildNav(['token' => 'p7', 'enabled' => true], 'member', false, ImpSuite::shippedKeys(), [], 'planner', 'mine');
        $this->assertSame(['plan', 'campaigns', 'mine'], array_column($nav['Subnav'], 'key'));
        $mine = $nav['Subnav'][2];
        $this->assertSame('My items', $mine['label']);
        $this->assertSame('fa-user-check', $mine['icon']);
        $this->assertSame('ImpPlan/mine/p7', $mine['route']);
        $this->assertTrue($mine['current']);
        $this->assertFalse($nav['Subnav'][0]['current']);

        $mgr = ImpSuite::buildNav(['token' => 'k3', 'enabled' => true], 'manager', false, ImpSuite::shippedKeys(), [], 'planner', 'mine');
        $this->assertSame(['plan', 'campaigns', 'mine', 'channels'], array_column($mgr['Subnav'], 'key'), 'My items sits before the managers-only Channels');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function planAs(int $uid): ImpPlan
    {
        $p = new ImpPlan();
        $p->setActor($uid);
        return $p;
    }

    private function impModelAs(int $uid): Model_Imp
    {
        require_once DIR_UI . 'model/model.Imp.php';
        $m = new Model_Imp();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function suiteAs(int $uid): ImpSuite
    {
        $s = new ImpSuite();
        $s->setActor($uid);
        return $s;
    }

    /** The server-local date $days from today (the hub's "today", Ruling R30). */
    private function localDay(int $days): string
    {
        return date('Y-m-d', strtotime(($days >= 0 ? '+' : '') . $days . ' days'));
    }

    /** An untimed item of Y on $date with $status, linked to $channels. */
    private function item(string $title, string $date, string $status, array $cols = [], array $channels = []): int
    {
        $id = $this->planItem($this->K, $this->Y, $this->yOfficer, $cols + ['title' => $title, 'plan_date' => $date, 'status' => $status]);
        foreach ($channels as $c) {
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state)
                                  VALUES (?, ?, '', ?)")->execute([$id, $c, $status === 'posted' ? 'posted' : 'pending']);
        }
        return $id;
    }

    /** A social post made through the Planner's own rules (so it can be marked Ready). */
    private function newPost(string $title, array $channels): int
    {
        $i = new ImpPlanItem();
        $i->setActor($this->memberY);
        $r = $i->create($this->K, $this->Y, [
            'Type' => 'social', 'Title' => $title, 'Date' => gmdate('Y-m-d', time() + 7 * 86400),
            'Caption' => 'See you there!', 'ChannelIds' => $channels,
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['ItemId'];
    }

    private function rowFor(array $week, int $itemId): array
    {
        foreach (array_merge($week['Overdue'], $week['Week']) as $r) {
            if ((int) $r['ItemId'] === $itemId) {
                return $r;
            }
        }
        $this->fail('Item ' . $itemId . ' is not in the week.');
    }

    private function timesListed(array $week, int $itemId): int
    {
        return count(array_keys(array_merge(array_column($week['Overdue'], 'ItemId'), array_column($week['Week'], 'ItemId')), $itemId, true));
    }

    private function hubRow(array $hub, int $itemId): array
    {
        foreach (array_merge($hub['Week']['Overdue'], $hub['Week']['Days']) as $r) {
            if ((int) $r['ItemId'] === $itemId) {
                return $r;
            }
        }
        $this->fail('Item ' . $itemId . ' is not on the hub.');
    }

    private function itemRow(int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ?');
        $st->execute([$itemId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'item ' . $itemId);
        return $row;
    }

    private function channelRow(int $channelId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_channel WHERE imp_plan_channel_id = ?');
        $st->execute([$channelId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'channel ' . $channelId);
        return $row;
    }

    private function channelState(int $itemId, int $channelId): string
    {
        $st = $this->pdo->prepare('SELECT state FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_item_id = ? AND imp_plan_channel_id = ?');
        $st->execute([$itemId, $channelId]);
        return (string) $st->fetchColumn();
    }
}
