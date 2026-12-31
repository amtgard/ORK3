<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The event page's address: street, then "City, State Zip". The country is never shown. */
final class EventAddressLineTest extends TestCase
{
    public static function cases(): array
    {
        return [
            'map-picker address' => [['167 Fairground Rd, Clear Brook, VA 22624, USA', 'Clear Brook', 'Virginia', '22624'], ['167 Fairground Rd', 'Clear Brook, VA 22624']],
            'embedded city and state, no zip' => [['9 Oak St, Clear Brook, VA, United States', 'Clear Brook', 'Virginia', '22624'], ['9 Oak St', 'Clear Brook, VA 22624']],
            'another country' => [['1 King St, Toronto, ON M5H 1A1, Canada', 'Toronto', 'Ontario', 'M5H 1A1'], ['1 King St', 'Toronto, ON M5H 1A1']],
            'street only gets the rest' => [['123 Main St', 'Austin', 'Texas', '78701'], ['123 Main St', 'Austin, Texas 78701']],
            'city name inside the street' => [['12 Salem Church Rd', 'Salem', 'Oregon', ''], ['12 Salem Church Rd', 'Salem, Oregon']],
            'no street' => [['', 'Austin', 'Texas', ''], ['Austin, Texas']],
            'no city field' => [['5 Elm St, Dover, DE 19901, USA', '', '', ''], ['5 Elm St', 'Dover, DE 19901']],
            'address is only city and state' => [['Clear Brook, VA 22624, USA', 'Clear Brook', 'Virginia', '22624'], ['Clear Brook, VA 22624']],
            'nothing' => [['', '', '', ''], []],
        ];
    }

    #[DataProvider('cases')]
    public function testAddressLines(array $in, array $expected): void
    {
        $this->assertSame($expected, Common::address_lines(...$in));
    }

    /** What Google Maps is asked for: the shown address plus its country, each part once. */
    public static function mapQueries(): array
    {
        return [
            'map-picker address' => [['167 Fairground Rd, Clear Brook, VA 22624, USA', 'Clear Brook', 'Virginia', '22624', 'United States'], '167 Fairground Rd, Clear Brook, VA 22624, USA'],
            'separate fields' => [['123 Main St', 'Austin', 'Texas', '78701', 'United States'], '123 Main St, Austin, Texas 78701, United States'],
            'the address names its own country' => [['1 King St, Toronto, ON M5H 1A1, Canada', 'Toronto', 'Ontario', 'M5H 1A1', 'United States'], '1 King St, Toronto, ON M5H 1A1, Canada'],
            'a country address_lines leaves in place' => [['1 George St, Sydney NSW 2000, Australia', '', '', '', 'Australia'], '1 George St, Sydney NSW 2000, Australia'],
            'no country' => [['123 Main St', 'Austin', 'Texas', '', ''], '123 Main St, Austin, Texas'],
            'a country alone is not a place' => [['', '', '', '', 'United States'], ''],
        ];
    }

    #[DataProvider('mapQueries')]
    public function testMapQueryAddress(array $in, string $expected): void
    {
        $this->assertSame($expected, Common::map_query_address(...$in));
    }
}
