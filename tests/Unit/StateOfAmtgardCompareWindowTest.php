<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * StateOfAmtgard::CompareWindow: the same dates one year earlier.
 */
final class StateOfAmtgardCompareWindowTest extends TestCase
{
    public function testCalendarYear(): void
    {
        $this->assertSame(['start' => '2025-01-01', 'end' => '2025-12-31'], StateOfAmtgard::CompareWindow('2026-01-01', '2026-12-31'));
    }

    public function testSeasonStaysASeason(): void
    {
        $this->assertSame(['start' => '2025-05-01', 'end' => '2025-08-31'], StateOfAmtgard::CompareWindow('2026-05-01', '2026-08-31'));
    }

    public function testLeapDayFallsBackToFeb28(): void
    {
        $this->assertSame(['start' => '2023-02-28', 'end' => '2023-03-01'], StateOfAmtgard::CompareWindow('2024-02-29', '2024-03-01'));
    }

    public function testOrdinaryFebruaryIsUnchanged(): void
    {
        $this->assertSame(['start' => '2024-02-28', 'end' => '2024-02-28'], StateOfAmtgard::CompareWindow('2025-02-28', '2025-02-28'));
    }

    public function testCheapSectionsOnly(): void
    {
        $this->assertSame(['kingdoms', 'classes', 'longevity', 'awards', 'players'], StateOfAmtgard::COMPARE_SECTIONS);
    }
}
