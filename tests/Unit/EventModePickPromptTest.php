<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.EventMode.php';

final class EventModePickPromptTest extends TestCase
{
    private const NOW = '2026-11-21 12:00';

    private function cand(int $detail, string $start, bool $signedIn, string $end = '2026-11-22 16:00'): array
    {
        return ['EventId' => $detail + 1000, 'DetailId' => $detail, 'Name' => "E$detail",
                'Start' => $start, 'End' => $end, 'SignedIn' => $signedIn, 'Rsvp' => !$signedIn, 'RsvpStatus' => ''];
    }

    public function testSignedInBeatsLaterRsvp(): void
    {
        $r = EventMode::PickPrompt([
            $this->cand(1, '2026-11-21 09:00', false),
            $this->cand(2, '2026-11-20 09:00', true),
        ], self::NOW);
        $this->assertSame(2, $r['Pick']['DetailId']);
        $this->assertSame([1], array_column($r['Others'], 'DetailId'));
    }

    public function testLaterStartFirstAmongRsvps(): void
    {
        $r = EventMode::PickPrompt([
            $this->cand(1, '2026-11-19 09:00', false),
            $this->cand(2, '2026-11-21 09:00', false),
            $this->cand(3, '2026-11-20 09:00', false),
        ], self::NOW);
        $this->assertSame(2, $r['Pick']['DetailId']);
        $this->assertSame([3, 1], array_column($r['Others'], 'DetailId'));
    }

    public function testTieGoesToHigherDetailId(): void
    {
        $r = EventMode::PickPrompt([
            $this->cand(5, '2026-11-20 09:00', false),
            $this->cand(9, '2026-11-20 09:00', false),
        ], self::NOW);
        $this->assertSame(9, $r['Pick']['DetailId']);
    }

    public function testNonRunningDropped(): void
    {
        $r = EventMode::PickPrompt([
            $this->cand(1, '2026-11-25 09:00', true, '2026-11-26 16:00'),
            $this->cand(2, '2026-11-20 09:00', false),
        ], self::NOW);
        $this->assertSame(2, $r['Pick']['DetailId']);
        $this->assertSame([], $r['Others']);
    }

    public function testAllNonRunningIsNull(): void
    {
        $this->assertNull(EventMode::PickPrompt([$this->cand(1, '2026-11-25 09:00', true, '2026-11-26 16:00')], self::NOW));
        $this->assertNull(EventMode::PickPrompt([], self::NOW));
    }
}
