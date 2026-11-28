<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Park::PlayAmtgard (the public "parks near here" call play.amtgard.com uses):
 * every request value is forced to a number or a date before it is used, and
 * anything else is refused.
 */
final class ParkPlayAmtgardInputTest extends TestCase
{
    private Park $park;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->park = new Park();
    }

    /** @return array<string, mixed> */
    private function near(array $overrides): array
    {
        return $this->park->PlayAmtgard($overrides + [
            'latitude' => 45.42, 'longitude' => -75.69,
            'start' => '2026-11-28', 'end' => '2026-12-05',
            'distance' => 100, 'limit' => 12,
        ]);
    }

    private function refused(array $r): bool
    {
        return !isset($r['ParkDays']) && (int) ($r['Status']['Status'] ?? 0) !== 0;
    }

    public function testAnOrdinaryRequestIsAnswered(): void
    {
        $r = $this->near([]);
        $this->assertIsArray($r['Status']);
        // Rows or not depends on the data; either way it is a normal answer.
        $this->assertLessThanOrEqual(12, count($r['ParkDays'] ?? []));
    }

    public function testNumbersSentAsStringsStillWork(): void
    {
        $asStrings = $this->near(['latitude' => '45.42', 'longitude' => '-75.69', 'distance' => '100', 'limit' => '12']);
        $this->assertSame($this->near([]), $asStrings);
    }

    #[DataProvider('notNumbers')]
    public function testAValueThatIsNotANumberIsRefused(string $field, $value): void
    {
        $this->assertTrue($this->refused($this->near([$field => $value])), "$field should be refused");
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function notNumbers(): array
    {
        return [
            'latitude words'       => ['latitude', 'north'],
            'latitude with extras' => ['latitude', '45.42 and more'],
            'longitude empty'      => ['longitude', ''],
            'longitude list'       => ['longitude', ['-75.69']],
            'distance words'       => ['distance', 'far'],
            'distance with extras' => ['distance', '100 miles'],
            'limit words'          => ['limit', 'all'],
            'limit with extras'    => ['limit', '12 rows'],
        ];
    }

    public function testMissingCoordinatesAreRefused(): void
    {
        $this->assertTrue($this->refused($this->park->PlayAmtgard(['end' => '2026-12-05'])));
        $this->assertTrue($this->refused($this->park->PlayAmtgard(['latitude' => 45.42, 'end' => '2026-12-05'])));
    }

    public function testCoordinatesOffTheGlobeAreRefused(): void
    {
        $this->assertTrue($this->refused($this->near(['latitude' => 91])));
        $this->assertTrue($this->refused($this->near(['longitude' => -181])));
    }

    public function testDatesThatAreNotDatesAreRefused(): void
    {
        $this->assertTrue($this->refused($this->near(['start' => 'not a date'])));
        $this->assertTrue($this->refused($this->near(['end' => 'not a date'])));
    }

    public function testLimitAndDistanceAreBounded(): void
    {
        $r = $this->near(['limit' => 100000, 'distance' => 999999999, 'end' => '2027-11-28']);
        $this->assertLessThanOrEqual(100, count($r['ParkDays'] ?? []));
        // Below the floor is raised to it, not refused.
        $this->assertIsArray($this->near(['limit' => 0, 'distance' => -5])['Status']);
    }

    public function testNoEndDateMeansAWeekAhead(): void
    {
        $withEnd = $this->near(['end' => '2026-12-05']);
        $r = $this->park->PlayAmtgard(['latitude' => 45.42, 'longitude' => -75.69, 'start' => '2026-11-28', 'distance' => 100, 'limit' => 12]);
        $this->assertSame($withEnd['ParkDays'] ?? [], $r['ParkDays'] ?? []);
    }
}
