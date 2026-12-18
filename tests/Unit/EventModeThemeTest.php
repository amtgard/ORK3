<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Static checks on the Event Mode shell (eventmode.theme) and stylesheet.
 */
final class EventModeThemeTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../orkui/template/';
    private const BOOTSTRAP_RE = '/\(function\(\)\{var t=null;try\{t=localStorage\.getItem\(\'ork_theme\'\).*?\}\)\(\);/s';

    private string $theme;
    private string $css;

    protected function setUp(): void
    {
        $this->theme = (string) file_get_contents(self::ROOT . 'default/eventmode.theme');
        $this->css = (string) file_get_contents(self::ROOT . 'revised-frontend/style/event-mode.css');
        $this->assertNotSame('', $this->theme);
        $this->assertNotSame('', $this->css);
    }

    public function testThemeBootstrapIdenticalToDefaultTheme(): void
    {
        $default = (string) file_get_contents(self::ROOT . 'default/default.theme');
        $this->assertSame(1, preg_match(self::BOOTSTRAP_RE, $default, $a));
        $this->assertSame(1, preg_match(self::BOOTSTRAP_RE, $this->theme, $b));
        $this->assertSame($a[0], $b[0]);
    }

    public function testThemeContainsRequiredMarkers(): void
    {
        $this->assertSame(2, substr_count($this->theme, 'GTM-5HZHGSLT'));
        foreach ([
            'G-PVQCKENY0M', 'cloudflareinsights', 'name="viewport"', 'rel="manifest"',
            'content="noindex"', 'tokens.css', 'orkui.css', 'event-mode.css',
            'font-awesome/7.0.1', 'ork-dyslexia-font', 'Lexend', '$ork_env_label',
            'lang="en"', '$CONTROLLER_CONTENTS', 'viewport-fit=cover',
        ] as $needle) {
            $this->assertStringContainsString($needle, $this->theme, $needle);
        }
    }

    public function testThemeOmitsSiteChrome(): void
    {
        foreach (['wn-dismiss', 'newmenu', 'ork-survey-banner', 'ork-dues-banner', 'ork-offline-banner'] as $needle) {
            $this->assertStringNotContainsString($needle, $this->theme, $needle);
        }
        $this->assertStringNotContainsStringIgnoringCase('jquery', $this->theme);
    }

    public function testCssRequiredFeatures(): void
    {
        foreach ([
            'html[data-theme="dark"] body.evm-body', 'prefers-reduced-motion', 'safe-area-inset-bottom',
        ] as $needle) {
            $this->assertStringContainsString($needle, $this->css, $needle);
        }
    }

    public function testEverySelectorIsScoped(): void
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $this->css);
        $unscoped = [];
        $depthStack = [];
        $buf = '';
        $len = strlen($css);
        for ($i = 0; $i < $len; $i++) {
            $ch = $css[$i];
            if ($ch === '{') {
                $prelude = trim($buf);
                $buf = '';
                if ($prelude !== '' && $prelude[0] === '@') {
                    $depthStack[] = 'at';
                    continue;
                }
                $depthStack[] = 'rule';
                $inKeyframes = false;
                foreach ($depthStack as $d) {
                    if ($d === 'kf') {
                        $inKeyframes = true;
                    }
                }
                if ($inKeyframes) {
                    continue;
                }
                foreach (explode(',', $prelude) as $sel) {
                    $sel = trim($sel);
                    if (strpos($sel, 'body.evm-body') !== 0 && strpos($sel, 'html[data-theme="dark"] body.evm-body') !== 0) {
                        $unscoped[] = $sel;
                    }
                }
            } elseif ($ch === '}') {
                array_pop($depthStack);
                $buf = '';
            } else {
                $buf .= $ch;
            }
        }
        // @keyframes frames (from/to/0%) are legitimately unscoped; ignore them.
        $unscoped = array_filter($unscoped, static fn ($s) => !preg_match('/^(from|to|\d+%(\s*,\s*\d+%)*)$/', $s));
        $this->assertSame([], array_values($unscoped), 'Unscoped selectors: ' . implode(' | ', $unscoped));
    }
}
