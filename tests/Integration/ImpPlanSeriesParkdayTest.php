<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Park-day rules read the ork_parkday row the way ORK does
 * (Park::CalculateNextParkDay): week_of_month 5 is the fifth weekday of the
 * month, so a month without one has no park day, and a monthly park day on
 * the 29th-31st skips the months too short for it. Rules derived from
 * ork_parkday carry 'Strict' => true; createFromItem series keep their own
 * meaning (5 = the last weekday, a short month's last day).
 */
final class ImpPlanSeriesParkdayTest extends TestCase
{
    use ImpPlanFixture;

    private const FROM = '2027-01-01';
    private const TO = '2027-06-30';

    private int $K = 0;
    private int $Y = 0;
    private int $outsider = 0;

    /** @var list<int> */
    private array $parkdays = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('PLSPD K');
        $this->Y = $this->park($this->K, 'PLSPD Y');
        $this->impEnable($this->K);
        $this->outsider = $this->player('plspdout', $this->Y, $this->K);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            if ($this->parkdays) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'parkday WHERE parkday_id IN (' . implode(',', array_map('intval', $this->parkdays)) . ')');
            }
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    /** Pure cases: [name, rule, expected dates in FROM … TO]. */
    public static function occurrenceCases(): array
    {
        return [
            'strict fifth Friday: only months that have one' => [
                ['Rule' => 'monthly_weekday', 'Weekday' => 5, 'WeekOfMonth' => 5, 'Strict' => true],
                ['2027-01-29', '2027-04-30'],
            ],
            'item series fifth Friday: the last Friday of every month' => [
                ['Rule' => 'monthly_weekday', 'Weekday' => 5, 'WeekOfMonth' => 5],
                ['2027-01-29', '2027-02-26', '2027-03-26', '2027-04-30', '2027-05-28', '2027-06-25'],
            ],
            'strict fourth Friday: unchanged' => [
                ['Rule' => 'monthly_weekday', 'Weekday' => 5, 'WeekOfMonth' => 4, 'Strict' => true],
                ['2027-01-22', '2027-02-26', '2027-03-26', '2027-04-23', '2027-05-28', '2027-06-25'],
            ],
            'strict day 31: only the long months' => [
                ['Rule' => 'monthly_day', 'MonthDay' => 31, 'Strict' => true],
                ['2027-01-31', '2027-03-31', '2027-05-31'],
            ],
            'strict day 30: February skipped' => [
                ['Rule' => 'monthly_day', 'MonthDay' => 30, 'Strict' => true],
                ['2027-01-30', '2027-03-30', '2027-04-30', '2027-05-30', '2027-06-30'],
            ],
            'strict day 29 in a non-leap year: February skipped' => [
                ['Rule' => 'monthly_day', 'MonthDay' => 29, 'Strict' => true],
                ['2027-01-29', '2027-03-29', '2027-04-29', '2027-05-29', '2027-06-29'],
            ],
            'item series day 31: a short month\'s last day' => [
                ['Rule' => 'monthly_day', 'MonthDay' => 31],
                ['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31', '2027-06-30'],
            ],
            'Strict must be true, not truthy' => [
                ['Rule' => 'monthly_day', 'MonthDay' => 31, 'Strict' => 1],
                ['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31', '2027-06-30'],
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('occurrenceCases')]
    public function testOccurrences(array $rule, array $expected): void
    {
        $this->assertSame($expected, ImpPlanSeries::occurrences($rule, self::FROM, self::TO));
    }

    public function testStrictFifthWeekdayInALeapFebruary(): void
    {
        // February 2028 starts on a Tuesday and has 29 days: a fifth Tuesday (the 29th), no fifth Wednesday.
        $tue = ['Rule' => 'monthly_weekday', 'Weekday' => 2, 'WeekOfMonth' => 5, 'Strict' => true];
        $wed = ['Rule' => 'monthly_weekday', 'Weekday' => 3, 'WeekOfMonth' => 5, 'Strict' => true];
        $this->assertSame(['2028-02-29'], ImpPlanSeries::occurrences($tue, '2028-02-01', '2028-02-29'));
        $this->assertSame([], ImpPlanSeries::occurrences($wed, '2028-02-01', '2028-02-29'));
        $this->assertSame(['2028-02-29'], ImpPlanSeries::occurrences(['Rule' => 'monthly_day', 'MonthDay' => 29, 'Strict' => true], '2028-02-01', '2028-02-29'));
    }

    public function testParkDayDatesReadFifthWeekAndLongMonthDaysStrictly(): void
    {
        $fifth = $this->parkday($this->Y, 'week-of-month', 'Friday', ['week_of_month' => 5]);
        $day31 = $this->parkday($this->Y, 'monthly', 'None', ['month_day' => 31]);
        $day30 = $this->parkday($this->Y, 'monthly', 'None', ['month_day' => 30]);

        $byDay = [];
        foreach ($this->seriesAs($this->outsider)->parkDayDates($this->Y, self::FROM, self::TO) as $g) {
            $byDay[$g['ParkdayId']][] = $g['Date'];
        }
        $this->assertSame(['2027-01-29', '2027-04-30'], $byDay[$fifth] ?? []);
        $this->assertSame(['2027-01-31', '2027-03-31', '2027-05-31'], $byDay[$day31] ?? []);
        $this->assertSame(['2027-01-30', '2027-03-30', '2027-04-30', '2027-05-30', '2027-06-30'], $byDay[$day30] ?? []);

        // A month with no date is one where ORK's own next-park-day lands outside it.
        $rows = [
            [$fifth, 'week-of-month', 5, 0],
            [$day31, 'monthly', 0, 31],
            [$day30, 'monthly', 0, 30],
        ];
        $saved = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            foreach ($rows as [$id, $recurrence, $week, $monthDay]) {
                for ($m = 1; $m <= 6; $m++) {
                    $first = sprintf('2027-%02d-01', $m);
                    $ork = Park::CalculateNextParkDay($recurrence, $week, $monthDay, 'Friday', strtotime($first));
                    $ours = array_values(array_filter($byDay[$id] ?? [], static fn (string $d): bool => substr($d, 0, 7) === substr($first, 0, 7)));
                    if (substr((string) $ork, 0, 7) === substr($first, 0, 7)) {
                        $this->assertSame([$ork], $ours, "parkday {$id} in {$first}: ORK says {$ork}");
                    } else {
                        $this->assertSame([], $ours, "parkday {$id} in {$first}: ORK has none this month ({$ork})");
                    }
                }
            }
        } finally {
            date_default_timezone_set($saved);
        }
    }

    public function testParkdayRulesAreStrictAndSeriesRulesAreNot(): void
    {
        $rule = new ReflectionMethod(ImpPlanSeries::class, 'parkdayRule');
        $this->assertSame(
            ['Rule' => 'monthly_weekday', 'Weekday' => 5, 'WeekOfMonth' => 5, 'Strict' => true],
            $rule->invoke(null, ['recurrence' => 'week-of-month', 'week_day' => 'Friday', 'week_of_month' => 5])
        );
        $this->assertSame(
            ['Rule' => 'monthly_day', 'MonthDay' => 31, 'Strict' => true],
            $rule->invoke(null, ['recurrence' => 'monthly', 'week_day' => 'None', 'month_day' => 31])
        );

        // A park-day series re-reads its park day: the rule it materializes from is strict.
        $ruleOf = new ReflectionMethod(ImpPlanSeries::class, 'ruleOf');
        $s = $this->seriesAs($this->outsider);
        $pdRow = ['parkday_id' => 1, 'park_id' => $this->Y, 'recurrence' => 'monthly', 'week_day' => 'None', 'month_day' => 31];
        $parkSeries = ['parkday_id' => 1, 'start_date' => self::FROM, 'until_date' => self::TO];
        $r = $ruleOf->invoke($s, $parkSeries, $pdRow);
        $this->assertTrue($r['Strict']);
        $this->assertSame(['2027-01-31', '2027-03-31', '2027-05-31'], ImpPlanSeries::occurrences($r, self::FROM, self::TO));

        // A createFromItem series (no park day) keeps "5 = last" and the short-month clamp.
        $itemSeries = [
            'parkday_id' => 0, 'rule' => 'monthly_weekday', 'interval_weeks' => 1, 'weekday' => 5,
            'week_of_month' => 5, 'month_day' => 0, 'start_date' => self::FROM, 'until_date' => self::TO,
        ];
        $r = $ruleOf->invoke($s, $itemSeries, null);
        $this->assertArrayNotHasKey('Strict', $r);
        $this->assertCount(6, ImpPlanSeries::occurrences($r, self::FROM, self::TO), 'the last Friday of every month');
    }

    // -----------------------------------------------------------------------

    private function seriesAs(int $uid): ImpPlanSeries
    {
        $s = new ImpPlanSeries();
        $s->setActor($uid);
        return $s;
    }

    private function parkday(int $parkId, string $recurrence, string $weekDay, array $cols = []): int
    {
        $row = $cols + [
            'park_id' => $parkId,
            'recurrence' => $recurrence,
            'week_of_month' => 0,
            'week_day' => $weekDay,
            'month_day' => 0,
            'time' => '10:00:00',
            'purpose' => 'park-day',
            'description' => 'PLSPD ' . bin2hex(random_bytes(3)),
            'address' => '', 'city' => '', 'province' => '', 'postal_code' => '', 'google_geocode' => '',
            'latitude' => 0, 'longitude' => 0, 'location' => '', 'map_url' => '', 'location_url' => '',
        ];
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'parkday (' . implode(', ', array_keys($row)) . ')
             VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
        return $this->parkdays[] = (int) $this->pdo->lastInsertId();
    }
}
