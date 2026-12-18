<?php

use PHPUnit\Framework\TestCase;

class EventModePromptPartialTest extends TestCase
{
    private function render($prompt, int $suppress = 0): string
    {
        if (!defined('UIR')) {
            define('UIR', 'http://x/?Route=');
        }
        $EventModePrompt = $prompt;
        $EventModeSuppressDetailId = $suppress;
        ob_start();
        include dirname(__DIR__, 2) . '/orkui/template/revised-frontend/_event_mode_prompt.tpl';
        return (string) ob_get_clean();
    }

    private function prompt(array $o = []): array
    {
        return array_merge([
            'EventId' => 812, 'DetailId' => 1934, 'Name' => 'Midreign', 'Reason' => 'signed_in',
            'RsvpStatus' => '', 'Start' => '2026-12-18 09:00', 'End' => '2026-12-20 16:00',
            'Visible' => true, 'Key' => '1934:2026-12-18', 'More' => 0,
        ], $o);
    }

    public function testNullPromptIsEmpty(): void
    {
        $this->assertSame('', trim($this->render(null)));
    }

    public function testSameOccurrenceSuppressed(): void
    {
        $this->assertSame('', trim($this->render($this->prompt(), 1934)));
    }

    public function testNameEscapedAndTitleExact(): void
    {
        $h = $this->render($this->prompt(['Name' => 'A <b>&']));
        $this->assertStringContainsString('<strong>A &lt;b&gt;&amp;</strong>', $h);
        $this->assertStringNotContainsString('<b>', $h);
        $this->assertStringContainsString("It's time for <strong>", $h);
        $this->assertStringContainsString('&mdash; enter Event Mode', $h);
    }

    public function testHiddenOnlyWhenNotVisible(): void
    {
        $this->assertMatchesRegularExpression('/data-end="[^"]*" hidden>/', $this->render($this->prompt(['Visible' => false])));
        $this->assertDoesNotMatchRegularExpression('/data-end="[^"]*" hidden>/', $this->render($this->prompt()));
    }

    public function testKeyCloseAndLink(): void
    {
        $h = $this->render($this->prompt());
        $this->assertStringContainsString('data-key="1934:2026-12-18"', $h);
        $this->assertStringContainsString('aria-label="Hide for today"', $h);
        $this->assertStringContainsString('EventMode/index/812/1934"', $h);
        $this->assertStringContainsString("You're signed in", $h);
    }

    public function testRsvpSubCopy(): void
    {
        $this->assertStringContainsString("You're interested", $this->render($this->prompt(['Reason' => 'rsvp', 'RsvpStatus' => 'interested'])));
        $this->assertStringContainsString("You're going", $this->render($this->prompt(['Reason' => 'rsvp', 'RsvpStatus' => 'going'])));
        $this->assertStringContainsString('+1 more event', $this->render($this->prompt(['More' => 1])));
    }

    public function testControllerSourceWiring(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/system/lib/system/class.Controller.php');
        $this->assertMatchesRegularExpression("/'Controller_DuesAjax',.*'Controller_EventModeAjax',.*\\]\\);/s", $src);
        $this->assertSame(1, preg_match_all('/->event_mode_prompt\(/', $src));
        $guard = strpos($src, "substr(get_class(\$this), -4) !== 'Ajax' && !in_array(get_class(\$this), ['Controller_EventMode']");
        $this->assertNotFalse($guard);
        $this->assertGreaterThan($guard, strpos($src, '->event_mode_prompt('));
    }
}
