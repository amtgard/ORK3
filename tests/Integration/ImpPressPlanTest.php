<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPress.php';
require_once DIR_UI . 'model/model.ImpPlan.php';
require_once DIR_UI . 'controller/controller.ImpPress.php';
require_once DIR_UI . 'controller/controller.ImpPlan.php';

/** Controller_ImpPress whose 404 is thrown instead of sent. */
final class ImpPressPlanPageProbe extends Controller_ImpPress
{
    protected function notFound(): void
    {
        throw new RuntimeException('404');
    }
}

/**
 * The Press Kit editor's Attach to plan seam (Task 70; spec §5.6 "Changes",
 * §7.4 Press deep link, §7.7): the editor opened for a press plan item
 * carries the Planner's handoff and loads ImpPlanLink, the deep link the
 * Planner's item page builds reaches edit() intact, and a kit entry linked
 * to a plan item reads back with Available and PublicUrl.
 *
 * Org tree: kingdom K (IMP on) with park Y. kOfficer manages K, memberK is an
 * IMP member at K. The Planner and the Press Kit are made "shipped" through
 * the provider seam.
 */
final class ImpPressPlanTest extends TestCase
{
    use ImpPressFixture;
    use ImpPlanFixture;
    use ImpTplRender;

    private int $K = 0;
    private int $Y = 0;
    private int $kOfficer = 0;
    private int $memberK = 0;
    private int $pressPlanItem = 0;

    private array $getBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $_GET = [];

