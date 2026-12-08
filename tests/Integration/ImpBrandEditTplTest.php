<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The managers' half of the brand page (ImpBrand_index.tpl, B-M2, B-M3,
 * B-M5, B-M11): only managers get imp-brand-edit.js, the guided-setup
 * banner frame, the mark-upload frame (with the attestation, upload off until
 * it is ticked) and the two Share switches. Rendered from fixture data shaped
 * as Controller_ImpBrand::index sets it; no database.
 */
final class ImpBrandEditTplTest extends TestCase
{
    use ImpTplRender;

    private const ATTEST = 'This is not a photograph of people.';

    /** A small resolved brand (brand-design §5) for park p7 in kingdom k3. */
    private function brand(string $token = 'p7'): array
    {
        return [
            'v' => 1,
            'scope' => ['token' => $token, 'level' => 'park', 'name' => 'Ambient Forest', 'rank' => 'Barony of',
                'fullName' => 'Barony of Ambient Forest', 'shortName' => 'Ambient Forest'],
            'etag' => 'b-0123456789abcdef',
            'updated' => '2026-12-01',
            'own' => ['any' => false, 'palette' => false, 'fonts' => false, 'marks' => false, 'words' => false, 'voice' => false],
            'palette' => [['key' => 'c1', 'name' => 'Royal Purple', 'hex' => '#5e2d79', 'rgb' => [94, 45, 121], 'role' => 'primary',
                'print' => '', 'text' => '#ffffff', 'contrast' => 9.1, 'metal' => false, 'hard' => false, 'from' => 'k3']],
            'fill' => ['mode' => 'solid', 'c1' => '#5e2d79', 'c2' => '', 'dir' => 'across', 'stops' => ['#5e2d79'], 'angle' => 90, 'from' => 'k3'],
            'fonts' => ['title' => ['key' => 'cinzel', 'label' => 'Cinzel', 'from' => 'k3'],
                'body' => ['key' => 'open-sans', 'label' => 'Open Sans', 'from' => 'default'], 'note' => '', 'noteFrom' => ''],
            'marks' => [],
            'words' => ['taglines' => [], 'hashtags' => [], 'handles' => [], 'alsoTag' => [], 'website' => '', 'websiteFrom' => '',
                'about' => [], 'requiredLines' => []],
            'voice' => ['words' => [], 'notes' => [], 'rules' => []],
            'sources' => [$token => 'Barony of Ambient Forest', 'k3' => 'Kingdom of the Celestial Kingdom', 'a' => 'Amtgard', 'default' => 'ORK default'],
            'public' => ['on' => false, 'listed' => false, 'url' => ''],
            'lastChange' => null,
        ];
    }

