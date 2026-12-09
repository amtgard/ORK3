<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The public brand page (ImpBrand_public.tpl, B-M11) and the shared public
 * page chrome (Imp_public_head.tpl, spec §4.4, Ruling R25): neutral chrome,
 * the group's full name and primary mark, one 4px accent rule; no IMP nav,
 * scope switcher, Help, imp-api.js or editor; a page that is not live says
 * one line and nothing about the scope. Rendered from fixture data shaped as
 * Controller_ImpBrand::public sets it; no database.
 */
final class ImpBrandPublicTplTest extends TestCase
{
    use ImpTplRender;

    private string $scopeName = 'Ambient Forest';

    /** A public-audience resolved brand (brand-design §5) for park p7 in kingdom k3. */
    private function publicBrand(): array
    {
        return [
            'v' => 1,
            'scope' => ['token' => 'p7', 'level' => 'park', 'name' => $this->scopeName, 'rank' => 'Barony of',
                'fullName' => 'Barony of ' . $this->scopeName, 'shortName' => $this->scopeName],
            'etag' => 'b-0123456789abcdef',
            'updated' => '2026-12-01',
            'own' => ['any' => true, 'palette' => true, 'fonts' => false, 'marks' => true, 'words' => true, 'voice' => false],
            'palette' => [['key' => 'c1', 'name' => 'Royal Purple', 'hex' => '#5e2d79', 'rgb' => [94, 45, 121], 'role' => 'primary',
                'print' => '', 'text' => '#ffffff', 'contrast' => 9.1, 'metal' => false, 'hard' => false, 'from' => 'p7']],
            'fill' => ['mode' => 'solid', 'c1' => '#5e2d79', 'c2' => '', 'dir' => 'across', 'stops' => ['#5e2d79'], 'angle' => 90, 'from' => 'p7'],
            'fonts' => ['title' => ['key' => 'cinzel', 'label' => 'Cinzel', 'from' => 'k3'],
                'body' => ['key' => 'open-sans', 'label' => 'Open Sans', 'from' => 'default'], 'note' => '', 'noteFrom' => ''],
            'marks' => [['id' => 41, 'kind' => 'logo', 'name' => 'Device', 'primary' => true, 'linked' => false,
                'internal' => false, 'clearSpace' => 0.1, 'minPx' => 64, 'minIn' => 0.75, 'blazon' => '', 'from' => 'p7',
                'versions' => ['full' => ['url' => '/orkui/index.php?Route=ImpBrand/file/9.display', 'master' => '/orkui/index.php?Route=ImpBrand/file/9.master',
                    'thumb' => '/orkui/index.php?Route=ImpBrand/file/9.thumb', 'w' => 800, 'h' => 800, 'transparent' => true, 'ext' => 'png'],
                    'dark' => null, 'mono' => null]]],
            'words' => ['taglines' => [], 'hashtags' => [['tag' => 'AmbientForest', 'required' => true, 'from' => 'p7']],
                'handles' => [], 'alsoTag' => [], 'website' => '', 'websiteFrom' => '',
                'about' => [['short' => 'We fight with foam every Saturday.', 'long' => '', 'from' => 'p7']], 'requiredLines' => []],
            'voice' => ['words' => [], 'notes' => [], 'rules' => []],
            'sources' => ['p7' => 'Barony of ' . $this->scopeName, 'k3' => 'Kingdom of the Celestial Kingdom', 'a' => 'Amtgard', 'default' => 'ORK default'],
            'public' => ['on' => true, 'listed' => false, 'url' => 'https://ork.example/index.php?Route=ImpBrand/public/p7'],
            'lastChange' => null,
        ];
    }

    private function pageData(array $over = []): array
    {
        return $over + [
            'BrandUnavailable' => false,
            'BrandPublic' => $this->publicBrand(),
            'BrandQr' => ['size' => 21, 'rows' => array_fill(0, 21, str_repeat('10', 10) . '1')],
            'PressRoute' => '',
            'no_index' => true,
        ];
    }

    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('/window\.ImpBrandPage = (.*?);<\/script>/s', $html, $m), 'window.ImpBrandPage is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    private function head(array $over = []): string
    {
        return $this->impRender('Imp_public_head.tpl', $over + ['impPublicName' => 'Barony of Ambient Forest', 'impPublicSubtitle' => 'Brand guide',
            'impPublicMark' => '', 'impPublicAccent' => '#5e2d79', 'impPublicNoindex' => false]);
    }

