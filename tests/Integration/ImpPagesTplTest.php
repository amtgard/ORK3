<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The four pages that existed before the suite (Photo Library, Image Studio,
 * Approvals, Team), rendered on the new shell with real ImpSuite::page() data
 * for a fixture park: the library's Upload action and My reports sub-nav item,
 * the studio's name, plan context and size, the Other approvals section, the
 * team lede, review banner and stale ids, the park-move notice, and the
 * script-safe page config. Every real provider is forced "not shipped" so a
 * module built later cannot change the nav.
 */
final class ImpPagesTplTest extends TestCase
{
    use ImpOrgFixture;
    use ImpTplRender;

    private const NOT_SHIPPED = ['planner' => null, 'print' => null, 'press' => null, 'brand' => null];

    private const LEDE = 'runs Marketing here without holding an office';

    private const PARK_MOVE = "This park's Marketing data is still filed under its old kingdom. Reload this page to try again. If this stays, tell an ORK administrator.";

    private int $K = 0;

    private int $Y = 0;

    private int $yOfficer = 0;

    private int $memberY = 0;

    private array $savedGet = [];

    protected function setUp(): void
    {
        $this->savedGet = $_GET;
        $this->setUpFixture();
        ImpSuite::setProviders(self::NOT_SHIPPED);
        $this->K = $this->kingdom('impPgK');
        $this->Y = $this->park($this->K, 'impPgY');
        $this->yOfficer = $this->player('impPgYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('impPgMY', $this->Y, $this->K);
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                                   VALUES (?, ?, ?, 'member', 0, NOW())");
        $st->execute([$this->K, $this->Y, $this->memberY]);
        $this->impEnable($this->K);
    }

    protected function tearDown(): void
    {
        $_GET = $this->savedGet;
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

    /** The data impGate() hands a page, built from ImpSuite::page(). */
    private function pageData(string $module, string $page, string $role): array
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
            'ImpIsOfficer' => $role === 'manager',
            'ImpShell' => $shell,
            'ImpScopes' => $shell['Scopes'],
            'ImpPending' => $shell['Pending'],
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
        ];
    }

    private function studioData(array $extra = []): array
    {
        return $extra + $this->pageData('image', 'studio', 'member') + [
            'Photo' => null,
            'EventId' => 0,
            'Badge' => '/assets/heraldry/park/00001.png',
            'UpcomingEvents' => [],
            'Wordmark' => ['Rank' => 'Barony of', 'Name' => 'Impy'],
            'SizeKey' => '',
        ];
    }

    private function accessData(array $extra = []): array
    {
        return $extra + $this->pageData('team', 'team', 'manager') + [
            'Enabled' => true,
            'ShowEnableToggle' => false,
            'Members' => [
                ['mundane_id' => $this->memberY, 'persona' => 'Member Y', 'granted_by' => 0,
                 'granted_by_persona' => '', 'granted_at' => '2026-01-01 10:00:00'],
            ],
            'TeamReview' => null,
            'ParkMove' => null,
        ];
    }

