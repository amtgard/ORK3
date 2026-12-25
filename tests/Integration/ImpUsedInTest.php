<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPress.php';
require_once DIR_UI . 'model/model.ImpPlan.php';
require_once DIR_UI . 'controller/controller.ImpAjax.php';
require_once DIR_UI . 'controller/controller.ImpPress.php';

/** The JSON a Controller_ImpAjax action would have sent, thrown instead. */
final class ImpUsedInJson extends RuntimeException
{
    public function __construct(public array $data)
    {
        parent::__construct('json');
    }
}

/** Controller_ImpAjax whose JSON answer is thrown instead of sent (and never exits). */
final class ImpUsedInAjaxProbe extends Controller_ImpAjax
{
    protected function jsonOut(array $data): void
    {
        throw new ImpUsedInJson($data);
    }
}

/** Controller_ImpPress whose 404 is thrown instead of sent. */
final class ImpUsedInPressProbe extends Controller_ImpPress
{
    protected function notFound(): void
    {
        throw new RuntimeException('404');
    }
}

/**
 * "Used in" links across modules (Task 87; spec §5.2 last row, §7.7 second
 * bullet; planner-design §10.1 C, D): ImpAjax/photo carries plan_uses (the
 * plan items the viewer may read that use the photo; [] without the
 * Planner), the library panel draws "Used in the plan", and the Press Kit
 * editor shows "Used in: Pitch to {outlet}, {date}" from PlanUses.
 *
 * Org tree: kingdom K (IMP on) with sibling parks Y and Z. memberK uploads a
 * photo at K (so Y and Z both see it); memberY plans a Y item that uses it;
 * memberZ is an IMP member at Z only.
 */
final class ImpUsedInTest extends TestCase
{
    use ImpPressFixture;
    use ImpPlanFixture;
    use ImpTplRender;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $memberK = 0;
    private int $memberY = 0;
    private int $memberZ = 0;

    private array $getBackup = [];
    private array $postBackup = [];
    private int $prevAccessActor = 0;
    private int $prevSuiteActor = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $this->postBackup = $_POST;
        $_GET = [];
        $_POST = [];
        $this->prevAccessActor = Ork3::$Lib->impaccess->actor();
        $this->prevSuiteActor = Ork3::$Lib->impsuite->actor();

        $this->K = $this->kingdom('impUiK');
        $this->Y = $this->park($this->K, 'impUiY');
        $this->Z = $this->park($this->K, 'impUiZ');
        $this->impEnable($this->K);
        $this->memberK = $this->player('impUiMK', $this->Y, $this->K);
        $this->pressMember($this->K, 0, $this->memberK);
        $this->memberY = $this->player('impUiMY', $this->Y, $this->K);
        $this->pressMember($this->K, $this->Y, $this->memberY);
        $this->memberZ = $this->player('impUiMZ', $this->Z, $this->K);
        $this->pressMember($this->K, $this->Z, $this->memberZ);

        $this->ship(true);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $_POST = $this->postBackup;
        if (isset($this->pdo)) {
            Ork3::$Lib->impaccess->setActor($this->prevAccessActor);
            Ork3::$Lib->impsuite->setActor($this->prevSuiteActor);
            $this->planCleanup();
            $this->pressCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // ImpAjax/photo — plan_uses
    // -----------------------------------------------------------------------

    public function testPhotoPayloadListsOnlyPlanItemsTheViewerMayRead(): void
    {
        [$photo, $item] = $this->photoUsedByAYItem();

        $d = $this->photoPayload($this->memberY, 'p' . $this->Y, $photo);
        $this->assertSame(0, $d['status']);
        // Every key the panel already reads keeps its name.
        foreach (['photo', 'history', 'press', 'urls'] as $key) {
            $this->assertArrayHasKey($key, $d);
        }
        $this->assertCount(1, $d['plan_uses']);
        $row = $d['plan_uses'][0];
        $this->assertSame(['ItemId', 'Token', 'ScopeName', 'Title', 'Date', 'Status'], array_keys($row));
        $this->assertSame($item, $row['ItemId']);
        $this->assertSame('p' . $this->Y, $row['Token']);
        $this->assertSame('Spring War is coming', $row['Title']);
        $this->assertSame('2026-12-18', $row['Date']);
        $this->assertSame('draft', $row['Status']);

        // A member of sibling park Z sees the photo (it lives at K) but none of Y's plan.
        $z = $this->photoPayload($this->memberZ, 'p' . $this->Z, $photo);
        $this->assertSame(0, $z['status']);
        $this->assertSame($photo, $z['photo']['PhotoId']);
        $this->assertSame([], $z['plan_uses']);
    }

    public function testWithoutThePlannerTheKeyIsAnEmptyList(): void
    {
        [$photo] = $this->photoUsedByAYItem();
        $this->ship(false);
        $d = $this->photoPayload($this->memberY, 'p' . $this->Y, $photo);
        $this->assertSame(0, $d['status']);
        $this->assertArrayHasKey('plan_uses', $d);
        $this->assertSame([], $d['plan_uses']);
    }

    public function testTheLibraryPanelLinksEachUseThroughTheShell(): void
    {
        $js = (string) file_get_contents(DIR_UI . 'template/revised-frontend/script/imp/imp-library.js');
        $this->assertStringContainsString('d.plan_uses', $js);
        $this->assertStringContainsString('Used in the plan', $js);
        $this->assertStringContainsString("ImpShell.url('planner', { item: ", $js);
    }

    // -----------------------------------------------------------------------
    // The Press Kit editor — PlanUses
    // -----------------------------------------------------------------------

    public function testKitItemShowsWhereItWasPitched(): void
    {
        $kit = $this->liveRelease();
        $plan = $this->planItem($this->K, 0, $this->memberK, [
            'type' => 'press', 'title' => 'Pitch the Gazette', 'plan_date' => '2026-12-10',
            'details' => json_encode(['outlet' => 'The Gazette']),
        ]);
        $r = $this->planModelAs($this->memberK)->item_link_kit($plan, [['Id' => $kit, 'Label' => 'Spring release']]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));

        $c = $this->pressPageAs($this->memberK, ['item' => (string) $kit]);
        $c->edit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_edit.tpl', $c->template);
        $this->assertCount(1, $c->data['PlanUses']);
        $use = $c->data['PlanUses'][0];
        $this->assertSame($plan, $use['ItemId']);
        $this->assertSame('The Gazette', $use['Outlet']);
        $this->assertSame('2026-12-10', $use['Date']);

        $html = $this->impRender('ImpPress_edit.tpl', $c->data);
        $this->assertStringContainsString('id="imppk-used-in"', $html);
        $this->assertStringContainsString('Used in:', $html);
        $this->assertStringContainsString('Pitch to The Gazette, Dec 10, 2026', $html);
        $this->assertMatchesRegularExpression('#data-plan-item="' . $plan . '"#', $html);

        // The editor script turns each row into a link through the shell.
        $js = (string) file_get_contents(DIR_UI . 'template/revised-frontend/script/imp/imp-press-edit.js');
        $this->assertStringContainsString("ImpShell.url('planner', { item: ", $js);
        $this->assertStringContainsString('[data-plan-item]', $js);
    }

