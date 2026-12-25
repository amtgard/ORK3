<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPrint.php';
require_once DIR_UI . 'model/model.ImpPlan.php';
require_once DIR_UI . 'controller/controller.ImpPrint.php';

/**
 * Print Studio's seam with the Marketing Planner (Task 69; spec §5.5
 * "Changes", §7.4): Model_ImpPrint::print_plan() hands the page the
 * Planner's handoff object only when the Planner is shipped, the page loads
 * imp-plan-link.js before the studio only then, and the two attach paths a
 * saved design can take (a design reference, or the PDF exported from it)
 * are refused for a stale rev and always record the design's own photos, so
 * a takedown still reaches the plan.
 *
 * Controllers are built without their constructor (it needs a full
 * request). The Planner and Print Studio are made "shipped" through the
 * provider seam with subclasses declaring their SUITE_PAGES.
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z. memberY is a member at
 * (K,Y), memberZ at (K,Z).
 */
final class ImpPrintPlanTest extends TestCase
{
    use ImpPlanFixture;
    use ImpTplRender;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $memberY = 0;
    private int $memberZ = 0;
    private int $printItem = 0;

    private array $getBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $_GET = [];

        $this->K = $this->kingdom('ppnK');
        $this->Y = $this->park($this->K, 'ppnY');
        $this->Z = $this->park($this->K, 'ppnZ');
        $this->impEnable($this->K);
        $this->memberY = $this->player('ppnYMem', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->memberY);
        $this->memberZ = $this->player('ppnZMem', $this->Z, $this->K);
        $this->member($this->K, $this->Z, $this->memberZ);