    private function queuesData(array $extra = []): array
    {
        return $extra + $this->pageData('team', 'approvals', 'manager') + [
            'Shares' => null,
            'Takedowns' => [],
            'OtherApprovals' => [],
        ];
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
    // Photo Library
    // -----------------------------------------------------------------------

    public function testLibraryHeaderActionIsUploadAndMyReportsIsALinkUnderTheFilters(): void
    {
        $html = $this->impRender('Imp_index.tpl', $this->pageData('library', 'browse', 'member'));
        $this->assertMatchesRegularExpression('#class="imp-link imp-reports-link" data-imp-page="reports" href="[^"]*Imp/index/p' . $this->Y . '&amp;reports=1"#', $html);
        $this->assertDoesNotMatchRegularExpression('#class="imp-sub-link"[^>]*data-imp-page="reports"#', $html);
        $this->assertStringContainsString('"reportsOpen":false', $html);
        $this->assertStringNotContainsString('id="imp-myreports-btn"', $html);
        // The header action is a primary Upload link to this scope's upload page.
        $this->assertMatchesRegularExpression(
            '#<a class="imp-btn imp-btn-primary[^"]*"[^>]*href="[^"]*Imp/upload/p' . $this->Y . '"[^>]*>.*?<span class="imp-header-btn-label">Upload</span></a>#s',
            $html
        );
        // The My reports section stays on the page.
        $this->assertStringContainsString('id="imp-myreports"', $html);
        $this->assertStringNotContainsString(' title=', $html);
    }

    public function testLibraryHasOneFilterPanelAndOneToolbarRow(): void
    {
        $html = $this->impRender('Imp_index.tpl', $this->pageData('library', 'browse', 'member'));
        $aside = substr($html, (int) strpos($html, 'id="imp-filters"'));
        $aside = substr($aside, 0, (int) strpos($aside, '</aside>'));
        $this->assertSame(1, substr_count($aside, 'class="rp-filter-card"'));
        $this->assertSame(6, substr_count($aside, 'class="imp-filter-group"'));
        foreach (['id="imp-filter-tags"', 'id="imp-filter-people"', 'id="imp-filter-mine"', 'id="imp-filter-press"', 'name="imp-credit"', 'name="imp-level"', 'name="imp-shape"'] as $keep) {
            $this->assertStringContainsString($keep, $aside);
        }
        // The search box and the result count share one bar.
        $this->assertMatchesRegularExpression('#<div class="imp-lib-bar">\s*<div class="imp-search">.*?id="imp-clear".*?</div>\s*</div>#s', $html);
    }

    public function testUploadFormHasTwoColumnsInDomOrder(): void
    {
        $html = $this->impRender('Imp_upload.tpl', $this->pageData('library', 'upload', 'member'));
        $this->assertSame(2, substr_count($html, 'class="imp-upload-col"'));
        $order = ['id="imp-up-photo-h"', 'id="imp-up-details-h"', 'class="imp-upload-col"', 'id="imp-up-who-h"', 'id="imp-up-release-h"', 'id="imp-up-attest-h"', 'id="imp-submit-error"', 'class="imp-submit-bar"'];
        $at = 0;
        foreach ($order as $needle) {
            $pos = strpos($html, $needle, $at);
            $this->assertNotFalse($pos, $needle);
            $at = $pos;
        }
    }

    public function testLibraryOpensMyReportsWithTheReportsParameter(): void
    {
        $_GET['reports'] = '1';
        $html = $this->impRender('Imp_index.tpl', $this->pageData('library', 'reports', 'member'));
        $this->assertTrue($this->impConfig($html)['reportsOpen']);
    }

    // -----------------------------------------------------------------------
    // Image Studio
    // -----------------------------------------------------------------------

    public function testStudioIsCalledPostsAndCarriesContextAndSize(): void
    {
        $html = $this->impRender('Imp_studio.tpl', $this->studioData(['SizeKey' => 'story', 'ImpContext' => $this->planContext()]));
        $this->assertStringContainsString('"sizeKey":"story"', $html);
        $this->assertStringContainsString('"canAttach":true', $html);
        $this->assertStringNotContainsString('>Studio<', $html);
        $this->assertStringContainsString('<h1 class="rp-header-title">Posts</h1>', $html);
        $this->assertSame(1, substr_count($html, 'imp-fonts.js'));               // loaded once, by the header
        $c = $this->impConfig($html);
        $this->assertSame('plan', $c['context']['kind']);
        $this->assertSame('Instagram blast', $c['context']['title']);
        $this->assertSame('2026-12-10', $c['context']['date']);
        $this->assertSame(UIR . 'ImpPlan/index/p' . $this->Y . '&item=5', $c['context']['backUrl']);
        $this->assertArrayNotHasKey('backRoute', $c['context']);
        // Existing keys stay.
        foreach (['uir', 'csrf', 'scope', 'scopeName', 'photo', 'badge', 'wordmark', 'phoenix', 'events', 'eventId', 'fontsUrl', 'uploadUrl', 'studioUrl'] as $k) {
            $this->assertArrayHasKey($k, $c, $k);
        }
        // imp-fonts.js (header) comes before imp-studio.js.
        $this->assertLessThan(strpos($html, 'imp/imp-studio.js'), strpos($html, 'imp/imp-fonts.js'));
    }

    public function testStudioWithoutAContextHasANullContextAndAnEmptySize(): void
    {
        $c = $this->impConfig($this->impRender('Imp_studio.tpl', $this->studioData()));
        $this->assertNull($c['context']);
        $this->assertSame('', $c['sizeKey']);
    }

    // -----------------------------------------------------------------------
    // Approvals
    // -----------------------------------------------------------------------

    public function testOtherApprovalsSectionOnlyWithRows(): void
    {
        $none = $this->impRender('Imp_queues.tpl', $this->queuesData());
        $this->assertStringNotContainsString('Other approvals', $none);

        $row = [
            'Kind' => 'press', 'Id' => 7, 'What' => 'Press kit item: “Spring letter”', 'Why' => '',
            'Who' => 'Sir Example', 'Since' => '2026-12-01 10:00:00', 'Waited' => '6 days',
            'Urgent' => false, 'UrgentLabel' => '', 'Route' => 'ImpPress/index/p' . $this->Y . '&item=7',
        ];
        $html = $this->impRender('Imp_queues.tpl', $this->queuesData(['OtherApprovals' => [$row]]));
        $this->assertStringContainsString('Other approvals', $html);
        $this->assertStringContainsString('Press kit item: “Spring letter”', $html);
        $this->assertStringContainsString('Sir Example', $html);
        $this->assertStringContainsString('6 days', $html);
        $this->assertMatchesRegularExpression(
            '#<a class="imp-btn imp-btn-secondary"[^>]*href="' . preg_quote(htmlspecialchars(UIR, ENT_QUOTES, 'UTF-8'), '#') . 'ImpPress/index/p' . $this->Y . '&amp;item=7"[^>]*>Review</a>#',
            $html
        );
        // The section follows the two tables.
        $this->assertGreaterThan(strpos($html, 'id="imp-reports"'), strpos($html, 'Other approvals'));
    }

    public function testQueuesCarryTheFocusedShareAndReport(): void
    {
        $c = $this->impConfig($this->impRender('Imp_queues.tpl', $this->queuesData()));
        $this->assertSame(0, $c['focusShare']);
        $this->assertSame(0, $c['focusReport']);
        $_GET['share'] = '12';
        $_GET['report'] = '41x';
        $c = $this->impConfig($this->impRender('Imp_queues.tpl', $this->queuesData()));
        $this->assertSame(12, $c['focusShare']);
        $this->assertSame(41, $c['focusReport']);
        $_GET['share'] = ['1'];
        $_GET['report'] = '-3';
        $c = $this->impConfig($this->impRender('Imp_queues.tpl', $this->queuesData()));
        $this->assertSame(0, $c['focusShare']);
        $this->assertSame(0, $c['focusReport']);
    }

    // -----------------------------------------------------------------------
    // Team
    // -----------------------------------------------------------------------

    public function testTeamPageExplainsThePermissionModelOnce(): void
    {
        $html = $this->impRender('Imp_access.tpl', $this->accessData());
        $this->assertSame(1, substr_count($html, self::LEDE));
        $this->assertStringContainsString('Team members can use every Marketing tool for ', $html);
        $this->assertStringNotContainsString('IMP is', $html);
        $this->assertStringNotContainsString('Turn IMP', $html);
        $this->assertStringNotContainsString(' title=', $html);
        // An officer picks the role; a Marketing lead only adds members.
        $this->assertStringContainsString('<option value="lead">Marketing lead</option>', $html);
        $lead = $this->impRender('Imp_access.tpl', ['ImpIsOfficer' => false] + $this->accessData());
        $this->assertStringNotContainsString('id="imp-add-role"', $lead);
        $this->assertStringContainsString('id="imp-add-form"', $lead);
        $this->assertStringContainsString('Only an officer can choose leads.', $lead);
    }

    public function testTheSwitchSaysMarketingTools(): void
    {
        $on = $this->impRender('Imp_access.tpl', $this->accessData(['ShowEnableToggle' => true]));
        $this->assertStringContainsString('Marketing tools are on for ', $on);
        $this->assertStringContainsString('Turn Marketing tools off for ', $on);
        $off = $this->impRender('Imp_access.tpl', $this->accessData(['ShowEnableToggle' => true, 'Enabled' => false]));
        $this->assertStringContainsString('Marketing tools are off for ', $off);
        $this->assertStringContainsString('Turn Marketing tools on for ', $off);
        foreach ([$on, $off] as $html) {
            $this->assertStringNotContainsString('IMP ', strip_tags(preg_replace('#<script.*?</script>#s', '', $html)));
            $this->assertStringNotContainsString('the library', $html);
        }
    }

    public function testTheReviewBannerShowsWhenDueAndCarriesTheStaleIds(): void
    {
        $review = [
            'Due' => true, 'Reason' => 'officers_changed',
            'Stale' => [['mundane_id' => $this->memberY, 'persona' => 'Member Y', 'granted_by_persona' => 'Old Officer', 'granted_at' => '2025-01-01 10:00:00']],
            'Members' => 1, 'Route' => 'Imp/access/p' . $this->Y . '&review=1',
        ];
        $html = $this->impRender('Imp_access.tpl', $this->accessData(['TeamReview' => $review]));
        $this->assertSame(1, substr_count($html, 'id="imp-team-reviewed"'));
        $this->assertStringContainsString('Access looks right', $html);
        $this->assertStringContainsString('1 member was added by someone who no longer runs Marketing here.', $html);
        $this->assertSame([$this->memberY], $this->impConfig($html)['staleIds']);
        $this->assertLessThan(strpos($html, 'id="imp-members"'), strpos($html, 'id="imp-team-reviewed"'));

        $six = $this->impRender('Imp_access.tpl', $this->accessData(['TeamReview' => ['Reason' => 'six_months', 'Stale' => []] + $review]));
        $this->assertStringContainsString('It has been six months since anyone checked this list.', $six);
    }

    public function testTheReviewBannerIsAbsentWhenNotDueUnlessAsked(): void
    {
        $review = ['Due' => false, 'Reason' => '', 'Stale' => [], 'Members' => 1, 'Route' => 'Imp/access/p' . $this->Y . '&review=1'];
        $quiet = $this->impRender('Imp_access.tpl', $this->accessData(['TeamReview' => $review]));
        $this->assertStringNotContainsString('id="imp-team-reviewed"', $quiet);
        $this->assertSame([], $this->impConfig($quiet)['staleIds']);
        $none = $this->impRender('Imp_access.tpl', $this->accessData());
        $this->assertStringNotContainsString('id="imp-team-reviewed"', $none);

        $_GET['review'] = '1';
        $asked = $this->impRender('Imp_access.tpl', $this->accessData(['TeamReview' => $review]));
        $this->assertStringContainsString('id="imp-team-reviewed"', $asked);
        // A refused or disabled-scope review (null) never shows the banner, even when asked.
        $this->assertStringNotContainsString('id="imp-team-reviewed"', $this->impRender('Imp_access.tpl', $this->accessData()));
    }

    public function testAnUnfinishedParkMoveShowsOneNotice(): void
    {
        $html = $this->impRender('Imp_access.tpl', $this->accessData(['ParkMove' => ['Error' => 'whatever the lib said']]));
        $this->assertSame(1, substr_count($html, self::PARK_MOVE));
        $this->assertMatchesRegularExpression('#<div[^>]*role="status"[^>]*>(?:(?!</div>).)*' . preg_quote("This park's Marketing data", '#') . '#s', $html);
        $this->assertLessThan(strpos($html, 'id="imp-members"'), strpos($html, "This park's Marketing data"));
        $this->assertStringNotContainsString('whatever the lib said', $html);

        $none = $this->impRender('Imp_access.tpl', $this->accessData());
        $this->assertStringNotContainsString("This park's Marketing data", $none);
    }

    // -----------------------------------------------------------------------
    // Script-safe config
    // -----------------------------------------------------------------------

    public function testMemberTypedTextCannotBreakOutOfThePageConfig(): void
    {
        $evil = "</script><b>X \xC3\x28";
        $pages = [
            'Imp_access.tpl' => $this->accessData(['Members' => [
                ['mundane_id' => $this->memberY, 'persona' => $evil, 'granted_by' => 0, 'granted_by_persona' => $evil, 'granted_at' => '2026-01-01 10:00:00'],
            ]]),
            'Imp_queues.tpl' => $this->queuesData(['Takedowns' => [
                ['TakedownId' => 3, 'PhotoId' => 9, 'Title' => $evil, 'Reason' => 'other', 'Note' => $evil, 'FiledBy' => $evil, 'FiledAt' => '2026-12-01 10:00:00'],
            ], 'OtherApprovals' => [
                ['Kind' => 'press', 'Id' => 7, 'What' => $evil, 'Why' => '', 'Who' => $evil, 'Since' => '', 'Waited' => '1 day', 'Urgent' => false, 'UrgentLabel' => '', 'Route' => 'ImpPress/index/p1'],
            ]]),
            'Imp_studio.tpl' => $this->studioData(['ImpContext' => ['Title' => $evil, 'Label' => $evil] + $this->planContext()]),
        ];
        foreach ($pages as $tpl => $data) {
            $html = $this->impRender($tpl, $data);
            $this->assertStringNotContainsString('</script><b>X', $html, $tpl);
            $c = $this->impConfig($html);
            $this->assertNotEmpty($c, $tpl);
        }
    }
}
