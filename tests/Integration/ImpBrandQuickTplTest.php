<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The header's quick brand panel partial (Imp_brand_quick.tpl, B-M9): prints
 * nothing without a brand; with one, emits window.ImpBrand once with safe JSON,
 * the Brand button, the empty panel and the three brand scripts.
 */
final class ImpBrandQuickTplTest extends TestCase
{
    use ImpTplRender;

    /** The floor brand (brand-design §5): nothing saved anywhere on the ladder. */
    private function floorBrand(): array
    {
        return [
            'v' => 1,
            'scope' => ['token' => 'p7', 'level' => 'park', 'name' => 'Ambient Forest', 'rank' => 'Barony of',
                'fullName' => 'Barony of Ambient Forest', 'shortName' => 'Ambient Forest'],
            'etag' => 'b-0123456789abcdef',
            'updated' => '',
            'own' => ['any' => false, 'palette' => false, 'fonts' => false, 'marks' => false, 'words' => false, 'voice' => false],
            'palette' => [['key' => 'c1', 'name' => 'Navy', 'hex' => '#14285a', 'rgb' => [20, 40, 90], 'role' => 'primary',
                'print' => '', 'text' => '#ffffff', 'contrast' => 14.2, 'metal' => false, 'hard' => false, 'from' => 'default']],
            'fill' => ['mode' => 'solid', 'c1' => '#14285a', 'c2' => '', 'dir' => 'across', 'stops' => ['#14285a'], 'angle' => 90, 'from' => 'default'],
            'fonts' => ['title' => ['key' => 'open-sans', 'label' => 'Open Sans', 'from' => 'default'],
                'body' => ['key' => 'open-sans', 'label' => 'Open Sans', 'from' => 'default'], 'note' => '', 'noteFrom' => ''],
            'marks' => [['id' => 'orkh-a', 'kind' => 'heraldry', 'name' => 'Amtgard', 'primary' => true, 'linked' => true,
                'internal' => false, 'clearSpace' => 0.1, 'minPx' => 64, 'minIn' => 0.75, 'blazon' => '', 'from' => 'a',
                'versions' => ['full' => ['url' => '/assets/phoenix.png', 'master' => '/assets/phoenix.png', 'thumb' => '/assets/phoenix.png',
                    'w' => 400, 'h' => 400, 'transparent' => false, 'ext' => 'png'], 'dark' => null, 'mono' => null]]],
            'words' => ['taglines' => [], 'hashtags' => [], 'handles' => [], 'alsoTag' => [], 'website' => '', 'websiteFrom' => '',
                'about' => [], 'requiredLines' => []],
            'voice' => ['words' => [], 'notes' => [], 'rules' => []],
            'sources' => ['p7' => 'Barony of Ambient Forest', 'k3' => 'Kingdom of the Celestial Kingdom', 'a' => 'Amtgard', 'default' => 'ORK default'],
            'public' => ['on' => false, 'listed' => false, 'url' => ''],
            'lastChange' => null,
        ];
    }

