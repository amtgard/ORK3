<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.EventMode.php';

/** Board-day dismiss keys, dismissed fall-through, uid-scoped dismissals, the interested rule. */
final class EventModeBoardDayPromptTest extends TestCase
{
    private function cand(int $detail, string $start, string $end, bool $signedIn, string $rsvp = ''): array
    {
        return ['EventId' => $detail + 1000, 'DetailId' => $detail, 'Name' => "E$detail", 'Start' => $start, 'End' => $end,
                'SignedIn' => $signedIn, 'Rsvp' => $rsvp !== '', 'RsvpStatus' => $rsvp];
    }

    public function testBoardDayRollsAtFiveAm(): void
    {
        $this->assertSame('2026-12-18', EventMode::BoardDay('2026-12-19 00:30'));
        $this->assertSame('2026-12-18', EventMode::BoardDay('2026-12-19 04:59'));
        $this->assertSame('2026-12-19', EventMode::BoardDay('2026-12-19 05:00'));
        $this->assertSame('2026-12-31', EventMode::BoardDay('2027-01-01 01:00:00'));
        $this->assertSame('2026-12-19', EventMode::BoardDay('2026-12-19'));
    }

    public function testKeyAtHalfPastMidnightIsYesterdaysBoardDay(): void
    {
        $c = [$this->cand(1934, '2026-12-18 09:00:00', '2026-12-20 16:00:00', true)];
        $p = EventMode::BuildPrompt($c, '2026-12-19 00:30', []);
        $this->assertSame('1934:2026-12-18', $p['Key']);
        // Hidden at 23:00 Friday stays hidden at 00:30, and returns at 05:00.
        $this->assertNull(EventMode::BuildPrompt($c, '2026-12-19 00:30', ['1934:2026-12-18']));
        $this->assertSame('1934:2026-12-19', EventMode::BuildPrompt($c, '2026-12-19 05:00', ['1934:2026-12-18'])['Key']);
    }

    public function testDismissedPickFallsThroughToTheNextRunningEvent(): void
    {
        $c = [
            $this->cand(1, '2026-12-18 09:00:00', '2026-12-20 16:00:00', true),
            $this->cand(2, '2026-12-17 09:00:00', '2026-12-20 16:00:00', false, 'going'),
            $this->cand(3, '2026-12-16 09:00:00', '2026-12-20 16:00:00', false, 'going'),
        ];
        $p = EventMode::BuildPrompt($c, '2026-12-19 10:00', []);
        $this->assertSame(1, $p['DetailId']);
        $this->assertSame(2, $p['More']);

        $p = EventMode::BuildPrompt($c, '2026-12-19 10:00', ['1:2026-12-19']);
        $this->assertSame(2, $p['DetailId']);
        $this->assertTrue($p['Visible']);
        $this->assertSame(1, $p['More']);
        $this->assertSame('2:2026-12-19', $p['Key']);

        $this->assertNull(EventMode::BuildPrompt($c, '2026-12-19 10:00', ['1:2026-12-19', '2:2026-12-19', '3:2026-12-19']));
    }

    public function testTwoEventsAtHalfPastMidnight(): void
    {
        // Friday-only event ends at 23:00; the weekend runs on. At 00:30 Saturday both are
        // still on the Friday board day.
        $c = [
            $this->cand(10, '2026-12-18 18:00:00', '2026-12-18 23:00:00', true),
            $this->cand(11, '2026-12-17 09:00:00', '2026-12-20 16:00:00', false, 'going'),
        ];
        $p = EventMode::BuildPrompt($c, '2026-12-19 00:30', []);
        $this->assertSame(10, $p['DetailId']);
        $this->assertSame('10:2026-12-18', $p['Key']);
        $this->assertSame(1, $p['More']);
        $p = EventMode::BuildPrompt($c, '2026-12-19 00:30', ['10:2026-12-18']);
        $this->assertSame(11, $p['DetailId']);
        $this->assertSame('11:2026-12-18', $p['Key']);
        $this->assertSame(0, $p['More']);
    }

    public function testInterestedOnlyShowsOnARunningDay(): void
    {
        $tomorrow = [$this->cand(5, '2026-12-19 09:00:00', '2026-12-20 16:00:00', false, 'interested')];
        $this->assertNull(EventMode::BuildPrompt($tomorrow, '2026-12-18 22:00', []), 'interested: no hidden early strip');
        $p = EventMode::BuildPrompt($tomorrow, '2026-12-19 10:00', []);
        $this->assertNotNull($p);
        $this->assertTrue($p['Visible']);
        $going = [$this->cand(5, '2026-12-19 09:00:00', '2026-12-20 16:00:00', false, 'going')];
        $this->assertFalse(EventMode::BuildPrompt($going, '2026-12-18 22:00', [])['Visible']);
    }

