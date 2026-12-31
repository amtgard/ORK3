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

    /** The banner is the one way in from a page, so the event page RSVP must refresh it. */
    public function testEventPageReliesOnTheBanner(): void
    {
        $this->assertStringNotContainsString('Enter Event Mode', $this->src('orkui/template/revised-frontend/Eventnew_index.tpl'));
        $this->assertStringContainsString('EventMode/index/', $this->src('orkui/template/revised-frontend/_event_mode_prompt.tpl'));
    }

    /** Every controller that writes an RSVP refreshes the banner before it answers. */
    public function testEveryRsvpWriteRefreshesTheBanner(): void
    {
        $writes = 0;
        foreach (glob(dirname(__DIR__, 2) . '/orkui/controller/controller.*.php') ?: [] as $file) {
            $src = (string)file_get_contents($file);
            preg_match_all('/->(?:toggle_rsvp|set_rsvp|set_rsvp_dated|withdraw_rsvp_self|remove_rsvp)\(.*?exit;/s', $src, $m);
            foreach ($m[0] as $block) {
                $writes++;
                // A failed Ajax write exits early; the success path is what must bust.
                $after = substr($src, (int)strpos($src, $block), 1500);
                $this->assertStringContainsString('bust_event_mode_prompt_cache($', $after, basename($file) . ': ' . substr($block, 0, 80));
            }
        }
        $this->assertSame(7, $writes, 'RSVP write sites');
    }

    /** toggle_rsvp without a token is refused, and it turned an "interested" cancel into "going". */
    public function testProfileCancelWithdrawsWithTheToken(): void
    {
        $src = $this->src('orkui/controller/controller.Player.php');
        $this->assertStringNotContainsString('toggle_rsvp', $src);
        $this->assertSame(2, preg_match_all('/withdraw_rsvp_self\([^;]*session->token/', $src));
    }

    /** Only a strip that shows takes the survey banner's place; one the device clock reveals hides it. */
    public function testHiddenPromptLeavesTheSurveyBanner(): void
    {
        $theme = $this->src('orkui/template/default/default.theme');
        $this->assertStringContainsString("empty(\$EventModePrompt['Visible'])", $theme);
        $this->assertStringContainsString("getElementById('evm-prompt')", $theme);
        $this->assertStringContainsString("!empty(\$this->data['EventModePrompt']['Visible'])", $this->src('system/lib/system/class.Controller.php'));
    }

    public function testEventPageRsvpCanClearAndRefreshesTheBanner(): void
    {
        $src = $this->src('orkui/controller/controller.Event.php');
        $this->assertMatchesRegularExpression('/\$action === \'rsvp\'.*?withdraw_rsvp_self.*?bust_event_mode_prompt_cache\(\$detail_id\).*?exit;/s', $src);
    }
}
