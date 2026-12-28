<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Photo Library's photo panel offers "Make a flyer" beside "Make a post"
 * (spec §5.2). The panel is drawn by imp-library.js, so this is a source
 * contract: the link comes from the Marketing shell (ImpShell.url('print')),
 * never from a hardcoded Print Studio route, and it follows the same CanPost
 * guard as "Make a post".
 */
final class ImpLibraryPrintTplTest extends TestCase
{
    private function js(): string
    {
        return (string) file_get_contents(DIR_TEMPLATE . 'revised-frontend/script/imp/imp-library.js');
    }

    public function testLibraryBuildsTheFlyerLinkFromTheShellOnly(): void
    {
        $js = $this->js();
        $this->assertStringContainsString("ImpShell.url('print'", $js);
        $this->assertStringContainsString('Make a flyer', $js);
        $this->assertStringNotContainsString('ImpPrint/index', $js); // no hardcoded module URL
    }

    public function testTheFlyerLinkIsGuardedLikeMakeAPost(): void
    {
        $js = $this->js();
        $this->assertStringContainsString('p.CanPost', $js);
        $this->assertMatchesRegularExpression('/imp-btn imp-btn-secondary[^\n]*data-imp-guard[^\n]*\n?[^\n]*Make a flyer|data-imp-guard[\s\S]{0,400}Make a flyer/', $js);
    }

    public function testTheDetailActionsAreTwoTiersAndReportStaysVisible(): void
    {
        $js = $this->js();
        $this->assertStringContainsString('imp-actions-make', $js);
        $this->assertStringContainsString('imp-actions-manage', $js);
        $this->assertMatchesRegularExpression('/imp-btn imp-btn-quiet imp-btn-sm" data-act="report"/', $js);
        $this->assertMatchesRegularExpression('/imp-btn imp-btn-danger-quiet imp-btn-sm" data-act="takedown"/', $js);
    }

    public function testMyReportsIsAViewThatHidesTheLibrary(): void
    {
        $js = $this->js();
        $this->assertStringContainsString('els.lib.hidden = open', $js);
        $this->assertStringContainsString('Back to Browse', $js);
    }

    public function testTheLibraryPageStillLoadsTheShellBeforeTheLibraryScript(): void
    {
        $tpl = (string) file_get_contents(DIR_TEMPLATE . 'revised-frontend/Imp_index.tpl');
        // The shared header prints imp-shell.js, so it has to come first.
        $header = strpos($tpl, "include __DIR__ . '/Imp_header.tpl'");
        $library = strpos($tpl, 'imp/imp-library.js');
        $this->assertNotFalse($header);
        $this->assertNotFalse($library);
        $this->assertLessThan($library, $header);
        $this->assertStringContainsString('imp/imp-shell.js', (string) file_get_contents(DIR_TEMPLATE . 'revised-frontend/Imp_header.tpl'));
    }
}
