<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The brand page (ImpBrand_index.tpl, B-M1): the shell header without the
 * no-minors line, one polite status region, the section frames the view
 * fills, the two downloads and the "Include internal notes" switch, the
 * script-safe window.ImpBrandPage config and the script order. Rendered from
 * fixture data shaped as Controller_ImpBrand::index sets it; no database.
 */
final class ImpBrandPageTplTest extends TestCase
{
    use ImpTplRender;

    private const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    /** A small resolved brand (brand-design §5) for park p7 in kingdom k3. */
    private function brand(string $token = 'p7'): array
    {
        return [
            'v' => 1,
            'scope' => ['token' => $token, 'level' => 'park', 'name' => 'Ambient Forest', 'rank' => 'Barony of',
                'fullName' => 'Barony of Ambient Forest', 'shortName' => 'Ambient Forest'],
            'etag' => 'b-0123456789abcdef',
            'updated' => '2026-12-01',
            'own' => ['any' => true, 'palette' => false, 'fonts' => false, 'marks' => false, 'words' => true, 'voice' => false],
            'palette' => [['key' => 'c1', 'name' => 'Royal Purple', 'hex' => '#5e2d79', 'rgb' => [94, 45, 121], 'role' => 'primary',
                'print' => 'Pantone 268 C', 'text' => '#ffffff', 'contrast' => 9.1, 'metal' => false, 'hard' => false, 'from' => 'k3']],
            'fill' => ['mode' => 'solid', 'c1' => '#5e2d79', 'c2' => '', 'dir' => 'across', 'stops' => ['#5e2d79'], 'angle' => 90, 'from' => 'k3'],
            'fonts' => ['title' => ['key' => 'cinzel', 'label' => 'Cinzel', 'from' => 'k3'],
                'body' => ['key' => 'open-sans', 'label' => 'Open Sans', 'from' => 'default'], 'note' => '', 'noteFrom' => ''],
            'marks' => [['id' => 'orkh-' . $token, 'kind' => 'heraldry', 'name' => 'Heraldry (from the ORK)', 'primary' => true, 'linked' => true,
                'internal' => false, 'clearSpace' => 0.1, 'minPx' => 64, 'minIn' => 0.75, 'blazon' => '', 'from' => $token,
                'versions' => ['full' => ['url' => '/assets/h.png', 'master' => '/assets/h.png', 'thumb' => '/assets/h.png',
                    'w' => 400, 'h' => 400, 'transparent' => false, 'ext' => 'png'], 'dark' => null, 'mono' => null]]],
            'words' => ['taglines' => [['text' => 'Swords in the park', 'from' => 'k3']],
                'hashtags' => [['tag' => 'AmbientForest', 'required' => true, 'from' => $token]],
                'handles' => [], 'alsoTag' => [], 'website' => '', 'websiteFrom' => '',
                'about' => [['one' => '', 'short' => 'We fight with foam every Saturday.', 'long' => '', 'from' => $token]],
                'requiredLines' => []],
            'voice' => ['words' => [], 'notes' => [], 'rules' => [['kind' => 'do', 'text' => 'Say when and where.', 'internal' => false, 'from' => 'a']]],
            'sources' => [$token => 'Barony of Ambient Forest', 'k3' => 'Kingdom of the Celestial Kingdom', 'a' => 'Amtgard', 'default' => 'ORK default'],
            'public' => ['on' => false, 'listed' => false, 'url' => ''],
            'lastChange' => ['persona' => 'Sir Test', 'at' => '2026-12-01 10:00:00'],
        ];
    }

    /** The data Controller_ImpBrand::index hands the template for $role at park 7 (kingdom 3). */
    private function brandPageData(string $role, array $scope = ['kingdom_id' => 3, 'park_id' => 7, 'token' => 'p7']): array
    {
        $token = $scope['token'];
        $brand = $this->brand($token);
        $isManager = $role === 'manager';
        $urls = ['home' => 'Imp/home/' . $token, 'library' => 'Imp/index/' . $token, 'brand' => 'ImpBrand/index/' . $token];
        $nav = [];
        foreach ($urls as $key => $route) {
            $nav[] = ['key' => $key, 'label' => ucfirst($key), 'icon' => 'fa-house', 'route' => $route, 'current' => $key === 'brand', 'count' => 0];
        }
        return [
            'ImpScope' => $scope + ['name' => 'Ambient Forest', 'enabled' => true],
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpIsOfficer' => $role === 'manager',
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
            'BrandOwn' => $isManager ? ['shortName' => '', 'palette' => [], 'marks' => [], 'about' => ['one' => '', 'short' => '', 'long' => '']] : null,
            'BrandQr' => ['size' => 21, 'rows' => array_fill(0, 21, str_repeat('10', 10) . '1')],
            'BrandAboutDraft' => $isManager ? ['base' => 'Barony of Ambient Forest is an Amtgard park.', 'loaner' => 'Loaner gear is available.'] : null,
            'BrandStarterRules' => [],
        ];
    }