        $i = new ImpPlanItem();
        $i->setActor($this->memberY);
        $r = $i->create($this->K, $this->Y, [
            'Type' => 'print', 'Title' => 'Feast flyers', 'Date' => gmdate('Y-m-d', time() + 9 * 86400),
            'Details' => ['format' => 'letter', 'quantity' => 40],
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->printItem = (int) $r['ItemId'];

        ImpSuite::setProviders([
            'planner' => $this->plannerWrapper(),
            'print'   => $this->printWrapper(),
            'press'   => null,
            'brand'   => null,
        ]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        if (isset($this->pdo)) {
            $p = DB_PREFIX;
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $designs = $this->pdo->query(
                "SELECT imp_design_id FROM {$p}imp_design WHERE created_by IN ({$m}) OR updated_by IN ({$m})"
            )->fetchAll(PDO::FETCH_COLUMN);
            $d = implode(',', array_map('intval', $designs ?: [-1]));
            $this->pdo->exec("DELETE FROM {$p}imp_design_photo WHERE imp_design_id IN ({$d})");
            $this->pdo->exec("DELETE FROM {$p}imp_design WHERE imp_design_id IN ({$d})");
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // The handoff on the page
    // -----------------------------------------------------------------------

    public function testPrintStudioCarriesThePlannersHandoffForAPrintItem(): void
    {
        $c = $this->printPageAs($this->memberY, ['plan' => (string) $this->printItem, 'format' => 'tabloid']);
        $c->index('p' . $this->Y);
        $this->assertIsArray($c->data['PlanHandoff']);
        $this->assertSame('print', $c->data['PlanHandoff']['Kind']);
        $this->assertSame($this->printItem, $c->data['PlanHandoff']['ItemId']);
        $this->assertSame('letter', $c->data['PlanHandoff']['Format']);
        $this->assertSame('plan', $c->data['ImpContext']['Kind']);
        $this->assertSame('tabloid', $c->data['Print']['Open']['product']);             // the URL's format still opens the studio

        $html = $this->impRender('ImpPrint_index.tpl', $c->data);
        $link = strpos($html, 'imp-plan-link.js');
        $this->assertNotFalse($link);
        $this->assertLessThan(strpos($html, 'imp-print-studio.js'), $link);
        $cfg = $this->config($html);
        $this->assertSame($this->printItem, $cfg['plan']['ItemId']);
        $this->assertSame('Feast flyers', $cfg['plan']['Title']);
        foreach (['id="impp-plan-attach"', 'id="impp-plan-pdf"', 'Save the design first.'] as $s) {
            $this->assertStringContainsString($s, $html, $s);
        }
        $this->assertStringNotContainsString(' title="', $html, 'tooltips use data-tip');
    }

    public function testNoPlannerNoHandoff(): void
    {
        ImpSuite::setProviders(['planner' => null, 'print' => $this->printWrapper(), 'press' => null, 'brand' => null]);
        $c = $this->printPageAs($this->memberY, ['plan' => (string) $this->printItem]);
        $c->index('p' . $this->Y);
        $this->assertNull($c->data['PlanHandoff']);
        $html = $this->impRender('ImpPrint_index.tpl', $c->data);
        $this->assertStringNotContainsString('imp-plan-link.js', $html);
        $this->assertStringNotContainsString('id="impp-plan-attach"', $html);
        $this->assertNull($this->config($html)['plan']);
    }

    public function testNoPlanParameterOrAnItemOfAnotherScopeGivesNoHandoff(): void
    {
        $c = $this->printPageAs($this->memberY);
        $c->index('p' . $this->Y);
        $this->assertNull($c->data['PlanHandoff']);

        $c = $this->printPageAs($this->memberZ, ['plan' => (string) $this->printItem]);
        $c->index('p' . $this->Z);
        $this->assertNull($c->data['PlanHandoff']);                                      // Y's item, opened at Z

        $this->assertNull($this->printModelAs($this->memberZ)->print_plan($this->printItem, $this->K, $this->Y));   // Z cannot edit Y's plan
        $this->assertNull($this->printModelAs($this->memberY)->print_plan(0, $this->K, $this->Y));
        $this->assertSame($this->printItem, $this->printModelAs($this->memberY)->print_plan($this->printItem, $this->K, $this->Y)['ItemId']);
    }

    // -----------------------------------------------------------------------
    // Attaching a saved design
    // -----------------------------------------------------------------------

    public function testAttachDesignMakesAReferenceThatFollowsTakedowns(): void
    {
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $saved = $this->saveDesign($photo);
        $a = new ImpPlanAsset();
        $a->setActor($this->memberY);
        $r = $a->attachDesign($this->printItem, $saved['DesignId'], (int) $saved['Rev'], 'Flyer', [$photo]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $rows = (new ImpPlanAsset())->forItem($this->printItem);
        $this->assertCount(1, $rows);
        $this->assertFalse($rows[0]['Blocked']);

        $this->hidePhoto($photo);
        $this->assertTrue((new ImpPlanAsset())->forItem($this->printItem)[0]['Blocked']);
    }

    public function testAttachRefusesAStaleRevAndRecordsTheDesignsPhotosWhenTheClientSendsNone(): void
    {
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $saved = $this->saveDesign($photo);
        $rev = (int) $saved['Rev'];
        $again = $this->printModelAs($this->memberY)->design_save($this->K, $this->Y, [
            'DesignId' => $saved['DesignId'], 'Name' => 'Feast flyer', 'Doc' => $this->doc($photo, 'Feast at noon'), 'Rev' => $rev,
        ]);
        $this->assertSame(0, (int) $again['Status'], (string) ($again['Error'] ?? ''));
        $current = (int) $again['Rev'];
        $this->assertGreaterThan($rev, $current);

        $plan = $this->planModelAs($this->memberY);
        $stale = $plan->asset_attach_design($this->printItem, $saved['DesignId'], $rev, 'Flyer', [$photo], 'letter');
        $this->assertSame([1, 'Save the design first.'], [$stale['Status'], $stale['Error']]);
        $this->assertSame([], (new ImpPlanAsset())->forItem($this->printItem));

        $ok = $plan->asset_attach_design($this->printItem, $saved['DesignId'], $current, 'Flyer', [], 'letter');
        $this->assertSame(0, $ok['Status'], (string) $ok['Error']);
        $stored = $this->pdo->query(
            'SELECT imp_photo_id FROM ' . DB_PREFIX . 'imp_plan_asset_photo WHERE imp_plan_asset_id = ' . (int) $ok['AssetId']
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([$photo], array_map('intval', $stored));

        $this->hidePhoto($photo);
        $this->assertTrue((new ImpPlanAsset())->forItem($this->printItem)[0]['Blocked']);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function plannerWrapper(): object
    {
        return new class () extends ImpPlan {
            public const SUITE_PAGES = [
                'plan' => ['label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index'],
            ];
        };
    }

    private function printWrapper(): object
    {
        return new class () extends ImpPrint {
            public const SUITE_PAGES = [
                'make'    => ['label' => 'Make', 'icon' => 'fa-print', 'route' => 'ImpPrint/index'],
                'designs' => ['label' => 'Designs', 'icon' => 'fa-folder-open', 'route' => 'ImpPrint/designs'],
            ];
        };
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

    private function printModelAs(int $uid): Model_ImpPrint
    {
        $m = new Model_ImpPrint();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function planModelAs(int $uid): Model_ImpPlan
    {
        $m = new Model_ImpPlan();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function printPageAs(int $uid, array $get = []): Controller_ImpPrint
    {
        $_GET = $get;
        $c = (new ReflectionClass(Controller_ImpPrint::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $c->ImpPrint = $this->printModelAs($uid);
        $c->data = [];
        return $c;
    }

    private function doc(int $photo, string $title = 'Feast flyer'): array
    {
        return [
            'v' => 1,
            'job' => 'custom',
            'layout' => 'photo_hero',
            'product' => 'letter',
            'orient' => 'portrait',
            'photos' => [['slot' => 'hero', 'id' => $photo, 'fx' => 0.5, 'fy' => 0.4, 'zoom' => 1]],
            'text' => ['title' => $title, 'tagline' => ''],
            'fill' => ['kind' => 'none', 'eventId' => 0, 'detailId' => 0],
        ];
    }

    /** A design saved through Model_ImpPrint at (K,Y) placing $photo. → the save reply (DesignId, Rev). */
    private function saveDesign(int $photo): array
    {
        $r = $this->printModelAs($this->memberY)->design_save($this->K, $this->Y, [
            'DesignId' => 0, 'Name' => 'Feast flyer', 'Doc' => $this->doc($photo), 'Rev' => 0,
        ]);
        $this->assertSame(0, (int) $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertGreaterThan(0, (int) $r['DesignId']);
        $this->assertGreaterThan(0, (int) $r['Rev']);
        $r['DesignId'] = (int) $r['DesignId'];
        return $r;
    }

    private function hidePhoto(int $photoId): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = ?")->execute([$photoId]);
    }

    /** window.ImpConfig, decoded. */
    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m), 'window.ImpConfig is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
