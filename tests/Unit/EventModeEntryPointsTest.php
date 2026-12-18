<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class EventModeEntryPointsTest extends TestCase
{
    private function src(string $rel): string
    {
        $root = dirname(__DIR__, 2) . '/';
        return (string)file_get_contents($root . $rel);
    }

    public function testEventControllerHasModeAlias(): void
    {
        $src = $this->src('orkui/controller/controller.Event.php');
        $this->assertMatchesRegularExpression('/function\s+mode\s*\(\s*\$p\s*=\s*null\s*\)/', $src);
        $this->assertStringContainsString("'EventMode/index/'", $src);
    }

    public function testSignInRedirectsEventScopeToEventMode(): void
    {
        $src = $this->src('orkui/controller/controller.SignIn.php');
        $this->assertMatchesRegularExpression("/ScopeType'\]\s*\?\?\s*''\)\s*===\s*'event'.*?EventMode\/index\//s", $src);
        $this->assertStringContainsString('Player/profile/', $src);
        $this->assertStringContainsString('bust_event_mode_prompt_cache', $src);
    }

    public function testTemplateButtonGuardedByIsRunning(): void
    {
        $src = $this->src('orkui/template/revised-frontend/Eventnew_index.tpl');
        $this->assertMatchesRegularExpression('/EventMode::IsRunning.*?Enter Event Mode/s', $src);
    }
}
