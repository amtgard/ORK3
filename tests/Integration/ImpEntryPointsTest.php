<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';

/**
 * The suite's entry points on pages outside Marketing (spec §3.4, §7.10):
 * the one Marketing button on the Kingdom and Park heroes, the profile links
 * (one shell call), the event page's Promote menu, the park's recruiting
 * flyer link, the kingdom Admin Tasks switch link and the ORK Admin link.
 * Templates are checked as source contracts; the data they render comes from
 * Model_Imp calls exercised here with fake providers.
 */
final class ImpEntryPointsTest extends TestCase
{
    use ImpOrgFixture;

    private const NOT_SHIPPED = ['planner' => null, 'print' => null, 'press' => null, 'brand' => null];

    private int $K = 0;

    private int $Y = 0;

    private int $memberY = 0;

    private int $stranger = 0;

    /** @var list<int> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        ImpSuite::setProviders(self::NOT_SHIPPED);
        $this->K = $this->kingdom('impEpK');
        $this->Y = $this->park($this->K, 'impEpY');
        $this->memberY = $this->player('impEpM', $this->Y, $this->K);
        $this->stranger = $this->player('impEpS', $this->Y, $this->K);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())")
            ->execute([$this->K, $this->Y, $this->memberY]);
        $this->impEnable($this->K);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            foreach ($this->events as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $id);
            }
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function modelAs(int $uid): Model_Imp
    {
        $m = new Model_Imp();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function tpl(string $name): string
    {
        return (string) file_get_contents(DIR_TEMPLATE . 'revised-frontend/' . $name);
    }

    private function controller(string $name): string
    {
        return (string) file_get_contents(DIR_UI . 'controller/controller.' . $name . '.php');
    }

    /** Every block between the imp-entry start/end markers of a template. */
    private function entryBlocks(string $src): string
    {
        preg_match_all('~imp-entry:start \*/ \?>(.*?)<\?php /\* imp-entry:end~s', $src, $m);
        return implode("\n", $m[1]);
    }

