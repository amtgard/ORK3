<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The on-screen colours (.bgm-c-<key> in battlegame-map.css) must equal the catalogue hexes that print and export use. */
final class BattleGameMapColorsCssTest extends TestCase
{
    public function testEveryMapColourInTheStylesheetMatchesTheCatalogue(): void
    {
        $css = (string) file_get_contents(ORK3_ROOT . '/orkui/template/default/style/battlegame-map.css');
        preg_match_all('/\.bgm-c-([a-z]+)\s*\{\s*--bgm-c:\s*(#[0-9a-fA-F]{3,8})\s*;\s*\}/', $css, $m, PREG_SET_ORDER);
        $this->assertNotEmpty($m, 'no .bgm-c-<key> { --bgm-c: #hex; } rules found');
        $found = [];
        foreach ($m as [, $key, $hex]) {
            $found[$key] = strtolower($hex);
        }
        $want = [];
        foreach (BattleGameCatalog::MAP_COLORS as $key => [, $hex]) {
            $want[$key] = strtolower($hex);
        }
        ksort($found);
        ksort($want);
        $this->assertSame($want, $found, 'battlegame-map.css colours differ from BattleGameCatalog::MAP_COLORS');
    }
}
