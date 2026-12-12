<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * One rule for whether a stored weather row may still be shown for a park,
 * shared by the weather page's map and list, its headline rundown, and its
 * event count. A park that goes dormant keeps its last fetch (up to two weeks
 * of forecast) in the table after cron stops refreshing it; that leftover
 * must not surface anywhere. Pure function; no database, no network.
 */
final class WeatherRowServabilityTest extends TestCase
{
    private const NOW = 1800000000;

    private function row(int $minutesAgo): array
    {
        return array('fetched_at' => date('Y-m-d H:i:s', self::NOW - $minutesAgo * 60));
    }

    public function testNoRowIsNeverServable(): void
    {
        $this->assertFalse(Weather::row_is_servable(null, true, self::NOW));
        $this->assertFalse(Weather::row_is_servable(array(), true, self::NOW));
        $this->assertFalse(Weather::row_is_servable(array('fetched_at' => ''), true, self::NOW));
        $this->assertFalse(Weather::row_is_servable(array('fetched_at' => 'not a date'), false, self::NOW));
    }

    public function testAnActiveParkRowIsServableAtAnyAge(): void
    {
        $this->assertTrue(Weather::row_is_servable($this->row(1), true, self::NOW));
        $this->assertTrue(Weather::row_is_servable($this->row(Weather::STALE_MIN + 1), true, self::NOW));
        $this->assertTrue(Weather::row_is_servable($this->row(3 * 24 * 60), true, self::NOW));
    }

    public function testADormantParkRowIsServableOnlyWhileFresh(): void
    {
        $this->assertTrue(Weather::row_is_servable($this->row(Weather::STALE_MIN - 1), false, self::NOW));
        $this->assertTrue(Weather::row_is_servable($this->row(Weather::STALE_MIN), false, self::NOW));
        $this->assertFalse(Weather::row_is_servable($this->row(Weather::STALE_MIN + 1), false, self::NOW));
    }

    public function testBifrostCrossingTheWeekItWentDormant(): void
    {
        // Last attendance 2026-10-10, so dormant from Dec 9; cron's last fetch
        // was three days before the page view yet still covered that day.
        $this->assertFalse(Weather::row_is_servable($this->row(3 * 24 * 60), false, self::NOW));
    }
}
