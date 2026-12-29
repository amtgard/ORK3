<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What Park::PlayAmtgard tells play.amtgard.com about the parks it finds. */
final class ParkPlayAmtgardResultTest extends TestCase
{
    private const PARK_ID = 990281;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        if (ork3_test_db_available()) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        global $DB;
        $DB->Clear();
        $DB->Execute('DELETE FROM ' . DB_PREFIX . 'parkday WHERE park_id = ' . self::PARK_ID);
        $DB->Execute('DELETE FROM ' . DB_PREFIX . 'park WHERE park_id = ' . self::PARK_ID);
    }

    /** Search from a park alone in the empty South Atlantic. @return list<array<string, mixed>> */
    private function search(string $latitude, array $schedules, int $heraldry = 0, string $end = '2027-01-03', int $limit = 12): array
    {
        global $DB;
        $DB->Execute('INSERT INTO ' . DB_PREFIX . "park (park_id, name, active, has_heraldry, latitude, longitude)
            VALUES (" . self::PARK_ID . ", 'Play Result Park', 'Active', {$heraldry}, {$latitude}, -20.0)");
        foreach ($schedules as $n => $schedule) {
            $s = $schedule + ['recurrence' => 'weekly', 'week_of_month' => 0, 'week_day' => 'Saturday', 'month_day' => 0, 'start_date' => '1000-01-01', 'week_interval' => 0];
            $DB->Execute('INSERT INTO ' . DB_PREFIX . "parkday (park_id, recurrence, week_of_month, week_day, month_day, start_date, week_interval, time, purpose, description, latitude, longitude)
                VALUES (" . self::PARK_ID . ", '{$s['recurrence']}', {$s['week_of_month']}, '{$s['week_day']}', {$s['month_day']}, '{$s['start_date']}', {$s['week_interval']}, '12:00:00', 'park-day', 'n{$n}', {$latitude}, -20.0)");
        }
        $r = (new Park())->PlayAmtgard([
            'latitude' => $latitude, 'longitude' => '-20.0', 'start' => '2026-12-27', 'end' => $end, 'distance' => 20, 'limit' => $limit,
        ]);
        $this->clean();
        return $r['ParkDays'] ?? [];
    }

    /** @return array<string, mixed> */
    private function find(string $latitude, array $schedule = [], int $heraldry = 0, string $end = '2027-01-03'): array
    {
        $found = $this->search($latitude, [$schedule], $heraldry, $end);
        $this->assertCount(1, $found, "the park at latitude {$latitude} should be found from its own location");
        return $found[0];
    }

    #[DataProvider('schedules')]
    public function testNextDayFollowsTheParksSchedule(array $schedule, string $expected): void
    {
        $this->assertSame($expected, $this->find('-40.0', $schedule, 0, '2027-03-07')['NextDay']);
        $thisWeek = $this->search('-40.0', [$schedule]);
        $this->assertCount($expected < '2027-01-03' ? 1 : 0, $thisWeek, 'only listed when it meets before the end date');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function schedules(): array
    {
        return [
            'weekly'                    => [[], '2027-01-02'],
            'first Saturday'            => [['recurrence' => 'week-of-month', 'week_of_month' => 1], '2027-01-02'],
            'second Saturday'           => [['recurrence' => 'week-of-month', 'week_of_month' => 2], '2027-01-09'],
            'every other week, off'     => [['recurrence' => 'every-x-weeks', 'start_date' => '2026-12-26', 'week_interval' => 2], '2027-01-09'],
            'every other week, on'      => [['recurrence' => 'every-x-weeks', 'start_date' => '2026-12-19', 'week_interval' => 2], '2027-01-02'],
            'the 30th of the month'     => [['recurrence' => 'monthly', 'week_day' => 'None', 'month_day' => 30], '2026-12-30'],
            'the 15th of the month'     => [['recurrence' => 'monthly', 'week_day' => 'None', 'month_day' => 15], '2027-01-15'],
        ];
    }

    public function testSoonestComesFirstAndTheLimitKeepsTheSoonest(): void
    {
        $days = array_column($this->search('-40.0', [['week_day' => 'Friday'], ['week_day' => 'Monday'], ['week_day' => 'Wednesday']], 0, '2027-01-03', 2), 'WeekDay');
        $this->assertSame(['Monday', 'Wednesday'], $days);
    }

    public function testAParkIsFoundFromItsExactLocation(): void
    {
        for ($i = 0; $i < 150; $i++) {
            $park = $this->find(sprintf('%.7F', -40 + $i * 0.0713713));
            $this->assertLessThan(0.1, (float) $park['Distance']);
        }
    }

    public function testHeraldryUrlIsOnlyGivenWhenThereIsHeraldry(): void
    {
        $this->assertSame('', $this->find('-40.0')['HeraldryUrl']);
        $this->assertStringContainsString('/park/990281.', $this->find('-40.0', [], 1)['HeraldryUrl']);
    }
}
