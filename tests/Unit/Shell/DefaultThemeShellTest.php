<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * F-33: the two shared-shell edits in orkui/template/default/default.theme.
 *  - the "API documentation" Resources item, logged-in players only (U6)
 *  - the suppress_third_party_scripts flag (U18)
 * The theme is rendered the way View::render does (extract($data), $this = the view),
 * with a stub view so no database is needed.
 */
final class DefaultThemeShellTest extends TestCase
{
    private const THEME = __DIR__ . '/../../../orkui/template/default/default.theme';

    private function render(bool $loggedIn, array $data = []): string
    {
        $view = new class ($loggedIn, $data) {
            public $__session;
            public $__data;
            public $__settings;
            public function __construct(bool $in, array $data)
            {
                $this->__session = (object)[
                    'token' => $in ? 'stub-token' : null,
                    'user_id' => $in ? 999999999 : 0,
                    'user_name' => 'stub',
                ];
                $this->__data = $data;
                $this->__settings = (object)['theme' => 'default'];
            }
            public function run(string $theme, array $data): string
            {
                $THEME_CONTENTS = '';
                $TEMPLATE_CONTENTS = '';
                $CONTROLLER_CONTENTS = '';
                extract($data);
                ob_start();
                try {
                    include $theme;
                } finally {
                    $out = ob_get_clean();
                }
                return (string)$out;
            }
        };
        return $view->run(self::THEME, $data);
    }

    public function testDocsLinkOnlyForLoggedInPlayers(): void
    {
        $this->assertStringContainsString('ApiDocs', $this->render(true));
        $this->assertStringContainsString('API documentation', $this->render(true));
        $this->assertStringNotContainsString('ApiDocs', $this->render(false));
        $this->assertStringNotContainsString('API documentation', $this->render(false));
    }

    public function testThirdPartyScriptsRenderByDefault(): void
    {
        foreach ([[], ['suppress_third_party_scripts' => false]] as $data) {
            $html = $this->render(false, $data);
            $this->assertStringContainsString('googletagmanager.com/gtm.js', $html);
            $this->assertStringContainsString('googletagmanager.com/gtag/js', $html);
            $this->assertStringContainsString('static.cloudflareinsights.com/beacon.min.js', $html);
            $this->assertStringContainsString('googletagmanager.com/ns.html', $html);
        }
    }

    public function testFlagRemovesEveryThirdPartyScriptBlockAndNothingElse(): void
    {
        foreach ([false, true] as $in) {
            $on = $this->render($in);
            $off = $this->render($in, ['suppress_third_party_scripts' => true]);
            foreach (['googletagmanager.com', 'cloudflareinsights.com', 'gtag(', 'dataLayer'] as $needle) {
                $this->assertStringNotContainsString($needle, $off, $needle);
            }
            $this->assertStringContainsString('fonts.googleapis.com', $off, 'font stylesheet stays');
            $this->assertStringContainsString('font-awesome', $off, 'FontAwesome stylesheet stays');
            $this->assertStringContainsString('default/script/orkui.js', $off);
            // Everything except the four blocks is identical.
            $strip = static function (string $h): string {
                $h = preg_replace('#<!-- Google Tag Manager -->.*?<!-- End Google Tag Manager -->#s', '', $h);
                $h = preg_replace('#<!-- Google tag \(gtag\.js\) -->.*?<!-- End Cloudflare Web Analytics -->#s', '', $h);
                $h = preg_replace('#<!-- Google Tag Manager \(noscript\) -->.*?<!-- End Google Tag Manager \(noscript\) -->#s', '', $h);
                return (string)preg_replace('/\s+/', '', $h);
            };
            $this->assertSame($strip($on), $strip($off));
        }
    }

    public function testVendoredAssetIntegrityMatchesFiles(): void
    {
        $dir = __DIR__ . '/../../../orkui/template/revised-frontend/';
        $tpl = (string)file_get_contents($dir . '_key_page_vendor_assets.tpl');
        $this->assertSame(4, preg_match_all('#(?:href|src)="<\?= \$__kpv \?>([^"]+)" integrity="sha384-([^"]+)"#', $tpl, $m, PREG_SET_ORDER));
        foreach ($m as $row) {
            $file = $dir . 'script/vendor/' . $row[1];
            $this->assertFileExists($file);
            $this->assertSame(base64_encode(hash_file('sha384', $file, true)), $row[2], $row[1]);
        }
        $this->assertSame(0, preg_match('#<(?:link|script)[^>]+(?:href|src)="https?:#', $tpl), 'no remote tag in the partial');
    }
}
