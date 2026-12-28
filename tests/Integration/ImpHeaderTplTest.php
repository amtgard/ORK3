<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Imp_header.tpl rendered with real ImpSuite::page() data for a fixture
 * scope: the two-level Marketing nav, the "Working for" switcher, the leave
 * bar, the per-module Help sheet, the context chip, the no-minors line and
 * the #imp-shell-data JSON that imp-shell.js reads. Every real provider is
 * forced "not shipped" so a module built later cannot change the nav.
 */
final class ImpHeaderTplTest extends TestCase
{
    use ImpOrgFixture;
    use ImpTplRender;

    private const NOT_SHIPPED = ['planner' => null, 'print' => null, 'press' => null, 'brand' => null];

    private int $K = 0;

    private int $Y = 0;

    private int $yOfficer = 0;

    private int $memberY = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        ImpSuite::setProviders(self::NOT_SHIPPED);
        $this->K = $this->kingdom('impHdK');
        $this->Y = $this->park($this->K, 'impHdY');
        $this->yOfficer = $this->player('impHdYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('impHdMY', $this->Y, $this->K);
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                                   VALUES (?, ?, ?, 'member', 0, NOW())");
        $st->execute([$this->K, $this->Y, $this->memberY]);
        $this->impEnable($this->K);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $this->impCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function scope(int $k, int $p): array
    {
        $a = new ImpAccess();
        $s = $a->resolveScope(ImpAccess::scopeToken($k, $p));
        $this->assertNotNull($s);
        return $s + ['enabled' => $a->isEnabled($k, $p)];
    }

    /** The data impGate() hands the template, built from ImpSuite::page(). */
    private function headerData(string $role, string $module, string $page): array
    {
        $uid = $role === 'manager' ? $this->yOfficer : $this->memberY;
        $suite = new ImpSuite();
        $suite->setActor($uid);
        $scope = $this->scope($this->K, $this->Y);
        $shell = $suite->page($scope, $role, false, $module, $page);
        return [
            'ImpScope' => $scope,
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpShell' => $shell,
            'ImpScopes' => $shell['Scopes'],
            'ImpPending' => $shell['Pending'],
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
        ];
    }

    private function shellData(string $html): array
    {
        $this->assertSame(1, preg_match('#<script type="application/json" id="imp-shell-data">(.*?)</script>#s', $html, $m));
        $data = json_decode($m[1], true);
        $this->assertIsArray($data, 'imp-shell-data must be valid JSON');
        return $data;
    }

    private function planContext(): array
    {
        return [
            'Kind' => 'plan', 'Id' => 5, 'Origin' => 'own', 'Verb' => 'Making the image for',
            'Label' => 'Instagram blast · Thu 10 Dec', 'BackRoute' => 'ImpPlan/index/p' . $this->Y . '&item=5',
            'BackLabel' => 'Back to plan', 'Title' => 'Instagram blast', 'Date' => '2026-12-10',
            'Channel' => 'instagram', 'EventId' => 0, 'PhotoId' => 0, 'SizeKey' => 'story', 'CanAttach' => true,
        ];
    }

    // -----------------------------------------------------------------------
    // Tests
    // -----------------------------------------------------------------------

    public function testMemberHeaderHasNoTeamLinkAndShowsWorkingFor(): void
    {
        $html = $this->impRender('Imp_header.tpl', $this->headerData('member', 'library', 'browse'));
        $this->assertStringContainsString('Working for', $html);
        $this->assertStringContainsString('<p class="imp-eyebrow">Marketing · ', $html);
        $this->assertStringNotContainsString('Imp/queues/', $html);
        $this->assertStringNotContainsString('Team &amp; approvals', $html);
        $this->assertStringContainsString('Photos may never show anyone under 18.', $html);
        $this->assertStringContainsString('class="imp-suite-link" data-imp-guard', $html);
        $this->assertStringContainsString('data-imp-module="library"', $html);
        $this->assertStringContainsString('<h1 class="rp-header-title">Photos</h1>', $html);
        // The library's sub-nav, with the current page marked.
        $this->assertMatchesRegularExpression('#<a class="imp-sub-link" data-imp-guard data-imp-page="browse"[^>]*aria-current="page"#', $html);
        $this->assertStringNotContainsString('id="imp-team-btn"', $html);
        // The ids imp-shell.js and the e2e tests rely on.
        foreach (['imp-leave', 'imp-leave-stay', 'imp-leave-go', 'imp-help', 'imp-help-title', 'imp-help-release',
                  'imp-help-overview', 'imp-suite-nav', 'imp-suite-toggle', 'imp-suite-list', 'imp-help-btn'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html, $id);
        }
        $this->assertStringNotContainsString('class="imp-tabs"', $html);
        $this->assertStringNotContainsString(' title=', $html);
        // Scripts: fonts first, then the shell core, then the shell.
        $fonts = strpos($html, 'script/imp/imp-fonts.js');
        $core = strpos($html, 'script/imp/imp-shell-core.js');
        $shell = strpos($html, 'script/imp/imp-shell.js');
        $this->assertNotFalse($fonts);
        $this->assertTrue($fonts < $core && $core < $shell);
        $this->assertSame(1, substr_count($html, 'imp-fonts.js'));
        // The standard save button, before any page's own script.
        $this->assertSame(1, substr_count($html, 'imp/imp-save.js'));
        $this->assertLessThan($core, strpos($html, 'imp/imp-save.js'));
        // The shared page helpers, likewise.
        $this->assertSame(1, substr_count($html, 'imp/imp-ui.js'));
        $this->assertLessThan($core, strpos($html, 'imp/imp-ui.js'));
    }

    public function testManagerSeesTheApprovalsCountOnTheKeptId(): void
    {
        $data = $this->headerData('manager', 'team', 'approvals');
        // Team & approvals is a header link carrying the count, never a tab.
        $lib = $this->impRender('Imp_header.tpl', $this->headerData('manager', 'library', 'browse'));
        $this->assertMatchesRegularExpression('#<a class="rp-btn-ghost imp-header-btn" id="imp-team-btn"[^>]*Imp/queues/#', $lib);
        $this->assertDoesNotMatchRegularExpression('#class="imp-suite-link"[^>]*Imp/queues/#', $lib);
        $html = $this->impRender('Imp_header.tpl', $data);
        $this->assertMatchesRegularExpression('/id="imp-tab-queues-n"[^>]*data-imp-waiting="team"/', $html);
        $this->assertMatchesRegularExpression('/id="imp-tab-queues-n"[^>]*hidden/', $html);   // zero waiting
        $this->assertStringContainsString('Imp/queues/p' . $this->Y, $html);
        $this->assertStringContainsString('data-imp-page="team"', $html);
        $this->assertStringNotContainsString('data-imp-page="tags"', $html);   // not an ORK admin

        // Three waiting: visible on the sub-nav, the toggle (another module) and the switcher.
        $lib = $this->headerData('manager', 'library', 'browse');
        foreach ($lib['ImpShell']['Nav'] as &$n) {
            if ($n['key'] === 'team') {
                $n['count'] = 3;
            }
        }
        unset($n);
        $lib['ImpShell']['Pending']['Total'] = 3;
        $lib['ImpPending'] = $lib['ImpShell']['Pending'];
        $html = $this->impRender('Imp_header.tpl', $lib);
        $this->assertMatchesRegularExpression('#<span class="imp-tab-count" data-imp-waiting="team"><span aria-hidden="true">3</span><span class="rp-sr-only">, 3 waiting</span></span>#', $html);
        $this->assertSame(3, $this->shellData($html)['waiting']);

        $team = $this->headerData('manager', 'team', 'approvals');
        $team['ImpShell']['Subnav'][0]['count'] = 3;
        $html = $this->impRender('Imp_header.tpl', $team);
        $this->assertMatchesRegularExpression('#id="imp-tab-queues-n" data-imp-waiting="team"><span aria-hidden="true">3</span>#', $html);
    }

    public function testTheSwitcherListsEveryScopeWithItsWaitingCountAndOffState(): void
    {
        $data = $this->headerData('manager', 'library', 'browse');
        $data['ImpShell']['Scopes'][] = ['token' => 'k' . $this->K, 'name' => 'Other & Co', 'role' => 'manager', 'enabled' => true,
            'current' => false, 'waiting' => 3, 'route' => 'Imp/index/k' . $this->K];
        $data['ImpShell']['Scopes'][] = ['token' => 'p999', 'name' => 'Dark Park', 'role' => 'manager', 'enabled' => false,
            'current' => false, 'waiting' => -1, 'route' => 'Imp/access/p999'];
        $html = $this->impRender('Imp_header.tpl', $data);
        $this->assertStringContainsString('id="imp-scope-select"', $html);
        $this->assertStringContainsString('aria-label="Switch the group you are working for"', $html);
        $this->assertStringContainsString('Other &amp; Co — 3 waiting', $html);
        $this->assertStringContainsString('Dark Park (turned off)', $html);
        $this->assertMatchesRegularExpression('#<option value="[^"]*Imp/index/p' . $this->Y . '" selected>#', $html);

        $single = $this->impRender('Imp_header.tpl', $this->headerData('member', 'library', 'browse'));
        $this->assertStringNotContainsString('id="imp-scope-select"', $single);
        $this->assertStringContainsString('class="imp-scope-name"', $single);
    }

    public function testContextChipRendersOnlyWithAContext(): void
    {
        $data = $this->headerData('member', 'image', 'studio');
        $html = $this->impRender('Imp_header.tpl', $data);
        $this->assertStringNotContainsString('id="imp-context"', $html);
        $this->assertNull($this->shellData($html)['context']);

        $data['ImpContext'] = $this->planContext();
        $html = $this->impRender('Imp_header.tpl', $data);
        $this->assertStringContainsString('id="imp-context"', $html);
        $this->assertStringContainsString('Making the image for: <strong>Instagram blast · Thu 10 Dec</strong>', $html);
        $this->assertMatchesRegularExpression('#<a class="imp-chip-back" data-imp-guard href="[^"]*ImpPlan/index/p' . $this->Y . '&amp;item=5">Back to plan</a>#', $html);
        $ctx = $this->shellData($html)['context'];
        $this->assertSame('plan', $ctx['kind']);
        $this->assertSame('story', $ctx['sizeKey']);
        $this->assertTrue($ctx['canAttach']);
        $this->assertStringEndsWith('ImpPlan/index/p' . $this->Y . '&item=5', $ctx['backUrl']);
        $this->assertArrayNotHasKey('BackRoute', $ctx);
    }

    public function testBrandPanelIsIncludedOnlyWhenTheBrandIsAnArray(): void
    {
        $html = $this->impRender('Imp_header.tpl', $this->headerData('member', 'library', 'browse'));
        $this->assertStringNotContainsString('imp-brand-quick', $html);
        $this->assertStringNotContainsString('imp-brand-btn', $html);
        $this->assertStringNotContainsString('window.ImpBrand', $html);

        $data = $this->headerData('member', 'library', 'browse');
        $data['ImpBrand'] = 'not an array';
        $html = $this->impRender('Imp_header.tpl', $data);
        $this->assertStringNotContainsString('imp-brand-quick', $html);

        // With a brand (and the partial built): first in the actions, after imp-fonts.js, before Help.
        if (!is_file(DIR_TEMPLATE . 'revised-frontend/Imp_brand_quick.tpl')) {
            return;
        }
        $data['ImpBrand'] = ['v' => 1, 'palette' => [['key' => 'c1', 'name' => 'Navy', 'hex' => '#14285a', 'role' => 'primary']]];
        $data['impHeaderActions'] = '<a class="imp-btn" id="x-action" href="#">Upload</a>';
        $html = $this->impRender('Imp_header.tpl', $data);
        $this->assertSame(1, substr_count($html, 'imp-brand-quick.js'));
        $this->assertTrue(strpos($html, 'imp-fonts.js') < strpos($html, 'imp-brand-core.js'));
        $this->assertTrue(strpos($html, 'id="imp-brand-btn"') < strpos($html, 'id="x-action"'));
        $this->assertTrue(strpos($html, 'id="x-action"') < strpos($html, 'id="imp-help-btn"'));
        $this->assertTrue(strpos($html, 'imp-brand-quick.js') < strpos($html, 'imp-shell.js'));
    }

    public function testALongGroupNameIsEscapedAndTheShellDataIsValidJson(): void
    {
        $name = str_pad('</script><b>Bold</b> & "quotes" \'apos\'', 60, 'x');
        $this->assertSame(60, mb_strlen($name));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET name = ? WHERE park_id = ?')->execute([$name, $this->Y]);
        $data = $this->headerData('member', 'library', 'browse');
        $this->assertSame($name, $data['ImpScope']['name']);
        $html = $this->impRender('Imp_header.tpl', $data);

        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('</script><b>', $html);
        $this->assertStringContainsString('Marketing · &lt;/script&gt;&lt;b&gt;Bold&lt;/b&gt; &amp; &quot;quotes&quot;', $html);
        $shell = $this->shellData($html);
        $this->assertSame($name, $shell['scope']['name']);
        $this->assertSame('p' . $this->Y, $shell['scope']['token']);
        $this->assertSame('member', $shell['scope']['role']);
        $this->assertFalse($shell['scope']['isAdmin']);
        $this->assertSame(['key' => 'library', 'label' => 'Photos'], $shell['module']);
        $this->assertSame('browse', $shell['page']);
        $this->assertSame('csrf-token-x', $shell['csrf']);
        $this->assertSame(UIR, $shell['uir']);
        $this->assertSame('imp', $shell['help']['doc']);
        $this->assertStringEndsWith('Imp/index/p' . $this->Y, $shell['urls']['library']);
        $this->assertArrayNotHasKey('team', $shell['urls']);
        $this->assertSame(0, $shell['waiting']);

        // Invalid UTF-8 in a name is substituted, never a broken config.
        $data['ImpScope']['name'] = "bad \xC3\x28 byte";
        $shell = $this->shellData($this->impRender('Imp_header.tpl', $data));
        $this->assertStringStartsWith('bad ', $shell['scope']['name']);
    }

    public function testHomePageHidesTheRuleAndAPhotoModuleShowsIt(): void
    {
        $home = $this->impRender('Imp_header.tpl', $this->headerData('member', 'home', 'home'));
        $this->assertStringNotContainsString('imp-rule', $home);
        $this->assertStringNotContainsString('class="imp-subnav"', $home);   // one page: no sub-nav
        $this->assertStringContainsString('<h1 class="rp-header-title">Marketing home</h1>', $home);

        $studio = $this->impRender('Imp_header.tpl', $this->headerData('member', 'image', 'studio'));
        $this->assertStringContainsString('class="rp-context imp-rule"', $studio);
        $this->assertStringContainsString('Photos may never show anyone under 18.', $studio);

        // A page may override the rule and the help topic.
        $data = $this->headerData('member', 'home', 'home') + ['impShowRule' => true, 'impHelpDoc' => 'image'];
        $html = $this->impRender('Imp_header.tpl', $data);
        $this->assertStringContainsString('imp-rule', $html);
        $this->assertSame('image', $this->shellData($html)['help']['doc']);
    }

    public function testSubNavAndRuleShareOneSubbarWrapper(): void
    {
        $home = $this->impRender('Imp_header.tpl', $this->headerData('member', 'home', 'home'));
        $this->assertStringNotContainsString('imp-subbar', $home);   // neither a sub-nav nor the rule: no wrapper

        $studio = $this->impRender('Imp_header.tpl', $this->headerData('member', 'library', 'browse'));
        $this->assertSame(1, substr_count($studio, 'class="imp-subbar"'));
        $bar = strpos($studio, 'class="imp-subbar"');
        $nav = strpos($studio, 'class="imp-subnav"');
        $rule = strpos($studio, 'class="rp-context imp-rule"');
        $this->assertTrue($bar < $nav && $nav < $rule, 'the sub-nav comes first in the wrapper, then the rule');
        $this->assertTrue($rule < strpos($studio, 'id="imp-shell-data"'));

        // The rule alone (a page that overrides it on) still gets the wrapper.
        $ruleOnly = $this->impRender('Imp_header.tpl', $this->headerData('member', 'home', 'home') + ['impShowRule' => true]);
        $this->assertStringContainsString('class="imp-subbar"', $ruleOnly);
        $this->assertStringNotContainsString('class="imp-subnav"', $ruleOnly);
    }

    public function testHelpButtonWrapsItsWordForAPhoneIconOnlyView(): void
    {
        $html = $this->impRender('Imp_header.tpl', $this->headerData('member', 'library', 'browse'));
        $this->assertStringContainsString('<span class="imp-header-btn-label">Help</span></button>', $html);
        $this->assertMatchesRegularExpression('#id="imp-help-btn"[^>]*>\s*<i class="fas fa-circle-question" aria-hidden="true"></i><span class="imp-header-btn-label">Help</span>#', $html);
    }

    public function testHelpSheetFollowsTheModule(): void
    {
        $html = $this->impRender('Imp_header.tpl', $this->headerData('member', 'library', 'browse'));
        $shell = $this->shellData($html);
        $this->assertStringContainsString('<h2 id="imp-help-title">' . htmlspecialchars($shell['help']['title'], ENT_QUOTES, 'UTF-8') . '</h2>', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="imp-btn imp-btn-link" id="imp-help-overview" hidden>How Marketing works: roles, scopes, turning it on</button>#', $html);
        $this->assertTrue($shell['help']['release']);
        $this->assertDoesNotMatchRegularExpression('#id="imp-help-release"[^>]*hidden#', $html);

        $home = $this->headerData('member', 'home', 'home');
        $home['ImpShell']['HelpRelease'] = false;
        $this->assertMatchesRegularExpression('#id="imp-help-release"[^>]*hidden#', $this->impRender('Imp_header.tpl', $home));
    }

    public function testExtraHeaderActionsComeBeforeHelp(): void
    {
        $data = $this->headerData('member', 'library', 'browse') + ['impHeaderActions' => '<a class="imp-btn" id="x-action" href="#">Upload</a>'];
        $html = $this->impRender('Imp_header.tpl', $data);
        $this->assertTrue(strpos($html, 'id="x-action"') < strpos($html, 'id="imp-help-btn"'));
    }
}