    /** window.ImpBrandPage, decoded; fails when it is missing or not valid JSON. */
    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('/window\.ImpBrandPage = (.*?);<\/script>/s', $html, $m), 'window.ImpBrandPage is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    // -----------------------------------------------------------------------

    public function testMemberPageHasNoEditScriptAndNoOwnData(): void
    {
        $html = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('member'));
        $this->assertStringContainsString('"audience":"member"', $html);
        $this->assertStringContainsString('"own":null', $html);
        $this->assertStringNotContainsString('imp-brand-edit.js', $html);
        $this->assertStringNotContainsString('Photos may never show anyone under 18.', $html);
        foreach (['imp-brand-view.js', 'imp-brand-sheet.js', 'imp-brand-kit.js', 'imp-pdf.js', 'id="imp-brand-sheet-btn"', 'id="imp-brand-logos-btn"'] as $s) {
            $this->assertStringContainsString($s, $html);
        }
    }

    public function testTheNoMinorsLineStaysOffEvenWhenTheShellAsksForIt(): void
    {
        $data = $this->brandPageData('member');
        $data['ImpShell']['ShowRule'] = true;
        $this->assertStringNotContainsString('Photos may never show anyone under 18.', $this->impRender('ImpBrand_index.tpl', $data));
    }

    public function testTheConfigShapeForAMember(): void
    {
        $cfg = $this->config($this->impRender('ImpBrand_index.tpl', $this->brandPageData('member')));
        $this->assertSame(['audience', 'uir', 'csrf', 'scope', 'role', 'fontsUrl', 'own', 'qr', 'aboutDraft', 'starterRules', 'pressUrl', 'profileUrl'], array_keys($cfg));
        $this->assertSame('member', $cfg['audience']);
        $this->assertSame(UIR, $cfg['uir']);
        $this->assertSame('csrf-token-x', $cfg['csrf']);
        $this->assertSame('p7', $cfg['scope']);
        $this->assertSame('member', $cfg['role']);
        $this->assertSame(HTTP_TEMPLATE . 'revised-frontend/style/fonts/', $cfg['fontsUrl']);
        $this->assertNull($cfg['own']);
        $this->assertSame(21, $cfg['qr']['size']);
        $this->assertCount(21, $cfg['qr']['rows']);
        $this->assertNull($cfg['aboutDraft']);
        $this->assertSame([], $cfg['starterRules']);
        $this->assertSame('', $cfg['pressUrl']);                       // Press Kit not in the shell's Urls
        $this->assertSame(UIR . 'Park/profile/7', $cfg['profileUrl']);
    }

    public function testManagersGetTheirOwnValuesDraftAndRules(): void
    {
        $data = $this->brandPageData('manager');
        $data['BrandStarterRules'] = [['kind' => 'do', 'text' => 'Say when and where in the first line.']];
        $cfg = $this->config($this->impRender('ImpBrand_index.tpl', $data));
        $this->assertSame('manager', $cfg['role']);
        $this->assertIsArray($cfg['own']);
        $this->assertSame(['base', 'loaner'], array_keys($cfg['aboutDraft']));
        $this->assertSame('Say when and where in the first line.', $cfg['starterRules'][0]['text']);
    }

    public function testPressAndProfileUrls(): void
    {
        $data = $this->brandPageData('member');
        $data['ImpShell']['Urls']['press'] = 'ImpPress/index/p7';
        $this->assertSame(UIR . 'ImpPress/index/p7', $this->config($this->impRender('ImpBrand_index.tpl', $data))['pressUrl']);

        $k = $this->brandPageData('member', ['kingdom_id' => 3, 'park_id' => 0, 'token' => 'k3']);
        $this->assertSame(UIR . 'Kingdom/profile/3', $this->config($this->impRender('ImpBrand_index.tpl', $k))['profileUrl']);

        $a = $this->brandPageData('member', ['kingdom_id' => 0, 'park_id' => 0, 'token' => 'a']);
        $this->assertSame('', $this->config($this->impRender('ImpBrand_index.tpl', $a))['profileUrl']);
    }

    public function testScriptSafeConfig(): void
    {
        $evil = '</script><b>X';
        $data = $this->brandPageData('manager');
        $data['BrandOwn']['shortName'] = $evil . "\xC3\x28";
        $data['BrandAboutDraft']['base'] = "\xC3\x28" . $evil;
        $data['Brand']['words']['taglines'][0]['text'] = $evil . "\xC3\x28";
        $data['ImpBrand'] = $data['Brand'];
        $html = $this->impRender('ImpBrand_index.tpl', $data);
        $this->assertStringNotContainsString($evil, $html);
        $cfg = $this->config($html);
        $this->assertStringContainsString($evil, $cfg['own']['shortName']);
        $this->assertStringContainsString($evil, $cfg['aboutDraft']['base']);
    }

    public function testThePageEmitsTheBrandItselfWhenTheHeaderHasNone(): void
    {
        $data = $this->brandPageData('member');
        $data['ImpBrand'] = null;
        $data['Brand']['words']['taglines'][0]['text'] = "</script><b>X\xC3\x28";
        $html = $this->impRender('ImpBrand_index.tpl', $data);
        $this->assertStringNotContainsString('</script><b>X', $html);
        $this->assertSame(1, substr_count($html, 'window.ImpBrand = '));
        $this->assertSame(1, preg_match('/window\.ImpBrand = (.*?);<\/script>/s', $html, $m));
        $brand = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('p7', $brand['scope']['token']);

        // With the header's brand, the page does not print a second copy.
        $html2 = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('member'));
        $this->assertSame(1, substr_count($html2, 'window.ImpBrand = '));
    }

    public function testFramesStatusDownloadsAndSwitch(): void
    {
        $html = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('member'));
        foreach (['colors', 'marks', 'fonts', 'words', 'voice', 'share'] as $sec) {
            $this->assertSame(1, substr_count($html, 'data-brand-sec="' . $sec . '"'), $sec);
        }
        $this->assertSame(1, substr_count($html, 'id="imp-brand-status"'));
        $this->assertMatchesRegularExpression('/id="imp-brand-status"[^>]*role="status"[^>]*aria-live="polite"/', $html);
        $this->assertStringContainsString('id="imp-brand-root"', $html);
        $this->assertStringContainsString('Download brand sheet (PDF)', $html);
        $this->assertStringContainsString('Download logos (zip)', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*id="imp-brand-internal"[^>]*role="switch"/', $html);
        $this->assertStringContainsString('Include internal notes', $html);
        $this->assertStringContainsString('turn on JavaScript to see this brand guide', $html);
        $this->assertDoesNotMatchRegularExpression('/\stitle=/', $html);
        $this->assertStringContainsString('imp-brand.css', $html);
    }

    public function testJumpLinksPointAtTheRealHeadingsAndTheWordsLedeNamesTheWebsite(): void
    {
        $html = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('member'));
        $this->assertSame(1, preg_match('/<nav class="imp-brand-jump" aria-label="Sections">(.*?)<\/nav>/s', $html, $m));
        $this->assertSame(6, preg_match_all('/href="#(imp-brand-h-[a-z]+)"/', $m[1], $links));
        $this->assertSame(['imp-brand-h-colors', 'imp-brand-h-marks', 'imp-brand-h-fonts', 'imp-brand-h-words', 'imp-brand-h-voice', 'imp-brand-h-share'], $links[1]);
        foreach ($links[1] as $id) {
            $this->assertSame(1, substr_count($html, 'id="' . $id . '"'), $id);
        }
        // After the status paragraph, before the guide.
        $this->assertLessThan(strpos($html, '<nav class="imp-brand-jump"'), strpos($html, 'id="imp-brand-status"'));
        $this->assertLessThan(strpos($html, 'id="imp-brand-root"'), strpos($html, '<nav class="imp-brand-jump"'));
        $this->assertStringContainsString('Names, website, taglines, hashtags, accounts and the About text to reuse.', $html);
    }

    public function testScriptOrder(): void
    {
        $html = $this->impRender('ImpBrand_index.tpl', $this->brandPageData('member'));
        $order = ['script/revised.js', 'script/imp/imp-core.js', 'script/imp/imp-api.js', 'script/imp/imp-pdf.js',
            'script/imp/imp-brand-sheet.js', 'script/imp/imp-brand-view.js', 'script/imp/imp-brand-kit.js'];
        $last = -1;
        foreach ($order as $s) {
            $pos = strpos($html, $s);
            $this->assertNotFalse($pos, $s);
            $this->assertGreaterThan($last, $pos, $s . ' loads in order');
            $last = $pos;
        }
        // The config is printed before the scripts that read it.
        $this->assertLessThan(strpos($html, 'script/imp/imp-brand-view.js'), strpos($html, 'window.ImpBrandPage'));
    }
}
