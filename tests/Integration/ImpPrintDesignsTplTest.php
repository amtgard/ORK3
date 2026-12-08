<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Print Studio Designs page (ImpPrint_designs.tpl, Task 52): the scope's
 * saved designs as a DataTable (cards under 600px) whose thumbnails are drawn
 * in the browser from each design's doc, with Open, Duplicate, Rename and
 * Delete; Rename and Delete only where the row's Can allows. The hidden
 * confirm-row templates hold the copy the script fills. Rendered from fixture
 * data shaped as Controller_ImpPrint::designs sets it; no database.
 */
final class ImpPrintDesignsTplTest extends TestCase
{
    use ImpTplRender;

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
    }

    /** One ImpDesign::listFor() row; $over replaces keys (Can merges). */
    private function designRow(array $over = []): array
    {
        $row = [
            'DesignId' => 41,
            'Name' => 'Spring War poster',
            'Job' => 'event_poster',
            'Product' => 'tabloid',
            'Layout' => 'photo_hero',
            'EventId' => 5,
            'EventName' => 'Spring War',
            'IsTemplate' => false,
            'UpdatedAt' => '2026-11-30 14:05:00',
            'UpdatedBy' => 'Sir Bob',
            'Rev' => 3,
            'Doc' => ['v' => 1, 'job' => 'event_poster', 'product' => 'tabloid', 'layout' => 'photo_hero', 'photos' => [['id' => 12]]],
            'Can' => ['Rename' => true, 'Delete' => true, 'Template' => false],
        ];
        if (isset($over['Can'])) {
            $over['Can'] += $row['Can'];
        }
        return $over + $row;
    }

    /** The data Controller_ImpPrint::designs hands the template for $role at park 7 (kingdom 3). */
    private function designsData(string $role, array $designs): array
    {
        $scope = ['kingdom_id' => 3, 'park_id' => 7, 'token' => 'p7'];
        $urls = ['home' => 'Imp/home/p7', 'library' => 'Imp/index/p7', 'print' => 'ImpPrint/index/p7', 'brand' => 'ImpBrand/index/p7'];
        $nav = [];
        foreach ($urls as $key => $route) {
            $nav[] = ['key' => $key, 'label' => ucfirst($key), 'icon' => 'fa-house', 'route' => $route, 'current' => $key === 'print', 'count' => 0];
        }
        return [
            'ImpScope' => $scope + ['name' => 'Ambient Forest', 'enabled' => true],
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpShell' => [
                'Module' => ['key' => 'print', 'label' => 'Print Studio', 'title' => 'Print Studio', 'icon' => 'fa-print'],
                'Page' => 'designs', 'PageTitle' => 'Designs · Print Studio · Marketing', 'Nav' => $nav,
                'Subnav' => [
                    ['key' => 'make', 'label' => 'Make', 'icon' => 'fa-print', 'route' => 'ImpPrint/index/p7', 'current' => false],
                    ['key' => 'designs', 'label' => 'Designs', 'icon' => 'fa-folder-open', 'route' => 'ImpPrint/designs/p7', 'current' => true],
                ],
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'print', 'HelpTitle' => 'Print Studio', 'HelpRelease' => false,
                'ShowRule' => false, 'Urls' => $urls,
            ],
            'ImpScopes' => [],
            'ImpPending' => null,
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
            'Designs' => $designs,
        ];
    }

    /** window.ImpConfig, decoded; fails when it is missing or not valid JSON. */
    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m), 'window.ImpConfig is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /** The <tr> for design $id. */
    private function rowHtml(string $html, int $id): string
    {
        $this->assertSame(1, preg_match('#<tr[^>]*data-id="' . $id . '"[^>]*>.*?</tr>#s', $html, $m), "row {$id}");
        return $m[0];
    }

    // -----------------------------------------------------------------------

    public function testDesignsPageListsDesignsAndHidesActionsTheViewerMayNotTake(): void
    {
        $html = $this->impRender('ImpPrint_designs.tpl', $this->designsData('member', [
            $this->designRow(['Can' => ['Rename' => false, 'Delete' => false]]),
            $this->designRow(['DesignId' => 42, 'Name' => 'Recruiting flyer', 'Job' => 'recruit', 'EventId' => 0, 'EventName' => '', 'Product' => 'letter']),
        ]));
        $this->assertStringContainsString('imp-print-designs.js', $html);
        $this->assertStringContainsString('"Rename":false', $html);
        $this->assertStringNotContainsString('<img', $html);                                  // thumbnails are drawn, never stored

        $theirs = $this->rowHtml($html, 41);
        $this->assertStringContainsString('Spring War poster', $theirs);
        $this->assertStringContainsString('data-act="open"', $theirs);
        $this->assertStringContainsString('ImpPrint/index/p7&amp;design=41', $theirs);
        $this->assertStringContainsString('data-act="duplicate"', $theirs);
        $this->assertStringNotContainsString('data-act="rename"', $theirs);
        $this->assertStringNotContainsString('data-act="delete"', $theirs);
        $this->assertStringContainsString('<canvas', $theirs);

        $mine = $this->rowHtml($html, 42);
        $this->assertStringContainsString('data-act="rename"', $mine);
        $this->assertStringContainsString('data-act="delete"', $mine);
    }

    public function testColumnsAndHumanDates(): void
    {
        $html = $this->impRender('ImpPrint_designs.tpl', $this->designsData('manager', [
            $this->designRow(),
            $this->designRow(['DesignId' => 42, 'Job' => 'recruit', 'EventId' => 0, 'EventName' => '', 'Product' => 'letter']),
        ]));
        $this->assertSame(1, preg_match('#<table[^>]*id="impp-designs"[^>]*>#', $html, $t));
        $this->assertStringContainsString('imp-dt', $t[0], 'the shared table class stacks rows into cards under 600px');
        foreach (['Name', 'Made for', 'Size', 'Changed', 'By'] as $h) {
            $this->assertMatchesRegularExpression('#<th[^>]*>' . preg_quote($h, '#') . '</th>#', $html, $h);
        }
        $event = $this->rowHtml($html, 41);
        $this->assertStringContainsString('Spring War', $event);
        $this->assertStringContainsString('Tabloid poster', $event);
        $this->assertStringContainsString('Nov 30, 2026', $event);
        $this->assertStringContainsString('data-order="2026-11-30 14:05:00"', $event);
        $this->assertStringContainsString('Sir Bob', $event);
        $this->assertStringContainsString('data-label="Changed"', $event);
        $recruit = $this->rowHtml($html, 42);
        $this->assertStringContainsString('Recruit for my park', $recruit, 'with no event, Made for names the job');
        $this->assertStringContainsString('Letter flyer', $recruit);
        $this->assertStringNotContainsString(' title="', $html, 'tooltips use data-tip');
    }

    public function testATemplateRowSaysSo(): void
    {
        $html = $this->impRender('ImpPrint_designs.tpl', $this->designsData('manager', [$this->designRow(['IsTemplate' => true])]));
        $this->assertStringContainsString('Template', $this->rowHtml($html, 41));
    }

    public function testSubNavNowHasMakeAndDesigns(): void
    {
        ImpSuite::setProviders(null);
        $this->assertTrue(class_exists('ImpPrint'));
        $this->assertSame(['make', 'designs'], array_keys(ImpSuite::module('print')['pages']));
        $this->assertSame(['label' => 'Designs', 'icon' => 'fa-folder-open', 'route' => 'ImpPrint/designs'], ImpPrint::SUITE_PAGES['designs']);
    }

    public function testEmptyStateOffersMakeAFlyer(): void
    {
        $html = $this->impRender('ImpPrint_designs.tpl', $this->designsData('member', []));
        $this->assertStringContainsString('No designs yet', $html);
        $this->assertStringContainsString('href="' . htmlspecialchars(UIR, ENT_QUOTES) . 'ImpPrint/index/p7"', $html);
        $this->assertStringNotContainsString('id="impp-designs"', $html, 'no empty table');
    }

    public function testTheConfirmTemplatesHoldTheirCopy(): void
    {
        $html = $this->impRender('ImpPrint_designs.tpl', $this->designsData('member', [$this->designRow()]));
        $this->assertStringContainsString('Use the next occurrence of this event', $html);
        $this->assertStringContainsString('It leaves the Designs list for everyone.', $html);
        $this->assertStringContainsString('>Keep<', $html);
        $this->assertStringContainsString('<template id="imppd-dup-tpl">', $html);
        $this->assertStringContainsString('<template id="imppd-del-tpl">', $html);
    }

    public function testScriptsLoadInOrder(): void
    {
        $html = $this->impRender('ImpPrint_designs.tpl', $this->designsData('member', [$this->designRow()]));
        $order = array_map(fn ($f) => strpos($html, $f), ['jquery.dataTables.min.js', 'imp-core.js', 'imp-api.js', 'imp-print-core.js', 'imp-print-paint.js', 'imp-print-designs.js']);
        $this->assertNotContains(false, $order, 'every script is loaded');
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
        $this->assertSame(1, substr_count($html, 'imp-brand-core.js'));
        $this->assertStringContainsString('imp-print.css', $html);
    }

    public function testTheConfigIsScriptSafe(): void
    {
        $data = $this->designsData('member', [$this->designRow(['Name' => "</script><b>X \xC3\x28 poster"])]);
        $html = $this->impRender('ImpPrint_designs.tpl', $data);
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->config($html);
        $this->assertStringContainsString('</script><b>X', $c['designs'][0]['Name']);
        $this->assertSame('p7', $c['scope']);
        $this->assertSame('csrf-token-x', $c['csrf']);
        $this->assertSame(['Rename' => true, 'Delete' => true, 'Template' => false], $c['designs'][0]['Can']);
    }
}
