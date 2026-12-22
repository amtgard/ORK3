<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** BattleGame_shell.tpl: the header and the navigation every battle game page shares. */
final class BattleGameFeaturesShellNavTest extends TestCase
{
    private const TPL = __DIR__ . '/../../orkui/template/default/';

    protected function setUp(): void
    {
        defined('UIR') || define('UIR', 'index.php?Route=');
        defined('HTTP_TEMPLATE') || define('HTTP_TEMPLATE', 'http://localhost/orkui/template/');
        BattleGameFeatures::allOff();
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
    }

    private function render(array $BglShell, ?array $BglNav, bool $BglEnabled = true): string
    {
        ob_start();
        include self::TPL . 'BattleGame_shell.tpl';
        return (string) ob_get_clean();
    }

    /** @return string[] the entries' labels, the current one marked with * */
    private function entries(string $html): array
    {
        preg_match_all('/class="bgl-nav-link( is-active)?"[^>]*>([^<]+)</', $html, $m, PREG_SET_ORDER);
        return array_map(static fn ($x) => ($x[1] !== '' ? '*' : '') . $x[2], $m);
    }

    public function testAVisitorSeesOnlyWhatAVisitorMayOpen(): void
    {
        $this->assertSame(['*Find'], $this->entries($this->render(['section' => 'library'], ['uid' => 0, 'park_id' => 0, 'ours' => false])));
    }

    public function testASignedInPlayerGetsFindMyGamesAndFields(): void
    {
        foreach ([false, true] as $ours) {
            $who = ['uid' => 5, 'park_id' => 7, 'ours' => $ours];
            foreach (['mine', 'ours', 'saved'] as $section) {
                $html = $this->render(['section' => $section], $who);
                $this->assertSame(['Find', '*My games', 'Fields'], $this->entries($html), $section);
                $this->assertStringContainsString('is-active" aria-current="' . ($section === 'mine' ? 'page' : 'true') . '"', $html, $section);
            }
        }
    }

    public function testAdditionsAddTheirEntriesOnlyWhileTheyAreOn(): void
    {
        BattleGameFeatures::override(array_fill_keys(array_keys(BattleGameFeatures::FLAGS), true));
        $entries = $this->entries($this->render(['section' => 'library'], ['uid' => 5, 'park_id' => 7, 'ours' => false]));
        $added = array_slice($entries, 3);
        $this->assertCount(count(BattleGameFeatures::slots()['library_nav'] ?? []), $added);
        $this->assertContains('Plans', $added);
        $this->assertNotContains('Prop kit', $added);
    }

    public function testAParkPageKeepsItsParkAndAChildPageIsNotThePageItself(): void
    {
        $html = $this->render(['section' => 'library', 'park_id' => 33, 'crumbs' => [['Battle games', UIR . 'BattleGame/index'], ['<b>Game</b>', null]]], ['uid' => 5, 'park_id' => 7, 'ours' => false]);
        $this->assertStringContainsString('BattleGame/index/Park/33"', $html);
        $this->assertStringContainsString('BattleGame/fields&amp;scope=all&amp;park_id=33"', $html);
        $this->assertStringContainsString('is-active" aria-current="true"', $html);
        $this->assertStringContainsString('<li aria-current="page">&lt;b&gt;Game&lt;/b&gt;</li>', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    public function testNoNavigationWhileTheLibraryIsOff(): void
    {
        $this->assertStringNotContainsString('bgl-nav', $this->render(['section' => 'library'], null, false));
    }

    public function testEveryPageTemplateUsesTheShell(): void
    {
        foreach (glob(self::TPL . 'BattleGame{_,X_}*.tpl', GLOB_BRACE) ?: [] as $f) {
            if (basename($f) === 'BattleGame_shell.tpl') {
                continue;
            }
            $src = (string) file_get_contents($f);
            $this->assertStringContainsString("include __DIR__ . '/BattleGame_shell.tpl'", $src, basename($f));
            $this->assertStringContainsString('style/reports.css', $src, basename($f));
            $this->assertMatchesRegularExpression('/class="rp-root [^"]*bgl-root/', $src, basename($f));
        }
    }
}
