<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Imp_home.tpl, the Marketing home page (shell-design §6.2; spec §3.2):
 * a to-do list rendered from one ImpSuite::hub() payload. The header data
 * comes from the real ImpSuite::page() for a fixture park; the hub payload is
 * built here in the shape ImpSuite::hub() returns, so every block (including
 * the second-wave ones Task 71 fills later) can be pinned. One test renders
 * the real hub() for a member with every provider unshipped.
 */
final class ImpHomeTplTest extends TestCase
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
        $this->K = $this->kingdom('impHomeK');
        $this->Y = $this->park($this->K, 'impHomeY');
        $this->yOfficer = $this->player('impHomeYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('impHomeMY', $this->Y, $this->K);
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

    private function tok(): string
    {
        return 'p' . $this->Y;
    }

    /** The data Controller_Imp::home() hands the template: impGate()'s shell data plus Hub. */
    private function homeData(array $hub = [], string $role = 'member'): array
    {
        $uid = $role === 'manager' ? $this->yOfficer : $this->memberY;
        $suite = new ImpSuite();
        $suite->setActor($uid);
        $scope = $this->scope($this->K, $this->Y);
        $shell = $suite->page($scope, $role, false, 'home', 'home');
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
            'Hub' => $hub + $this->emptyHub($role),
        ];
    }

    /** ImpSuite::hub() with nothing in it: no Planner, no events, no news. */
    private function emptyHub(string $role = 'member'): array
    {
        return [
            'Status' => 0, 'Error' => '', 'Today' => '2026-12-07', 'Role' => $role,
            'Week' => null, 'ComingUp' => [], 'Unplanned' => [], 'NeedsYou' => null, 'ReportNews' => [],
            'Actions' => [], 'Brand' => null, 'Checklist' => null, 'TeamReview' => null, 'FromAbove' => null, 'Recent' => [],
        ];
    }

    /** One hub week row in ImpSuite::hubRow()'s shape. */
    private function row(int $id, string $next, array $over = []): array
    {
        $tok = $this->tok();
        $open = 'ImpPlan/index/' . $tok . '&item=' . $id;
        $actions = [
            'make_image' => ['Kind' => 'link', 'Label' => 'Make the image', 'Route' => 'Imp/studio/' . $tok . '&plan=' . $id . '&size=ig_square', 'ItemId' => $id],
            'make_flyer' => ['Kind' => 'link', 'Label' => 'Make the flyer', 'Route' => 'ImpPrint/index/' . $tok . '&plan=' . $id, 'ItemId' => $id],
            'add_press' => ['Kind' => 'link', 'Label' => 'Add the press letter', 'Route' => 'ImpPress/edit/' . $tok . '&plan=' . $id, 'ItemId' => $id],
            'post_now' => ['Kind' => 'link', 'Label' => 'Post now', 'Route' => 'ImpPlan/kit/' . $tok . '&item=' . $id, 'ItemId' => $id],
            'open' => ['Kind' => 'link', 'Label' => 'Open', 'Route' => $open, 'ItemId' => $id],
        ];
        return $over + [
            'ItemId' => $id, 'Date' => '2026-12-10', 'DayLabel' => 'Thu 10 Dec', 'IsToday' => false, 'Time' => '18:00',
            'Channel' => 'instagram', 'ChannelIcon' => 'fab fa-instagram', 'ChannelLabel' => 'Instagram',
            'Title' => 'Item ' . $id, 'Owner' => 'Sir Owner', 'Status' => 'needs_image', 'StatusLabel' => 'Needs image',
            'Action' => $actions[$next], 'Secondary' => null, 'OpenRoute' => $open,
        ];
    }

    private function week(array $overdue, array $days): array
    {
        return [
            'Overdue' => $overdue,
            'Days' => $days,
            'PlanRoute' => 'ImpPlan/index/' . $this->tok(),
            'NewRoute' => 'ImpPlan/index/' . $this->tok() . '&new=1',
        ];
    }

    private function weekWith(array $nexts): array
    {
        $days = [];
        foreach ($nexts as $i => $next) {
            $days[] = $this->row(100 + $i, $next, $i === 0 ? ['IsToday' => true, 'Date' => '2026-12-07', 'DayLabel' => 'Mon 7 Dec'] : []);
        }
        return $this->week([], $days);
    }

    /** One overdue Ready post (Post now) carrying the Mark-posted Secondary. */
    private function weekWithOverdue(): array
    {
        $late = $this->row(77, 'post_now', [
            'Date' => '2026-12-05', 'DayLabel' => 'Sat 5 Dec', 'Status' => 'ready', 'StatusLabel' => 'Ready',
            'Secondary' => ['Kind' => 'post', 'Label' => 'Did this go out? Mark posted', 'Route' => ''],
        ]);
        return $this->week([$late], []);
    }

    private function event(int $id, string $name): array
    {
        return ['EventId' => $id, 'Name' => $name, 'Date' => '2026-12-12', 'DayLabel' => 'Sat 12 Dec', 'Place' => 'Riverside Park',
            'Route' => 'Imp/studio/' . $this->tok() . '&event=' . $id];
    }

    private function needsYou(int $total): array
    {
        $tok = $this->tok();
        return [
            'Items' => [
                ['Kind' => 'takedown', 'Id' => 4, 'What' => 'Reported photo: “Feast”', 'Why' => 'A minor appears', 'Who' => '',
                 'Since' => '2026-12-05 10:00:00', 'Urgent' => true, 'UrgentLabel' => 'Hiding this photo everywhere',
                 'Route' => 'Imp/queues/' . $tok . '&report=4', 'Waited' => '2 days'],
                ['Kind' => 'share', 'Id' => 9, 'What' => 'Share request: “Battle”', 'Why' => '', 'Who' => 'Dame Sender',
                 'Since' => '2026-12-06 10:00:00', 'Urgent' => false, 'UrgentLabel' => '',
                 'Route' => 'Imp/queues/' . $tok . '&share=9', 'Waited' => '1 day'],
            ],
            'Total' => $total,
            'More' => max(0, $total - 2),
            'Counts' => ['Total' => $total],
        ];
    }

    private function actions(): array
    {
        $tok = $this->tok();
        return [
            ['Key' => 'post', 'Label' => 'Make a post', 'Icon' => 'fa-wand-magic-sparkles', 'Route' => 'Imp/studio/' . $tok],
            ['Key' => 'upload', 'Label' => 'Upload photos', 'Icon' => 'fa-upload', 'Route' => 'Imp/upload/' . $tok],
        ];
    }

    /** Every second-wave block filled, as Task 71 will supply them. */
    private function fullHub(): array
    {
        $tok = $this->tok();
        return [
            'Week' => $this->weekWith(['make_image']),
            'NeedsYou' => $this->needsYou(2),
            'Actions' => $this->actions(),
            'ReportNews' => [['TakedownId' => 3, 'Title' => 'Lake photo', 'Status' => 'removed', 'StatusLabel' => 'Photo removed',
                'DecidedAt' => '2026-12-06 09:00:00', 'DayLabel' => 'Sun 6 Dec', 'Note' => 'Removed at your request.']],
            'TeamReview' => ['Due' => true, 'Reason' => 'officers_changed', 'Stale' => [['MundaneId' => 1], ['MundaneId' => 2]], 'Members' => 4,
                'Route' => 'Imp/access/' . $tok . '&review=1'],
            'Checklist' => ['Steps' => [
                ['Key' => 'team', 'Label' => 'Add your social media volunteer', 'Done' => true, 'Detail' => '', 'Route' => 'Imp/access/' . $tok],
                ['Key' => 'photos', 'Label' => 'Upload your first 10 photos', 'Done' => false, 'Detail' => '4 of 10', 'Route' => 'Imp/upload/' . $tok],
            ], 'DoneCount' => 1, 'Total' => 2],
            'Unplanned' => [$this->event(51, 'Winter Feast')],
            'FromAbove' => ['Heading' => 'From your kingdom', 'Items' => [
                ['ItemId' => 61, 'Date' => '2026-12-09', 'DayLabel' => 'Wed 9 Dec', 'Title' => 'Kingdom coronation', 'Channel' => 'facebook',
                 'ChannelIcon' => 'fab fa-facebook', 'SourceName' => 'Kingdom HQ', 'Route' => 'Imp/studio/' . $tok . '&plan=61'],
            ]],
            'Brand' => ['State' => 'ready', 'Route' => 'ImpBrand/index/' . $tok,
                'Logo' => ['Url' => '/assets/imp/brand/logo.png', 'Name' => 'Our heraldry'],
                'Swatches' => [['Hex' => '#5e2d79', 'Name' => 'Royal purple'], ['Hex' => 'red;x:1', 'Name' => 'Bad']],
                'Fonts' => ['Title' => 'Cinzel', 'Body' => 'Open Sans']],
            'Recent' => [['Module' => 'print', 'Icon' => 'fa-print', 'Title' => 'Feast flyer', 'UpdatedAt' => '2026-12-06 10:00:00',
                'DayLabel' => 'Sun 6 Dec', 'Route' => 'ImpPrint/index/' . $tok . '&design=5']],
        ];
    }

    /** The HTML after the header, so header markup never satisfies a hub assertion. */
    private function body(string $html): string
    {
        $at = strpos($html, '<div class="imp-hub"');
        $this->assertNotFalse($at, 'the hub container is rendered');
        return substr($html, $at);
    }

    // -----------------------------------------------------------------------
    // Tests: the plan's cases
    // -----------------------------------------------------------------------

    public function testThisWeekComesFirstWithOnePrimaryActionPerRow(): void
    {
        $html = $this->impRender('Imp_home.tpl', $this->homeData(['Week' => $this->weekWith(['make_image', 'post_now']), 'Actions' => $this->actions()]));
        $this->assertNotFalse(strpos($html, 'imp-hub-actions'));
        $this->assertLessThan(strpos($html, 'imp-hub-actions'), strpos($html, 'This week'));
        $this->assertSame(2, substr_count($html, 'imp-btn imp-btn-primary'));
        $this->assertStringContainsString('Post now', $html);
        $this->assertStringContainsString('Make the image', $html);
        $this->assertStringContainsString('href="' . UIR . 'ImpPlan/kit/' . $this->tok() . '&amp;item=101"', $html);
        $this->assertStringNotContainsString('data-hub-post="', $html);                       // Mark posted is offered only in Overdue rows
        $this->assertStringContainsString('Today', $html);                                      // the first row is today
        $this->assertStringContainsString('<span class="rp-sr-only">Instagram</span>', $html);   // the channel is named, not only an icon
        $this->assertStringContainsString('Sir Owner · Needs image', $html);
        $this->assertStringContainsString('Open the planner', $html);

        $overdue = $this->impRender('Imp_home.tpl', $this->homeData(['Week' => $this->weekWithOverdue()]));   // one overdue Ready post with a Secondary
        $this->assertStringContainsString('Past due', $overdue);
        $this->assertStringContainsString('<h3', $overdue);
        $this->assertStringContainsString('Overdue', $overdue);
        $this->assertStringContainsString('imp-hub-row-late', $overdue);
        $this->assertStringContainsString('Did this go out? Mark posted', $overdue);
        $this->assertSame(1, substr_count($overdue, 'data-hub-post="'));
        $this->assertStringContainsString('data-hub-post="77"', $overdue);
        $this->assertSame(1, substr_count($overdue, 'imp-btn imp-btn-primary'));              // the secondary control is not a primary button
        // The failure path's "Open" link comes from the row.
        $this->assertStringContainsString('data-open="' . UIR . 'ImpPlan/index/' . $this->tok() . '&amp;item=77"', $overdue);
        // The row's failure message is a direct child of the row (full width), not inside the action column.
        $this->assertMatchesRegularExpression('#<div class="imp-hub-do">.*?</div><p class="imp-hub-row-msg" role="alert" hidden></p></li>#s', $overdue);
    }

    public function testWithoutAPlannerTheBlockIsComingUp(): void
    {
        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData([
            'ComingUp' => [$this->event(31, 'Midwinter Revel'), $this->event(32, 'Spring Tourney')],
        ])));
        $this->assertStringContainsString('Coming up', $html);
        $this->assertStringNotContainsString('This week', $html);
        $this->assertSame(2, substr_count($html, 'Make a post'));
        $this->assertStringContainsString('Midwinter Revel', $html);
        $this->assertStringContainsString('Riverside Park', $html);
        $this->assertStringContainsString('href="' . UIR . 'Imp/studio/' . $this->tok() . '&amp;event=31"', $html);

        // No events: never an empty hub because a module is missing.
        $empty = $this->body($this->impRender('Imp_home.tpl', $this->homeData()));
        $this->assertStringContainsString('Coming up', $empty);
        $this->assertStringContainsString('No events on the calendar yet.', $empty);
        $this->assertStringContainsString('Start with a photo.', $empty);

        // Amtgard has no calendar of its own.
        $amtgard = $this->homeData();
        $amtgard['ImpScope'] = ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0, 'enabled' => true];
        $a = $this->body($this->impRender('Imp_home.tpl', $amtgard));
        $this->assertStringContainsString('Start with a photo.', $a);
        $this->assertStringNotContainsString('No events on the calendar yet.', $a);
    }

    public function testEmptyWeekOffersPlanAPost(): void
    {
        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData([
            'Week' => $this->week([], []),
            'Unplanned' => [$this->event(41, 'A'), $this->event(42, 'B')],
        ])));
        $this->assertStringContainsString('This week', $html);
        $this->assertStringContainsString('Nothing planned this week', $html);
        $this->assertMatchesRegularExpression('#<a [^>]*href="' . preg_quote(UIR, '#') . 'ImpPlan/index/' . $this->tok() . '&amp;new=1"[^>]*>[^<]*Plan a post#', $html);
        $this->assertStringContainsString('2 events coming up with nothing planned', $html);
        $this->assertStringContainsString('href="#imp-unplanned"', $html);
        $this->assertStringContainsString('id="imp-unplanned"', $html);
        $this->assertStringNotContainsString('id="imp-hub-week-more"', $html);

        $one = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['Week' => $this->week([], []), 'Unplanned' => [$this->event(41, 'A')]])));
        $this->assertStringContainsString('1 event coming up with nothing planned', $one);

        $none = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['Week' => $this->week([], [])])));
        $this->assertStringNotContainsString('href="#imp-unplanned"', $none);
    }

    public function testMembersSeeNoNeedsYouAndManagersSeeTheStrip(): void
    {
        $member = $this->body($this->impRender('Imp_home.tpl', $this->homeData()));
        $this->assertStringNotContainsString('id="imp-needs"', $member);
        $this->assertStringNotContainsString('imp-hub-strip', $member);
        $this->assertStringNotContainsString('Needs you', $member);
        // A member's payload never carries NeedsYou, but the template does not trust that either.
        $forged = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['NeedsYou' => $this->needsYou(3)])));
        $this->assertStringNotContainsString('id="imp-needs"', $forged);

        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['NeedsYou' => $this->needsYou(3), 'Actions' => $this->actions()], 'manager')));
        $this->assertMatchesRegularExpression('#<a class="imp-hub-strip" href="\#imp-needs">.*?3 waiting for your decision#s', $html);
        $this->assertStringContainsString('id="imp-needs"', $html);
        $this->assertStringContainsString('Needs you', $html);
        $this->assertStringContainsString('Reporter hidden', $html);
        $this->assertStringContainsString('from Dame Sender', $html);
        $this->assertStringContainsString('waiting 2 days', $html);
        $this->assertStringContainsString('Hiding this photo everywhere', $html);
        $this->assertStringContainsString('fa-eye-slash', $html);
        $this->assertStringContainsString('<a class="imp-btn imp-btn-secondary" href="' . UIR . 'Imp/queues/' . $this->tok() . '&amp;report=4">Review', $html);
        $this->assertStringContainsString('and 1 more in Approvals', $html);
        $this->assertStringContainsString('href="' . UIR . 'Imp/queues/' . $this->tok() . '"', $html);
        // The strip leads; Needs you follows the quick actions.
        $this->assertLessThan(strpos($html, 'id="imp-needs"'), strpos($html, 'imp-hub-actions'));
        $this->assertLessThan(strpos($html, 'imp-hub-actions'), strpos($html, 'imp-hub-strip'));

        // Nothing waiting: no strip and no block.
        $quiet = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['NeedsYou' => ['Items' => [], 'Total' => 0, 'More' => 0, 'Counts' => ['Total' => 0]]], 'manager')));
        $this->assertStringNotContainsString('imp-hub-strip', $quiet);
        $this->assertStringNotContainsString('id="imp-needs"', $quiet);
    }

    public function testEmptyBlocksAreOmitted(): void
    {
        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData()));
        foreach (['Our brand', 'Getting started', 'Recently made', 'Events with nothing planned', 'Photos you reported',
                  'Review who has Marketing access', 'From your kingdom', 'Needs you', 'imp-hub-actions'] as $h) {
            $this->assertStringNotContainsString($h, $html, $h);
        }
        $this->assertStringNotContainsString('id="imp-unplanned"', $html);
    }

    public function testNoMinorsLineIsNotOnTheHub(): void
    {
        $html = $this->impRender('Imp_home.tpl', $this->homeData($this->fullHub(), 'manager'));
        $this->assertStringNotContainsString('Photos may never show anyone under 18.', $html);
    }

    // -----------------------------------------------------------------------
    // Tests: the rest of the page contract
    // -----------------------------------------------------------------------

    public function testTheRealHubRendersForAMemberWithoutProviders(): void
    {
        $suite = new ImpSuite();
        $suite->setActor($this->memberY);
        $hub = $suite->hub($this->K, $this->Y);
        $this->assertSame(0, $hub['Status']);
        $data = $this->homeData();
        $data['Hub'] = $hub;
        $html = $this->impRender('Imp_home.tpl', $data);
        $body = $this->body($html);
        $this->assertStringContainsString('Coming up', $body);
        $this->assertStringContainsString('What do you want to do?', $body);
        $this->assertStringContainsString('Make a post', $body);
        $this->assertStringContainsString('Upload photos', $body);
        $this->assertStringNotContainsString('id="imp-needs"', $body);
        $this->assertStringNotContainsString(' title=', $html);
        $this->assertStringEndsWith('</script>', trim($html));
    }

    public function testQuickActionsAreLinksWithIcons(): void
    {
        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['Actions' => $this->actions()])));
        $this->assertStringContainsString('<nav class="imp-hub-actions imp-hub-side" aria-labelledby="imp-hub-make-title">', $html);
        $this->assertSame(2, substr_count($html, 'class="imp-hub-action"'));
        $this->assertStringContainsString('href="' . UIR . 'Imp/upload/' . $this->tok() . '"', $html);
        $this->assertStringContainsString('fas fa-upload', $html);

        // At most six, even if more arrive.
        $many = array_fill(0, 8, $this->actions()[0]);
        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['Actions' => $many])));
        $this->assertSame(6, substr_count($html, 'class="imp-hub-action"'));
    }

    public function testRowsAfterTheThirdFoldBehindShowMore(): void
    {
        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['Week' => $this->weekWith(['open', 'open', 'open', 'make_image', 'open'])])));
        $this->assertSame(2, substr_count($html, 'imp-hub-row-more'));
        $this->assertMatchesRegularExpression('#<button type="button" class="imp-btn imp-btn-link imp-hub-more" id="imp-hub-week-more" aria-expanded="false" aria-controls="imp-hub-week-list">Show 2 more</button>#', $html);
        $this->assertStringContainsString('id="imp-hub-week-list"', $html);

        $three = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['Week' => $this->weekWith(['open', 'open', 'open'])])));
        $this->assertStringNotContainsString('imp-hub-row-more', $three);
        $this->assertStringNotContainsString('id="imp-hub-week-more"', $three);

        // Overdue rows count first.
        $mixed = $this->weekWith(['open', 'open', 'open']);
        $mixed['Overdue'] = $this->weekWithOverdue()['Overdue'];
        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['Week' => $mixed])));
        $this->assertSame(1, substr_count($html, 'imp-hub-row-more'));
        $this->assertStringContainsString('Show 1 more', $html);
    }

    public function testEverySecondWaveBlockRendersInOrderWithTheSideColumnMarked(): void
    {
        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData($this->fullHub(), 'manager')));
        $order = ['imp-hub-strip', 'imp-hub-week', 'imp-hub-actions', 'id="imp-needs"', 'imp-hub-reports', 'imp-hub-team',
                  'imp-hub-checklist', 'id="imp-unplanned"', 'imp-hub-above', 'imp-hub-brand', 'imp-hub-recent'];
        $last = -1;
        foreach ($order as $needle) {
            $at = strpos($html, $needle);
            $this->assertNotFalse($at, $needle);
            $this->assertGreaterThan($last, $at, $needle . ' is in DOM order');
            $last = $at;
        }
        // Blocks 3, 6, 7 and 10 sit in the side column at 900px and up.
        foreach (['imp-hub-actions', 'imp-hub-team', 'imp-hub-checklist', 'imp-hub-brand'] as $side) {
            $this->assertMatchesRegularExpression('#class="[^"]*' . $side . '[^"]*imp-hub-side|class="[^"]*imp-hub-side[^"]*' . $side . '#', $html, $side);
        }
        $this->assertSame(4, substr_count($html, 'imp-hub-side'));

        // Report news
        $this->assertStringContainsString('Photos you reported', $html);
        $this->assertStringContainsString('Photo removed', $html);
        $this->assertStringContainsString('Removed at your request.', $html);
        $this->assertStringContainsString('data-hub-dismiss="reports"', $html);
        $this->assertStringContainsString('Got it', $html);
        $this->assertStringContainsString('href="' . UIR . 'Imp/index/' . $this->tok() . '&amp;reports=1"', $html);
        // Team review
        $this->assertStringContainsString('Review who has Marketing access', $html);
        $this->assertStringContainsString('2 members were added by people who no longer run Marketing here.', $html);
        $this->assertStringContainsString('Review the team', $html);
        // Checklist
        $this->assertStringContainsString('Getting started', $html);
        $this->assertStringContainsString('1 of 2 done', $html);
        $this->assertStringContainsString('fa-circle-check', $html);
        $this->assertStringContainsString('<span class="rp-sr-only">To do</span>', $html);
        $this->assertStringContainsString('4 of 10', $html);
        $this->assertStringContainsString('data-hub-dismiss="checklist"', $html);
        $this->assertStringContainsString('Hide this list', $html);
        // Unplanned
        $this->assertStringContainsString('Events with nothing planned', $html);
        $this->assertStringContainsString('Plan promotion', $html);
        // From above
        $this->assertStringContainsString('From your kingdom', $html);
        $this->assertStringContainsString('Kingdom HQ', $html);
        $this->assertStringContainsString('Make our version', $html);
        // Our brand: only a valid hex becomes a swatch.
        $this->assertStringContainsString('Our brand', $html);
        $this->assertStringContainsString('<img src="/assets/imp/brand/logo.png" alt="Our heraldry"', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="imp-hub-swatch" data-hex="\#5e2d79" data-tip="Copy \#5e2d79"#', $html);
        $this->assertSame(1, substr_count($html, 'class="imp-hub-swatch"'));
        $this->assertStringNotContainsString('red;x:1', $html);
        $this->assertStringContainsString('background:#5e2d79', $html);
        $this->assertStringContainsString('Cinzel', $html);
        $this->assertMatchesRegularExpression('#<a [^>]*href="/assets/imp/brand/logo\.png" download[^>]*>.*?Download logo#s', $html);
        $this->assertStringContainsString('Brand guidelines', $html);
        $this->assertMatchesRegularExpression('#role="status"[^>]*id="imp-hub-brand-status"|id="imp-hub-brand-status"[^>]*role="status"#', $html);
        // Recent
        $this->assertStringContainsString('Recently made', $html);
        $this->assertStringContainsString('Feast flyer', $html);
    }

    public function testBrandSetupAndUnsafeLogoUrl(): void
    {
        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['Brand' => ['State' => 'setup', 'Route' => 'ImpBrand/index/' . $this->tok()]], 'manager')));
        $this->assertStringContainsString('Set up your brand', $html);
        $this->assertStringContainsString('href="' . UIR . 'ImpBrand/index/' . $this->tok() . '"', $html);
        $this->assertStringNotContainsString('Download logo', $html);

        $brand = $this->fullHub()['Brand'];
        $brand['Logo']['Url'] = 'javascript:alert(1)';
        $html = $this->body($this->impRender('Imp_home.tpl', $this->homeData(['Brand' => $brand])));
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('Download logo', $html);
        $this->assertStringContainsString('Our brand', $html);
    }

    public function testTypedTextIsEscapedAndTheConfigDecodes(): void
    {
        $week = $this->weekWith(['make_image']);
        $week['Days'][0]['Title'] = '</script><b>X' . "\xC3\x28";
        $week['Days'][0]['Owner'] = 'A & "B"';
        $data = $this->homeData(['Week' => $week]);
        $data['ImpScope']['name'] = '</script><b>X' . "\xC3\x28";
        $html = $this->impRender('Imp_home.tpl', $data);
        $this->assertStringNotContainsString('</script><b>X', $html);
        $this->assertStringContainsString('&lt;/script&gt;&lt;b&gt;X', $html);
        $this->assertStringContainsString('A &amp; &quot;B&quot;', $html);
        $c = $this->impConfig($html);
        $this->assertSame(['uir', 'csrf', 'scope', 'scopeName', 'role'], array_keys($c));
        $this->assertSame(UIR, $c['uir']);
        $this->assertSame('csrf-token-x', $c['csrf']);
        $this->assertSame($this->tok(), $c['scope']);
        $this->assertSame('member', $c['role']);
        $this->assertStringStartsWith('</script><b>X', $c['scopeName']);
    }

    public function testStylesAndScriptsLoadInOrderAndTheRootCloses(): void
    {
        $html = $this->impRender('Imp_home.tpl', $this->homeData());
        $this->assertStringContainsString('revised-frontend/style/imp-hub.css?v=', $html);
        $cfg = strpos($html, 'window.ImpConfig');
        $rev = strpos($html, 'script/revised.js');
        $api = strpos($html, 'script/imp/imp-api.js');
        $hub = strpos($html, 'script/imp/imp-hub.js');
        $shell = strpos($html, 'script/imp/imp-shell.js');
        foreach ([$cfg, $rev, $api, $hub, $shell] as $at) {
            $this->assertNotFalse($at);
        }
        $this->assertTrue($shell < $cfg && $cfg < $rev && $rev < $api && $api < $hub);
        $this->assertSame(1, substr_count($html, '<div class="rp-root imp-root"'));
        // Every button and link in the hub body is a real control (no bare spans with handlers).
        $this->assertStringNotContainsString('onclick=', $html);
    }

    public function testARefusedHubShowsItsErrorAndNoBlocks(): void
    {
        $data = $this->homeData();
        $data['Hub'] = ['Status' => 3, 'Error' => 'You do not have access to these Marketing tools.'];
        $html = $this->body($this->impRender('Imp_home.tpl', $data));
        $this->assertStringContainsString('You do not have access to these Marketing tools.', $html);
        $this->assertStringNotContainsString('Coming up', $html);
        $this->assertStringNotContainsString('imp-hub-actions', $html);
    }

    public function testARefusalAlwaysOffersAWayOn(): void
    {
        $lost = $this->impRender('Imp_denied.tpl', ['Error' => 'This item is no longer available.']);
        $this->assertStringContainsString('Go to Marketing home', $lost);
        $this->assertStringNotContainsString('rp-btn-ghost', $lost, 'white on white here');
        $player = $this->impRender('Imp_denied.tpl', ['Error' => 'Ask an officer.', 'ImpNoAccess' => true, 'ImpCanDonate' => true]);
        $this->assertStringContainsString('Imp/donate', $player);
        $this->assertStringNotContainsString('Go to Marketing home', $player);
        $none = $this->impRender('Imp_denied.tpl', ['Error' => 'Ask an officer.', 'ImpNoAccess' => true, 'ImpCanDonate' => false]);
        $this->assertStringNotContainsString('<a ', $none);
    }
}