    public function testDismissalsAreScopedToTheUser(): void
    {
        $stored = EventMode::StoreDismissed(null, 7, '1:2026-12-18');
        $this->assertSame(['uid' => 7, 'keys' => ['1:2026-12-18']], $stored);
        $this->assertSame(['1:2026-12-18'], EventMode::DismissedFor($stored, 7));
        $this->assertSame([], EventMode::DismissedFor($stored, 8));
        $this->assertSame([], EventMode::DismissedFor(['1:2026-12-18'], 7), 'old unscoped list is ignored');
        $this->assertSame([], EventMode::DismissedFor(null, 7));
        $this->assertSame(['uid' => 8, 'keys' => ['2:2026-12-18']], EventMode::StoreDismissed($stored, 8, '2:2026-12-18'));
        $this->assertSame(['1:2026-12-18', '2:2026-12-18'], EventMode::StoreDismissed($stored, 7, '2:2026-12-18')['keys']);
    }

    public function testOnlyCandidateKeysAreDismissable(): void
    {
        $c = [$this->cand(1934, '2026-12-18 09:00:00', '2026-12-20 16:00:00', true)];
        $now = '2026-12-19 00:30';
        $this->assertTrue(EventMode::IsDismissableKey('1934:2026-12-18', $c, $now));
        $this->assertTrue(EventMode::IsDismissableKey('1934:2026-12-19', $c, $now));
        $this->assertFalse(EventMode::IsDismissableKey('1935:2026-12-18', $c, $now), 'not a candidate');
        $this->assertFalse(EventMode::IsDismissableKey('1934:2026-11-01', $c, $now), 'date far from the board day');
        $this->assertFalse(EventMode::IsDismissableKey('1934:2026-12-18;x', $c, $now));
        $this->assertFalse(EventMode::IsDismissableKey('1934:2026-12-18', [], $now));
    }

    public function testPromptScriptUsesTheBoardDayForDayN(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/orkui/template/revised-frontend/_event_mode_prompt.tpl');
        $this->assertStringContainsString('var tail = ymd(new Date(now.getTime() - 5 * 3600000));', $src);
        $this->assertMatchesRegularExpression('/var bday = tail < s \? s : tail;.*dn = new Date\(\(bday > e \? e : bday\)/s', $src);
        $this->assertStringContainsString("'X-Requested-With': 'XMLHttpRequest'", $src);
    }

    public function testDismissEndpointChecksOriginAndCandidates(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/orkui/controller/controller.EventModeAjax.php');
        $this->assertSame(1, preg_match('/function dismiss\(.*?\n    }\n/s', $src, $m));
        $b = $m[0];
        $this->assertStringContainsString("REQUEST_METHOD", $b);
        $this->assertStringContainsString('same_origin($_SERVER)', $b);
        $this->assertStringContainsString('HTTP_X_REQUESTED_WITH', $b);
        $this->assertStringContainsString('IsDismissableKey', $b);
        $this->assertStringContainsString('StoreDismissed', $b);
    }

    public function testClearActionEmptiesDismissedListAndMemo(): void
    {
        $root = dirname(__DIR__, 2);
        $ctl = (string) file_get_contents($root . '/system/lib/system/class.Controller.php');
        $this->assertSame(1, preg_match('/function clear_event_mode_prompt_state\(.*?\n    }\n/s', $ctl, $m));
        $this->assertStringContainsString('bust_event_mode_prompt_cache()', $m[0]);
        $this->assertStringContainsString('unset($this->session->{EventMode::PROMPT_DISMISSED_KEY})', $m[0]);
        // Once the stored value is gone, nothing reads as dismissed and a fresh dismiss starts clean.
        $this->assertSame([], EventMode::DismissedFor(null, 7));
        $this->assertSame(['uid' => 7, 'keys' => ['1:2026-12-18']], EventMode::StoreDismissed(null, 7, '1:2026-12-18'));
    }

    public function testLoginAndLogoutClearPromptState(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/orkui/controller/controller.Login.php');
        $this->assertSame(4, substr_count($src, '$this->clear_event_mode_prompt_state();'));
        foreach (['logout', 'logout_all'] as $fn) {
            $this->assertSame(1, preg_match('/function ' . $fn . '\(.*?\n    }\n/s', $src, $m), $fn);
            $this->assertLessThan(strpos($m[0], '$this->Login->'), strpos($m[0], 'clear_event_mode_prompt_state'), $fn);
        }
    }
}