    private function eventAt(int $k, int $p, string $status): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, 'T20 entry event', ?)")
            ->execute([$k, $p, $status]);
        return $this->events[] = (int) $this->pdo->lastInsertId();
    }

    // -----------------------------------------------------------------------
    // Hero Marketing button
    // -----------------------------------------------------------------------

    public function testHeroHasOneMarketingButtonToTheHomePage(): void
    {
        foreach (['Kingdomnew_index.tpl' => 'Imp/home/k', 'Parknew_index.tpl' => 'Imp/home/p'] as $tpl => $href) {
            $src = $this->tpl($tpl);
            $this->assertStringContainsString($href, $src, $tpl);
            $this->assertStringContainsString('waiting for you in Marketing', $src, $tpl);
            // Two spots, never both: the Marketing button, or (while it is off) an ORK admin's way to its photos.
            $this->assertSame(2, substr_count($src, 'imp-mkt-btn"'), $tpl);
            $this->assertStringContainsString('<?php elseif (($ImpOversightUrl ?? \'\') !== \'\')', $src, $tpl);
            $this->assertStringNotContainsString("'Imp/index/'", $src, $tpl);
            $this->assertStringNotContainsString("'queues' : 'index'", $src, $tpl);
            $this->assertStringNotContainsString('photo library queues', $src, $tpl);
            // Module links come only from ImpProfileLinks.
            $this->assertStringNotContainsString('ImpPress/', $src, $tpl);
            $this->assertStringNotContainsString('ImpBrand/', $src, $tpl);
            $this->assertStringContainsString("ImpPending['Total']", $src, $tpl);
        }
    }

    public function testProfilesRenderTheShellsLinksWithUir(): void
    {
        foreach (['Kingdomnew_index.tpl', 'Parknew_index.tpl'] as $tpl) {
            $blocks = $this->entryBlocks($this->tpl($tpl));
            $this->assertStringContainsString('$ImpProfileLinks', $blocks, $tpl);
            $this->assertStringContainsString("UIR . \$_impLink['Route']", $blocks, $tpl);
        }
        foreach (['Kingdom' => 'k', 'Park' => 'p'] as $c => $t) {
            $this->assertStringContainsString("\$this->Imp->profile_page('{$t}'", $this->controller($c), $c);
        }
    }

    public function testParkRecruitingFlyerLinkIsInTheParkDaysBlock(): void
    {
        $src = $this->tpl('Parknew_index.tpl');
        $schedule = strpos($src, 'pk-about-schedule');
        $flyer = strpos($src, 'Make a recruiting flyer');
        $this->assertNotFalse($schedule);
        $this->assertNotFalse($flyer);
        $this->assertGreaterThan($schedule, $flyer);
        $this->assertStringContainsString("\$ImpRecruitUrl", $src);
    }

    // -----------------------------------------------------------------------
    // Event Promote menu
    // -----------------------------------------------------------------------

    public function testEventPageHasOnePromoteControlAndNoModuleRoutes(): void
    {
        $src = $this->tpl('Eventnew_index.tpl');
        $this->assertSame(1, substr_count($src, 'id="ev-imp-promote"'));
        $this->assertStringContainsString('<button class="ev-btn ev-btn-outline" id="ev-imp-promote" aria-expanded="false"', $src);
        foreach (['ImpPrint/', 'ImpPlan/', 'Imp/studio'] as $r) {
            $this->assertStringNotContainsString($r, $src);
        }
        $blocks = $this->entryBlocks($src);
        $this->assertStringContainsString('$ImpPromoteActions', $blocks);
        $this->assertStringContainsString('Escape', $src);
        $this->assertStringContainsString('html[data-theme="dark"] .ev-imp-menu', $src);
        $this->assertStringContainsString("\$this->data['ImpPromoteActions']", $this->controller('Event'));
    }

    public function testNoTemplateUsesTitleOrNativeDialogsForTheNewControls(): void
    {
        foreach (['Kingdomnew_index.tpl', 'Parknew_index.tpl', 'Eventnew_index.tpl', 'Admin_index.tpl'] as $tpl) {
            $blocks = $this->entryBlocks($this->tpl($tpl));
            $this->assertNotSame('', trim($blocks), $tpl . ' marks its entry blocks');
            $this->assertStringNotContainsString('title=', $blocks, $tpl);
            $this->assertDoesNotMatchRegularExpression('/\b(confirm|alert|prompt)\(/', $blocks, $tpl);
        }
    }

    // -----------------------------------------------------------------------
    // Admin links
    // -----------------------------------------------------------------------

    public function testAdminLinksUseTheMarketingWording(): void
    {
        $kn = $this->tpl('Kingdomnew_index.tpl');
        $this->assertStringContainsString('Turn on Marketing tools', $kn);
        $this->assertStringNotContainsString('Turn on the photo library', $kn);
        $this->assertStringContainsString('Imp/access/k', $kn);

        $ad = $this->tpl('Admin_index.tpl');
        $this->assertStringContainsString("'Imp/home/a' : 'Imp/access/a'", $ad);
        $this->assertStringNotContainsString('Imp/index/a', $ad);
        $this->assertStringContainsString('Marketing (IMP)', $ad);
    }

    // -----------------------------------------------------------------------
    // The data behind the links
    // -----------------------------------------------------------------------

    public function testRecruitRouteIsEmptyUntilPrintStudioShips(): void
    {
        ImpSuite::setProviders(['print' => null] + self::NOT_SHIPPED);
        $this->assertSame('', $this->modelAs($this->memberY)->suite_route('print', 'p' . $this->Y, ['job' => 'recruit']));
    }

    public function testRecruitRouteCarriesTheJobOnceItShips(): void
    {
        ImpSuite::setProviders(['print' => new class () {}] + self::NOT_SHIPPED);
        $route = $this->modelAs($this->memberY)->suite_route('print', 'p' . $this->Y, ['job' => 'recruit']);
        $this->assertStringContainsString('/p' . $this->Y, $route);
        $this->assertStringEndsWith('&job=recruit', $route);
    }

    public function testProfileLinksReachASignedOutViewer(): void
    {
        ImpSuite::setProviders(['press' => new class () {
            public function suiteProfileLinks(int $k, int $p, int $uid): array
            {
                return [['Key' => 'press', 'Label' => 'Press', 'Icon' => 'fa-newspaper', 'Route' => 'ImpPress/kit/' . ($p > 0 ? 'p' . $p : 'k' . $k)]];
            }
        }] + self::NOT_SHIPPED);
        $rows = $this->modelAs(0)->suite_profile_links($this->K, $this->Y, 0);
        $this->assertSame([['Key' => 'press', 'Label' => 'Press', 'Icon' => 'fa-newspaper', 'Route' => 'ImpPress/kit/p' . $this->Y]], $rows);
        ImpSuite::setProviders(self::NOT_SHIPPED);
        $this->assertSame([], $this->modelAs(0)->suite_profile_links($this->K, 0, 0));
    }

    public function testPromoteActionsAreForMembersOfTheHostOnly(): void
    {
        ImpSuite::setProviders(['print' => new class () {}, 'planner' => null, 'press' => null, 'brand' => null]);
        $event = $this->eventAt($this->K, $this->Y, 'published');
        $rows = $this->modelAs($this->memberY)->suite_event_actions($event);
        $this->assertSame(['post', 'flyer'], array_column($rows, 'Key'));
        foreach ($rows as $row) {
            $this->assertSame(['Key', 'Label', 'Icon', 'Route'], array_keys($row));
        }
        $this->assertSame([], $this->modelAs($this->stranger)->suite_event_actions($event));
        $this->assertSame([], $this->modelAs(0)->suite_event_actions($event));
    }

    public function testProfilePageGivesEachViewerTheirOwnEntryPoints(): void
    {
        ImpSuite::setProviders(['print' => new class () {}] + self::NOT_SHIPPED);
        $officer = $this->player('impEpO', $this->Y, $this->K);
        $this->officer($officer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $park = fn (int $uid): array => $this->modelAs($uid)->profile_page('p' . $this->Y, $uid);

        $nothing = ['ImpEnabled' => false, 'ImpRole' => null, 'ImpPending' => null, 'ImpCanToggle' => false, 'ImpRecruitUrl' => '', 'ImpDonateUrl' => '', 'ImpProfileLinks' => [], 'ImpOversightUrl' => ''];
        $this->assertSame($nothing, $park(0), 'signed out');
        $this->assertEquals(['ImpEnabled' => true, 'ImpDonateUrl' => UIR . 'Imp/donate/p' . $this->Y] + $nothing, $park($this->stranger), 'on, but no role: they can give photos');
        $m = $park($this->memberY);
        $this->assertSame('member', $m['ImpRole']);
        $this->assertNull($m['ImpPending']);
        $this->assertSame('', $m['ImpDonateUrl'], 'the team has the upload page');
        $this->assertStringEndsWith('&job=recruit', $m['ImpRecruitUrl']);
        $this->assertSame(0, $park($officer)['ImpPending']['Total']);
        $this->assertSame($nothing, $this->modelAs($officer)->profile_page('p999999999', $officer), 'no such park');

        $kingdom = fn (int $uid): array => $this->modelAs($uid)->profile_page('k' . $this->K, $uid);
        $this->assertSame('', $kingdom($officer)['ImpRecruitUrl']);
        $this->assertFalse($kingdom($officer)['ImpCanToggle'], 'already on');
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->K);
        $this->assertTrue($kingdom($officer)['ImpCanToggle']);
        $this->assertFalse($kingdom($this->memberY)['ImpCanToggle']);

        // Off, with photos kept: only an ORK admin gets a way to them, and only where there are any.
        $admin = $this->player('impEpA', $this->Y, $this->K);
        $this->officer($admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->assertSame('', $kingdom($admin)['ImpOversightUrl'], 'no photos');
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_photo (owner_kingdom_id, owner_park_id, uploader_id, title, description, release_version,
            credit_required, photographer_is_uploader, photographer_credit, attested_at, width, height, file_key, status, created_at, updated_at)
            VALUES ({$this->K}, 0, {$admin}, 'Kept', '', 'amr-1.0', 0, 1, '', NOW(), 10, 10, '" . bin2hex(random_bytes(16)) . "', 'active', NOW(), NOW())");
        $this->assertSame(UIR . 'Imp/index/k' . $this->K, $kingdom($admin)['ImpOversightUrl']);
        $this->assertSame('', $kingdom($officer)['ImpOversightUrl']);
    }

    /** A fault in Marketing leaves its links out; the Park, Kingdom, Event and Admin pages still render. */
    public function testAFaultInMarketingNeverReachesThePage(): void
    {
        $realAccess = Ork3::$Lib->impaccess;
        $realSuite = Ork3::$Lib->impsuite;
        $log = ini_set('error_log', '/dev/null');
        try {
            Ork3::$Lib->impsuite = new class () {
                public function __call(string $n, array $a)
                {
                    throw new RuntimeException('forced by ImpEntryPointsTest');
                }
            };
            $r = $this->modelAs($this->memberY)->profile_page('p' . $this->Y, $this->memberY);
            $this->assertSame([], $r['ImpProfileLinks']);
            Ork3::$Lib->impaccess = Ork3::$Lib->impsuite;
            $r = $this->modelAs($this->memberY)->profile_page('k' . $this->K, $this->memberY);
            $this->assertFalse($r['ImpEnabled']);
            $m = $this->modelAs($this->memberY);
            $this->assertSame([], $m->guarded(fn () => $m->suite_event_actions(5), []));
        } finally {
            Ork3::$Lib->impaccess = $realAccess;
            Ork3::$Lib->impsuite = $realSuite;
            ini_set('error_log', (string) $log);
        }
        foreach (['Event' => 'suite_event_actions', 'Admin' => 'access_is_enabled'] as $c => $call) {
            $this->assertMatchesRegularExpression('/guarded\(fn \(\) => \$this->Imp->' . $call . '/', $this->controller($c), $c);
        }
    }
}
