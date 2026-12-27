<?php

declare(strict_types=1);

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

    /** One park in the empty South Atlantic, found from $from. @return array<string, mixed> */
    private function find(string $latitude, array $schedule, int $heraldry = 0): array
    {
        global $DB;
        $DB->Execute('INSERT INTO ' . DB_PREFIX . "park (park_id, name, active, has_heraldry, latitude, longitude)
            VALUES (" . self::PARK_ID . ", 'Play Result Park', 'Active', {$heraldry}, {$latitude}, -20.0)");
        [$recurrence, $weekOfMonth, $startDate, $interval] = $schedule;
        $DB->Execute('INSERT INTO ' . DB_PREFIX . "parkday (park_id, recurrence, week_of_month, week_day, start_date, week_interval, time, purpose, latitude, longitude)
            VALUES (" . self::PARK_ID . ", '{$recurrence}', {$weekOfMonth}, 'Saturday', '{$startDate}', {$interval}, '12:00:00', 'park-day', {$latitude}, -20.0)");
        $r = (new Park())->PlayAmtgard([
            'latitude' => $latitude, 'longitude' => '-20.0', 'start' => '2026-12-27', 'end' => '2027-01-03', 'distance' => 20, 'limit' => 12,
        ]);
        $this->clean();
        $this->assertCount(1, $r['ParkDays'] ?? [], "the park at latitude {$latitude} should be found from its own location");
        return $r['ParkDays'][0];
    }

    public function testNextMeetingFollowsTheParksSchedule(): void
    {
        $weekly = $this->find('-40.0', ['weekly', 0, '1000-01-01', 0]);
        $this->assertSame(['2027-01-02', '2027-01-02'], [$weekly['NextDay'], $weekly['NextMeeting']]);
        $second = $this->find('-40.0', ['week-of-month', 2, '1000-01-01', 0]);
        $this->assertSame('2027-01-09', $second['NextMeeting']);
        $alternate = $this->find('-40.0', ['every-x-weeks', 0, '2026-12-26', 2]);
        $this->assertSame('2027-01-09', $alternate['NextMeeting']);
    }

    public function testAParkIsFoundFromItsExactLocation(): void
    {
        for ($i = 0; $i < 150; $i++) {
            $park = $this->find(sprintf('%.7F', -40 + $i * 0.0713713), ['weekly', 0, '1000-01-01', 0]);
            $this->assertLessThan(0.1, (float) $park['Distance']);
        }
    }

    public function testHeraldryUrlIsOnlyGivenWhenThereIsHeraldry(): void
    {
        $this->assertSame('', $this->find('-40.0', ['weekly', 0, '1000-01-01', 0])['HeraldryUrl']);
        $this->assertStringContainsString('/park/990281.', $this->find('-40.0', ['weekly', 0, '1000-01-01', 0], 1)['HeraldryUrl']);
    }
}