        $this->K = $this->kingdom('prsPlK');
        $this->Y = $this->park($this->K, 'prsPlY');
        $this->impEnable($this->K);
        $this->kOfficer = $this->player('prsPlKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('prsPlMK', $this->Y, $this->K);
        $this->pressMember($this->K, 0, $this->memberK);

        $this->pressPlanItem = $this->planItem($this->K, 0, $this->memberK, [
            'type' => 'press', 'title' => 'Pitch the Gazette', 'plan_date' => '2026-12-10',
            'details' => json_encode(['outlet' => 'The Gazette']),
        ]);

        $this->ship(true);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->pressCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // The editor opened for a plan item
    // -----------------------------------------------------------------------

    public function testEditorOpenedForAPressPlanItemCarriesTheHandoff(): void
    {
        $c = $this->pressPageAs($this->memberK, ['new' => 'release', 'date' => '2026-12-10', 'plan' => (string) $this->pressPlanItem]);
        $c->edit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_edit.tpl', $c->template);
        $this->assertSame('press', $c->data['PlanHandoff']['Kind']);
        $this->assertSame($this->pressPlanItem, $c->data['PlanHandoff']['ItemId']);
        $this->assertSame('Adding the press letter for', $c->data['ImpContext']['Verb']);

        $html = $this->impRender('ImpPress_edit.tpl', $c->data);
        $config = $this->config($html);
        $this->assertSame($this->pressPlanItem, $config['plan']['ItemId']);
        $this->assertSame('Pitch the Gazette', $config['plan']['Title']);
        $this->assertNotFalse(strpos($html, 'imp-plan-link.js'));
        $this->assertLessThan(strpos($html, 'imp-press-edit.js'), strpos($html, 'imp-plan-link.js'));
        $this->assertMatchesRegularExpression('#id="imppk-plan-attach"[^>]*hidden#', $html);
        $this->assertMatchesRegularExpression('#id="imppk-plan-done"[^>]*hidden#', $html);
        // A new release starts with the plan item's title and the asked date.
        $this->assertMatchesRegularExpression('#data-field="headline"[^>]*>Pitch the Gazette</textarea>#', $html);
        $this->assertMatchesRegularExpression('#data-field="date"[^>]*value="2026-12-10"#', $html);
        // Every reload (Publish, Save, version changes) keeps the plan: editBase carries &plan=.
        $this->assertSame(UIR . 'ImpPress/edit/k' . $this->K . '&plan=' . $this->pressPlanItem, $config['editBase']);
        $this->assertMatchesRegularExpression('#class="imppk-plan-bar imp-form-actions"#', $html);
    }

    public function testAfterPublishTheReloadedEditorKeepsThePlan(): void
    {
        // Publish reloads as editBase + &item={id}; the saved item opened that way is still in the plan.
        $kit = $this->liveRelease();
        $c = $this->pressPageAs($this->memberK, ['item' => (string) $kit, 'plan' => (string) $this->pressPlanItem]);
        $c->edit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_edit.tpl', $c->template);
        $this->assertSame($this->pressPlanItem, $c->data['PlanHandoff']['ItemId']);

        $html = $this->impRender('ImpPress_edit.tpl', $c->data);
        $config = $this->config($html);
        $this->assertSame($this->pressPlanItem, $config['plan']['ItemId']);
        $this->assertSame(UIR . 'ImpPress/edit/k' . $this->K . '&plan=' . $this->pressPlanItem, $config['editBase']);
        $this->assertStringContainsString('imp-plan-link.js', $html);
        $this->assertStringContainsString('id="imppk-plan-attach"', $html);
        // A saved item keeps its own words: no plan title over them.
        $this->assertMatchesRegularExpression('#data-field="headline"[^>]*>Spring war</textarea>#', $html);
    }

    public function testThePlanTitleStartsAStatementButNeverAFactSheet(): void
    {
        $c = $this->pressPageAs($this->memberK, ['new' => 'statement', 'plan' => (string) $this->pressPlanItem]);
        $c->edit('k' . $this->K);
        $html = $this->impRender('ImpPress_edit.tpl', $c->data);
        $this->assertMatchesRegularExpression('#data-field="title"[^>]*value="Pitch the Gazette"#', $html);

        $c = $this->pressPageAs($this->kOfficer, ['new' => 'factsheet', 'plan' => (string) $this->pressPlanItem]);
        $c->edit('k' . $this->K);
        $this->assertTrue($c->data['IsNew']);
        $this->assertSame($this->pressPlanItem, $c->data['PlanHandoff']['ItemId']);
        $html = $this->impRender('ImpPress_edit.tpl', $c->data);
        $this->assertDoesNotMatchRegularExpression('#data-field="[^"]*"[^>]*(value="Pitch the Gazette"|>Pitch the Gazette</textarea>)#', $html);
        $this->assertMatchesRegularExpression('#id="imppk-edit-title"[^>]*>New fact sheet<#', $html);
    }

    public function testWithoutAPlanNothingOfThePlannerIsLoaded(): void
    {
        $c = $this->pressPageAs($this->memberK, ['new' => 'release', 'date' => '2026-12-10']);
        $c->edit('k' . $this->K);
        $this->assertNull($c->data['PlanHandoff']);
        $html = $this->impRender('ImpPress_edit.tpl', $c->data);
        $this->assertNull($this->config($html)['plan']);
        $this->assertStringNotContainsString('imp-plan-link.js', $html);
        $this->assertStringNotContainsString('imppk-plan-attach', $html);
        $this->assertMatchesRegularExpression('#data-field="headline"[^>]*></textarea>#', $html);
        $this->assertSame(UIR . 'ImpPress/edit/k' . $this->K, $this->config($html)['editBase']);
        $this->assertStringNotContainsString('&plan=', $this->config($html)['editBase']);
    }

    public function testNoPlannerNoHandoff(): void
    {
        $this->ship(false);
        $c = $this->pressPageAs($this->memberK, ['new' => 'release', 'plan' => (string) $this->pressPlanItem]);
        $c->edit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_edit.tpl', $c->template);
        $this->assertNull($c->data['PlanHandoff']);
        $html = $this->impRender('ImpPress_edit.tpl', $c->data);
        $this->assertStringNotContainsString('imp-plan-link.js', $html);
        // No handoff, no plan on the reloads either.
        $this->assertStringNotContainsString('&plan=', $this->config($html)['editBase']);
    }

    public function testAPlanItemTheViewerCannotEditGivesNoHandoff(): void
    {
        $other = $this->planItem($this->K, $this->Y, $this->memberK, ['type' => 'press', 'title' => 'Park pitch']);
        $c = $this->pressPageAs($this->memberK, ['new' => 'release', 'plan' => (string) $other]);
        $c->edit('k' . $this->K);                                             // the item is Y's, opened at K
        $this->assertNull($c->data['PlanHandoff']);
    }

    // -----------------------------------------------------------------------
    // The Planner's deep link
    // -----------------------------------------------------------------------

    public function testThePlannersPressUrlIsTheEditRouteAndReachesEditIntact(): void
    {
        $route = (new Model_Imp())->suite_route('press', 'k' . $this->K, ['new' => 'release', 'date' => '2026-12-10', 'plan' => $this->pressPlanItem], 'edit');
        $this->assertNotSame('', $route);

        $_GET = ['id' => (string) $this->pressPlanItem];
        $plan = (new ReflectionClass(Controller_ImpPlan::class))->newInstanceWithoutConstructor();
        $plan->session = (object) ['user_id' => $this->memberK];
        $plan->Imp = $this->impModelAs($this->memberK);
        $plan->ImpPlan = $this->planModelAs($this->memberK);
        $plan->data = [];
        $plan->item('k' . $this->K);
        $this->assertSame(UIR . $route, $plan->data['PressUrl']);

        // Dispatch it as index.php does: Route=Controller/action/arg, the rest is the query string.
        [$path, $query] = explode('&', $route, 2);
        parse_str($query, $get);
        [$controller, $action, $arg] = explode('/', $path, 3);
        $this->assertSame(['ImpPress', 'edit'], [$controller, $action]);
        $c = $this->pressPageAs($this->memberK, $get);
        $c->$action($arg);
        $this->assertStringEndsWith('ImpPress_edit.tpl', $c->template);
        $this->assertSame('release', $c->data['Type']);
        $this->assertSame('2026-12-10', $c->data['Date']);
        $this->assertSame($this->pressPlanItem, $c->data['Plan']);
        $this->assertSame($this->pressPlanItem, $c->data['PlanHandoff']['ItemId']);
    }

    // -----------------------------------------------------------------------
    // Kit links on the plan item
    // -----------------------------------------------------------------------

    public function testAttachKitLinksTheItemAndThePlanShowsCopyDownloadLink(): void
    {
        $kit = $this->liveRelease();
        $m = $this->planModelAs($this->memberK);
        $r = $m->item_add_kit($this->pressPlanItem, $kit, 'Spring release');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);

        $row = $m->item_get($this->pressPlanItem)['Item']['Kit'][0];
        $this->assertSame($kit, $row['Id']);
        $this->assertSame('Spring release', $row['Label']);
        $this->assertTrue($row['Available']);
        $this->assertStringContainsString('ImpPress/read/' . $kit, $row['PublicUrl']);

        $this->assertSame(0, $m->item_add_kit($this->pressPlanItem, $kit, 'Spring release')['Status']);
        $this->assertCount(1, $m->item_get($this->pressPlanItem)['Item']['Kit']);
    }

