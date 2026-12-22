<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * bgl_enabled() (system/lib/ork3/common.php) is the one kill-switch check the templates use.
 * A missing BGL_ENABLED constant means the library is OFF. The test bootstrap loads config.test.php,
 * which defines the constant, so the defined/undefined cases run in a fresh `php` process that loads
 * only common.php.
 */
final class BattleGameEnabledHelperTest extends TestCase
{
    private function run1(string $code): string
    {
        $common = dirname(__DIR__, 2) . '/system/lib/ork3/common.php';
        $cmd = escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg('require ' . var_export($common, true) . '; ' . $code);
        $out = [];
        $rc = 0;
        exec($cmd . ' 2>&1', $out, $rc);
        $this->assertSame(0, $rc, implode("\n", $out));
        return implode("\n", $out);
    }

    public function testUndefinedMeansOff(): void
    {
        $this->assertSame('false', $this->run1('var_export(bgl_enabled());'));
    }

    public function testDefinedTrueMeansOn(): void
    {
        $this->assertSame('true', $this->run1('define("BGL_ENABLED", true); var_export(bgl_enabled());'));
    }

    public function testDefinedFalseMeansOff(): void
    {
        $this->assertSame('false', $this->run1('define("BGL_ENABLED", false); var_export(bgl_enabled());'));
    }

    public function testInThisProcessItFollowsTheConfigConstant(): void
    {
        $this->assertTrue(function_exists('bgl_enabled'));
        $this->assertSame(defined('BGL_ENABLED') && (bool) constant('BGL_ENABLED'), bgl_enabled());
    }

    public function testNoTemplateReadsTheConstantDirectly(): void
    {
        $root = dirname(__DIR__, 2);
        foreach ([
            'orkui/template/default/default.theme',
            'orkui/template/default/Attendance_park.tpl',
            'orkui/template/revised-frontend/Parknew_index.tpl',
            'orkui/template/revised-frontend/Kingdomnew_index.tpl',
        ] as $f) {
            $src = (string) file_get_contents($root . '/' . $f);
            $this->assertStringNotContainsString('BGL_ENABLED', $src, $f);
            $this->assertStringContainsString('bgl_enabled()', $src, $f);
        }
    }
}
