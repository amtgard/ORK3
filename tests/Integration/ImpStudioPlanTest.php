<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPlan.php';
require_once DIR_UI . 'controller/controller.Imp.php';

/**
 * Image Studio's seam into the Planner (Task 68; suite spec §7.4 items 3-6,
 * §9): Controller_Imp::studio() carries the plan item's handoff when the
 * page is opened with &plan=, Imp_studio.tpl puts it in ImpConfig.plan and
 * loads imp-plan-link.js before imp-studio.js, and the export row gets the
 * two attach buttons (hidden until the script shows them) with the attach
 * button as the row's one primary (Plan Ruling P21). Without a plan nothing
 * of the Planner reaches the page, and Download stays the one primary.
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z. memberY is a member at
 * (K,Y); the post is a social item at Y with an Instagram and an X channel
 * (two sizes); zPost is an item of park Z.
 */
final class ImpStudioPlanTest extends TestCase
{
    use ImpPlanFixture;
    use ImpTplRender;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $memberY = 0;
    private int $memberZ = 0;
    private int $post = 0;
    private int $zPost = 0;

    private array $getBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $_GET = [];

        $this->K = $this->kingdom('stPlK');
        $this->Y = $this->park($this->K, 'stPlY');
        $this->Z = $this->park($this->K, 'stPlZ');
        $this->impEnable($this->K);
        $this->memberY = $this->player('stPlMY', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->memberZ = $this->player('stPlMZ', $this->Z, $this->K);
        $this->impMember($this->K, $this->Z, $this->memberZ);

        $insta = $this->planChannel($this->K, $this->Y, 'instagram', 'Instagram @stpl');
        $x = $this->planChannel($this->K, $this->Y, 'x', 'X @stpl');
        $this->post = $this->createItem($this->memberY, $this->K, $this->Y, [
            'Type' => 'social', 'Title' => 'Park day blast', 'ChannelIds' => [$insta, $x],
        ]);
        $this->zPost = $this->createItem($this->memberZ, $this->K, $this->Z, ['Type' => 'social', 'Title' => 'Zed post']);

        ImpSuite::setProviders([
            'planner' => $this->plannerWrapper(),
            'print'   => null,
            'press'   => null,
            'brand'   => null,
        ]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $this->planCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // The handoff and the link script
    // -----------------------------------------------------------------------

    public function testStudioWithAPlanParameterCarriesTheHandoffAndLoadsTheLink(): void
    {
        $c = $this->controllerAs($this->memberY, ['plan' => (string) $this->post, 'size' => 'ig_portrait']);
        $c->studio('p' . $this->Y);
        $this->assertStringEndsWith('Imp_studio.tpl', $c->template);
        $this->assertSame($this->post, $c->data['PlanHandoff']['ItemId']);
        $this->assertSame(['ig_portrait', 'landscape'], array_column($c->data['PlanHandoff']['Sizes'], 'Key'));
        $this->assertSame('plan', $c->data['ImpContext']['Kind']);

        $html = $this->impRender('Imp_studio.tpl', $c->data);
        $this->assertStringContainsString('"plan":{"ItemId":' . $this->post, $html);
        $this->assertSame(1, substr_count($html, 'imp/imp-plan-link.js'));
        $this->assertLessThan(strpos($html, 'imp/imp-studio.js'), strpos($html, 'imp/imp-plan-link.js'));
        foreach (['id="imp-plan-attach"', 'id="imp-plan-attach-all"'] as $b) {
            $this->assertMatchesRegularExpression('#' . $b . '[^>]*hidden#', $html);
        }
        $this->assertStringNotContainsString(' title="', $html);
    }

    public function testWithAPlanTheAttachButtonIsTheRowsOnlyPrimaryAndLeads(): void
    {
        $c = $this->controllerAs($this->memberY, ['plan' => (string) $this->post]);
        $c->studio('p' . $this->Y);
        $x = $this->xpath($this->impRender('Imp_studio.tpl', $c->data));

        $prim = $x->query('//*[' . self::cls('imp-exports') . ']//*[' . self::cls('imp-btn-primary') . ']');
        $this->assertSame(1, $prim->length);
        $lead = $prim->item(0);
        $this->assertInstanceOf(DOMElement::class, $lead);
        // Two sizes: "Attach all sizes this post needs" leads; "Attach to plan" sits in the More list.
        $this->assertSame('imp-plan-attach-all', $lead->getAttribute('id'));
        $this->assertStringContainsString('imp-exports-lead', $lead->getAttribute('class'));
        $this->assertStringContainsString('Attach all sizes this post needs', $lead->textContent);
        $this->assertSame(0, $x->query('//*[@id="imp-exports-more-list"]//*[@id="imp-plan-attach-all"]')->length);
        $this->assertSame(1, $x->query('//*[@id="imp-exports-more-list"]//*[@id="imp-plan-attach"]')->length);
        $this->assertStringContainsString('Attach to plan', $x->query('//*[@id="imp-plan-attach"]')->item(0)->textContent);

        $dl = $x->query('//*[@id="imp-dl"]')->item(0);
        $this->assertStringContainsString('imp-btn-secondary', $dl->getAttribute('class'));
        $this->assertSame(1, $x->query('//*[@id="imp-plan-done"]')->length);
    }

    public function testWithOneSizeAttachToPlanLeadsAndAttachAllIsNotInTheRow(): void
    {
        $one = $this->createItem($this->memberY, $this->K, $this->Y, ['Type' => 'social', 'Title' => 'Square only', 'Details' => ['size' => 'ig_square']]);
        $c = $this->controllerAs($this->memberY, ['plan' => (string) $one]);
        $c->studio('p' . $this->Y);
        $this->assertSame(['ig_square'], array_column($c->data['PlanHandoff']['Sizes'], 'Key'));
        $x = $this->xpath($this->impRender('Imp_studio.tpl', $c->data));

        $prim = $x->query('//*[' . self::cls('imp-exports') . ']//*[' . self::cls('imp-btn-primary') . ']');
        $this->assertSame(1, $prim->length);
        $this->assertSame('imp-plan-attach', $prim->item(0)->getAttribute('id'));
        $this->assertStringContainsString('imp-exports-lead', $prim->item(0)->getAttribute('class'));
        $this->assertSame(0, $x->query('//*[@id="imp-exports-more-list"]//*[@id="imp-plan-attach"]')->length);
    }

    public function testWithoutAPlanThePostCanStillBeAddedToOne(): void
    {
        $c = $this->controllerAs($this->memberY, []);
        $c->studio('p' . $this->Y);
        $this->assertNull($c->data['PlanHandoff']);
        $html = $this->impRender('Imp_studio.tpl', $c->data);
        $this->assertStringContainsString('"plan":null', $html);
        $this->assertStringNotContainsString('imp-plan-attach', $html);
        // "Add to the plan" makes the item first, with the new item's own defaults.
        $this->assertSame((int) $this->memberY, $c->data['PlanNew']['AssigneeId']);
        $this->assertStringContainsString('"planNew":{"ChannelIds":[', $html);
        $this->assertStringContainsString('imp-plan-link.js', $html);
        $this->assertStringContainsString('id="imp-plan-add"', $html);

        $x = $this->xpath($html);
        $prim = $x->query('//*[' . self::cls('imp-exports') . ']//*[' . self::cls('imp-btn-primary') . ']');
        $this->assertSame(1, $prim->length);
        $this->assertSame('imp-dl', $prim->item(0)->getAttribute('id'));
    }

    public function testAPlanItemOfAnotherScopeGivesNoHandoff(): void
    {
        $c = $this->controllerAs($this->memberY, ['plan' => (string) $this->zPost]);
        $c->studio('p' . $this->Y);
        $this->assertStringEndsWith('Imp_studio.tpl', $c->template);
        $this->assertNull($c->data['PlanHandoff']);
        $this->assertNull($c->data['ImpContext']);
    }

    public function testWithoutThePlannerNoHandoffAndNoCounts(): void
    {
        ImpSuite::setProviders(['planner' => null, 'print' => null, 'press' => null, 'brand' => null]);
        $c = $this->controllerAs($this->memberY, ['plan' => (string) $this->post]);
        $c->studio('p' . $this->Y);
        $this->assertNull($c->data['PlanHandoff']);
        $this->assertSame([], $c->data['PlannedCounts']);
        $html = $this->impRender('Imp_studio.tpl', $c->data);
        $this->assertStringContainsString('"planned":{}', $html);
        $this->assertNull($c->data['PlanNew']);
        $this->assertStringNotContainsString('id="imp-plan-add"', $html);
        $this->assertStringNotContainsString('imp-plan-link.js', $html);
    }

    public function testPlannedCountsReachTheConfigForTheScopesEvents(): void
    {
        $start = gmdate('Y-m-d', time() + 14 * 86400);
        [$eventId, $detailId] = $this->planEvent($this->K, $this->Y, 'Studio plan war', $start, gmdate('Y-m-d', time() + 15 * 86400));
        foreach (['First', 'Second'] as $t) {
            $this->planItem($this->K, $this->Y, $this->memberY, ['title' => $t, 'event_id' => $eventId, 'event_calendardetail_id' => $detailId]);
        }
        $c = $this->controllerAs($this->memberY, []);
        $c->studio('p' . $this->Y);
        $this->assertContains($eventId, array_column($c->data['UpcomingEvents'], 'id'));
        $this->assertSame(2, $c->data['PlannedCounts'][$eventId] ?? null);
        $html = $this->impRender('Imp_studio.tpl', $c->data);
        $this->assertStringContainsString('"planned":{"' . $eventId . '":2}', $html);
    }

    // -----------------------------------------------------------------------
    // The script
    // -----------------------------------------------------------------------

    public function testStudioDoesNotAttachOnExport(): void
    {
        $js = (string) file_get_contents(DIR_TEMPLATE . 'revised-frontend/script/imp/imp-studio.js');
        $this->assertDoesNotMatchRegularExpression("/on\(\s*'export'[^)]*attach/s", $js);
        $this->assertDoesNotMatchRegularExpression('/\.on\(\s*[\'"]export[\'"]/', $js);
        // The attach handlers go through the studio's own export path.
        $this->assertStringContainsString('ImpPlanLink', $js);
        $this->assertMatchesRegularExpression('/Link\.attach\(/', $js);
        $this->assertMatchesRegularExpression('/Link\.done\(/', $js);
        $this->assertStringContainsString("origin: 'studio'", $js);
        $this->assertStringContainsString('canAttach === false', $js);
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

    private function createItem(int $uid, int $k, int $p, array $in): int
    {
        $i = new ImpPlanItem();
        $i->setActor($uid);
        $r = $i->create($k, $p, $in + ['Date' => gmdate('Y-m-d', time() + 7 * 86400)]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return (int) $r['ItemId'];
    }

    private function controllerAs(int $uid, array $get): Controller_Imp
    {
        $_GET = $get;
        $c = (new ReflectionClass(Controller_Imp::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $imp = new Model_Imp();
        $imp->session = (object) ['user_id' => $uid];
        $c->Imp = $imp;
        $plan = new Model_ImpPlan();
        $plan->session = (object) ['user_id' => $uid];
        $c->ImpPlan = $plan;
        $c->data = ['ImpCsrf' => 'csrf-token-x'];
        return $c;
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return new DOMXPath($dom);
    }

    private static function cls(string $c): string
    {
        return "contains(concat(' ', normalize-space(@class), ' '), ' $c ')";
    }
}
