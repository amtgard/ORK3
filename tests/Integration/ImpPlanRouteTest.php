<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPlan.php';
require_once DIR_UI . 'controller/controller.ImpPlan.php';
require_once DIR_UI . 'controller/controller.ImpPlanAjax.php';

/** Thrown by the Planner Ajax probe instead of printing and exiting. */
final class ImpPlanRouteJsonOut extends RuntimeException
{
    public array $payload;

    public function __construct(array $payload)
    {
        parent::__construct('jsonOut');
        $this->payload = $payload;
    }
}

/** Controller_ImpPlanAjax whose answer is thrown, so an action can be called in a test. */
final class ImpPlanRouteAjaxProbe extends Controller_ImpPlanAjax
{
    protected function jsonOut(array $data): void
    {
        throw new ImpPlanRouteJsonOut($data);
    }
}

/** Thrown by the page probe instead of redirecting. */
final class ImpPlanRouteRedirect extends RuntimeException
{
}

/** Controller_ImpPlan whose redirect is thrown and whose file helper is reachable. */
final class ImpPlanRoutePageProbe extends Controller_ImpPlan
{
    protected function redirect(string $route): void
    {
        throw new ImpPlanRouteRedirect($route);
    }

    public static function parseFileArg(string $arg): ?array
    {
        return self::fileArg($arg);
    }
}

/** A session object that fails on every touch. */
final class ImpPlanRouteBrokenSession
{
    public function __get($name)
    {
        throw new RuntimeException('broken session');
    }

    public function __set($name, $value)
    {
        throw new RuntimeException('broken session');
    }

    public function __isset($name)
    {
        throw new RuntimeException('broken session');
    }
}

/**
 * The Planner's own model and controllers (Task 63): the closed
 * Model_ImpPlan, the pages on the shared ImpPage gate, the studio deep links
 * built from the shell only, the file argument, the lazy jobs that never
 * throw, and a few ImpPlanAjax actions. Controllers are built without their
 * constructor (it needs a full request). The Planner, Print Studio and the
 * Press Kit are made "shipped" through the provider seam with subclasses
 * declaring their SUITE_PAGES.
 *
 * Org tree: kingdom K (IMP on) with park Y. yOfficer manages Y, memberY is a
 * member at (K,Y), memberK a member at (K,0), stranger has no role.
 */
