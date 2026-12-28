<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Print Studio's "Share on our Downloads page" seam (Task 83; spec §5.5, §7.6):
 * ImpPrint_index.tpl loads imp-press-publish.js only when the Press Kit is
 * shipped and open in this scope (the shell's Urls has 'press', as
 * ImpSuite::page() builds it from the registry), and imp-print-studio.js
 * reaches the Press Kit only through ImpPressPublish.open(), passing the
 * saved design's id and rev, with the button gated on ImpShell.isDirty().
 * Rendered from fixture data shaped as Controller_ImpPrint::index sets it;
 * no database.
 */
final class ImpPrintPublishTplTest extends TestCase
{
    use ImpTplRender;

    protected function setUp(): void
    {
        // The Press Kit counts as shipped unless a test says otherwise.
        ImpSuite::setProviders(['press' => new stdClass()]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
    }

    /** The data Controller_ImpPrint::index hands the template, with the nav built from the registry. */
    private function printPageData(string $role): array
    {
        $scope = ['kingdom_id' => 3, 'park_id' => 7, 'token' => 'p7', 'name' => 'Ambient Forest', 'enabled' => true];
        $nav = ImpSuite::buildNav($scope, $role, false, ImpSuite::shippedKeys(), [], 'print', 'make');
        return [
            'ImpScope' => $scope,
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpShell' => [
                'Module' => ['key' => 'print', 'label' => 'Print Studio', 'title' => 'Print Studio', 'icon' => 'fa-print'],
                'Page' => 'make', 'PageTitle' => 'Print Studio · Marketing', 'Nav' => $nav['Nav'], 'Subnav' => $nav['Subnav'],
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'print', 'HelpTitle' => 'Print Studio', 'HelpRelease' => false,
                'ShowRule' => true, 'Urls' => array_column($nav['Nav'], 'route', 'key'),
            ],
            'ImpScopes' => [],
            'ImpPending' => null,
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
            'Print' => [
                'Token' => 'p7',
                'Level' => 'park',
                'Wordmark' => ['Rank' => 'Barony of', 'Name' => 'Ambient Forest'],
                'QrEnv' => ['PublicHost' => 'ork.amtgard.com', 'IsTestServer' => false],
                'Open' => ['design' => 0, 'template' => 0, 'job' => '', 'event' => 0, 'detail' => 0, 'photo' => 0,
                    'product' => '', 'occ' => 0, 'from' => ''],
                'Jobs' => ImpPrint::JOBS,
                'Products' => ImpPrint::PRODUCTS,
                'Layouts' => ImpPrint::LAYOUTS,
            ],
        ];
    }

    private function studioJs(): string
    {
        return (string) file_get_contents(DIR_UI . 'template/revised-frontend/script/imp/imp-print-studio.js');
    }

    // -----------------------------------------------------------------------

    public function testPublishScriptLoadsOnlyWhenPressKitIsShipped(): void
    {
        $html = $this->impRender('ImpPrint_index.tpl', $this->printPageData('member'));
        $this->assertStringContainsString('imp-press-publish.js', $html);
        $this->assertStringContainsString('imp-press.css', $html);
        $this->assertStringContainsString('id="impp-publish"', $html);
        $this->assertStringContainsString('Share on our Downloads page', $html);
        $this->assertStringContainsString('Save the design first.', $html);
        // Loaded after the API it needs and before the studio that calls it.
        $this->assertLessThan(strpos($html, 'imp-press-publish.js'), strpos($html, 'imp/imp-api.js'));
        $this->assertLessThan(strpos($html, 'imp-print-studio.js'), strpos($html, 'imp-press-publish.js'));

        ImpSuite::setProviders(['press' => null]);
        $html = $this->impRender('ImpPrint_index.tpl', $this->printPageData('member'));
        $this->assertStringNotContainsString('imp-press-publish.js', $html);
        $this->assertStringNotContainsString('imp-press.css', $html);
        $this->assertStringNotContainsString('id="impp-publish"', $html);
    }

    public function testStudioUsesTheShellAndThePublishInterfaceOnly(): void
    {
        $js = $this->studioJs();
        $this->assertStringContainsString('ImpPressPublish.open(', $js);
        $this->assertStringNotContainsString('ImpPressAjax/', $js);
        $this->assertStringContainsString("url('press'", $js, 'the button shows only when ImpShell.url(\'press\') is not empty');
    }

    public function testPublishPassesTheSavedRevAndWaitsForASave(): void
    {
        $js = $this->studioJs();
        $at = strpos($js, 'ImpPressPublish.open(');
        $this->assertNotFalse($at);
        $call = substr($js, $at, 600);
        $this->assertMatchesRegularExpression('/\brev:\s*/', $call, 'the saved rev goes to the sheet');
        $this->assertMatchesRegularExpression('/\bdesignId:\s*/', $call);
        $this->assertStringContainsString('getPdf:', $call);
        // The enable rule reads the shell's dirty state.
        $this->assertSame(1, preg_match('/function flyerSaved\(\)\s*\{(.*?)\n    \}/s', $js, $m), 'flyerSaved() is the enable rule');
        $this->assertStringContainsString('Shell.isDirty()', $m[1]);
        $this->assertStringContainsString('isDirty()', $m[1]);
        // The PDF is the home-mode PDF from the normal export path.
        $this->assertSame(1, preg_match('/function publishPdf\(\)\s*\{(.*?)\n    \}/s', $js, $m2));
        $this->assertStringContainsString('exportFile(', $m2[1]);
        $this->assertStringContainsString("mode: 'home'", $m2[1]);
    }
}