    public function testADeletedKitItemReadsAsUnavailableOnThePlanItem(): void
    {
        $kit = $this->liveRelease();
        $m = $this->planModelAs($this->memberK);
        $this->assertSame(0, $m->item_add_kit($this->pressPlanItem, $kit, 'Spring release')['Status']);

        $press = new ImpPress();
        $press->setActor($this->kOfficer);
        $this->assertSame(0, (int) $press->delete($kit)['Status']);

        $row = $m->item_get($this->pressPlanItem)['Item']['Kit'][0];
        $this->assertSame($kit, $row['Id']);
        $this->assertFalse($row['Available']);
        $this->assertSame('', $row['PublicUrl']);
    }

    // -----------------------------------------------------------------------
    // The editor script
    // -----------------------------------------------------------------------

    public function testTheEditorAttachesOnlyFromAnExplicitTap(): void
    {
        $js = (string) file_get_contents(DIR_UI . 'template/revised-frontend/script/imp/imp-press-edit.js');
        $this->assertStringContainsString('attachKit(', $js);
        $this->assertStringContainsString("case 'plan-attach'", $js);
        $this->assertDoesNotMatchRegularExpression("/addEventListener\(\s*'imp:press-item-saved'/", $js);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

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

    private function pressModelAs(int $uid): Model_ImpPress
    {
        $m = new Model_ImpPress();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function pressPageAs(int $uid, array $get = []): ImpPressPlanPageProbe
    {
        $_GET = $get;
        $c = (new ReflectionClass(ImpPressPlanPageProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $c->ImpPress = $this->pressModelAs($uid);
        $c->ImpPlan = $this->planModelAs($uid);
        $c->data = [];
        return $c;
    }

    /** window.ImpConfig, decoded. */
    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m), 'window.ImpConfig is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
