<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class EventModeAjaxRouteTest extends TestCase
{
    private const CONTROLLER = __DIR__ . '/../../orkui/controller/controller.EventModeAjax.php';

    private function body(string $method): string
    {
        $src = (string) file_get_contents(self::CONTROLLER);
        $this->assertSame(1, preg_match('/function ' . $method . '\(.*?\n    }\n/s', $src, $m), $method);
        return $m[0];
    }

    public function testActionsHaveNoRequiredParameters(): void
    {
        require_once DIR_UI . 'controller/controller.EventModeAjax.php';
        foreach (['snapshot', 'dismiss'] as $a) {
            $this->assertTrue(method_exists(Controller_EventModeAjax::class, $a), $a);
            $this->assertSame(0, (new ReflectionMethod(Controller_EventModeAjax::class, $a))->getNumberOfRequiredParameters(), $a);
        }
    }

    public function testSnapshotClosesSessionAfterSessionCheck(): void
    {
        $b = $this->body('snapshot');
        $ok = strpos($b, 'session_ok()');
        $close = strpos($b, 'session_write_close()');
        $this->assertNotFalse($ok);
        $this->assertNotFalse($close);
        $this->assertLessThan($close, $ok);
    }

    public function testDismissWritesSessionWithoutClosingIt(): void
    {
        $b = $this->body('dismiss');
        $this->assertStringNotContainsString('session_write_close', $b);
        $this->assertStringContainsString('PROMPT_DISMISSED_KEY', $b);
        $this->assertStringContainsString('IsValidPromptKey', $b);
    }

    public function testLoadsModelAndAnswersStatus5(): void
    {
        $src = (string) file_get_contents(self::CONTROLLER);
        $this->assertStringContainsString("load_model('EventMode')", $src);
        $this->assertStringContainsString("'status' => 5", $src);
    }
}