final class ImpPlanRouteTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $yOfficer = 0;
    private int $memberY = 0;
    private int $memberK = 0;
    private int $stranger = 0;
    private int $insta = 0;
    private int $post = 0;

    private array $getBackup = [];
    private array $postBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $this->postBackup = $_POST;
        $_GET = [];
        $_POST = [];

        $this->K = $this->kingdom('plRtK');
        $this->Y = $this->park($this->K, 'plRtY');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('plRtYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('plRtMY', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->memberY);
        $this->memberK = $this->player('plRtMK', $this->Y, $this->K);
        $this->member($this->K, 0, $this->memberK);
        $this->stranger = $this->player('plRtS', $this->Y, $this->K);

        $this->insta = $this->planChannel($this->K, $this->Y, 'instagram', 'Instagram @plrt');
        $this->post = $this->createItem(['Type' => 'social', 'Title' => 'Park day blast', 'ChannelIds' => [$this->insta]]);

        ImpSuite::setProviders([
            'planner' => $this->plannerWrapper(),
            'print'   => $this->printWrapper(),
            'press'   => $this->pressWrapper(),
            'brand'   => null,
        ]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $_POST = $this->postBackup;
        $this->planCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Pages
    // -----------------------------------------------------------------------

    public function testPagesUseTheSharedGate(): void
    {
        $c = $this->planPageAs($this->memberY);
        $c->index('p' . $this->Y);
        $this->assertStringEndsWith('ImpPlan_index.tpl', $c->template);
        $this->assertSame(['planner', 'plan'], [$c->data['ImpShell']['Module']['key'], $c->data['ImpShell']['Page']]);
        $this->assertFalse((new ReflectionClass('Controller_ImpPlan'))->hasMethod('gate'));

        $boot = $c->data['PlanBoot'];
        $this->assertSame('p' . $this->Y, $boot['Token']);
        $this->assertFalse($boot['CanRollup']);
        $this->assertSame([], $boot['Calendar']['Asks']);
        foreach (['Items', 'Rollup', 'Bands', 'Events', 'ParkDays', 'External', 'Truncated'] as $key) {
            $this->assertArrayHasKey($key, $boot['Calendar']);
        }
        $this->assertSame(['Instagram @plrt'], array_column($boot['Channels'], 'Name'));
        $this->assertFalse($boot['IsManager']);

        $denied = $this->planPageAs($this->stranger);
        $denied->index('p' . $this->Y);
        $this->assertStringEndsWith('Imp_denied.tpl', $denied->template);
        $this->assertArrayNotHasKey('PlanBoot', $denied->data);
    }

    public function testTheSixImpPageHelpersAreProtected(): void
    {
        $rc = new ReflectionClass('Controller_ImpPlan');
        foreach (['impBoot', 'impGate', 'impLanding', 'impContext', 'impDeny', 'impUid'] as $m) {
            $this->assertTrue($rc->hasMethod($m), $m);
            $this->assertTrue($rc->getMethod($m)->isProtected(), $m . ' must be protected');
        }
    }

    public function testChannelsIsManagerOnly(): void
    {
        $member = $this->planPageAs($this->memberY);
        $member->channels('p' . $this->Y);
        $this->assertStringEndsWith('Imp_denied.tpl', $member->template);

        $officer = $this->planPageAs($this->yOfficer);
        $officer->channels('p' . $this->Y);
        $this->assertStringEndsWith('ImpPlan_channels.tpl', $officer->template);
        $this->assertSame(['planner', 'channels'], [$officer->data['ImpShell']['Module']['key'], $officer->data['ImpShell']['Page']]);
        $this->assertArrayHasKey('instagram', $officer->data['Platforms']);
        $this->assertContains('ig_portrait', $officer->data['SizeKeys']);
    }

    public function testEventParameterMeansTheEventIdAndOpensItsNextOccurrence(): void
    {
        $start = gmdate('Y-m-d', time() + 20 * 86400);
        [$eventId, $detailId] = $this->planEvent($this->K, $this->Y, 'Plan route war', $start, gmdate('Y-m-d', time() + 21 * 86400));
        $c = $this->planPageAs($this->memberY, ['event' => (string) $eventId]);
        $c->index('p' . $this->Y);
        $boot = $c->data['PlanBoot'];
        $this->assertSame($detailId, $boot['Anchor']);
        $this->assertTrue($boot['Promote']);
        $this->assertSame($start, $boot['Date']);                    // the calendar opens on the event's month
        $this->assertIsArray($boot['AnchorPanel']);

        // An unknown event opens nothing.
        $none = $this->planPageAs($this->memberY, ['event' => '999999999']);
        $none->index('p' . $this->Y);
        $this->assertSame(0, $none->data['PlanBoot']['Anchor']);
        $this->assertFalse($none->data['PlanBoot']['Promote']);
    }

    public function testItemPageBuildsStudioUrlsFromTheShellOnly(): void
    {
        $c = $this->planPageAs($this->memberY, ['id' => (string) $this->post]);
        $c->item('p' . $this->Y);
        $this->assertStringEndsWith('ImpPlan_item.tpl', $c->template);
        $this->assertSame('edit', $c->data['ItemAccess']);
        $this->assertSame($this->post, $c->data['Item']['ItemId']);
        $this->assertTrue($c->data['impShowRule']);
        $this->assertArrayNotHasKey('Brand', $c->data);              // no second copy of the brand (spec §7.3)
        $this->assertStringContainsString('Imp/studio/p' . $this->Y . '&plan=' . $this->post . '&size=ig_portrait', $c->data['StudioUrl']);
        $this->assertStringContainsString('ImpPrint/index/p' . $this->Y . '&plan=' . $this->post, $c->data['PrintUrl']);

        $press = $this->createItem(['Type' => 'press', 'Title' => 'Pitch the paper', 'Details' => ['outlet' => 'The Gazette']]);
        $cp = $this->planPageAs($this->memberY, ['id' => (string) $press]);
        $cp->item('p' . $this->Y);
        $this->assertStringContainsString('ImpPress/edit/p' . $this->Y . '&new=release&date=', $cp->data['PressUrl']);
        $this->assertStringContainsString('&plan=' . $press, $cp->data['PressUrl']);

        ImpSuite::setProviders(['planner' => $this->plannerWrapper(), 'print' => null, 'press' => null, 'brand' => null]);
        $c2 = $this->planPageAs($this->memberY, ['id' => (string) $this->post]);
        $c2->item('p' . $this->Y);
        $this->assertSame('', $c2->data['PrintUrl']);
        $this->assertSame('', $c2->data['PressUrl']);
        $this->assertStringContainsString('Imp/studio/', $c2->data['StudioUrl']);
        $this->assertSame([], $c2->data['KitPicker']);
    }

    public function testItemPageForAReaderHasNoStudioLinksAndAGoneItemIsDenied(): void
    {
        // A kingdom member reads a park item through the roll-up under the kingdom token.
        $c = $this->planPageAs($this->memberK, ['id' => (string) $this->post]);
        $c->item('k' . $this->K);
        $this->assertStringEndsWith('ImpPlan_item.tpl', $c->template);
        $this->assertSame('read', $c->data['ItemAccess']);
        $this->assertSame('', $c->data['StudioUrl']);

        $gone = $this->planPageAs($this->memberY, ['id' => '999999999']);
        $gone->item('p' . $this->Y);
        $this->assertStringEndsWith('Imp_denied.tpl', $gone->template);
        $this->assertSame('This item is no longer available.', $gone->data['Error']);
    }

    public function testEditingAnItemFromAnotherScopeRedirectsToItsOwnScope(): void
    {
        // The Y officer climbs to K only through Y; a K officer edits the Y item from K and is sent to p{Y}.
        $kOfficer = $this->player('plRtKO', $this->Y, $this->K);
        $this->officer($kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $c = $this->planPageAs($kOfficer, ['id' => (string) $this->post]);
        try {
            $c->item('k' . $this->K);
            $this->fail('No redirect.');
        } catch (ImpPlanRouteRedirect $e) {
            $this->assertSame('ImpPlan/item/p' . $this->Y . '&id=' . $this->post, $e->getMessage());
        }
    }

    public function testNewItemPageCarriesItsDefaults(): void
    {
        $c = $this->planPageAs($this->memberY, ['new' => '1', 'date' => '2026-12-24', 'type' => 'print', 'detail' => '0']);
        $c->item('p' . $this->Y);
        $this->assertStringEndsWith('ImpPlan_item.tpl', $c->template);
        $this->assertNull($c->data['Item']);
        $this->assertSame(['Date' => '2026-12-24', 'Type' => 'print', 'EventDetailId' => 0, 'CampaignId' => 0], $c->data['NewDefaults']);
        $this->assertSame('', $c->data['StudioUrl']);
    }

    public function testItemHandoffCarriesABackUrl(): void
    {
        $h = $this->planModelAs($this->memberY)->item_handoff($this->post, $this->K, $this->Y);
        $this->assertStringEndsWith('ImpPlan/item/p' . $this->Y . '&id=' . $this->post, $h['BackUrl']);
        $this->assertStringStartsWith(UIR, $h['BackUrl']);
        $this->assertNull($this->planModelAs($this->stranger)->item_handoff($this->post, $this->K, $this->Y));
    }

    public function testFileArgumentPattern(): void
    {
        $this->assertSame([12, 'full'], ImpPlanRoutePageProbe::parseFileArg('12.full'));
        $this->assertSame([12, 'thumb'], ImpPlanRoutePageProbe::parseFileArg('12.thumb'));
        $this->assertSame([12, 'thumb'], ImpPlanRoutePageProbe::parseFileArg('/12.thumb/'));
        foreach (['12', '12.pdf', '0.full', '../1.full', '12.full.jpg', '-1.full', '12345678901.full', '', '12.FULL'] as $bad) {
            $this->assertNull(ImpPlanRoutePageProbe::parseFileArg($bad), $bad);
        }
    }

    // -----------------------------------------------------------------------
    // Model
    // -----------------------------------------------------------------------

    public function testTheModelIsClosed(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->planModelAs($this->memberY)->suiteWeek($this->K, $this->Y, gmdate('Y-m-d'), 7);
    }

    public function testPageBootAndSweepNeverThrow(): void
    {
        $m = new Model_ImpPlan();
        $m->session = new ImpPlanRouteBrokenSession();
        $m->page_boot($this->K, $this->Y);
        $m->sweep();

        $n = new Model_ImpPlan();
        $n->session = null;
        $n->page_boot($this->K, $this->Y);
        $n->sweep();

        // A working session records when the jobs last ran, per scope.
        $ok = $this->planModelAs($this->memberY);
        $ok->page_boot($this->K, $this->Y);
        $ok->sweep();
        $this->assertArrayHasKey($this->K . ':' . $this->Y, $ok->session->imp_plan_boot);
        $this->assertIsInt($ok->session->imp_plan_sweep);
    }

    public function testItemGetMarksKitLinksUnavailableWithoutThePressKit(): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_item_kit (imp_plan_item_id, kit_item_id, label, added_by, added_at) VALUES (?, 999999991, ?, 0, UTC_TIMESTAMP())'
        )->execute([$this->post, 'Fact sheet']);
        ImpSuite::setProviders(['planner' => $this->plannerWrapper(), 'print' => null, 'press' => null, 'brand' => null]);
        $r = $this->planModelAs($this->memberY)->item_get($this->post);
        $this->assertSame(0, $r['Status']);
        $this->assertSame([['Id' => 999999991, 'Label' => 'Fact sheet', 'Available' => false, 'PublicUrl' => '']], $r['Item']['Kit']);
        $this->assertSame([], $this->planModelAs($this->memberY)->kit_picker($this->K, $this->Y));
        $this->assertSame([], $this->planModelAs($this->memberY)->external_entries($this->K, $this->Y, '2026-12-01', '2026-12-31'));
    }

    // -----------------------------------------------------------------------
    // Ajax
    // -----------------------------------------------------------------------

    public function testAttachFromPrintWithoutADesignAsksToSaveIt(): void
    {
        $r = $this->reply($this->ajaxAs($this->memberY, ['item_id' => (string) $this->post, 'kind' => 'pdf', 'origin' => 'print']), 'attach');
        $this->assertSame(['status' => 1, 'error' => 'Save the design first.'], $r);
    }

    public function testCalendarAndListAnswerLowercaseKeys(): void
    {
        $from = gmdate('Y-m-d');
        $to = gmdate('Y-m-d', time() + 30 * 86400);
        $cal = $this->reply($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y, 'from' => $from, 'to' => $to]), 'calendar');
        $this->assertSame(0, $cal['status']);
        $this->assertContains($this->post, array_column($cal['calendar']['Items'], 'ItemId'));
        $this->assertArrayNotHasKey('Status', $cal['calendar']);

        $list = $this->reply($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y, 'from' => $from, 'to' => $to, 'type' => '["social"]']), 'list');
        $this->assertSame(0, $list['status']);
        $this->assertContains($this->post, array_column($list['items'], 'ItemId'));
        $this->assertFalse($list['truncated']);

        $denied = $this->reply($this->ajaxAs($this->stranger, ['scope' => 'p' . $this->Y, 'from' => $from, 'to' => $to]), 'calendar');
        $this->assertSame(3, $denied['status']);

        $out = $this->reply($this->ajaxAs(0, ['scope' => 'p' . $this->Y]), 'calendar');
        $this->assertSame(['status' => 5, 'error' => 'Not logged in.'], $out);
    }

    public function testItemSaveCreatesUpdatesAndAnswersAConflict(): void
    {
        $date = gmdate('Y-m-d', time() + 9 * 86400);
        $made = $this->reply($this->ajaxAs($this->memberY, [
            'scope' => 'p' . $this->Y,
            'item_id' => '0',
            'item' => json_encode(['Type' => 'other', 'Title' => 'Hang posters', 'Date' => $date]),
        ]), 'itemsave');
        $this->assertSame(0, $made['status']);
        $this->assertSame(1, $made['version']);
        $this->assertSame('todo', $made['item_status']);

        $saved = $this->reply($this->ajaxAs($this->memberY, [
            'item_id' => (string) $made['item_id'], 'version' => '1', 'item' => json_encode(['Title' => 'Hang more posters']),
        ]), 'itemsave');
        $this->assertSame(0, $saved['status']);
        $this->assertSame(2, $saved['version']);

        $stale = $this->reply($this->ajaxAs($this->memberY, [
            'item_id' => (string) $made['item_id'], 'version' => '1', 'item' => json_encode(['Title' => 'Mine']),
        ]), 'itemsave');
        $this->assertSame(1, $stale['status']);
        $this->assertTrue($stale['conflict']);
        $this->assertSame(2, $stale['version']);
        $this->assertArrayHasKey('by', $stale);
        $this->assertArrayHasKey('at', $stale);

        $big = $this->reply($this->ajaxAs($this->memberY, [
            'scope' => 'p' . $this->Y, 'item_id' => '0', 'item' => json_encode(['Title' => str_repeat('x', 60001)]),
        ]), 'itemsave');
        $this->assertSame(1, $big['status']);
    }

    public function testItemReadAnswersAccessAndCanDelete(): void
    {
        $r = $this->reply($this->ajaxAs($this->memberY, ['item_id' => (string) $this->post]), 'item');
        $this->assertSame(0, $r['status']);
        $this->assertSame('edit', $r['access']);
        $this->assertTrue($r['can_delete']);
        $this->assertSame('Park day blast', $r['item']['Title']);

        $no = $this->reply($this->ajaxAs($this->stranger, ['item_id' => (string) $this->post]), 'item');
        $this->assertSame(3, $no['status']);
    }

    // -----------------------------------------------------------------------
    // The bell hook
    // -----------------------------------------------------------------------

    public function testPlayerProfileSweepsRemindersBeforeTheBellIsRead(): void
    {
        // Whitespace-blind: the commit hook's formatter splits the one-line try over several lines.
        $src = (string) preg_replace('/\s+/', '', (string) file_get_contents(DIR_UI . 'controller/controller.Player.php'));
        $hook = "try{\$this->load_model('ImpPlan');\$this->ImpPlan->sweep();}catch(\\Throwable\$e){}";
        $at = strpos($src, $hook);
        $this->assertNotFalse($at);
        $this->assertLessThan(strpos($src, '$this->Notification->get_for_user($uid,20)'), $at);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function plannerWrapper(): object
    {
        return new class () extends ImpPlan {
            public const SUITE_PAGES = [
                'plan'      => ['label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index'],
                'campaigns' => ['label' => 'Campaigns', 'icon' => 'fa-bullhorn', 'route' => 'ImpPlan/campaigns'],
                'channels'  => ['label' => 'Channels', 'icon' => 'fa-share-nodes', 'route' => 'ImpPlan/channels', 'manager' => true],
            ];
        };
    }

    private function printWrapper(): object
    {
        return new class () extends ImpPrint {
            public const SUITE_PAGES = [
                'make' => ['label' => 'Make', 'icon' => 'fa-print', 'route' => 'ImpPrint/index'],
            ];
        };
    }

    private function pressWrapper(): object
    {
        return new class () extends ImpPress {
            public const SUITE_PAGES = [
                'kit'  => ['label' => 'Kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index'],
                'edit' => ['label' => 'Edit', 'icon' => 'fa-pen', 'route' => 'ImpPress/edit', 'nav' => false],
            ];
        };
    }

    private function createItem(array $in): int
    {
        $i = new ImpPlanItem();
        $i->setActor($this->memberY);
        $r = $i->create($this->K, $this->Y, $in + ['Date' => gmdate('Y-m-d', time() + 7 * 86400)]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return (int) $r['ItemId'];
    }

    private function member(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$k, $p, $uid]);
    }

    private function impModelAs(int $uid): Model_Imp
    {
        $m = new Model_Imp();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function planModelAs(int $uid): Model_ImpPlan
    {
        $m = new Model_ImpPlan();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function planPageAs(int $uid, array $get = []): ImpPlanRoutePageProbe
    {
        $_GET = $get;
        $c = (new ReflectionClass(ImpPlanRoutePageProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $c->ImpPlan = $this->planModelAs($uid);
        $c->data = [];
        return $c;
    }

    private function ajaxAs(int $uid, array $post = []): ImpPlanRouteAjaxProbe
    {
        $_POST = $post;
        $c = (new ReflectionClass(ImpPlanRouteAjaxProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $c->ImpPlan = $this->planModelAs($uid);
        $c->data = [];
        return $c;
    }

    private function reply(ImpPlanRouteAjaxProbe $c, string $action): array
    {
        try {
            $c->$action();
        } catch (ImpPlanRouteJsonOut $e) {
            return $e->payload;
        }
        $this->fail($action . ' answered nothing.');
    }
}
