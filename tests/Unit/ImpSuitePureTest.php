<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpSuite registry, nav, scope-switch and formatting rules. Pure: no DB.
 * Provider modules are pinned through ImpSuite::setProviders() so these stay
 * true after the real module classes ship.
 */
final class ImpSuitePureTest extends TestCase
{
    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
    }

    private function noProviders(): void
    {
        ImpSuite::setProviders(['planner' => null, 'print' => null, 'press' => null, 'brand' => null]);
    }

    private static function planner(): object
    {
        return new class () {
            public const SUITE_PAGES = [
                'plan'     => ['label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index'],
                'channels' => ['label' => 'Channels', 'icon' => 'fa-share-nodes', 'route' => 'ImpPlan/channels', 'manager' => true],
            ];
        };
    }

    // ---------------------------------------------------------------- registry

    public function testEveryModuleRowHasTheRequiredKeys(): void
    {
        $this->assertSame(['home', 'planner', 'library', 'image', 'print', 'press', 'brand', 'team'], array_keys(ImpSuite::MODULES));
        foreach (ImpSuite::MODULES as $key => $row) {
            foreach (['label', 'title', 'icon', 'provider', 'help', 'photos', 'manager', 'pages'] as $field) {
                $this->assertArrayHasKey($field, $row, "$key.$field");
            }
            $this->assertArrayHasKey($row['help'], ImpSuite::HELP_FILES, $key);
            foreach ($row['pages'] as $pk => $page) {
                foreach (['label', 'icon', 'route'] as $field) {
                    $this->assertArrayHasKey($field, $page, "$key.$pk.$field");
                }
            }
        }
        $this->assertSame('ImpPlan', ImpSuite::MODULES['planner']['provider']);
        $this->assertSame(['no_consent', 'photographer', 'minor', 'inappropriate', 'other'], array_keys(ImpSuite::REASON_LABELS));
        $this->assertSame('Someone in it is under 18', ImpSuite::REASON_LABELS['minor']);
        $this->assertSame(['reports_seen'], ImpSuite::USER_MARKS);
        $this->assertSame(['checklist_dismissed', 'team_reviewed'], ImpSuite::SCOPE_MARKS);
        $this->assertSame([7, 30, 30, 180, 10, 6], [ImpSuite::WEEK_DAYS, ImpSuite::GAP_DAYS, ImpSuite::REPORT_NEWS_DAYS,
            ImpSuite::TEAM_REVIEW_DAYS, ImpSuite::CHECKLIST_PHOTOS, ImpSuite::SWITCHER_COUNT_CAP]);
    }

    public function testBuiltInModulesAreShippedAndProvidersFollowTheSeam(): void
    {
        $this->noProviders();
        foreach (['home', 'library', 'image', 'team'] as $key) {
            $this->assertTrue(ImpSuite::shipped($key), $key);
        }
        foreach (['planner', 'print', 'press', 'brand', 'nope'] as $key) {
            $this->assertFalse(ImpSuite::shipped($key), $key);
        }
        $this->assertSame(['home', 'library', 'image', 'team'], ImpSuite::shippedKeys());
        $this->assertNull(ImpSuite::module('planner'));
        $this->assertNull(ImpSuite::module('nope'));
    }

    public function testAProviderWithoutTheClassIsNotShippedByRealLookup(): void
    {
        ImpSuite::setProviders(null);
        foreach (['planner' => 'ImpPlan', 'print' => 'ImpPrint', 'press' => 'ImpPress', 'brand' => 'ImpBrand'] as $key => $class) {
            $declared = class_exists($class, false) && defined($class . '::SUITE_MODULE') && constant($class . '::SUITE_MODULE') === $key;
            $this->assertSame($declared, ImpSuite::shipped($key), $key);
        }
    }

    public function testModuleMergesSuitePagesAndFallsBackToAMainPage(): void
    {
        ImpSuite::setProviders(['planner' => self::planner(), 'print' => new class () {}]);
        $m = ImpSuite::module('planner');
        $this->assertSame('planner', $m['key']);
        $this->assertSame(['plan', 'channels'], array_keys($m['pages']));
        $this->assertTrue($m['pages']['channels']['manager']);
        $this->assertFalse($m['pages']['plan']['manager']);
        $this->assertTrue($m['pages']['plan']['scoped']);
        $this->assertSame([], $m['pages']['plan']['query']);
        $p = ImpSuite::module('print');
        $this->assertSame(['main'], array_keys($p['pages']));
        $this->assertSame('Imp/print', $p['pages']['main']['route']);
        $this->assertSame('Flyers', $p['pages']['main']['label']);
        $this->assertSame('Imp/print/k7', ImpSuite::route('print', 'k7'));
    }

    public function testRouteJoinsWithAmpersandAndSkipsEmpties(): void
    {
        $this->assertSame('Imp/studio/p12&plan=5', ImpSuite::route('image', 'p12', ['plan' => 5, 'photo' => 0, 'event' => '']));
        $this->assertSame('Imp/index/p12&reports=1', ImpSuite::route('library', 'p12', [], 'reports'));
        $this->assertSame('Imp/tags', ImpSuite::route('team', 'a', [], 'tags'));
        $this->assertSame('Imp/index/k7', ImpSuite::route('library', 'k7'));
        $this->assertSame('Imp/studio/a&size=ig_square&q=a%20b%26c', ImpSuite::route('image', 'a', ['size' => 'ig_square', 'q' => 'a b&c', 'x' => null]));
        $this->assertSame('', ImpSuite::route('library', 'k7', [], 'nope'));
        $this->assertSame('', ImpSuite::route('nope', 'k7'));
    }

    public function testProviderModuleIsShippedOnlyThroughItsConstantOrTheSeam(): void
    {
        ImpSuite::setProviders(['planner' => null]);
        $this->assertFalse(ImpSuite::shipped('planner'));
        $this->assertSame('', ImpSuite::route('planner', 'k7'));
        ImpSuite::setProviders(['planner' => self::planner()]);
        $this->assertTrue(ImpSuite::shipped('planner'));
        $this->assertSame('ImpPlan/index/k7&new=1', ImpSuite::route('planner', 'k7', ['new' => 1]));
        $this->assertSame('ImpPlan/channels/k7', ImpSuite::route('planner', 'k7', [], 'channels'));
    }

    public function testAHiddenPageIsRoutableButNeverInTheNav(): void
    {
        ImpSuite::setProviders(['press' => new class () {
            public const SUITE_PAGES = [
                'kit'  => ['label' => 'Kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index'],
                'edit' => ['label' => 'Edit', 'icon' => 'fa-pen', 'route' => 'ImpPress/edit', 'nav' => false]];
        }]);
        $this->assertSame('ImpPress/edit/k7&new=release&plan=5', ImpSuite::route('press', 'k7', ['new' => 'release', 'plan' => 5], 'edit'));
        $nav = ImpSuite::buildNav(['token' => 'k7', 'enabled' => true], 'manager', false, ImpSuite::shippedKeys(), [], 'press', 'kit');
        $this->assertSame(['kit'], array_column($nav['Subnav'], 'key'));
        $this->assertSame('ImpPress/index/p9', ImpSuite::switchRoute('press', 'edit', ['token' => 'p9', 'role' => 'member', 'enabled' => true]));
    }

    // ---------------------------------------------------------------- nav

    public function testMemberNavHasNoTeamAndNoManagerPage(): void
    {
        $nav = ImpSuite::buildNav(['token' => 'p12', 'enabled' => true], 'member', false, ImpSuite::shippedKeys(), [], 'library', 'browse');
        $this->assertNotContains('team', array_column($nav['Nav'], 'key'));
        $this->assertSame(['browse', 'upload'], array_column($nav['Subnav'], 'key'));
        $this->assertCount(1, array_filter($nav['Nav'], fn ($r) => $r['current']));
        $this->assertCount(1, array_filter($nav['Subnav'], fn ($r) => $r['current']));
    }

    public function testMemberSeesNoManagerPageOfAProvider(): void
    {
        ImpSuite::setProviders(['planner' => self::planner()]);
        $nav = ImpSuite::buildNav(['token' => 'p12', 'enabled' => true], 'member', false, ImpSuite::shippedKeys(), ['planner' => 2], 'planner', 'plan');
        $this->assertSame(['plan'], array_column($nav['Subnav'], 'key'), 'manager page hidden from a member');
        $planner = array_values(array_filter($nav['Nav'], fn ($r) => $r['key'] === 'planner'))[0];
        $this->assertSame('ImpPlan/index/p12', $planner['route']);
        $this->assertSame(2, $planner['count']);
        $this->assertTrue($planner['current']);
    }

    public function testManagerSeesTeamWithCountsAndAdminSeesTags(): void
    {
        $this->noProviders();
        $nav = ImpSuite::buildNav(['token' => 'k7', 'enabled' => true], 'manager', false, ImpSuite::shippedKeys(), ['team' => 3], 'team', 'approvals');
        $this->assertSame(['home', 'library', 'image', 'team'], array_column($nav['Nav'], 'key'));
        $team = $nav['Nav'][3];
        $this->assertSame(3, $team['count']);
        $this->assertSame('Imp/queues/k7', $team['route']);
        $this->assertSame(['approvals', 'team'], array_column($nav['Subnav'], 'key'));
        $this->assertSame([3, 0], array_column($nav['Subnav'], 'count'));
        $this->assertSame(['Imp/queues/k7', 'Imp/access/k7'], array_column($nav['Subnav'], 'route'));
        foreach (['Nav', 'Subnav'] as $level) {
            $this->assertCount(1, array_filter($nav[$level], fn ($r) => $r['current']), $level);
        }
        foreach ($nav['Nav'] as $row) {
            $this->assertSame(['key', 'label', 'icon', 'route', 'current', 'count'], array_keys($row));
        }

        $admin = ImpSuite::buildNav(['token' => 'k7', 'enabled' => true], 'manager', true, ImpSuite::shippedKeys(), [], 'team', 'tags');
        $this->assertSame(['approvals', 'team', 'tags'], array_column($admin['Subnav'], 'key'));
        $this->assertSame('Imp/tags', $admin['Subnav'][2]['route']);
        $this->assertTrue($admin['Subnav'][2]['current']);
    }

    public function testDisabledScopeYieldsOnlyTeamAndForOrkAdminsThePhotosAndApprovals(): void
    {
        $nav = ImpSuite::buildNav(['token' => 'k3', 'enabled' => false], 'manager', false, ImpSuite::shippedKeys(), ['team' => 4], 'team', 'team');
        $this->assertSame(['team'], array_column($nav['Nav'], 'key'));
        $this->assertSame('Imp/access/k3', $nav['Nav'][0]['route']);
        $this->assertSame(['team'], array_column($nav['Subnav'], 'key'));

        $admin = ImpSuite::buildNav(['token' => 'k3', 'enabled' => false], 'manager', true, ImpSuite::shippedKeys(), [], 'team', 'team');
        $this->assertSame(['library', 'team'], array_column($admin['Nav'], 'key'));
        $this->assertSame(['approvals', 'team', 'tags'], array_column($admin['Subnav'], 'key'));

        $member = ImpSuite::buildNav(['token' => 'k3', 'enabled' => false], 'member', false, ImpSuite::shippedKeys(), [], 'library', 'browse');
        $this->assertSame([], $member['Nav']);
    }

    public function testAnUnshippedModuleIsAbsentFromTheNav(): void
    {
        $this->noProviders();
        $nav = ImpSuite::buildNav(['token' => 'p12', 'enabled' => true], 'manager', false, ['home', 'library', 'image', 'team', 'planner'], [], 'home', 'home');
        $this->assertNotContains('planner', array_column($nav['Nav'], 'key'));
        $this->assertSame([], $nav['Subnav'], 'home has one page');
    }

    // ---------------------------------------------------------------- switching

    public function testSwitchRouteDropsRequestParametersAndRefusals(): void
    {
        $this->assertSame('Imp/home/p9', ImpSuite::switchRoute('team', 'approvals', ['token' => 'p9', 'role' => 'member', 'enabled' => true]));
        $this->assertSame('Imp/access/k3', ImpSuite::switchRoute('image', 'studio', ['token' => 'k3', 'role' => 'manager', 'enabled' => false]));
        $this->assertSame('Imp/studio/p9', ImpSuite::switchRoute('image', 'studio', ['token' => 'p9', 'role' => 'member', 'enabled' => true]));
    }

    public function testSwitchRouteKeepsPageQueryAndHandlesSpecialPages(): void
    {
        $member = ['token' => 'p9', 'role' => 'member', 'enabled' => true];
        $manager = ['token' => 'k7', 'role' => 'manager', 'enabled' => true];
        $this->assertSame('Imp/index/p9', ImpSuite::switchRoute('library', 'reports', $member));
        $this->assertSame('Imp/home/k7', ImpSuite::switchRoute('team', 'tags', $manager));
        $this->assertSame('Imp/access/k7', ImpSuite::switchRoute('team', 'team', $manager));
        $this->assertSame('Imp/index/p9', ImpSuite::switchRoute('library', '', $member));
        $this->assertSame('Imp/index/p9', ImpSuite::switchRoute('library', 'photo-item', $member));
        $this->assertSame('Imp/home/p9', ImpSuite::switchRoute('nope', 'x', $member));

        ImpSuite::setProviders(['planner' => self::planner()]);
        $this->assertSame('Imp/home/p9', ImpSuite::switchRoute('planner', 'channels', $member));
        $this->assertSame('ImpPlan/channels/k7', ImpSuite::switchRoute('planner', 'channels', $manager));
    }

    public function testLandingRoute(): void
    {
        $this->assertSame('Imp/home/p12', ImpSuite::landingRoute([
            ['token' => 'k3', 'role' => 'manager', 'enabled' => false],
            ['token' => 'p12', 'role' => 'member', 'enabled' => true],
        ]));
        $this->assertSame('Imp/access/k3', ImpSuite::landingRoute([['token' => 'k3', 'role' => 'manager', 'enabled' => false]]));
        $this->assertNull(ImpSuite::landingRoute([]));
    }

    // ---------------------------------------------------------------- formatting

    public function testWaitedAndDayLabel(): void
    {
        $this->assertSame('just now', ImpSuite::waited('2026-12-07 10:00:00', '2026-12-07 10:59:00'));
        $this->assertSame('1 hour', ImpSuite::waited('2026-12-07 10:00:00', '2026-12-07 11:00:00'));
        $this->assertSame('23 hours', ImpSuite::waited('2026-12-06 11:00:01', '2026-12-07 11:00:00'));
        $this->assertSame('1 day', ImpSuite::waited('2026-12-06 11:00:00', '2026-12-07 11:00:00'));
        $this->assertSame('4 days', ImpSuite::waited('2026-12-03 18:00:00', '2026-12-07 19:00:00'));
        $this->assertSame('Thu 10 Dec', ImpSuite::dayLabel('2026-12-10'));
        $this->assertSame('', ImpSuite::dayLabel('nope'));
        $this->assertSame('', ImpSuite::dayLabel('2026-02-30'));
    }

    public function testHelpDocAndHelpKeyFallBackToImp(): void
    {
        $imp = ImpSuite::helpDoc('imp');
        $this->assertSame(['key' => 'imp', 'file' => 'imp-guide.md', 'title' => 'How Marketing works', 'release' => true], $imp);
        $this->assertNull(ImpSuite::helpDoc('nope'));
        $this->assertSame('imp', ImpSuite::helpKeyFor('library'));
        $this->assertSame('imp', ImpSuite::helpKeyFor('nope'));
        $brandFile = DIR_BASENAME . 'docs/' . ImpSuite::HELP_FILES['brand'];
        if (is_readable($brandFile)) {
            $this->assertSame('brand', ImpSuite::helpKeyFor('brand'));
            $this->assertSame(['key' => 'brand', 'file' => 'imp-brand-guide.md', 'title' => 'Help with Brand', 'release' => false], ImpSuite::helpDoc('brand'));
        } else {
            $this->assertNull(ImpSuite::helpDoc('brand'));
            $this->assertSame('imp', ImpSuite::helpKeyFor('brand'));
        }
    }

    public function testPublicUrlUsesTheConfiguredBase(): void
    {
        $this->assertSame(ImpSuite::publicBase() . 'index.php?Route=ImpPress/kit/k7', ImpSuite::publicUrl('ImpPress/kit/k7'));
        $this->assertStringEndsWith('/', ImpSuite::publicBase());
        $this->assertSame(defined('IMP_PUBLIC_URL') && (string) IMP_PUBLIC_URL !== '', ImpSuite::publicBaseIsFixed());
    }

    public function testPublicBaseRewritesHttpOnlyForAProductionHost(): void
    {
        $this->assertSame('https://ork.amtgard.com/orkui/', ImpSuite::publicBaseFrom('', 'http://ork.amtgard.com/orkui/'));
        $this->assertSame('http://localhost:19080/orkui/', ImpSuite::publicBaseFrom('', 'http://localhost:19080/orkui/'));
        $this->assertSame('https://example.org/x/', ImpSuite::publicBaseFrom('https://example.org/x', 'http://ork.amtgard.com/orkui/'));
        $this->assertSame('https://ORK.amtgard.com/', ImpSuite::publicBaseFrom('', 'http://ORK.amtgard.com'));
    }

    // ---------------------------------------------------------------- neutral trait bodies

    public function testHubAndHooksAnswerNeutrallyWithNobodyActing(): void
    {
        $s = new ImpSuite();
        $this->assertSame(3, $s->hub(1, 0)['Status'], 'the hub refuses a signed-out viewer');
        $this->assertNull($s->context(1, 0, 'image', ['plan' => 5]));
        $this->assertSame(3, $s->markPosted(1, 0, 5)['Status']);
        $this->assertSame(0, $s->parkRows(9, 3));
        $this->assertTrue($s->parkTransferred(9, 3));
        $this->assertSame([], $s->profileLinks(1, 0, 2));
        $this->assertSame([], $s->eventActions(4));
        $s->photoStatusChanged(1, 'removed');
        $s->setActor(42);
        $this->assertSame(42, $s->actor());
    }
}
