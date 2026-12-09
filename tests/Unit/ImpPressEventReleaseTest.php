<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The starter of a release about an event (ImpPressPublic::eventRelease and
 * dateRange, S-SHOULD-4): pure, no DB. Moved out of Controller_ImpPress so
 * the controller builds no domain text.
 */
final class ImpPressEventReleaseTest extends TestCase
{
    private function event(array $over = []): array
    {
        return $over + [
            'EventId' => 12, 'DetailId' => 34, 'Name' => 'Spring War', 'Place' => 'Austin, TX', 'Address' => '1 Park Rd',
            'City' => 'Austin', 'Province' => 'TX', 'Start' => '2027-05-01 09:00:00', 'End' => '2027-05-03 17:00:00',
        ];
    }

    public function testDateRangeWording(): void
    {
        $this->assertSame('May 1, 2027', ImpPressPublic::dateRange('2027-05-01 09:00:00', '2027-05-01 17:00:00'));
        $this->assertSame('May 1–3, 2027', ImpPressPublic::dateRange('2027-05-01 09:00:00', '2027-05-03 17:00:00'));
        $this->assertSame('May 30 – June 2, 2027', ImpPressPublic::dateRange('2027-05-30 09:00:00', '2027-06-02 17:00:00'));
        $this->assertSame('December 31, 2027 – January 2, 2028', ImpPressPublic::dateRange('2027-12-31 09:00:00', '2028-01-02 17:00:00'));
    }

    public function testDateRangeEdges(): void
    {
        $this->assertSame('May 1, 2027', ImpPressPublic::dateRange('2027-05-01 09:00:00', '0000-00-00 00:00:00'), 'no end: one day');
        $this->assertSame('May 1, 2027', ImpPressPublic::dateRange('2027-05-01 09:00:00', 'not a date'), 'an end that does not parse: one day');
        $this->assertSame('May 3, 2027', ImpPressPublic::dateRange('2027-05-03 09:00:00', '2027-05-01 17:00:00'), 'an end before the start: one day');
        $this->assertSame('', ImpPressPublic::dateRange('0000-00-00 00:00:00', '2027-05-01 17:00:00'));
        $this->assertSame('', ImpPressPublic::dateRange('', ''));
        $this->assertSame('', ImpPressPublic::dateRange('garbage', '2027-05-01'));
    }

    public function testEventReleaseWords(): void
    {
        $r = ImpPressPublic::eventRelease($this->event(), '2027-04-10');
        $this->assertSame(
            ['EventId', 'DetailId', 'Name', 'FactStrings', 'Headline', 'Date', 'City', 'Body', 'ShowUntil'],
            array_keys($r)
        );
        $this->assertSame(12, $r['EventId']);
        $this->assertSame(34, $r['DetailId']);
        $this->assertSame('Spring War', $r['Name']);
        $this->assertSame('Spring War comes to Austin, TX', $r['Headline']);
        $this->assertSame('2027-04-10', $r['Date']);
        $this->assertSame('Austin', $r['City']);
        $this->assertSame('Spring War takes place May 1–3, 2027 at Austin, TX, 1 Park Rd.', $r['Body']);
        $this->assertSame(['Spring War', 'Austin, TX', '1 Park Rd', 'May 1–3, 2027'], $r['FactStrings']);
    }

    public function testShowUntilIsThirtyDaysAfterTheEventEnds(): void
    {
        $this->assertSame(30, ImpPressPublic::EVENT_SHOW_DAYS);
        $this->assertSame('2027-06-02', ImpPressPublic::eventRelease($this->event(), '2027-04-10')['ShowUntil']);
        // No usable end: thirty days after the start.
        $this->assertSame('2027-05-31', ImpPressPublic::eventRelease($this->event(['End' => '0000-00-00 00:00:00']), '2027-04-10')['ShowUntil']);
        // No usable dates at all: no Show until, and no dates in the words.
        $none = ImpPressPublic::eventRelease($this->event(['Start' => '', 'End' => '']), '2027-04-10');
        $this->assertSame('', $none['ShowUntil']);
        $this->assertSame('Spring War takes place at Austin, TX, 1 Park Rd.', $none['Body']);
    }

    public function testWithoutAPlaceOrAddress(): void
    {
        $r = ImpPressPublic::eventRelease($this->event(['Place' => '  ', 'Address' => '1 Park Rd']), '2027-04-10');
        $this->assertSame('Spring War', $r['Headline']);
        $this->assertSame('Spring War takes place May 1–3, 2027.', $r['Body'], 'an address alone is never printed without its place');
        $this->assertSame(['Spring War', '1 Park Rd', 'May 1–3, 2027'], $r['FactStrings']);

        $noAddr = ImpPressPublic::eventRelease($this->event(['Address' => '']), '2027-04-10');
        $this->assertSame('Spring War takes place May 1–3, 2027 at Austin, TX.', $noAddr['Body']);
    }

    public function testDateDefaultsToToday(): void
    {
        $this->assertSame(date('Y-m-d'), ImpPressPublic::eventRelease($this->event())['Date']);
    }
}