    /** The data Controller_ImpBrand::index hands the template for $role at park 7 (kingdom 3). */
    private function brandPageData(string $role, array $public = ['on' => false, 'listed' => false, 'url' => '']): array
    {
        $brand = $this->brand();
        $brand['public'] = $public;
        $isManager = $role === 'manager';
        $urls = ['home' => 'Imp/home/p7', 'library' => 'Imp/index/p7', 'brand' => 'ImpBrand/index/p7'];
        $nav = [];
        foreach ($urls as $key => $route) {
            $nav[] = ['key' => $key, 'label' => ucfirst($key), 'icon' => 'fa-house', 'route' => $route, 'current' => $key === 'brand', 'count' => 0];
        }
        return [
            'ImpScope' => ['kingdom_id' => 3, 'park_id' => 7, 'token' => 'p7', 'name' => 'Ambient Forest', 'enabled' => true],
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpShell' => [
                'Module' => ['key' => 'brand', 'label' => 'Brand', 'title' => 'Brand Guidelines', 'icon' => 'fa-palette'],
                'Page' => 'main', 'PageTitle' => 'Brand Guidelines · Marketing', 'Nav' => $nav, 'Subnav' => [],
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'brand', 'HelpTitle' => 'Brand', 'HelpRelease' => false,
                'ShowRule' => false, 'Urls' => $urls,
            ],
            'ImpScopes' => [],
            'ImpPending' => null,
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => $brand,
            'Brand' => $brand,
            'BrandOwn' => $isManager ? ['shortName' => '', 'palette' => [], 'marks' => [], 'about' => ['one' => '', 'short' => '', 'long' => ''],
                'public' => $public] : null,
            'BrandQr' => null,
            'BrandAboutDraft' => $isManager ? ['base' => 'Barony of Ambient Forest is an Amtgard park.', 'loaner' => ' Loaner gear is available.'] : null,
            'BrandStarterRules' => [],
        ];
    }

    private function editJs(): string
    {
        return (string) file_get_contents(DIR_UI . 'template/revised-frontend/script/imp/imp-brand-edit.js');
    }

    // -----------------------------------------------------------------------

    public function testOnlyManagersGetTheEditorAndTheShareSwitch(): void
    {
        $member = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('member'));
        $manager = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('manager'));
        foreach (['imp-brand-edit.js', 'id="imp-brand-public-on"', 'id="imp-brand-public-listed"', 'id="imp-brand-setup"', 'id="imp-brand-markup-tpl"'] as $s) {
            $this->assertStringNotContainsString($s, $member, $s);
            $this->assertStringContainsString($s, $manager, $s);
        }
        $this->assertStringContainsString('Share our brand page', $manager);
        $this->assertStringContainsString('Show a Brand link on our profile', $manager);
        $this->assertStringNotContainsString('Share our brand page', $member);
    }

    public function testTheMarkUploadCarriesTheAttestationAndStartsDisabled(): void
    {
        $this->assertSame(ImpBrand::MARK_ATTEST, self::ATTEST, 'the template prints the lib attestation verbatim');
        $manager = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('manager'));
        $member = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('member'));
        $this->assertStringContainsString(self::ATTEST, $manager);
        $this->assertStringNotContainsString(self::ATTEST, $member);
        $this->assertMatchesRegularExpression('/<input[^>]*type="checkbox"[^>]*data-markup="attest"[^>]*required/', $manager);
        $this->assertMatchesRegularExpression('/<input[^>]*type="file"[^>]*data-markup="file"[^>]*\sdisabled/', $manager);
        $this->assertMatchesRegularExpression('/<button[^>]*data-markup="upload"[^>]*\sdisabled/', $manager);
        $this->assertStringContainsString('Logos and heraldry only. Photos go in the Photo Library. Only upload marks your group has the right to use.', $manager);
        $this->assertMatchesRegularExpression('/accept="image\/png,image\/jpeg,image\/webp"/', $manager);
    }

    public function testSetupBannerFrameStartsHiddenForTheScriptToOpen(): void
    {
        $html = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('manager'));
        $this->assertMatchesRegularExpression('/<section[^>]*id="imp-brand-setup"[^>]*hidden/', $html);
        $this->assertMatchesRegularExpression('/id="imp-brand-setup"[^>]*aria-labelledby="imp-brand-setup-h"/', $html);
        // The banner sits before the guide's sections.
        $this->assertLessThan(strpos($html, 'data-brand-sec="colors"'), strpos($html, 'id="imp-brand-setup"'));
    }

    public function testTheShareSwitchesShowTheSavedState(): void
    {
        $off = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('manager'));
        $this->assertMatchesRegularExpression('/<input[^>]*id="imp-brand-public-on"[^>]*role="switch"/', $off);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="imp-brand-public-on"[^>]*checked/', $off);
        $this->assertMatchesRegularExpression('/<input[^>]*id="imp-brand-public-listed"[^>]*disabled/', $off);

        $on = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('manager', ['on' => true, 'listed' => true, 'url' => 'https://ork.example/x']));
        $this->assertMatchesRegularExpression('/<input[^>]*id="imp-brand-public-on"[^>]*checked/', $on);
        $this->assertMatchesRegularExpression('/<input[^>]*id="imp-brand-public-listed"[^>]*checked/', $on);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="imp-brand-public-listed"[^>]*disabled/', $on);
    }

    public function testTheEditScriptLoadsAfterTheView(): void
    {
        $html = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('manager'));
        $view = strpos($html, 'script/imp/imp-brand-view.js');
        $kit = strpos($html, 'script/imp/imp-brand-kit.js');
        $edit = strpos($html, 'script/imp/imp-brand-edit.js');
        $this->assertNotFalse($edit);
        $this->assertGreaterThan($view, $edit);
        $this->assertGreaterThan($kit, $edit);
        $this->assertSame(1, substr_count($html, 'imp-brand-edit.js'));
    }

    public function testNoTitleTooltipsAndNoNativeDialogs(): void
    {
        $html = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('manager'));
        $this->assertDoesNotMatchRegularExpression('/\stitle=/', $html);
        $js = $this->editJs();
        $this->assertNotSame('', $js);
        $this->assertDoesNotMatchRegularExpression('/(?<![\w.])(alert|confirm|prompt)\s*\(|window\.(alert|confirm|prompt)|beforeunload/', $js);
        $this->assertDoesNotMatchRegularExpression('/\.title\s*=|setAttribute\(\s*[\'"]title[\'"]/', $js);
        // The script sends the attestation with every upload.
        $this->assertStringContainsString("'attest', '1'", $js);
    }
}
