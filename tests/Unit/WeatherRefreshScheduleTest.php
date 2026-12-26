<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The weather refresh schedule: how old a park's stored weather may get before
 * cron refreshes it, by how soon the park next meets, and what a stored row may
 * show on a page once it has aged. Pure functions; no database, no network.
 */
final class WeatherRefreshScheduleTest extends TestCase
{
    private const NOW = 1800000000;

    private function at(int $minutesAgo): string
    {
        return date('Y-m-d H:i:s', self::NOW - $minutesAgo * 60);
    }

    public function testAParkMeetingTodayIsHourlyAndEveryOtherParkNinetyMinutes(): void
    {
        $this->assertSame(60, Weather::refresh_interval_minutes(0));
        $this->assertSame(90, Weather::refresh_interval_minutes(1));
        $this->assertSame(90, Weather::refresh_interval_minutes(4));
        $this->assertSame(90, Weather::refresh_interval_minutes(30));
        $this->assertSame(90, Weather::refresh_interval_minutes(null));
    }

    public function testAnEventAlreadyUnderWayCountsAsToday(): void
    {
        $this->assertSame(60, Weather::refresh_interval_minutes(-2));
    }

    public function testAParkWithNoRowIsAlwaysDue(): void
    {
        $this->assertTrue(Weather::refresh_is_due(null, null, self::NOW));
        $this->assertTrue(Weather::refresh_is_due('', 0, self::NOW));
        $this->assertTrue(Weather::refresh_is_due('not a date', 0, self::NOW));
    }

    public function testDueDependsOnTheParksSchedule(): void
    {
        // 70 minutes old: due for a park meeting today, not for any other park.
        $this->assertTrue(Weather::refresh_is_due($this->at(70), 0, self::NOW));
        $this->assertFalse(Weather::refresh_is_due($this->at(70), 1, self::NOW));
        $this->assertFalse(Weather::refresh_is_due($this->at(70), null, self::NOW));
        // 90 minutes old: due for every park, whenever it next meets.
        $this->assertTrue(Weather::refresh_is_due($this->at(90), 1, self::NOW));
        $this->assertTrue(Weather::refresh_is_due($this->at(90), 5, self::NOW));
        $this->assertTrue(Weather::refresh_is_due($this->at(90), null, self::NOW));
    }

    public function testSlackLetsTheHalfHourlyCronHitAnHourlySchedule(): void
    {
        // Fetched 58 minutes ago by a run that finished a little late: the run on
        // the hour must still take it, or the park waits another 30 minutes.
        $this->assertTrue(Weather::refresh_is_due($this->at(58), 0, self::NOW));
        $this->assertFalse(Weather::refresh_is_due($this->at(30), 0, self::NOW));
    }

    public function testAFreshRowIsShownWhole(): void
    {
        $row = ['fetched_at' => $this->at(45), 'current_temp_f' => 71.0, 'current_code' => 2,
            'current_is_day' => 1, 'current_wind_mph' => 5.0, 'today_high_f' => 80.0, 'forecast_json' => '{}'];
        $this->assertSame($row, Weather::presentable_row($row, self::NOW));
    }

    public function testCurrentConditionsAreBlankedOnceTheyAreNotCurrent(): void
    {
        $row = ['fetched_at' => $this->at(300), 'current_temp_f' => 71.0, 'current_code' => 2,
            'current_is_day' => 1, 'current_wind_mph' => 5.0, 'today_high_f' => 80.0, 'forecast_json' => '{"daily":{}}'];
        $shown = Weather::presentable_row($row, self::NOW);
        $this->assertNull($shown['current_temp_f']);
        $this->assertNull($shown['current_code']);
        $this->assertNull($shown['current_is_day']);
        $this->assertNull($shown['current_wind_mph']);
        // The day-by-day forecast survives.
        $this->assertSame(80.0, $shown['today_high_f']);
        $this->assertSame('{"daily":{}}', $shown['forecast_json']);
    }

    public function testARowOlderThanADayIsNotShown(): void
    {
        $row = ['fetched_at' => $this->at(27 * 60), 'current_temp_f' => 71.0, 'forecast_json' => '{}'];
        $this->assertNull(Weather::presentable_row($row, self::NOW));
        $this->assertNull(Weather::presentable_row(null, self::NOW));
        $this->assertNull(Weather::presentable_row(['fetched_at' => 'garbage'], self::NOW));
    }

    public function testTheSlowestScheduleStaysInsideWhatPagesWillShow(): void
    {
        $this->assertLessThan(Weather::SERVE_MAX_AGE_MIN, Weather::REFRESH_MIN_OTHER + 60);
    }

    public function testCurrentConditionsOutlastTheWaitForTheNextCronRun(): void
    {
        // Cron runs every 30 minutes, so a row can be one run short of due and
        // wait another 30. Even then its current conditions must still show.
        $oldest = Weather::REFRESH_MIN_OTHER - Weather::REFRESH_SLACK_MIN + 30;
        $this->assertLessThan(Weather::CURRENT_MAX_AGE_MIN, $oldest);
        $this->assertLessThanOrEqual(Weather::REFRESH_MIN_OTHER, Weather::REFRESH_MIN_TODAY + 30);
    }

    public function testPastWeatherLookupsStopAtTheDailyLimit(): void
    {
        $this->assertTrue(Weather::archive_budget_allows(1));
        $this->assertTrue(Weather::archive_budget_allows(Weather::ARCHIVE_DAILY_LIMIT));
        $this->assertFalse(Weather::archive_budget_allows(Weather::ARCHIVE_DAILY_LIMIT + 1));
    }

    public function testPastWeatherLookupsStillWorkWithoutACounter(): void
    {
        $this->assertTrue(Weather::archive_budget_allows(false));
    }
}
