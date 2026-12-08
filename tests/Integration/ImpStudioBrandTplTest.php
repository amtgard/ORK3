<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Image Studio adopts the brand (brand-design §8, Ruling R44): the studio page
 * always has ImpBrandCore (from the header's quick-panel partial, or loaded by
 * the page itself when there is no brand object), loads imp-studio-brand.js
 * before imp-studio.js, keeps today's badge chain and the phoenix in ImpConfig
 * as the no-brand fallback, and prints the brand controls the studio fills.
 */
final class ImpStudioBrandTplTest extends TestCase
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
        $this->K = $this->kingdom('impSbK');
        $this->Y = $this->park($this->K, 'impSbY');
        $this->memberY = $this->player('impSbMY', $this->Y, $this->K);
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

    private function studioData(array $extra = []): array
    {
        $a = new ImpAccess();
        $scope = $a->resolveScope(ImpAccess::scopeToken($this->K, $this->Y));
        $this->assertNotNull($scope);
        $scope += ['enabled' => $a->isEnabled($this->K, $this->Y)];
        $suite = new ImpSuite();
        $suite->setActor($this->memberY);
        $shell = $suite->page($scope, 'member', false, 'image', 'studio');

        return $extra + [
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
        ];
    }

    /** A saved brand: purple fill, Cinzel titles, two public marks. */
    private function brand(): array
    {
        $file = static fn (string $u): array => ['url' => $u, 'master' => $u, 'thumb' => $u, 'w' => 600, 'h' => 600, 'transparent' => true, 'ext' => 'png'];

        return [
            'v' => 1,
            'scope' => ['token' => 'p' . $this->Y, 'level' => 'park', 'name' => 'Impy', 'rank' => 'Barony of',
                'fullName' => 'Barony of Impy', 'shortName' => 'Impy'],
            'etag' => 'b-0123456789abcdef',
            'updated' => '2026-12-01',
            'own' => ['any' => true, 'palette' => true, 'fonts' => true, 'marks' => true, 'words' => true, 'voice' => false],
            'palette' => [['key' => 'c1', 'name' => 'Royal Purple', 'hex' => '#5e2d79', 'rgb' => [94, 45, 121], 'role' => 'primary',
                'print' => '', 'text' => '#ffffff', 'contrast' => 9.1, 'metal' => false, 'hard' => false, 'from' => 'p' . $this->Y]],
            'fill' => ['mode' => 'solid', 'c1' => '#5e2d79', 'c2' => '', 'dir' => 'across', 'stops' => ['#5e2d79'], 'angle' => 90, 'from' => 'p' . $this->Y],
            'fonts' => ['title' => ['key' => 'cinzel', 'label' => 'Cinzel', 'from' => 'p' . $this->Y],
                'body' => ['key' => 'open-sans', 'label' => 'Open Sans', 'from' => 'default'], 'note' => '', 'noteFrom' => ''],
            'marks' => [
                ['id' => 41, 'kind' => 'logo', 'name' => 'Device', 'primary' => true, 'linked' => false, 'internal' => false,
                    'clearSpace' => 0.1, 'minPx' => 64, 'minIn' => 0.75, 'blazon' => '', 'from' => 'p' . $this->Y,
                    'versions' => ['full' => $file('/brandfile/41.full'), 'dark' => null, 'mono' => null]],
            ],
            'words' => ['taglines' => [], 'hashtags' => [['tag' => 'Impy', 'required' => false, 'from' => 'p' . $this->Y]],
                'handles' => [], 'alsoTag' => [], 'website' => '', 'websiteFrom' => '', 'about' => [], 'requiredLines' => []],
            'voice' => ['words' => [], 'notes' => [], 'rules' => []],
            'sources' => ['p' . $this->Y => 'Barony of Impy', 'a' => 'Amtgard', 'default' => 'ORK default'],
            'public' => ['on' => false, 'listed' => false, 'url' => ''],
            'lastChange' => null,
        ];
    }

    /** window.ImpConfig, decoded. */
    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m), 'one ImpConfig');
        $c = json_decode($m[1], true);
        $this->assertIsArray($c, 'ImpConfig must be valid JSON');

        return $c;
    }

    public function testStudioAlwaysHasBrandCoreAndKeepsTheBadgeFallback(): void
    {
        $html = $this->impRender('Imp_studio.tpl', $this->studioData(['ImpBrand' => null]));
        $this->assertSame(1, substr_count($html, 'imp-brand-core.js'));
        $this->assertLessThan(strpos($html, 'imp-studio.js'), strpos($html, 'imp-studio-brand.js'));
        $this->assertStringContainsString('"badge":', $html);
        $this->assertStringContainsString('"phoenix":', $html);   // no brand: today's badge chain still reaches the studio
        $this->assertStringContainsString('id="imp-brand-sw"', $html);
        $this->assertStringNotContainsString('window.ImpBrand =', $html);
        $c = $this->config($html);
        $this->assertSame('/assets/heraldry/park/00001.png', $c['badge']);
        // Brand core comes before the studio's brand module, which comes before the studio.
        $this->assertLessThan(strpos($html, 'imp-studio-brand.js'), strpos($html, 'imp-brand-core.js'));
    }

    public function testWithABrandTheHeaderSuppliesBrandCoreOnce(): void
    {
        $html = $this->impRender('Imp_studio.tpl', $this->studioData(['ImpBrand' => $this->brand()]));
        $this->assertSame(1, substr_count($html, 'imp-brand-core.js'));
        $this->assertSame(1, substr_count($html, 'imp-brand-ui.js'));
        $this->assertSame(1, substr_count($html, 'window.ImpBrand ='));
        $this->assertLessThan(strpos($html, 'imp-studio-brand.js'), strpos($html, 'imp-brand-core.js'));
        $this->assertLessThan(strpos($html, 'imp-studio.js'), strpos($html, 'imp-studio-brand.js'));
        $c = $this->config($html);
        $this->assertArrayHasKey('badge', $c);
        $this->assertArrayHasKey('phoenix', $c);
    }

    public function testTheBrandControlsAreInPlaceAndStartHidden(): void
    {
        $html = $this->impRender('Imp_studio.tpl', $this->studioData());
        // "Your brand" is the Banner color panel's first swatch row, before Tinctures.
        $this->assertMatchesRegularExpression('#<p class="imp-pop-sub" id="imp-brand-h" hidden>Your brand</p>#', $html);
        $this->assertMatchesRegularExpression('#<div class="imp-swatches" id="imp-brand-sw"[^>]*hidden#', $html);
        $this->assertLessThan(strpos($html, 'id="imp-tinct-h"'), strpos($html, 'id="imp-brand-h"'));
        // "Which mark" in the Shield panel, brand swatches above the Tint color input.
        $this->assertMatchesRegularExpression('#id="imp-sh-mark-row"[^>]*hidden#', $html);
        $this->assertStringContainsString('Which mark', $html);
        $this->assertMatchesRegularExpression('#id="imp-look-brand"[^>]*hidden#', $html);
        $this->assertLessThan(strpos($html, 'id="imp-tint"'), strpos($html, 'id="imp-look-brand"'));
        // The Font panel's missing-font note, the clear-space note beside the shield note.
        $this->assertMatchesRegularExpression('#id="imp-font-note"[^>]*hidden#', $html);
        $this->assertLessThan(strpos($html, 'id="imp-clear-note"'), strpos($html, 'id="imp-shield-note"'));
        // The Hashtags row comes after the credit row, and the credit row is unchanged.
        $this->assertMatchesRegularExpression('#id="imp-caption-tags"[^>]*hidden#', $html);
        $this->assertLessThan(strpos($html, 'id="imp-caption-tags"'), strpos($html, 'id="imp-caption-credit"'));
        $this->assertStringContainsString('id="imp-hashtags-copy"', $html);
        $this->assertStringContainsString('Copy caption with hashtags', $html);
        $this->assertStringContainsString('id="imp-brand-bar"', $html);
        // The reset reads today's label until the script knows the brand.
        $this->assertStringContainsString('id="imp-color-reset">Back to navy</button>', $html);
        $this->assertStringNotContainsString(' title="', $html);
    }
}
