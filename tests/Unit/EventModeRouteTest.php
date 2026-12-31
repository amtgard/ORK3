<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class EventModeRouteTest extends TestCase
{
    private const CONTROLLER = __DIR__ . '/../../orkui/controller/controller.EventMode.php';

    public function testIndexExistsWithNoRequiredParameters(): void
    {
        require_once DIR_UI . 'controller/controller.EventMode.php';
        $this->assertTrue(method_exists(Controller_EventMode::class, 'index'));
        $this->assertSame(0, (new ReflectionMethod(Controller_EventMode::class, 'index'))->getNumberOfRequiredParameters());
    }

    public function testRequireLoginPrecedesThemeSwitch(): void
    {
        $src = (string) file_get_contents(self::CONTROLLER);
        $login = strpos($src, 'require_login(');
        $theme = strpos($src, 'theme_template');
        $this->assertNotFalse($login);
        $this->assertNotFalse($theme);
        $this->assertLessThan($theme, $login);
    }

    public function testReadOnlyPage(): void
    {
        $this->assertStringNotContainsString('$_POST', (string) file_get_contents(self::CONTROLLER));
    }

    public function testTemplateEmbedsPayloadSafely(): void
    {
        $tpl = (string) file_get_contents(__DIR__ . '/../../orkui/template/revised-frontend/EventMode_index.tpl');
        foreach (['id="evm-data"', 'JSON_HEX_TAG', 'id="evm-main"', 'data-uir', 'evm-appbar-name', 'evm-appbar-sub', 'evm-appbar-menu',
                  'evm-sec-today', 'evm-sec-agenda', 'evm-sec-feast', 'evm-sec-people', 'evm-sec-info', 'id="evm-sheet"', 'id="evm-toast"', 'id="evm-status"'] as $needle) {
            $this->assertStringContainsString($needle, $tpl, $needle);
        }
    }
}
