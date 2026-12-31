<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.EventMode.php';

final class EventModePromptMemoTest extends TestCase
{
    private function counter(int &$n, array $ret = [['DetailId' => 1]]): callable
    {
        return function () use (&$n, $ret) {
            $n++;
            return $ret;
        };
    }

    public function testMissComputesOnce(): void
    {
        $n = 0;
        $r = EventMode::MemoPrompt(null, 7, 1000, $this->counter($n));
        $this->assertFalse($r['hit']);
        $this->assertSame(1, $n);
        $this->assertSame(['uid' => 7, 'at' => 1000, 'list' => [['DetailId' => 1]]], $r['cache']);
    }

    public function testHitInsideTtl(): void
    {
        $n = 0;
        $cache = ['uid' => 7, 'at' => 1000, 'list' => [['DetailId' => 9]]];
        $r = EventMode::MemoPrompt($cache, 7, 1119, $this->counter($n));
        $this->assertTrue($r['hit']);
        $this->assertSame(0, $n);
        $this->assertSame([['DetailId' => 9]], $r['entry']);
    }

    public function testTtlBoundaryRecomputes(): void
    {
        $n = 0;
        $cache = ['uid' => 7, 'at' => 1000, 'list' => []];
        $r = EventMode::MemoPrompt($cache, 7, 1000 + EventMode::PROMPT_TTL, $this->counter($n));
        $this->assertFalse($r['hit']);
        $this->assertSame(1, $n);
    }

    public function testOtherUidRecomputes(): void
    {
        $n = 0;
        $r = EventMode::MemoPrompt(['uid' => 8, 'at' => 1000, 'list' => []], 7, 1001, $this->counter($n));
        $this->assertFalse($r['hit']);
        $this->assertSame(1, $n);
    }

    /** @dataProvider malformed */
    public function testMalformedCacheRecomputes($cache): void
    {
        $n = 0;
        $r = EventMode::MemoPrompt($cache, 7, 1001, $this->counter($n));
        $this->assertFalse($r['hit']);
        $this->assertSame(1, $n);
    }

    public static function malformed(): array
    {
        return [['x'], [[]], [['uid' => 7, 'at' => 1000]], [null]];
    }

    private function cand(int $detail, string $start, string $end, bool $signedIn, string $rsvp = ''): array
    {
        return ['EventId' => 812, 'DetailId' => $detail, 'Name' => 'Midreign', 'Start' => $start, 'End' => $end,
                'SignedIn' => $signedIn, 'Rsvp' => $rsvp !== '', 'RsvpStatus' => $rsvp];
    }

    public function testBuildPromptShape(): void
    {
        $p = EventMode::BuildPrompt([
            $this->cand(1934, '2026-12-18 09:00:00', '2026-12-20 16:00:00', true, 'going'),
            $this->cand(1940, '2026-12-17 09:00:00', '2026-12-19 16:00:00', false, 'interested'),
        ], '2026-12-18 10:00', []);
        $this->assertSame(
            ['EventId' => 812, 'DetailId' => 1934, 'Name' => 'Midreign', 'Reason' => 'signed_in', 'RsvpStatus' => 'going',
             'Start' => '2026-12-18 09:00', 'End' => '2026-12-20 16:00', 'Visible' => true,
             'Key' => '1934:2026-12-18', 'More' => 1],
            $p
        );
    }

    public function testDismissedKeyReturnsNull(): void
    {
        $c = [$this->cand(1934, '2026-12-18 09:00:00', '2026-12-20 16:00:00', true)];
        $this->assertNull(EventMode::BuildPrompt($c, '2026-12-18 10:00', ['1934:2026-12-18']));
        $this->assertNotNull(EventMode::BuildPrompt($c, '2026-12-19 10:00', ['1934:2026-12-18']));
    }

    public function testInWindowNotRunningIsHidden(): void
    {
        $c = [$this->cand(1934, '2026-12-19 09:00:00', '2026-12-20 16:00:00', false, 'going')];
        $p = EventMode::BuildPrompt($c, '2026-12-18 22:00', []);
        $this->assertNotNull($p);
        $this->assertFalse($p['Visible']);
        $this->assertSame('rsvp', $p['Reason']);
        $this->assertSame('going', $p['RsvpStatus']);
        $this->assertSame(0, $p['More']);
    }

    public function testNoCandidatesIsNull(): void
    {
        $this->assertNull(EventMode::BuildPrompt([], '2026-12-18 10:00', []));
    }

    public function testAddDismissedKey(): void
    {
        $this->assertSame(['a', 'b'], EventMode::AddDismissedKey(['a', 'b'], 'b'));
        $this->assertSame(['a', 'b'], EventMode::AddDismissedKey(['b', 'a'], 'b'));
        $list = [];
        for ($i = 1; $i <= 25; $i++) {
            $list = EventMode::AddDismissedKey($list, "$i:2026-12-18");
        }
        $this->assertCount(EventMode::PROMPT_DISMISSED_MAX, $list);
        $this->assertSame('6:2026-12-18', $list[0]);
        $this->assertSame('25:2026-12-18', end($list));
    }

    public function testIsValidPromptKey(): void
    {
        $this->assertTrue(EventMode::IsValidPromptKey('1934:2026-12-18'));
        $this->assertFalse(EventMode::IsValidPromptKey('x'));
        $this->assertFalse(EventMode::IsValidPromptKey('1934:2026-1-8'));
        $this->assertFalse(EventMode::IsValidPromptKey('1934:2026-12-18;drop'));
        $this->assertFalse(EventMode::IsValidPromptKey("1934:2026-12-18\n"));
    }
}
