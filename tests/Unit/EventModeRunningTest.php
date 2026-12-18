<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.EventMode.php';

final class EventModeRunningTest extends TestCase
{
    public static function cases(): array
    {
        $s = '2026-11-20 09:00';
        $e = '2026-11-22 16:00';
        return [
            'day before'        => [$s, $e, '2026-11-19 23:59', false, 'upcoming'],
            'first midnight'    => [$s, $e, '2026-11-20 00:00', true, 'live'],
            'middle'            => [$s, $e, '2026-11-21 12:00', true, 'live'],
            'last day late'     => [$s, $e, '2026-11-22 23:59', true, 'live'],
            'last night tail'   => [$s, $e, '2026-11-23 04:59', true, 'live'],
            'tail over'         => [$s, $e, '2026-11-23 05:00', false, 'ended'],
            'zero end same day' => [$s, '0000-00-00 00:00', '2026-11-20 10:00', true, 'live'],
            'zero end next day' => [$s, '0000-00-00 00:00', '2026-11-21 06:00', false, 'ended'],
            'end before start'  => [$s, '2025-11-20 16:00', '2026-11-20 10:00', true, 'live'],
            'single day tail'   => [$s, '2026-11-20 16:00', '2026-11-21 04:00', true, 'live'],
            'null dates'        => [null, null, '2026-11-20 10:00', false, 'ended'],
        ];
    }

    /** @dataProvider cases */
    public function testIsRunningAndState(?string $start, ?string $end, string $now, bool $running, string $state): void
    {
        $this->assertSame($running, EventMode::IsRunning($start, $end, $now));
        $this->assertSame($state, EventMode::State($start, $end, $now));
    }

    public function testSecondsInNowAreAccepted(): void
    {
        $this->assertTrue(EventMode::IsRunning('2026-11-20 09:00', '2026-11-22 16:00', '2026-11-23 04:59:59'));
        $this->assertFalse(EventMode::IsRunning('2026-11-20 09:00', '2026-11-22 16:00', '2026-11-23 05:00:00'));
    }
}
