<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Geocoding a park or park day fills in the position, city, province and postal
 * code, and leaves the address the officer typed alone.
 */
final class ParkGeocodeAddressTest extends TestCase
{
    public function testTheEnteredAddressIsKept(): void
    {
        $formatted = '491 Grey St, Ottawa, ON K1V 1H8, Canada';
        $geometry = ['location' => ['lat' => 45.38, 'lng' => -75.66]];
        $details = [
            'Address'    => $formatted,
            'Geocode'    => json_encode(['results' => [['geometry' => $geometry, 'formatted_address' => $formatted]]]),
            'Location'   => json_encode($geometry),
            'City'       => 'Ottawa',
            'Province'   => 'Ontario',
            'PostalCode' => 'K1V 1H8',
        ];
        $parkday = (object) ['address' => '491 Grey St', 'city' => '', 'province' => 'ON', 'postal_code' => ''];

        $park = (new ReflectionClass(Park::class))->newInstanceWithoutConstructor();
        (new ReflectionMethod(Park::class, 'apply_geocode'))->invoke($park, $details, $parkday);

        $this->assertSame('491 Grey St', $parkday->address);
        $this->assertSame(['Ottawa', 'Ontario', 'K1V 1H8'], [$parkday->city, $parkday->province, $parkday->postal_code]);
        $this->assertSame([45.38, -75.66], [$parkday->latitude, $parkday->longitude]);
        $this->assertSame($details['Geocode'], $parkday->google_geocode);
        $this->assertSame($details['Location'], $parkday->location);
    }
}
