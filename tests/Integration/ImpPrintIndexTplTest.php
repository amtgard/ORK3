<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Print Studio page (ImpPrint_index.tpl, Task 44): the shell header with
 * the no-minors line, the job chooser, the studio frame (canvas, inline
 * editors, tools, Save and a disabled Download), the script-safe
 * window.ImpConfig and the engine's script order. ImpBrandCore always
 * reaches the page: from the header's brand partial, or loaded by the page
 * when there is no brand object. Rendered from fixture data shaped as
 * Controller_ImpPrint::index sets it; no database.
 */
final class ImpPrintIndexTplTest extends TestCase
{
    use ImpTplRender;

    /** A small resolved brand (brand-design §5) for park p7 in kingdom k3. */
    private function brand(): array
    {
        $file = ['url' => '/assets/h.png', 'master' => '/assets/h.png', 'thumb' => '/assets/h.png',
            'w' => 400, 'h' => 400, 'transparent' => false, 'ext' => 'png'];
        return [
            'v' => 1,
            'scope' => ['token' => 'p7', 'level' => 'park', 'name' => 'Ambient Forest', 'rank' => 'Barony of',
                'fullName' => 'Barony of Ambient Forest', 'shortName' => 'Ambient Forest'],
            'etag' => 'b-0123456789abcdef',
            'updated' => '2026-12-01',
            'own' => ['any' => true, 'palette' => true, 'fonts' => true, 'marks' => false, 'words' => false, 'voice' => false],
            'palette' => [['key' => 'c1', 'name' => 'Royal Purple', 'hex' => '#5e2d79', 'rgb' => [94, 45, 121], 'role' => 'primary',
                'print' => '', 'text' => '#ffffff', 'contrast' => 9.1, 'metal' => false, 'hard' => false, 'from' => 'p7']],
            'fill' => ['mode' => 'solid', 'c1' => '#5e2d79', 'c2' => '', 'dir' => 'across', 'stops' => ['#5e2d79'], 'angle' => 90, 'from' => 'p7'],
            'fonts' => ['title' => ['key' => 'cinzel', 'label' => 'Cinzel', 'from' => 'p7'],
                'body' => ['key' => 'open-sans', 'label' => 'Open Sans', 'from' => 'default'], 'note' => '', 'noteFrom' => ''],
            'marks' => [['id' => 'orkh-p7', 'kind' => 'heraldry', 'name' => 'Heraldry (from the ORK)', 'primary' => true, 'linked' => true,
                'internal' => false, 'clearSpace' => 0.1, 'minPx' => 64, 'minIn' => 0.75, 'blazon' => '', 'from' => 'p7',
                'versions' => ['full' => $file, 'dark' => null, 'mono' => null]]],
            'words' => ['taglines' => [], 'hashtags' => [], 'handles' => [], 'alsoTag' => [], 'website' => '', 'websiteFrom' => '',
                'about' => [], 'requiredLines' => []],
            'voice' => ['words' => [], 'notes' => [], 'rules' => []],
            'sources' => ['p7' => 'Barony of Ambient Forest', 'a' => 'Amtgard', 'default' => 'ORK default'],
            'public' => ['on' => false, 'listed' => false, 'url' => ''],
            'lastChange' => null,
        ];
    }