    // ---- the plan's three -------------------------------------------------

    public function testUnavailablePageRevealsNothing(): void
    {
        $html = $this->impRender('ImpBrand_public.tpl', ['BrandUnavailable' => true, 'BrandPublic' => null]);
        $this->assertStringContainsString("This brand page isn't available.", $html);
        $this->assertStringNotContainsString('window.ImpBrand', $html);
        $this->assertStringNotContainsString($this->scopeName, $html);
    }

    public function testPublicPageHasNoGatedChromeAndOneAccentRule(): void
    {
        $html = $this->impRender('ImpBrand_public.tpl', ['BrandPublic' => $this->publicBrand(), 'BrandQr' => null, 'PressRoute' => '']);
        foreach (['imp-suite-nav', 'imp-scope-select', 'imp-help-btn', 'imp-api.js', 'imp-brand-edit.js'] as $no) {
            $this->assertStringNotContainsString($no, $html);
        }
        $this->assertSame(1, substr_count($html, 'class="imp-public-rule"'));
        $this->assertStringContainsString('"audience":"public"', $html);
    }

    public function testAccentFallsBackToNavyForAnythingThatIsNotAHexColor(): void
    {
        $html = $this->impRender('Imp_public_head.tpl', ['impPublicName' => 'X', 'impPublicSubtitle' => '', 'impPublicMark' => '',
            'impPublicAccent' => 'red;}body{display:none', 'impPublicNoindex' => true]);
        $this->assertStringContainsString('#14285a', $html);
        $this->assertStringNotContainsString('display:none', $html);
        $this->assertStringContainsString('noindex', $html);
    }

    // ---- the shared header ------------------------------------------------

    public function testHeadPrintsNameSubtitleStylesheetsAndTheAccent(): void
    {
        $html = $this->head();
        $this->assertStringContainsString('Barony of Ambient Forest', $html);
        $this->assertStringContainsString('Brand guide', $html);
        $this->assertStringContainsString('--imp-public-accent:#5e2d79', $html);
        $this->assertStringNotContainsString('#14285a', $html);
        $this->assertStringNotContainsString('noindex', $html);
        $last = -1;
        foreach (['revised-frontend/style/revised.css', 'default/style/reports.css', 'revised-frontend/style/imp-public.css'] as $css) {
            $pos = strpos($html, $css);
            $this->assertNotFalse($pos, $css);
            $this->assertGreaterThan($last, $pos, $css . ' in order');
            $last = $pos;
        }
        $this->assertStringContainsString('<div class="rp-root imp-root imp-public"', $html);
        $this->assertDoesNotMatchRegularExpression('/\stitle=/', $html);
    }

    public function testHeadAcceptsUpperCaseHexAndNormalisesIt(): void
    {
        $this->assertStringContainsString('--imp-public-accent:#abcdef', $this->head(['impPublicAccent' => '#ABCDEF']));
        foreach (['#abc', 'abcdef', '#abcdefg', '', 'navy', '#12345z'] as $bad) {
            $this->assertStringContainsString('--imp-public-accent:#14285a', $this->head(['impPublicAccent' => $bad]), var_export($bad, true));
        }
    }

    public function testHeadExtraStylesheetsComeBeforeImpPublicCss(): void
    {
        $html = $this->head(['impPublicCss' => ['revised-frontend/style/imp.css', '../../etc/passwd', 'revised-frontend/style/imp-brand.css']]);
        $this->assertLessThan(strpos($html, 'style/imp-public.css'), strpos($html, 'style/imp.css'));
        $this->assertLessThan(strpos($html, 'style/imp-public.css'), strpos($html, 'style/imp-brand.css'));
        $this->assertStringNotContainsString('passwd', $html);
    }

