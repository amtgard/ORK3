<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ReleaseUtilization::DurationQuantile feeds the survey "time to complete" cards: the
 * median and 95th percentile of response durations, which a plain average
 * could not represent once a few tabs were left open for days.
 */
final class ReportDurationQuantileTest extends TestCase
{
    public function testEmptyListIsNull(): void
    {
        $this->assertNull(ReleaseUtilization::DurationQuantile([], 0.5));
        $this->assertNull(ReleaseUtilization::DurationQuantile([0, -5], 0.5), 'non-positive durations are ignored');
    }

    public function testMedianOfOddCount(): void
    {
        $this->assertSame(72.0, ReleaseUtilization::DurationQuantile([90, 60, 72], 0.5));
    }

    public function testMedianOfEvenCountInterpolates(): void
    {
        $this->assertSame(66.0, ReleaseUtilization::DurationQuantile([60, 72], 0.5));
    }

    public function testOutliersDoNotMoveTheMedian(): void
    {
        // 9 quick responses and one tab left open for 12 days
        $d = [40, 50, 60, 70, 72, 80, 90, 100, 120, 12 * 86400];
        $this->assertSame(76.0, ReleaseUtilization::DurationQuantile($d, 0.5));
        $this->assertGreaterThan(100.0, ReleaseUtilization::DurationQuantile($d, 0.95));
        $this->assertLessThan(12 * 86400, ReleaseUtilization::DurationQuantile($d, 0.95), 'p95 sits between the tail and the outlier');
    }

    public function testEndpointsAndClamping(): void
    {
        $this->assertSame(10.0, ReleaseUtilization::DurationQuantile([30, 10, 20], 0.0));
        $this->assertSame(30.0, ReleaseUtilization::DurationQuantile([30, 10, 20], 1.0));
        $this->assertSame(30.0, ReleaseUtilization::DurationQuantile([30, 10, 20], 7.0), 'q above 1 clamps');
    }

    public function testSingleValue(): void
    {
        $this->assertSame(45.0, ReleaseUtilization::DurationQuantile([45], 0.95));
    }
}
