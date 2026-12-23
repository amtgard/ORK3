<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Voting times are stored in UTC, and typed and shown in Eastern Time. */
final class VotingClockTest extends TestCase
{
    protected function tearDown(): void
    {
        VotingClock::freeze(null);
    }

    public function testATypedTimeIsEasternAndStoredInUtc(): void
    {
        $this->assertSame('2027-01-15 23:00:00', VotingClock::fromInput('2027-01-15T18:00'));
        $this->assertSame('2027-07-15 22:00:00', VotingClock::fromInput('2027-07-15T18:00'), 'daylight saving');
    }

    public function testATypedTimeSurvivesARoundTrip(): void
    {
        foreach (['2027-01-15T18:00', '2027-07-15T18:00', '2027-03-14T23:59', '2027-11-07T00:30'] as $t) {
            $this->assertSame($t, VotingClock::toInput(VotingClock::fromInput($t)));
        }
    }

    public function testNonsenseIsRefused(): void
    {
        foreach (['', 'tomorrow', '2027-02-30T10:00', '2027-13-01T10:00'] as $t) {
            $this->assertNull(VotingClock::fromInput($t), $t);
        }
    }

    public function testALabelNamesItsZone(): void
    {
        $this->assertStringContainsString('EST', VotingClock::label('2027-01-15 23:00:00'));
        $this->assertStringContainsString('EDT', VotingClock::label('2027-07-15 22:00:00'));
        $this->assertSame('2027-01-15T23:00:00Z', VotingClock::iso('2027-01-15 23:00:00'));
    }
}
