<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Park::MeetingPlace address line: the parts are joined, but a street field
 * that already holds the whole address is not followed by the city again.
 */
final class ParkMeetingPlaceTest extends TestCase
{
    private function line(array $day, array $park = []): string
    {
        return Park::MeetingPlace($day, $park)['AddressLine'];
    }

    public function testSeparatePartsAreJoined(): void
    {
        $this->assertSame(
            '12 Main St, Springfield, Illinois, 62701',
            $this->line(['Address' => '12 Main St', 'City' => 'Springfield', 'Province' => 'Illinois', 'PostalCode' => '62701'])
        );
    }

    public function testAStreetThatAlreadyHoldsTheWholeAddressStandsAlone(): void
    {
        $full = "600 Hog's Back Rd, Ottawa, ON K1V 1H8, Canada";
        $this->assertSame($full, $this->line(['Address' => $full, 'City' => 'Ottawa', 'Province' => 'Ontario', 'PostalCode' => 'K1V 1H8']));
        // Naming the postal code alone is enough.
        $this->assertSame('5 Oak Ave 90210', $this->line(['Address' => '5 Oak Ave 90210', 'City' => 'Beverly Hills', 'Province' => 'CA', 'PostalCode' => '90210']));
    }

    public function testACityNameInsideAnotherWordDoesNotCount(): void
    {
        // "York" is not named by "Yorkshire Road".
        $this->assertSame(
            '4 Yorkshire Road, York, Ontario',
            $this->line(['Address' => '4 Yorkshire Road', 'City' => 'York', 'Province' => 'Ontario'])
        );
    }

    public function testAParksWebsiteFieldBecomesASafeLinkOrNothing(): void
    {
        $this->assertSame('https://www.felfrost.ca', Park::PublicWebsiteUrl(' https://www.felfrost.ca '));
        $this->assertSame('http://example.org/park', Park::PublicWebsiteUrl('http://example.org/park'));
        // A bare host gets https.
        $this->assertSame('https://www.golden-plains.com', Park::PublicWebsiteUrl('www.golden-plains.com'));
        $this->assertSame('https://linktr.ee/Seaside_Keep', Park::PublicWebsiteUrl('linktr.ee/Seaside_Keep'));
        // Anything that is not a plain web address is dropped.
        foreach (['', 'none', 'ask on Facebook', 'javascript:alert(1)', 'mailto:someone@example.org', 'ftp://example.org/x',
                  'https://exa mple.org', 'https://example.org/"><b>', 'https://localhost/x', str_repeat('a', 301) . '.com'] as $bad) {
            $this->assertSame('', Park::PublicWebsiteUrl($bad), var_export($bad, true));
        }
        $this->assertSame('', Park::PublicWebsiteUrl(null));
    }

    public function testAParkDayWithNoAddressUsesThePark(): void
    {
        $this->assertSame(
            '9 Elm St, Austin, Texas',
            $this->line([], ['Address' => '9 Elm St', 'City' => 'Austin', 'Province' => 'Texas'])
        );
    }
}
