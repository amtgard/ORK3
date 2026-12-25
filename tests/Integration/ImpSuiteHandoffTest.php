<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPlan.php';
require_once DIR_UI . 'model/model.ImpPrint.php';
require_once DIR_UI . 'model/model.ImpPress.php';
require_once DIR_UI . 'controller/controller.Imp.php';
require_once DIR_UI . 'controller/controller.ImpPrint.php';
require_once DIR_UI . 'controller/controller.ImpPress.php';

/**
 * The Planner ↔ studio deep links end to end, server side (Task 88; spec
 * §7.1, §7.4): the hub's This-week row hands an Instagram post to Image
 * Studio, the studio carries the handoff, the image comes back as an
 * attachment with its credit, and the row walks Open → Post now → posted.
 * The print and press deep links carry the same context, and a scope switch
 * drops it. Every provider is the real one (no setProviders).
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z. memberY is a member at
 * (K,Y); kOfficer manages K.
 */
final class ImpSuiteHandoffTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $kOfficer = 0;
    private int $memberY = 0;
    private int $instagram = 0;
    private int $creditPhoto = 0;

    private array $getBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $_GET = [];
        ImpSuite::setProviders(null);

        $this->K = $this->kingdom('sHoK');
        $this->Y = $this->park($this->K, 'sHoY');
        $this->Z = $this->park($this->K, 'sHoZ');
        $this->impEnable($this->K);
        $this->kOfficer = $this->player('sHoKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberY = $this->player('sHoMY', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->memberY);

        $this->instagram = $this->planChannel($this->K, $this->Y, 'instagram', 'Instagram @shoy');
        $this->creditPhoto = $this->photoCredited($this->K, $this->Y, $this->memberY, 'Jo Smith');
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $this->planCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Image Studio: plan → make → attach → post
    // -----------------------------------------------------------------------

    public function testPlanAnInstagramPostMakeItsImageAttachItAndPostIt(): void
    {
        foreach (['planner', 'print', 'press', 'brand'] as $key) {
            $this->assertTrue(ImpSuite::shipped($key), $key . ' ships for real');
        }
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, $this->postIn('Instagram blast', $this->inDays(3), [$this->instagram]));
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $item = (int) $r['ItemId'];

        $row = $this->hubRow($this->suiteAs($this->memberY)->hub($this->K, $this->Y), $item);
        $this->assertSame('Make the image', $row['Action']['Label']);
        $this->assertSame('Imp/studio/p' . $this->Y . '&plan=' . $item . '&size=ig_portrait', $row['Action']['Route']);

        $studio = $this->controllerAs($this->memberY, ['plan' => (string) $item, 'size' => 'ig_portrait']);
        $studio->studio('p' . $this->Y);
        $this->assertStringEndsWith('Imp_studio.tpl', (string) $studio->template, (string) ($studio->data['Error'] ?? ''));
        $this->assertSame('Making the image for', $studio->data['ImpContext']['Verb']);
        $this->assertTrue($studio->data['ImpContext']['CanAttach']);
        $this->assertSame(['ig_portrait'], array_column($studio->data['PlanHandoff']['Sizes'], 'Key'));

        $r = $this->assetAs($this->memberY)->attachFile($item, $this->planJpeg(), 'image/jpeg', [
            'Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'ig_portrait', 'AltText' => 'alt', 'PhotoIds' => [$this->creditPhoto],
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertStringContainsString('Photo: Jo Smith', $this->itemRow($item)['caption']);
        $this->assertTrue($r['ReadyOk']);                                          // "Back to the plan" will open the kit

        $s = $this->itemAs($this->memberY)->setStatus($item, 'ready');
        $this->assertSame(0, $s['Status'], (string) ($s['Error'] ?? ''));
        $this->assertSame('Open', $this->hubRow($this->suiteAs($this->memberY)->hub($this->K, $this->Y), $item)['Action']['Label']);   // ready, due in three days

        $this->moveItemToToday($item);
        $row = $this->hubRow($this->suiteAs($this->memberY)->hub($this->K, $this->Y), $item);
        $this->assertSame(['Post now', 'ImpPlan/item/p' . $this->Y . '&id=' . $item . '&kit=1'], [$row['Action']['Label'], $row['Action']['Route']]);
        $this->assertNull($row['Secondary']);                                      // Mark posted is offered on the hub only when overdue

        $this->markTheOneChannelPosted($item);
        $this->assertSame('posted', $this->itemRow($item)['status']);
    }

    // -----------------------------------------------------------------------
    // Print Studio and the Press Kit
    // -----------------------------------------------------------------------

    public function testPrintAndPressDeepLinksCarryTheSameContext(): void
    {
        // A flyer for the park.
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'print', 'Title' => 'Feast flyers', 'Date' => $this->inDays(2), 'Details' => ['format' => 'letter', 'quantity' => 20],
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $print = (int) $r['ItemId'];
        $row = $this->hubRow($this->suiteAs($this->memberY)->hub($this->K, $this->Y), $print);
        $this->assertSame('Make the flyer', $row['Action']['Label']);
        $this->assertSame('ImpPrint/index/p' . $this->Y . '&plan=' . $print, $row['Action']['Route']);

        $c = $this->printAs($this->memberY, ['plan' => (string) $print]);
        $c->index('p' . $this->Y);
        $this->assertStringEndsWith('ImpPrint_index.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertSame('print', $c->data['PlanHandoff']['Kind']);
        $this->assertSame($print, (int) $c->data['PlanHandoff']['ItemId']);
        $this->assertSame('plan', $c->data['ImpContext']['Kind']);
        $this->assertSame('Making the flyer for', $c->data['ImpContext']['Verb']);
        $this->assertTrue($c->data['ImpContext']['CanAttach']);
        $this->assertSame('ImpPlan/index/p' . $this->Y . '&item=' . $print, $c->data['ImpContext']['BackRoute']);
        $this->assertSame('ImpPlan/item/p' . $this->Y . '&id=' . $print, $c->data['PlanHandoff']['BackRoute']);

        // A press letter for the kingdom.
        $date = $this->inDays(4);
        $r = $this->itemAs($this->kOfficer)->create($this->K, 0, [
            'Type' => 'press', 'Title' => 'Pitch the Gazette', 'Date' => $date, 'Details' => ['outlet' => 'Gazette'],
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $press = (int) $r['ItemId'];
        $row = $this->hubRow($this->suiteAs($this->kOfficer)->hub($this->K, 0), $press);
        $this->assertSame('Add the press letter', $row['Action']['Label']);
        $this->assertSame('ImpPress/edit/k' . $this->K . '&new=release&date=' . $date . '&plan=' . $press, $row['Action']['Route']);

        $c = $this->pressAs($this->kOfficer, ['new' => 'release', 'date' => $date, 'plan' => (string) $press]);
        $c->edit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_edit.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertSame('Adding the press letter for', $c->data['ImpContext']['Verb']);
        $this->assertSame('ImpPlan/index/k' . $this->K . '&item=' . $press, $c->data['ImpContext']['BackRoute']);
        $this->assertSame($press, (int) $c->data['Plan']);
        $this->assertSame('press', $c->data['PlanHandoff']['Kind']);
        $this->assertSame('ImpPlan/item/k' . $this->K . '&id=' . $press, $c->data['PlanHandoff']['BackRoute']);
        $this->assertSame($date, $c->data['Date']);
    }

    public function testScopeSwitchDropsThePlanContext(): void
    {
        $this->assertSame('Imp/studio/p' . $this->Z, ImpSuite::switchRoute('image', 'studio', ['token' => 'p' . $this->Z, 'role' => 'member', 'enabled' => true]));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function inDays(int $n): string
    {
        return date('Y-m-d', strtotime('+' . $n . ' days'));
    }

    /** A social item's create input. */
    private function postIn(string $title, string $date, array $channelIds): array
    {
        return ['Type' => 'social', 'Title' => $title, 'Date' => $date, 'ChannelIds' => $channelIds];
    }

    /** The hub's This-week row (Overdue or Days) for $itemId. */
    private function hubRow(array $hub, int $itemId): array
    {
        $this->assertSame(0, (int) ($hub['Status'] ?? 1), (string) ($hub['Error'] ?? ''));
        $this->assertIsArray($hub['Week'], 'the Planner is shipped, so the hub has a week');
        foreach (array_merge($hub['Week']['Overdue'], $hub['Week']['Days']) as $row) {
            if ((int) $row['ItemId'] === $itemId) {
                return $row;
            }
        }
        $this->fail('Item ' . $itemId . ' is not on the hub this week.');
    }

    private function moveItemToToday(int $itemId): void
    {
        $r = $this->itemAs($this->memberY)->move($itemId, date('Y-m-d'));
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
    }

    /** What the kit's "Mark posted on {channel}" does. */
    private function markTheOneChannelPosted(int $itemId): void
    {
        $r = $this->itemAs($this->memberY)->markChannel($itemId, $this->instagram, 'posted', '', 'kit');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
    }

    private function itemRow(int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ?');
        $st->execute([$itemId]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
    }

    /** A real library photo with a required credit of $credit (files removed by planCleanup). */
    private function photoCredited(int $k, int $p, int $uploader, string $credit): int
    {
        $photos = new ImpPhoto();
        $photos->setActor($uploader);
        $r = $photos->create($k, $p, [
            'Title' => 'Handoff photo', 'Description' => '', 'CreditRequired' => true, 'PhotographerIsUploader' => false,
            'PhotographerCredit' => $credit,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true], 'Tags' => [],
        ], $this->planJpeg(240, 160), 'image/jpeg');
        $this->assertSame(0, (int) $r['Status'], (string) ($r['Error'] ?? ''));
        $id = (int) $r['PhotoId'];
        $st = $this->pdo->prepare('SELECT file_key FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ?');
        $st->execute([$id]);
        $this->planFx['photo'][$id] = (string) $st->fetchColumn();
        return $id;
    }

    private function member(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$k, $p, $uid]);
    }

    private function itemAs(int $uid): ImpPlanItem
    {
        $i = new ImpPlanItem();
        $i->setActor($uid);
        return $i;
    }

    private function assetAs(int $uid): ImpPlanAsset
    {
        $a = new ImpPlanAsset();
        $a->setActor($uid);
        return $a;
    }

    private function suiteAs(int $uid): ImpSuite
    {
        $s = new ImpSuite();
        $s->setActor($uid);
        return $s;
    }

    /** A page controller built without its constructor, with every IMP model acting as $uid. */
    private function pageAs(string $class, int $uid, array $get): object
    {
        $_GET = $get;
        $c = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        foreach (['Imp', 'ImpPlan', 'ImpPrint', 'ImpPress'] as $name) {
            $model = 'Model_' . $name;
            $m = new $model();
            $m->session = (object) ['user_id' => $uid];
            $c->$name = $m;
        }
        $c->data = ['ImpCsrf' => 'csrf-token-x'];
        return $c;
    }

    private function controllerAs(int $uid, array $get): Controller_Imp
    {
        return $this->pageAs(Controller_Imp::class, $uid, $get);
    }

    private function printAs(int $uid, array $get): Controller_ImpPrint
    {
        return $this->pageAs(Controller_ImpPrint::class, $uid, $get);
    }

    private function pressAs(int $uid, array $get): Controller_ImpPress
    {
        return $this->pageAs(Controller_ImpPress::class, $uid, $get);
    }
}
