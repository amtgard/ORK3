<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Image Studio's export row (Plan Ruling P21) and the studio-to-studio
 * handoff (suite spec §7.5): Download is the row's one primary button and
 * stays outside the More list; the in-page More disclosure controls the list
 * that holds the rest, "Make a flyer from this" included; both studios load
 * imp-handoff.js before their own script.
 */
final class ImpStudioExportsTplTest extends TestCase
{
    use ImpOrgFixture;
    use ImpTplRender;

    private const NOT_SHIPPED = ['planner' => null, 'print' => null, 'press' => null, 'brand' => null];

    private int $K = 0;

    private int $Y = 0;

    private int $memberY = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        ImpSuite::setProviders(self::NOT_SHIPPED);
        $this->K = $this->kingdom('impSxK');
        $this->Y = $this->park($this->K, 'impSxY');
        $this->memberY = $this->player('impSxMY', $this->Y, $this->K);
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

    private function studioHtml(): string
    {
        $a = new ImpAccess();
        $scope = $a->resolveScope(ImpAccess::scopeToken($this->K, $this->Y));
        $this->assertNotNull($scope);
        $scope += ['enabled' => $a->isEnabled($this->K, $this->Y)];
        $suite = new ImpSuite();
        $suite->setActor($this->memberY);
        $shell = $suite->page($scope, 'member', false, 'image', 'studio');

        return $this->impRender('Imp_studio.tpl', [
            'ImpScope' => $scope,
            'ImpRole' => 'member',
            'ImpIsAdmin' => false,
            'ImpShell' => $shell,
            'ImpScopes' => $shell['Scopes'],
            'ImpPending' => $shell['Pending'],
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
            'Photo' => null,
            'EventId' => 0,
            'Badge' => '/assets/heraldry/park/00001.png',
            'UpcomingEvents' => [],
            'Wordmark' => ['Rank' => 'Barony of', 'Name' => 'Impy'],
            'SizeKey' => '',
        ]);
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

    public function testTheMoreButtonIsAnInPageDisclosure(): void
    {
        $x = $this->xpath($this->studioHtml());
        $more = $x->query('//*[@id="imp-exports-more"]');
        $this->assertSame(1, $more->length);
        $b = $more->item(0);
        $this->assertInstanceOf(DOMElement::class, $b);
        $this->assertSame('button', $b->nodeName);
        $this->assertSame('button', $b->getAttribute('type'));
        $this->assertSame('false', $b->getAttribute('aria-expanded'));
        $this->assertSame('imp-exports-more-list', $b->getAttribute('aria-controls'));
        $this->assertSame(1, $x->query('//*[@id="imp-exports-more-list"]')->length);
        $this->assertSame(0, $x->query('//*[' . self::cls('imp-exports') . ']//select')->length, 'More is not a native select');
        $this->assertSame(1, $x->query('//*[' . self::cls('imp-exports') . ']//*[@id="imp-exports-more"]')->length);
    }

    public function testMakeAFlyerSitsInTheMoreListAndDownloadDoesNot(): void
    {
        $x = $this->xpath($this->studioHtml());
        $this->assertSame(1, $x->query('//*[@id="imp-exports-more-list"]//*[@id="imp-make-flyer"]')->length);
        $this->assertSame(1, $x->query('//*[@id="imp-make-flyer"]')->length);
        $this->assertSame('button', $x->query('//*[@id="imp-make-flyer"]')->item(0)->nodeName);
        $this->assertStringContainsString('Make a flyer from this', $x->query('//*[@id="imp-make-flyer"]')->item(0)->textContent);
        $this->assertSame(0, $x->query('//*[@id="imp-exports-more-list"]//*[@id="imp-dl"]')->length);
        $this->assertSame(1, $x->query('//*[' . self::cls('imp-exports') . ']//*[@id="imp-dl"]')->length);
        // The rest of the row lives in the list.
        foreach (['imp-dl-all', 'imp-share', 'imp-share-now', 'imp-copy-caption'] as $id) {
            $this->assertSame(1, $x->query('//*[@id="imp-exports-more-list"]//*[@id="' . $id . '"]')->length, $id);
        }
    }

    public function testDownloadIsTheRowsOnlyPrimaryButton(): void
    {
        $x = $this->xpath($this->studioHtml());
        $prim = $x->query('//*[' . self::cls('imp-exports') . ']//*[' . self::cls('imp-btn-primary') . ']');
        $this->assertSame(1, $prim->length);
        $this->assertSame('imp-dl', $prim->item(0)->getAttribute('id'));
    }

    public function testHistoryBarIsTheCanvasPanelHead(): void
    {
        $x = $this->xpath($this->studioHtml());
        $bar = $x->query('//*[@id="imp-stage-bar"]');
        $this->assertSame(1, $bar->length);
        // The bar itself is no longer the group; the title comes first, then the history group.
        $this->assertSame('', $bar->item(0)->getAttribute('role'));
        $this->assertSame('imp-stage-title', $x->query('//*[@id="imp-stage-bar"]/*[1]')->item(0)->getAttribute('id'));
        $hist = $x->query('//*[@id="imp-stage-bar"]/*[' . self::cls('imp-stage-hist') . '][@role="group"][@aria-label="Edit history"]');
        $this->assertSame(1, $hist->length);
        foreach (['imp-undo', 'imp-redo', 'imp-reset-all'] as $id) {
            $this->assertSame(1, $x->query('//*[' . self::cls('imp-stage-hist') . ']//*[@id="' . $id . '"]')->length, $id);
        }
        // Undo and Redo are icon-only (words kept for screen readers); Reset all keeps its label.
        foreach (['imp-undo', 'imp-redo'] as $id) {
            $this->assertSame(1, $x->query('//*[@id="' . $id . '"][' . self::cls('imp-btn-icon') . ']/*[' . self::cls('imp-btn-label') . ']')->length, $id);
        }
        $this->assertSame('Reset all', $x->query('//*[@id="imp-reset-all"]')->item(0)->getAttribute('aria-label'));
    }

    public function testStudioFrameHasTheCompactPieces(): void
    {
        $html = $this->studioHtml();
        $x = $this->xpath($html);
        $hint = $x->query('//*[@id="imp-canvas-hint"]');
        $this->assertSame(1, $hint->length);
        $this->assertSame(1, $x->query('//*[@id="imp-canvas-hint"]/*[' . self::cls('imp-canvas-hint-keys') . ']')->length);
        $this->assertSame('Every size', trim($x->query('//*[@id="imp-sizes-h"]')->item(0)->textContent));
        // "Add photos" is the foot of the strip, a guarded link to this scope's upload page.
        $add = $x->query('//*[' . self::cls('imp-strip') . ']//a[' . self::cls('imp-strip-add') . '][@data-imp-guard]');
        $this->assertSame(1, $add->length);
        $this->assertStringContainsString('Imp/upload/', $add->item(0)->getAttribute('href'));
        // Style and Alt text start an inspector group.
        $this->assertSame(2, $x->query('//*[' . self::cls('imp-tool-gap') . ']')->length);
        $this->assertSame(2, $x->query('//*[' . self::cls('imp-tool-gap') . ']/button[@id="imp-t-style" or @id="imp-t-alt"]')->length);
    }

    public function testWordsComeFirstAndTheLookIsUnderStyle(): void
    {
        $x = $this->xpath($this->studioHtml());
        $this->assertSame('imp-t-words', $x->query('//*[' . self::cls('imp-tool-btn') . ']')->item(0)->getAttribute('id'));
        // Every text field, the headline included, is in Words.
        foreach (['title', 'when', 'place', 'subtitle', 'eyebrow', 'award', 'rank', 'date'] as $f) {
            $this->assertSame(1, $x->query('//*[@id="imp-p-words"]//label[@for="imp-f-' . $f . '"]')->length, $f);
            $this->assertSame(1, $x->query('//*[@id="imp-p-words"]//input[@id="imp-f-' . $f . '"]')->length, $f);
        }
        foreach (['color', 'font', 'shield', 'look', 'border'] as $t) {
            $this->assertSame(1, $x->query('//*[@id="imp-style-tools"][@hidden]//button[@id="imp-t-' . $t . '"]')->length, $t);
        }
        // The start screen is what shows until a post is open.
        $this->assertSame(1, $x->query('//*[@id="imp-studio"][' . self::cls('is-starting') . ']')->length);
        $this->assertSame(1, $x->query('//*[@id="imp-stage-empty"]//*[@id="imp-start-grid"]')->length);
    }

    public function testBothStudiosLoadTheHandoffBeforeTheirScript(): void
    {
        $html = $this->studioHtml();
        $this->assertSame(1, substr_count($html, 'imp/imp-handoff.js'));
        $this->assertLessThan(strpos($html, 'imp/imp-studio.js'), strpos($html, 'imp/imp-handoff.js'));
        $this->assertStringNotContainsString(' title="', $html);

        $print = (string) file_get_contents(DIR_TEMPLATE . 'revised-frontend/ImpPrint_index.tpl');
        $this->assertSame(1, substr_count($print, "'imp/imp-handoff.js'"));
        $this->assertLessThan(strpos($print, "'imp/imp-print-studio.js'"), strpos($print, "'imp/imp-handoff.js'"));
    }
}