    public function testHeadMarkIsRootRelativeOrAbsent(): void
    {
        $html = $this->head(['impPublicMark' => '/orkui/index.php?Route=ImpBrand/file/9.display']);
        $this->assertMatchesRegularExpression('/<img[^>]*class="imp-public-mark-img"[^>]*src="\/orkui\/index\.php\?Route=ImpBrand\/file\/9\.display"/', $html);
        $this->assertMatchesRegularExpression('/<img[^>]*alt=""/', $html);

        foreach (['', 'https://evil.example/x.png', '//evil.example/x.png', 'javascript:alert(1)', '/\\evil', "/a\"onerror=\"x"] as $bad) {
            $this->assertStringNotContainsString('<img', $this->head(['impPublicMark' => $bad]), var_export($bad, true));
        }
    }

    public function testHeadEscapesTheName(): void
    {
        $html = $this->head(['impPublicName' => '<b>Barony</b> & Co', 'impPublicSubtitle' => '<i>x</i>']);
        $this->assertStringNotContainsString('<b>Barony</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;Barony&lt;/b&gt; &amp; Co', $html);
        $this->assertStringNotContainsString('<i>x</i>', $html);
    }

    public function testNoTextSitsOnTheAccentRule(): void
    {
        $html = $this->head();
        $this->assertSame(1, preg_match('/<div class="imp-public-rule"[^>]*>(.*?)<\/div>/s', $html, $m));
        $this->assertSame('', trim($m[1]));
        $this->assertMatchesRegularExpression('/<div class="imp-public-rule"[^>]*aria-hidden="true"/', $html);
    }

    // ---- the page ---------------------------------------------------------

    public function testPageHeaderUsesTheBrandNamePrimaryMarkAndPrimaryColor(): void
    {
        $html = $this->impRender('ImpBrand_public.tpl', $this->pageData());
        $this->assertStringContainsString('Barony of Ambient Forest', $html);
        $this->assertStringContainsString('Brand guide', $html);
        $this->assertStringContainsString('--imp-public-accent:#5e2d79', $html);
        $this->assertStringContainsString('src="/orkui/index.php?Route=ImpBrand/file/9.display"', $html);
        $this->assertStringContainsString('noindex', $html);

        $listed = $this->pageData(['no_index' => false]);
        $this->assertStringNotContainsString('noindex', $this->impRender('ImpBrand_public.tpl', $listed));
    }

    public function testConfigShapeForThePublic(): void
    {
        $cfg = $this->config($this->impRender('ImpBrand_public.tpl', $this->pageData()));
        $this->assertSame(['audience', 'uir', 'csrf', 'scope', 'role', 'fontsUrl', 'own', 'qr', 'aboutDraft', 'starterRules', 'pressUrl', 'profileUrl'], array_keys($cfg));
        $this->assertSame('public', $cfg['audience']);
        $this->assertSame('', $cfg['csrf']);
        $this->assertSame('p7', $cfg['scope']);
        $this->assertSame('member', $cfg['role']);
        $this->assertSame(HTTP_TEMPLATE . 'revised-frontend/style/fonts/', $cfg['fontsUrl']);
        $this->assertNull($cfg['own']);
        $this->assertSame(21, $cfg['qr']['size']);
        $this->assertNull($cfg['aboutDraft']);
        $this->assertSame([], $cfg['starterRules']);
        $this->assertSame('', $cfg['pressUrl']);
        $this->assertSame(UIR . 'Park/profile/7', $cfg['profileUrl']);
    }

    public function testPressCrossLinkOnlyWhenTheRouteIsGiven(): void
    {
        $cfg = $this->config($this->impRender('ImpBrand_public.tpl', $this->pageData(['PressRoute' => 'ImpPress/kit/p7'])));
        $this->assertSame(UIR . 'ImpPress/kit/p7', $cfg['pressUrl']);
    }

    public function testWindowImpBrandIsThePublicBrandAndScriptSafe(): void
    {
        $data = $this->pageData();
        $data['BrandPublic']['words']['about'][0]['short'] = "</script><b>X\xC3\x28";
        $html = $this->impRender('ImpBrand_public.tpl', $data);
        $this->assertStringNotContainsString('</script><b>X', $html);
        $this->assertSame(1, substr_count($html, 'window.ImpBrand = '));
        $this->assertSame(1, preg_match('/window\.ImpBrand = (.*?);<\/script>/s', $html, $m));
        $brand = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('p7', $brand['scope']['token']);
        $this->assertStringContainsString('</script><b>X', $brand['words']['about'][0]['short']);
    }

