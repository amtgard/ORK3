<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Planner calendar page (ImpPlan_index.tpl, Task 64): the shell header
 * with no no-minors line, the toolbar (view switch, roll-up toggle only where
 * the scope has children, Add an item), the calendar root, the anchor side
 * sheet #imp-plan-anchor, the in-page confirm bar #imp-plan-confirm, the
 * script-safe window.ImpConfig with its `planner` block, and the script order
 * (imp-plan-core.js before imp-plan-calendar.js). Rendered from fixture data
 * shaped as Controller_ImpPlan::index sets it; no database.
 */
final class ImpPlanIndexTplTest extends TestCase
{
    use ImpTplRender;

    private const SCRIPT_BREAK = "</script><b>X \xC3\x28 Insta";

    // -----------------------------------------------------------------------
    // Fixture data
    // -----------------------------------------------------------------------

    /** The data Controller_ImpPlan::index hands the template for $role; park p7 (kingdom 3) unless $scope says otherwise. */
    private function planIndexData(string $role, array $scope = ['kingdom_id' => 3, 'park_id' => 7, 'token' => 'p7']): array
    {
        $token = (string) $scope['token'];
        $canRollup = (int) $scope['park_id'] === 0;
        $urls = ['home' => 'Imp/home/' . $token, 'planner' => 'ImpPlan/index/' . $token, 'library' => 'Imp/index/' . $token];
        $nav = [];
        foreach ($urls as $key => $route) {
            $nav[] = ['key' => $key, 'label' => ucfirst($key), 'icon' => 'fa-house', 'route' => $route, 'current' => $key === 'planner', 'count' => 0];
        }
        $subnav = [
            ['key' => 'plan', 'label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index/' . $token, 'current' => true, 'count' => 0],
            ['key' => 'campaigns', 'label' => 'Campaigns', 'icon' => 'fa-bullhorn', 'route' => 'ImpPlan/campaigns/' . $token, 'current' => false, 'count' => 0],
        ];
        $chip = [
            'ItemId' => 41, 'Token' => $token, 'ScopeName' => 'Ambient Forest', 'Type' => 'social', 'Title' => 'Park day post',
            'Status' => 'draft', 'Date' => '2026-12-10', 'HasTime' => true, 'Time' => '19:00', 'Tz' => 'America/Chicago',
            'DueUtc' => '2026-12-11 01:00:00', 'OverdueUtc' => '2026-12-11 01:00:00', 'PastDue' => false,
            'AssigneeId' => 0, 'AssigneePersona' => '', 'Mine' => false, 'CampaignId' => 0, 'EventDetailId' => 0,
            'Platforms' => ['instagram'], 'ChannelNames' => ['Y Insta'], 'HasImage' => false, 'Private' => false,
            'AskShare' => false, 'SourceItemId' => 0,
        ];
        return [
            'ImpScope' => $scope + ['name' => 'Ambient Forest', 'enabled' => true],
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpShell' => [
                'Module' => ['key' => 'planner', 'label' => 'Planner', 'title' => 'Planner', 'icon' => 'fa-calendar-days'],
                'Page' => 'plan', 'PageTitle' => 'Planner · Marketing', 'Nav' => $nav, 'Subnav' => $subnav,
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'planner', 'HelpTitle' => 'Planner', 'HelpRelease' => false,
                'ShowRule' => false, 'Urls' => $urls,
            ],
            'ImpScopes' => [],
            'ImpPending' => null,
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
            'PlanBoot' => [
                'Token' => $token,
                'View' => '',
                'Date' => '2026-12-08',
                'From' => '2026-11-29',
                'To' => '2027-01-09',
                'Rollup' => false,
                'CanRollup' => $canRollup,
                'Calendar' => ['Items' => [$chip], 'Rollup' => [], 'Bands' => [], 'Events' => [], 'ParkDays' => [], 'Asks' => [],
                    'External' => [], 'Truncated' => false],
                'UpNext' => ['Yours' => [], 'Nobody' => [], 'AwaitingOk' => []],
                'Settings' => ['DefaultPostTime' => '19:00', 'NeedsOk' => false, 'OnboardingDismissed' => false],
                'Channels' => [['ChannelId' => 5, 'Name' => 'Y Insta', 'Platform' => 'instagram', 'PlatformLabel' => 'Instagram',
                    'Icon' => 'fab fa-instagram', 'Link' => '', 'OpenUrl' => '', 'DefaultSize' => 'ig_portrait', 'CadencePerWeek' => 2,
                    'Active' => true, 'SortOrder' => 0, 'NeedsImage' => true, 'InUse' => true]],
                'People' => [['MundaneId' => 9, 'Persona' => 'Ser Quill', 'Role' => 'member']],
                'Campaigns' => [['CampaignId' => 3, 'Name' => 'Spring recruiting', 'Color' => '#1f6feb']],
                'Platforms' => [],
                'Onboarding' => null,
                'Anchor' => 0,
                'AnchorPanel' => null,
                'Promote' => false,
                'NewItem' => false,
                'OpenItem' => 0,
                'Filters' => ['Campaign' => 0, 'Mine' => false, 'Type' => ''],
                'IsManager' => $role === 'manager',
                'Uid' => 9,
                'Modules' => ['image' => true, 'print' => false, 'press' => false, 'brand' => false],
            ],
        ];
    }

    /** window.ImpConfig, decoded; fails when it is missing or not valid JSON. */
    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m), 'window.ImpConfig is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    // -----------------------------------------------------------------------

    public function testCalendarPageHasNoNoMinorsLineAndLoadsCoreBeforeCalendar(): void
    {
        $html = $this->impRender('ImpPlan_index.tpl', $this->planIndexData('member'));
        $this->assertStringNotContainsString('Photos may never show anyone under 18.', $html);
        $this->assertNotFalse(strpos($html, 'imp-plan-core.js'));
        $this->assertLessThan(strpos($html, 'imp-plan-calendar.js'), strpos($html, 'imp-plan-core.js'));
        foreach (['id="imp-plan-anchor"', 'id="imp-plan-confirm"', 'Add an item', '"view":'] as $s) {
            $this->assertStringContainsString($s, $html);
        }
        $this->assertStringNotContainsString('ImpPlan_subnav', $html);
        $this->assertStringNotContainsString('imp-plan-banner', $html);
    }

    public function testShowsNoRuleEvenWhenTheShellWouldDrawIt(): void
    {
        $data = $this->planIndexData('member');
        $data['ImpShell']['ShowRule'] = true;
        $this->assertStringNotContainsString('Photos may never show anyone under 18.', $this->impRender('ImpPlan_index.tpl', $data));
    }

    public function testScriptsLoadInTheHouseOrderWithTheStylesheet(): void
    {
        $html = $this->impRender('ImpPlan_index.tpl', $this->planIndexData('member'));
        $order = array_map(fn (string $f) => strpos($html, $f), ['revised.js', 'imp/imp-core.js', 'imp/imp-api.js', 'imp/imp-plan-core.js', 'imp/imp-plan-calendar.js']);
        $this->assertNotContains(false, $order, 'every script is loaded');
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
        $this->assertStringContainsString('style/imp-plan.css', $html);
        $this->assertStringContainsString('jquery.dataTables', $html);
        $this->assertStringContainsString('flatpickr', $html);
    }

    public function testTheRegionsOfTheCalendarAreThere(): void
    {
        $html = $this->impRender('ImpPlan_index.tpl', $this->planIndexData('member'));
        foreach (['id="imp-plan-cal"', 'id="imp-plan-upnext"', 'id="imp-plan-prev"', 'id="imp-plan-today"', 'id="imp-plan-next"',
            'data-view="month"', 'data-view="week"', 'data-view="list"', 'id="imp-plan-print"', 'id="imp-plan-csv"',
            'role="dialog"', 'aria-live="polite"'] as $s) {
            $this->assertStringContainsString($s, $html, $s);
        }
        $this->assertStringNotContainsString(' title="', $html, 'tooltips use data-tip');
    }

    public function testRollupToggleOnlyWhereThereAreChildren(): void
    {
        $park = $this->impRender('ImpPlan_index.tpl', $this->planIndexData('manager'));
        $this->assertStringNotContainsString('id="imp-plan-rollup"', $park);
        $this->assertFalse($this->config($park)['planner']['canRollup']);

        $kingdom = $this->impRender('ImpPlan_index.tpl', $this->planIndexData('manager', ['kingdom_id' => 3, 'park_id' => 0, 'token' => 'k3']));
        $this->assertStringContainsString('id="imp-plan-rollup"', $kingdom);
        $this->assertStringContainsString('Include our parks', $kingdom);
        $this->assertTrue($this->config($kingdom)['planner']['canRollup']);

        $amtgard = $this->impRender('ImpPlan_index.tpl', $this->planIndexData('manager', ['kingdom_id' => 0, 'park_id' => 0, 'token' => 'a']));
        $this->assertStringContainsString('Include kingdoms', $amtgard);
    }

    public function testThePlannerConfigCarriesTheBootKeys(): void
    {
        $data = $this->planIndexData('manager');
        $data['PlanBoot']['View'] = 'week';
        $data['PlanBoot']['Anchor'] = 77;
        $data['PlanBoot']['Promote'] = true;
        $data['PlanBoot']['OpenItem'] = 41;
        $c = $this->config($this->impRender('ImpPlan_index.tpl', $data));
        $this->assertSame(UIR, $c['uir']);
        $this->assertSame('csrf-token-x', $c['csrf']);
        $this->assertSame('p7', $c['scope']);
        $pl = $c['planner'];
        foreach (['view', 'date', 'rollup', 'canRollup', 'anchor', 'promote', 'newItem', 'openItem', 'token', 'isManager', 'uid', 'channels', 'itemUrl', 'tz'] as $key) {
            $this->assertArrayHasKey($key, $pl, $key);
        }
        $this->assertSame('week', $pl['view']);
        $this->assertSame('2026-12-08', $pl['date']);
        $this->assertSame(77, $pl['anchor']);
        $this->assertTrue($pl['promote']);
        $this->assertSame(41, $pl['openItem']);
        $this->assertTrue($pl['isManager']);
        $this->assertSame(9, $pl['uid']);
        $this->assertSame('p7', $pl['token']);
        $this->assertSame(UIR . 'ImpPlan/item/p7', $pl['itemUrl']);
        $this->assertSame('Y Insta', $pl['channels'][0]['Name']);
        $this->assertSame('Park day post', $pl['calendar']['Items'][0]['Title']);
        $this->assertNotSame('', $pl['tz']);
    }

    public function testAnUnknownViewIsLeftToTheScript(): void
    {
        $c = $this->config($this->impRender('ImpPlan_index.tpl', $this->planIndexData('member')));
        $this->assertSame('', $c['planner']['view'], 'the script picks list under 768px, month otherwise');
        $this->assertFalse($c['planner']['isManager']);
    }

    public function testTheConfigIsScriptSafe(): void
    {
        $data = $this->planIndexData('member');
        $data['PlanBoot']['Channels'][0]['Name'] = self::SCRIPT_BREAK;
        $html = $this->impRender('ImpPlan_index.tpl', $data);
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->config($html);
        $this->assertStringContainsString('</script><b>X', $c['planner']['channels'][0]['Name']);
    }

    public function testAPageWithoutBootDataStillRenders(): void
    {
        $data = $this->planIndexData('member');
        unset($data['PlanBoot']);
        $html = $this->impRender('ImpPlan_index.tpl', $data);
        $this->assertStringContainsString('id="imp-plan-cal"', $html);
        $this->assertIsArray($this->config($html)['planner']);
    }
}
