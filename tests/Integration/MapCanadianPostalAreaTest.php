<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Map::CanadianPostalArea: a typed Canadian postal code is answered from the
 * table shipped with the code, by its first three characters.
 */
final class MapCanadianPostalAreaTest extends TestCase
{
    public function testAFullCodeInAnyCommonSpellingFindsItsArea(): void
    {
        $glebe = Map::CanadianPostalArea('K1S 4Z4');
        $this->assertNotNull($glebe);
        $this->assertEqualsWithDelta(45.40, $glebe['Latitude'], 0.05);
        $this->assertEqualsWithDelta(-75.69, $glebe['Longitude'], 0.05);
        $this->assertStringContainsString('Ottawa', $glebe['Label']);
        $this->assertStringEndsWith(', ON', $glebe['Label']);

        foreach (['K1S4Z4', 'k1s4z4', 'k1s 4z4', 'K1S-4Z4', ' K1S 4Z4 ', 'K1S'] as $spelling) {
            $this->assertSame($glebe, Map::CanadianPostalArea($spelling), $spelling);
        }
    }

    public function testAnythingElseIsLeftToTheOrdinaryLookup(): void
    {
        foreach (['Ottawa', '90210', 'K1S 4Z', 'K1S 4Z4 Ottawa', 'D1A 1A1', 'W1A 1A1', 'K1O 4Z4', 'SW1A 1AA', ''] as $text) {
            $this->assertNull(Map::CanadianPostalArea($text), $text);
        }
    }

    public function testEveryRowOfTheTableIsAPointInCanada(): void
    {
        $rows = 0;
        foreach (file(dirname(__DIR__, 2) . '/system/lib/ork3/data/ca-postal-fsa.tsv', FILE_IGNORE_NEW_LINES) as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $cols = explode("\t", $line);
            $this->assertCount(5, $cols, $line);
            $this->assertMatchesRegularExpression('/^[A-Z]\d[A-Z]$/', $cols[0]);
            $this->assertTrue((float) $cols[1] >= 41 && (float) $cols[1] <= 84, $line);
            $this->assertTrue((float) $cols[2] >= -142 && (float) $cols[2] <= -52, $line);
            $rows++;
        }
        $this->assertGreaterThan(1500, $rows);
    }
}