    public function testScriptsAndTheirOrder(): void
    {
        $html = $this->impRender('ImpBrand_public.tpl', $this->pageData());
        $order = ['imp/imp-fonts.js', 'imp/imp-brand-core.js', 'imp/imp-brand-ui.js', 'imp/imp-core.js', 'imp/imp-pdf.js',
            'imp/imp-brand-sheet.js', 'imp/imp-brand-view.js', 'imp/imp-brand-kit.js'];
        $last = -1;
        foreach ($order as $s) {
            $this->assertSame(1, substr_count($html, $s), $s . ' once');
            $pos = strpos($html, $s);
            $this->assertGreaterThan($last, $pos, $s . ' loads in order');
            $last = $pos;
        }
        $this->assertLessThan(strpos($html, 'imp/imp-brand-view.js'), strpos($html, 'window.ImpBrandPage'));
        $this->assertLessThan(strpos($html, 'imp/imp-brand-view.js'), strpos($html, 'window.ImpBrand = '));
        foreach (['imp-brand-quick.js', 'imp-shell.js', 'dataTables'] as $no) {
            $this->assertStringNotContainsString($no, $html);
        }
        foreach (['revised-frontend/style/imp.css', 'revised-frontend/style/imp-brand.css', 'revised-frontend/style/imp-public.css'] as $css) {
            $this->assertSame(1, substr_count($html, $css), $css);
        }
    }

    public function testFramesDownloadsNoInternalSwitchAndNoscript(): void
    {
        $html = $this->impRender('ImpBrand_public.tpl', $this->pageData());
        foreach (['colors', 'marks', 'fonts', 'words', 'voice', 'share'] as $sec) {
            $this->assertSame(1, substr_count($html, 'data-brand-sec="' . $sec . '"'), $sec);
        }
        $this->assertMatchesRegularExpression('/id="imp-brand-root"[^>]*data-audience="public"/', $html);
        $this->assertMatchesRegularExpression('/id="imp-brand-status"[^>]*role="status"[^>]*aria-live="polite"/', $html);
        $this->assertStringContainsString('id="imp-brand-sheet-btn"', $html);
        $this->assertStringContainsString('id="imp-brand-logos-btn"', $html);
        $this->assertStringNotContainsString('imp-brand-internal', $html);
        $this->assertStringNotContainsString('Include internal notes', $html);
        $this->assertStringContainsString('<noscript><p class="imp-brand-noscript">Barony of Ambient Forest: turn on JavaScript to see this brand guide.</p></noscript>', $html);
        $this->assertStringNotContainsString('Photos may never show anyone under 18.', $html);
        $this->assertDoesNotMatchRegularExpression('/\stitle=/', $html);
    }

    public function testJumpLinksAndTheWordsLedeOnThePublicPage(): void
    {
        $html = $this->impRender('ImpBrand_public.tpl', $this->pageData());
        $this->assertSame(1, preg_match('/<nav class="imp-brand-jump" aria-label="Sections">(.*?)<\/nav>/s', $html, $m));
        $this->assertSame(6, preg_match_all('/href="#(imp-brand-h-[a-z]+)"/', $m[1], $links));
        foreach ($links[1] as $id) {
            $this->assertSame(1, substr_count($html, 'id="' . $id . '"'), $id);
        }
        $this->assertStringContainsString('Names, website, taglines, hashtags, accounts and the About text to reuse.', $html);
    }

    public function testThePageClosesTheRootTheHeadOpens(): void
    {
        foreach ([$this->pageData(), ['BrandUnavailable' => true, 'BrandPublic' => null]] as $data) {
            $html = $this->impRender('ImpBrand_public.tpl', $data);
            $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
        }
    }

    public function testAMissingBrandIsTreatedAsUnavailable(): void
    {
        $html = $this->impRender('ImpBrand_public.tpl', ['BrandUnavailable' => false, 'BrandPublic' => null]);
        $this->assertStringContainsString("This brand page isn't available.", $html);
        $this->assertStringNotContainsString('window.ImpBrand', $html);
        $this->assertStringNotContainsString('imp-public-rule', $html);
    }
}