    /** The data Controller_ImpPrint::index hands the template for $role at park 7 (kingdom 3). */
    private function printPageData(string $role, array $scope = ['kingdom_id' => 3, 'park_id' => 7, 'token' => 'p7'], array $open = []): array
    {
        $token = $scope['token'];
        $level = (int) $scope['park_id'] > 0 ? 'park' : ((int) $scope['kingdom_id'] > 0 ? 'kingdom' : 'amtgard');
        $urls = ['home' => 'Imp/home/' . $token, 'library' => 'Imp/index/' . $token, 'print' => 'ImpPrint/index/' . $token,
            'brand' => 'ImpBrand/index/' . $token];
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
                'Page' => 'make', 'PageTitle' => 'Print Studio · Marketing', 'Nav' => $nav, 'Subnav' => [],
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'print', 'HelpTitle' => 'Print Studio', 'HelpRelease' => false,
                'ShowRule' => false, 'Urls' => $urls,
            ],
            'ImpScopes' => [],
            'ImpPending' => null,
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
            'Print' => [
                'Token' => $token,
                'Level' => $level,
                'Wordmark' => ['Rank' => 'Barony of', 'Name' => 'Ambient Forest'],
                'QrEnv' => ['PublicHost' => 'ork.amtgard.com', 'IsTestServer' => false],
                'Open' => $open + ['design' => 0, 'template' => 0, 'job' => '', 'event' => 0, 'detail' => 0, 'photo' => 0,
                    'product' => '', 'occ' => 0, 'from' => ''],
                'Jobs' => ImpPrint::JOBS,
                'Products' => ImpPrint::PRODUCTS,
                'Layouts' => ImpPrint::LAYOUTS,
            ],
        ];
    }

    /** window.ImpConfig, decoded; fails when it is missing or not valid JSON. */
    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m), 'window.ImpConfig is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    // -----------------------------------------------------------------------

    public function testPageShowsTheNoMinorsLineAndLoadsTheEngineInOrder(): void
    {
        $html = $this->impRender('ImpPrint_index.tpl', $this->printPageData('member'));
        $this->assertStringContainsString('Photos may never show anyone under 18.', $html);
        $order = array_map(fn ($f) => strpos($html, $f), ['imp-core.js', 'imp-api.js', 'imp-print-core.js', 'imp-print-paint.js', 'imp-print-studio.js']);
        $this->assertNotContains(false, $order, 'every engine script is loaded');
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
        foreach (['Recruit for my park', 'Event poster', 'Event handbill', 'Demo table sign', 'Site sign', 'Ready to print?'] as $s) {
            $this->assertStringContainsString($s, $html);
        }
        $this->assertStringContainsString('imp-print.css', $html);
    }

    public function testThereIsNoImageUploadControl(): void
    {
        foreach (['member', 'manager'] as $role) {
            $html = $this->impRender('ImpPrint_index.tpl', $this->printPageData($role));
            $this->assertStringNotContainsString('type="file"', $html, $role);
        }
    }

    public function testTheStudioFrameHasItsRegionsAndADisabledDownload(): void
    {
        $html = $this->impRender('ImpPrint_index.tpl', $this->printPageData('member'));
        foreach (['id="impp-chooser"', 'id="impp-studio"', 'id="impp-canvas"', 'id="impp-editor"', 'id="impp-pop"', 'id="impp-strip"',
            'id="impp-ppi"', 'id="impp-sizes"', 'id="impp-notices"', 'id="impp-preflight-btn"', 'id="impp-save"', 'id="impp-qr-test"'] as $id) {
            $this->assertStringContainsString($id, $html, $id);
        }
        $this->assertSame(1, preg_match('#<button[^>]*id="impp-download"[^>]*>#', $html, $m));
        $this->assertStringContainsString('disabled', $m[0]);
        foreach (['Size', 'Layout', 'Details', 'Photo', 'Shield', 'Font', 'Color', 'Border', 'QR code'] as $tool) {
            $this->assertStringContainsString('>' . $tool . '<', $html, $tool);
        }
        $this->assertStringNotContainsString(' title="', $html, 'tooltips use data-tip');
    }

    public function testImpConfigCarriesThePrintDataAndNoPlan(): void
    {
        $c = $this->config($this->impRender('ImpPrint_index.tpl', $this->printPageData('manager', ['kingdom_id' => 3, 'park_id' => 7, 'token' => 'p7'], ['job' => 'recruit', 'product' => 'a5'])));
        $this->assertSame(UIR, $c['uir']);
        $this->assertSame('csrf-token-x', $c['csrf']);
        $this->assertSame('p7', $c['scope']);
        $this->assertSame('Ambient Forest', $c['scopeName']);
        $this->assertSame('manager', $c['role']);
        $this->assertNull($c['plan']);
        $this->assertSame('park', $c['print']['Level']);
        $this->assertSame('recruit', $c['print']['Open']['job']);
        $this->assertSame('a5', $c['print']['Open']['product']);
        $this->assertSame(['PublicHost' => 'ork.amtgard.com', 'IsTestServer' => false], $c['print']['QrEnv']);
        $this->assertSame(ImpPrint::JOBS, $c['print']['Jobs']);
    }

    public function testAnUnknownRoleIsAMember(): void
    {
        $c = $this->config($this->impRender('ImpPrint_index.tpl', $this->printPageData('admin-ish')));
        $this->assertSame('member', $c['role']);
    }

    public function testBrandCoreLoadsOnceWithOrWithoutABrand(): void
    {
        $data = $this->printPageData('member');
        $data['ImpBrand'] = null;
        $this->assertSame(1, substr_count($this->impRender('ImpPrint_index.tpl', $data), 'imp-brand-core.js'));

        $data['ImpBrand'] = $this->brand();
        $html = $this->impRender('ImpPrint_index.tpl', $data);
        $this->assertSame(1, substr_count($html, 'imp-brand-core.js'), "the header's copy only");
        $this->assertLessThan(strpos($html, 'imp-print-studio.js'), strpos($html, 'imp-brand-core.js'));
    }

    public function testTheConfigIsScriptSafe(): void
    {
        $data = $this->printPageData('member');
        $data['Print']['Wordmark']['Name'] = "</script><b>X \xC3\x28 Forest";
        $html = $this->impRender('ImpPrint_index.tpl', $data);
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->config($html);
        $this->assertStringContainsString('</script><b>X', $c['print']['Wordmark']['Name']);
    }

    public function testAnAmtgardScopeStillRendersTheChooser(): void
    {
        $html = $this->impRender('ImpPrint_index.tpl', $this->printPageData('manager', ['kingdom_id' => 0, 'park_id' => 0, 'token' => 'a']));
        $this->assertStringContainsString('Flyer or poster', $html);
        $this->assertSame('amtgard', $this->config($html)['print']['Level']);
    }
}