    /** The JSON printed after "window.ImpBrand = ", decoded. */
    private function emitted(string $html)
    {
        $this->assertSame(1, preg_match('/window\.ImpBrand = (.*?);<\/script>/s', $html, $m));

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    public function testPrintsNothingWithoutABrand(): void
    {
        $this->assertSame('', trim($this->impRender('Imp_brand_quick.tpl', ['ImpBrand' => null])));
        $this->assertSame('', trim($this->impRender('Imp_brand_quick.tpl', [])));
        $this->assertSame('', trim($this->impRender('Imp_brand_quick.tpl', ['ImpBrand' => 'not a brand'])));
    }

    public function testEmitsTheBrandOnceWithSafeJson(): void
    {
        $brand = $this->floorBrand();
        $brand['scope']['name'] = '</script><b>X';
        $brand['scope']['shortName'] = "bad \xC3\x28 byte";
        $html = $this->impRender('Imp_brand_quick.tpl', ['ImpBrand' => $brand]);
        $this->assertSame(1, substr_count($html, 'window.ImpBrand ='));
        $this->assertStringNotContainsString('</script><b>X', $html);
        $this->assertStringNotContainsString('window.ImpBrand = ;', $html);
        $this->assertStringNotContainsString('window.ImpBrand = false', $html);   // invalid UTF-8 is substituted, never fatal
        $this->assertStringContainsString('id="imp-brand-btn"', $html);
        $this->assertStringContainsString('aria-controls="imp-brand-panel"', $html);
        foreach (['imp-brand-core.js', 'imp-brand-ui.js', 'imp-brand-quick.js', 'imp-brand.css'] as $f) {
            $this->assertStringContainsString($f, $html);
        }

        $decoded = $this->emitted($html);
        $this->assertSame('</script><b>X', $decoded['scope']['name']);
        $this->assertSame(1, $decoded['v']);
    }

    public function testQuoteFlagsArePinned(): void
    {
        $brand = $this->floorBrand();
        $brand['scope']['shortName'] = "O'Brien's \"Hold\" & <Keep>";
        $html = $this->impRender('Imp_brand_quick.tpl', ['ImpBrand' => $brand]);
        $u = static fn (string $hex): string => chr(92) . 'u' . $hex;   // a JSON \uXXXX escape
        $this->assertStringContainsString('O' . $u('0027') . 'Brien' . $u('0027') . 's ' . $u('0022') . 'Hold' . $u('0022') . ' '
            . $u('0026') . ' ' . $u('003C') . 'Keep' . $u('003E'), $html);
        $this->assertSame("O'Brien's \"Hold\" & <Keep>", $this->emitted($html)['scope']['shortName']);
    }

    public function testTheButtonAndPanelMarkup(): void
    {
        $html = $this->impRender('Imp_brand_quick.tpl', ['ImpBrand' => $this->floorBrand()]);
        $this->assertStringContainsString(
            '<button type="button" class="imp-btn imp-btn-secondary" id="imp-brand-btn" aria-expanded="false" aria-controls="imp-brand-panel">',
            $html
        );
        $this->assertMatchesRegularExpression('/<button[^>]*id="imp-brand-btn"[^>]*>.*Logo &amp; colors.*<\/button>/s', $html);
        $this->assertMatchesRegularExpression('/<div[^>]*id="imp-brand-panel"[^>]*hidden[^>]*><\/div>/', $html);
        // The primary swatch is the button's icon, in its true color.
        $this->assertStringContainsString('background-color:#14285a', $html);
        // Tooltips are data-tip; no title attribute anywhere.
        $this->assertDoesNotMatchRegularExpression('/\stitle=/', $html);
        // Scripts load core, then ui, then quick.
        $core = strpos($html, 'imp-brand-core.js');
        $ui = strpos($html, 'imp-brand-ui.js');
        $quick = strpos($html, 'imp-brand-quick.js');
        $this->assertTrue($core < $ui && $ui < $quick);
        // Cache-busting with the file's mtime, as the other IMP templates do.
        $this->assertMatchesRegularExpression('/imp-brand-quick\.js\?v=\d+/', $html);
        $this->assertMatchesRegularExpression('/imp-brand\.css\?v=\d+/', $html);
    }

    public function testABadPrimaryHexNeverReachesTheStyleAttribute(): void
    {
        $brand = $this->floorBrand();
        $brand['palette'][0]['hex'] = 'red;background:url(x)';
        $html = $this->impRender('Imp_brand_quick.tpl', ['ImpBrand' => $brand]);
        $this->assertDoesNotMatchRegularExpression('/style="[^"]*url\(x\)/', $html);
        $this->assertStringNotContainsString('background-color:red', $html);
        $this->assertStringContainsString('style="background-color:#14285a"', $html);   // the floor navy instead
        $this->assertStringContainsString('id="imp-brand-btn"', $html);
    }

    public function testAnEmptyPaletteStillRenders(): void
    {
        $brand = $this->floorBrand();
        $brand['palette'] = [];
        $html = $this->impRender('Imp_brand_quick.tpl', ['ImpBrand' => $brand]);
        $this->assertStringContainsString('id="imp-brand-btn"', $html);
        $this->assertStringContainsString('background-color:#14285a', $html);   // the floor navy
    }
}