    public function testAKitItemNobodyPlannedOrNoPlannerShowsNoUsedIn(): void
    {
        $kit = $this->liveRelease();
        $c = $this->pressPageAs($this->memberK, ['item' => (string) $kit]);
        $c->edit('k' . $this->K);
        $this->assertSame([], $c->data['PlanUses']);
        $this->assertStringNotContainsString('id="imppk-used-in"', $this->impRender('ImpPress_edit.tpl', $c->data));

        $plan = $this->planItem($this->K, 0, $this->memberK, ['type' => 'press', 'title' => 'Pitch', 'plan_date' => '2026-12-10']);
        $this->assertSame(0, $this->planModelAs($this->memberK)->item_link_kit($plan, [['Id' => $kit, 'Label' => 'x']])['Status']);
        $this->ship(false);
        $c = $this->pressPageAs($this->memberK, ['item' => (string) $kit]);
        $c->edit('k' . $this->K);
        $this->assertSame([], $c->data['PlanUses']);

        // A new item has no uses either.
        $this->ship(true);
        $c = $this->pressPageAs($this->memberK, ['new' => 'release']);
        $c->edit('k' . $this->K);
        $this->assertSame([], $c->data['PlanUses']);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** A photo at K, attached to a Y plan item by memberY. → [photoId, itemId] */
    private function photoUsedByAYItem(): array
    {
        $photo = $this->pressPhoto($this->K, 0, $this->memberK, false);
        $item = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Spring War is coming', 'plan_date' => '2026-12-18']);
        $a = Ork3::$Lib->impplanasset;
        $a->setActor($this->memberY);
        $r = $a->attachFile($item, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return [$photo, $item];
    }

    private function photoPayload(int $uid, string $scope, int $photoId): array
    {
        $_POST = ['scope' => $scope, 'photo_id' => (string) $photoId];
        $c = (new ReflectionClass(ImpUsedInAjaxProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->modelAs(new Model_Imp(), $uid);
        $c->ImpPress = $this->modelAs(new Model_ImpPress(), $uid);
        $c->ImpPlan = $this->modelAs(new Model_ImpPlan(), $uid);
        try {
            $c->photo();
        } catch (ImpUsedInJson $e) {
            return $e->data;
        }
        $this->fail('ImpAjax/photo sent no JSON');
    }

    private function ship(bool $planner): void
    {
        $press = new class () extends ImpPress {
            public const SUITE_PAGES = [
                'kit'  => ['label' => 'Kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index'],
                'edit' => ['label' => 'Edit', 'icon' => 'fa-pen', 'route' => 'ImpPress/edit', 'nav' => false],
            ];
        };
        $plan = $planner ? new class () extends ImpPlan {
            public const SUITE_PAGES = [
                'plan' => ['label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index'],
            ];
        } : null;
        ImpSuite::setProviders(['planner' => $plan, 'press' => $press, 'print' => null, 'brand' => null]);
    }

    /** A live public press release at K. */
    private function liveRelease(): int
    {
        return $this->pressItem($this->K, 0, [
            'type' => 'release', 'title' => 'Spring war', 'summary' => 'Spring war is coming', 'audience' => 'public',
            'status' => 'live', 'body' => json_encode(['headline' => 'Spring war', 'body' => 'We fought in the park.']),
            'published_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function modelAs(Model $m, int $uid): Model
    {
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function planModelAs(int $uid): Model_ImpPlan
    {
        $m = new Model_ImpPlan();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function pressPageAs(int $uid, array $get = []): ImpUsedInPressProbe
    {
        $_GET = $get;
        $c = (new ReflectionClass(ImpUsedInPressProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->modelAs(new Model_Imp(), $uid);
        $c->ImpPress = $this->modelAs(new Model_ImpPress(), $uid);
        $c->ImpPlan = $this->planModelAs($uid);
        $c->data = [];
        return $c;
    }
}
