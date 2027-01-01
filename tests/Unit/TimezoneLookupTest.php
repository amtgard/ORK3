<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimezoneLookupTest extends TestCase
{
    #[DataProvider('places')]
    public function testFindsTheTimezone(float $lat, float $lng, ?string $expected): void
    {
        $this->assertSame($expected, TimezoneLookup::at($lat, $lng));
    }

    public static function places(): array
    {
        return [
            'El Paso is Mountain, unlike most of Texas' => [31.7619, -106.4850, 'America/Denver'],
            'Dallas' => [32.7767, -96.7970, 'America/Chicago'],
            'Phoenix has no daylight time' => [33.4484, -112.0740, 'America/Phoenix'],
            'Hopi land is a hole in Navajo land' => [35.8750, -110.6200, 'America/Phoenix'],
            'Window Rock, Navajo Nation' => [35.6806, -109.0526, 'America/Denver'],
            'West Wendover, Nevada keeps Utah time' => [40.7391, -114.0733, 'America/Denver'],
            'Detroit' => [42.3314, -83.0458, 'America/Detroit'],
            'Windsor, across the river' => [42.3149, -83.0364, 'America/Toronto'],
            'Ensenada' => [31.8667, -116.5964, 'America/Tijuana'],
            'Honolulu' => [21.3069, -157.8583, 'Pacific/Honolulu'],
            'Sydney, southern and eastern' => [-33.8688, 151.2093, 'Australia/Sydney'],
            'middle of the Pacific' => [30.0, -150.0, null],
            'not a latitude' => [91.0, 0.0, null],
            'not a number' => [NAN, 0.0, null],
        ];
    }

    public function testEveryKingdomTimezoneIsOnePhpKnows(): void
    {
        $known = DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);
        foreach (TimezoneBackfill::KINGDOMS as $kingdom) {
            $this->assertContains($kingdom[1], $known, $kingdom[0]);
        }
    }
}
