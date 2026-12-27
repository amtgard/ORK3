<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpPrint's fill sources: the event picker (events()), one event's facts
 * for a flyer (event()) and a park's park days (park()).
 * Org: kingdom K (IMP on) with parks Y and Z; kingdom K2 (IMP off) with
 * park W. Roles: Y's park officer, a member at [K,Y], K's kingdom officer,
 * a member at [K,0], an ORK admin, and a player with no role.
 */
final class ImpPrintFillTest extends TestCase
{
    use ImpPrintFixture;

    private int $K = 0;

    private int $K2 = 0;

    private int $Y = 0;

    private int $Z = 0;

    private int $W = 0;

    private int $yOfficer = 0;

    private int $memberY = 0;

    private int $kOfficer = 0;

    private int $memberK = 0;

    private int $admin = 0;

    private int $stranger = 0;

    /** A published Y event, price 0, start 00:00. */
    private int $freeEvent = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('prFK');
        $this->K2 = $this->kingdom('prFK2');
        $this->Y = $this->park($this->K, 'prFY');
        $this->Z = $this->park($this->K, 'prFZ');
        $this->W = $this->park($this->K2, 'prFW');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('prFYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('prFMY', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->kOfficer = $this->player('prFKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('prFMK', $this->Y, $this->K);
        $this->impMember($this->K, 0, $this->memberK);
        $this->admin = $this->player('prFA', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->stranger = $this->player('prFS', $this->Y, $this->K);
        [$this->freeEvent] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'start' => '+5 days']);
    }

    protected function tearDown(): void
    {
        $this->printCleanup();
        $this->tearDownFixture();
    }

    private function printAs(int $uid): ImpPrint
    {
        $p = new ImpPrint();
        $p->setActor($uid);
        return $p;
    }

    /** @return list<int> */
    private function eventIds(int $uid, int $k, int $p): array
    {
        $r = $this->printAs($uid)->events($k, $p);
        $this->assertSame(0, $r['Status'], $r['Error']);
        return array_column($r['Events'], 'EventId');
    }

    private function eventOk(int $uid, int $k, int $p, int $eventId, int $detailId = 0): array
    {
        $r = $this->printAs($uid)->event($k, $p, $eventId, $detailId);
        $this->assertSame(0, $r['Status'], $r['Error']);
        return $r['Event'];
    }

    private function parkOk(int $uid, int $k, int $p): array
    {
        $r = $this->printAs($uid)->park($k, $p);
        $this->assertSame(0, $r['Status'], $r['Error']);
        return $r['Park'];
    }

    // -----------------------------------------------------------------------
    // Constants
    // -----------------------------------------------------------------------

    public function testConstantsAreTheDocumentedLists(): void
    {
        $this->assertSame(['recruit', 'event_poster', 'event_handbill', 'table_sign', 'site_sign', 'custom'], ImpPrint::JOBS);
        $this->assertSame(['letter', 'a4', 'tabloid', 'a3', 'half_letter', 'quarter_letter', 'a5', 'a6', 'card_us', 'card_iso'], ImpPrint::PRODUCTS);
        $this->assertSame(['poster', 'photo_hero', 'photo_shape', 'photo_plaque', 'event_card', 'poster_row', 'photo_grid', 'photo_strip', 'photo_ends', 'photo_banners', 'photo_board', 'photo_wall', 'photo_table', 'type_only', 'table_sign', 'site_sign'], ImpPrint::LAYOUTS);
        $this->assertSame(25, ImpPrint::EVENT_LIST_LIMIT);
        $this->assertSame(12, ImpPrint::PARKDAY_LIMIT);
        $this->assertSame('print', ImpPrint::SUITE_MODULE);
    }

    // -----------------------------------------------------------------------
    // events()
    // -----------------------------------------------------------------------

    public function testParkScopeListsOnlyThatParksEvents(): void
    {
        [$z] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Z, 'start' => '+3 days']);
        [$kEv] = $this->printEvent(['kingdom' => $this->K, 'park' => 0, 'start' => '+3 days']);
        $ids = $this->eventIds($this->memberY, $this->K, $this->Y);
        $this->assertContains($this->freeEvent, $ids);
        $this->assertNotContains($z, $ids);
        $this->assertNotContains($kEv, $ids);
    }

    public function testKingdomScopeListsTheKingdomsEvents(): void
    {
        [$kEv] = $this->printEvent(['kingdom' => $this->K, 'park' => 0, 'start' => '+3 days']);
        [$other] = $this->printEvent(['kingdom' => $this->K2, 'park' => $this->W, 'start' => '+3 days']);
        $ids = $this->eventIds($this->memberK, $this->K, 0);
        $this->assertContains($kEv, $ids);
        $this->assertContains($this->freeEvent, $ids, 'a park event carries its kingdom_id');
        $this->assertNotContains($other, $ids);
    }

    public function testAmtgardListsNothing(): void
    {
        $this->printEnableAmtgard();
        $r = $this->printAs($this->admin)->events(0, 0);
        $this->assertSame(0, $r['Status'], $r['Error']);
        $this->assertSame([], $r['Events']);
    }

    public function testEventsAreSoonestFirstWithTheirNextOccurrenceAndPastOnlyEventsAreAbsent(): void
    {
        [$later, $laterNow] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'start' => '+20 days']);
        $this->printOccurrence($later, ['start' => '+40 days']);
        $this->printOccurrence($later, ['start' => '-40 days']);
        [$sooner] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'start' => '+1 day']);
        [$past] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'start' => '-3 days']);
        $r = $this->printAs($this->memberY)->events($this->K, $this->Y);
        $ids = array_column($r['Events'], 'EventId');
        $this->assertSame([$sooner, $this->freeEvent, $later], $ids);
        $this->assertNotContains($past, $ids);
        $row = $r['Events'][2];
        $this->assertSame($laterNow, $row['DetailId']);
        $this->assertSame(self::printDay('+20 days'), $row['Start']);
        $this->assertSame('', $row['End']);
        $this->assertFalse($row['IsDraft']);
        $this->assertSame(['EventId', 'DetailId', 'Name', 'Start', 'End', 'IsDraft', 'Place'], array_keys($row));
    }

    public function testEventListPlaceIsTheAtParkElseCityAndProvince(): void
    {
        [$a] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'start' => '+2 days', 'at_park' => $this->Z, 'city' => 'Nowhere']);
        [$b] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'start' => '+3 days', 'city' => 'Rivermoor', 'province' => 'TX', 'end' => '+4 days']);
        $rows = array_column($this->printAs($this->memberY)->events($this->K, $this->Y)['Events'], null, 'EventId');
        $zName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->Z);
        $this->assertSame($zName, $rows[$a]['Place']);
        $this->assertSame('Rivermoor, TX', $rows[$b]['Place']);
        $this->assertSame(self::printDay('+4 days'), $rows[$b]['End']);
    }

    public function testDraftEventsAreListedOnlyForManagers(): void
    {
        [$draft] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'status' => 'draft', 'start' => '+10 days']);
        $this->assertNotContains($draft, array_column($this->printAs($this->memberY)->events($this->K, $this->Y)['Events'], 'EventId'));
        $rows = array_column($this->printAs($this->yOfficer)->events($this->K, $this->Y)['Events'], null, 'EventId');
        $this->assertArrayHasKey($draft, $rows);
        $this->assertTrue($rows[$draft]['IsDraft']);
    }

    public function testEventsLimitIsHonoured(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'start' => '+' . (10 + $i) . ' days']);
        }
        $this->assertCount(2, $this->printAs($this->memberY)->events($this->K, $this->Y, 2)['Events']);
    }

    public function testEventsRefuseNoRoleAndImpOff(): void
    {
        $this->assertSame(3, $this->printAs($this->stranger)->events($this->K, $this->Y)['Status']);
        $wOfficer = $this->player('prFWO', $this->W, $this->K2);
        $this->officer($wOfficer, AUTH_PARK, $this->W, AUTH_CREATE);
        $this->assertSame(3, $this->printAs($wOfficer)->events($this->K2, $this->W)['Status']);
    }

    // -----------------------------------------------------------------------
    // event()
    // -----------------------------------------------------------------------

    public function testEventFactsNeverGuess(): void
    {
        $e = $this->eventOk($this->memberY, $this->K, $this->Y, $this->freeEvent);
        $this->assertNull($e['Fee']);
        $this->assertSame('', $e['StartTime']);
        $this->assertSame('', $e['EndTime']);
        $this->assertSame('', $e['End'], 'same-day end');
        // No occurrence id: the ORK redirects Event/detail/{id} to the next one.
        $this->assertSame(ImpPrintQr::eventUrl($this->freeEvent), $e['QrUrl']);
        $this->assertStringEndsWith('Route=Event/detail/' . $this->freeEvent, $e['QrUrl']);
        $this->assertArrayNotHasKey('Description', $e);
        $this->assertStringNotContainsString('Secret description', json_encode($e));
        $this->assertFalse($e['IsDraft']);
        $this->assertFalse($e['IsPast']);
        $this->assertSame('', $e['Heraldry']);
    }

    public function testEventFeeTimesAndMultiDayEnd(): void
    {
        [$id] = $this->printEvent([
            'kingdom' => $this->K, 'park' => $this->Y, 'start' => '+6 days', 'end' => '+8 days',
            'start_time' => '10:00:00', 'end_time' => '16:30:00', 'price' => 15,
        ]);
        $e = $this->eventOk($this->memberY, $this->K, $this->Y, $id);
        $this->assertSame(15.0, $e['Fee']);
        $this->assertSame('10:00', $e['StartTime']);
        $this->assertSame('16:30', $e['EndTime']);
        $this->assertSame(self::printDay('+6 days'), $e['Start']);
        $this->assertSame(self::printDay('+8 days'), $e['End']);
        $this->assertSame('15.00', $e['Snapshot']['fee']);
    }

    public function testEventPlaceHostAndSnapshot(): void
    {
        [$id] = $this->printEvent([
            'kingdom' => $this->K, 'park' => $this->Y, 'name' => 'Spring War', 'start' => '+6 days',
            'at_park' => $this->Z, 'address' => '12 Mill Rd', 'city' => 'Rivermoor', 'province' => 'TX',
        ]);
        $e = $this->eventOk($this->memberY, $this->K, $this->Y, $id);
        $zName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->Z);
        $yName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->Y);
        $kName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $this->K);
        $this->assertSame(['Name' => $zName, 'Address' => '12 Mill Rd', 'City' => 'Rivermoor', 'Province' => 'TX'], $e['Place']);
        $this->assertSame(['Park' => $yName, 'Kingdom' => $kName, 'Line' => 'Hosted by ' . $yName . ', ' . $kName], $e['Host']);
        $this->assertSame(['name', 'start', 'end', 'startTime', 'endTime', 'place', 'fee'], array_keys($e['Snapshot']));
        $this->assertSame('Spring War', $e['Snapshot']['name']);
        $this->assertSame($zName . ', 12 Mill Rd, Rivermoor, TX', $e['Snapshot']['place']);
        $this->assertSame('', $e['Snapshot']['fee']);
        foreach ($e['Snapshot'] as $v) {
            $this->assertIsString($v);
        }
        $this->assertSame(
            ['EventId', 'DetailId', 'Name', 'IsDraft', 'IsPast', 'Start', 'End', 'StartTime', 'EndTime', 'Place', 'Fee', 'Host', 'QrUrl', 'Heraldry', 'Next', 'Snapshot'],
            array_keys($e)
        );
    }

    public function testATransferredParksEventIsHostedByTheParksOwnKingdom(): void
    {
        // Recorded while Y belonged to K2; Y has since moved to K.
        [$id] = $this->printEvent(['kingdom' => $this->K2, 'park' => $this->Y, 'start' => '+6 days']);
        $e = $this->eventOk($this->memberY, $this->K, $this->Y, $id);
        $yName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->Y);
        $kName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $this->K);
        $this->assertSame(['Park' => $yName, 'Kingdom' => $kName, 'Line' => 'Hosted by ' . $yName . ', ' . $kName], $e['Host']);
    }

    public function testAParkEventWhoseParkRowIsGoneFallsBackToTheEventsKingdom(): void
    {
        $gone = (int) $this->scalar('SELECT COALESCE(MAX(park_id), 0) + 1000 FROM ' . DB_PREFIX . 'park');
        [$id] = $this->printEvent(['kingdom' => $this->K, 'park' => $gone, 'start' => '+6 days']);
        $e = $this->eventOk($this->memberK, $this->K, 0, $id);
        $kName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $this->K);
        $this->assertSame(['Park' => '', 'Kingdom' => $kName, 'Line' => 'Hosted by ' . $kName], $e['Host']);
    }

    public function testKingdomEventHostLineAndPlaceWithoutAtPark(): void
    {
        [$id] = $this->printEvent(['kingdom' => $this->K, 'park' => 0, 'start' => '+6 days', 'city' => 'Rivermoor']);
        $e = $this->eventOk($this->memberK, $this->K, 0, $id);
        $kName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $this->K);
        $this->assertSame('Hosted by ' . $kName, $e['Host']['Line']);
        $this->assertSame('', $e['Host']['Park']);
        $this->assertSame('', $e['Place']['Name']);
        $this->assertSame('Rivermoor', $e['Snapshot']['place']);
    }

    public function testDefaultOccurrenceIsTheNextUpcomingThenTheLatestPast(): void
    {
        [$id, $first] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'start' => '-30 days']);
        $past2 = $this->printOccurrence($id, ['start' => '-10 days']);
        $this->assertSame($past2, $this->eventOk($this->memberY, $this->K, $this->Y, $id)['DetailId'], 'latest past');
        $e = $this->eventOk($this->memberY, $this->K, $this->Y, $id);
        $this->assertTrue($e['IsPast']);
        $this->assertNull($e['Next']);
        $next = $this->printOccurrence($id, ['start' => '+30 days']);
        $soon = $this->printOccurrence($id, ['start' => '+3 days']);
        $e = $this->eventOk($this->memberY, $this->K, $this->Y, $id);
        $this->assertSame($soon, $e['DetailId']);
        $this->assertFalse($e['IsPast']);
        $this->assertSame(['DetailId' => $next, 'Start' => self::printDay('+30 days')], $e['Next']);
        $this->assertSame($first, $this->eventOk($this->memberY, $this->K, $this->Y, $id, $first)['DetailId'], 'an own occurrence id is used');
        $this->assertSame(['DetailId' => $past2, 'Start' => self::printDay('-10 days')], $this->eventOk($this->memberY, $this->K, $this->Y, $id, $first)['Next']);
    }

    public function testAnOccurrenceOfAnotherEventIsIgnored(): void
    {
        [, $otherDetail] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'start' => '+50 days']);
        $e = $this->eventOk($this->memberY, $this->K, $this->Y, $this->freeEvent, $otherDetail);
        $this->assertNotSame($otherDetail, $e['DetailId']);
        $this->assertSame(self::printDay('+5 days'), $e['Start']);
    }

    public function testEventWithoutOccurrencesHasDetailIdZero(): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, 'No dates', 'published')")
            ->execute([$this->K, $this->Y]);
        $id = $this->printFx['event'][] = (int) $this->pdo->lastInsertId();
        $e = $this->eventOk($this->memberY, $this->K, $this->Y, $id);
        $this->assertSame(0, $e['DetailId']);
        $this->assertSame('', $e['Start']);
        $this->assertNull($e['Next']);
    }

    public function testMissingEventIsStatusOne(): void
    {
        $r = $this->printAs($this->memberY)->event($this->K, $this->Y, 0);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('That event could not be found.', $r['Error']);
        $this->assertSame(1, $this->printAs($this->memberY)->event($this->K, $this->Y, 2147480000)['Status']);
    }

    public function testADraftRefusesAMemberAndAdmitsAManager(): void
    {
        [$draft] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'status' => 'draft', 'start' => '+10 days']);
        $r = $this->printAs($this->memberY)->event($this->K, $this->Y, $draft);
        $this->assertSame(3, $r['Status']);
        $this->assertSame('This event is still a draft. An officer can publish it, or start the flyer for you.', $r['Error']);
        $this->assertTrue($this->eventOk($this->yOfficer, $this->K, $this->Y, $draft)['IsDraft']);
        // The kingdom officer manages Y through authority that climbs.
        $this->assertTrue($this->eventOk($this->kOfficer, $this->K, 0, $draft)['IsDraft']);
    }

    public function testHeraldryIsEmptyWithoutAFile(): void
    {
        [$id] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'start' => '+6 days', 'has_heraldry' => 1]);
        $this->assertSame('', $this->eventOk($this->memberY, $this->K, $this->Y, $id)['Heraldry']);
    }

    public function testAPublishedEventOfAnotherScopeFills(): void
    {
        [$other] = $this->printEvent(['kingdom' => $this->K2, 'park' => $this->W, 'start' => '+10 days', 'name' => 'Far away']);
        $this->assertSame('Far away', $this->eventOk($this->memberY, $this->K, $this->Y, $other)['Name']);
    }

    public function testEventRefusesNoRole(): void
    {
        $this->assertSame(3, $this->printAs($this->stranger)->event($this->K, $this->Y, $this->freeEvent)['Status']);
    }

    // -----------------------------------------------------------------------
    // park()
    // -----------------------------------------------------------------------

    public function testParkRefusesAKingdomScope(): void
    {
        $r = $this->printAs($this->kOfficer)->park($this->K, 0);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Park days belong to a park. Switch to your park to use them.', $r['Error']);
    }

    public function testParkRefusesAmtgard(): void
    {
        $this->printEnableAmtgard();
        $r = $this->printAs($this->admin)->park(0, 0);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Park days belong to a park. Switch to your park to use them.', $r['Error']);
    }

    public function testParkRefusesNoRole(): void
    {
        $this->assertSame(3, $this->printAs($this->stranger)->park($this->K, $this->Y)['Status']);
    }

    public function testParkFactsAndOrkUrl(): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "park SET address = '1 Oak St', city = 'Rivermoor', province = 'TX' WHERE park_id = ?")->execute([$this->Y]);
        $park = $this->parkOk($this->memberY, $this->K, $this->Y);
        $yName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->Y);
        $this->assertSame($this->Y, $park['ParkId']);
        $this->assertSame($yName, $park['Name']);
        $this->assertSame('1 Oak St', $park['Address']);
        $this->assertSame('Rivermoor', $park['City']);
        $this->assertSame('TX', $park['Province']);
        $this->assertSame(ImpPrintQr::scopeUrl($this->K, $this->Y), $park['OrkUrl']);
        $this->assertSame([], $park['Days']);
    }

    public function testParkWebsiteGainsHttpsAndJunkBecomesEmpty(): void
    {
        $set = function (string $url): void {
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET url = ? WHERE park_id = ?')->execute([$url, $this->Y]);
        };
        $set('example.org');
        $this->assertSame('https://example.org', $this->parkOk($this->memberY, $this->K, $this->Y)['Website']);
        $set('javascript:x');
        $this->assertSame('', $this->parkOk($this->memberY, $this->K, $this->Y)['Website']);
        $set('http://rivermoor.example.org');
        $this->assertSame('http://rivermoor.example.org', $this->parkOk($this->memberY, $this->K, $this->Y)['Website']);
    }

    public function testParkDaysOrder(): void
    {
        $online = $this->printParkDay($this->Y, ['online' => 1, 'week_day' => 'Monday']);
        $arts = $this->printParkDay($this->Y, ['purpose' => 'arts-day', 'week_day' => 'Monday']);
        $sun = $this->printParkDay($this->Y, ['purpose' => 'park-day', 'week_day' => 'Sunday']);
        $other = $this->printParkDay($this->Y, ['purpose' => 'other', 'week_day' => 'Monday']);
        $fight = $this->printParkDay($this->Y, ['purpose' => 'fighter-practice', 'week_day' => 'Wednesday']);
        $tue = $this->printParkDay($this->Y, ['purpose' => 'park-day', 'week_day' => 'Tuesday']);
        $days = $this->parkOk($this->memberY, $this->K, $this->Y)['Days'];
        $this->assertSame([$tue, $sun, $fight, $arts, $other, $online], array_column($days, 'ParkDayId'));
        $this->assertTrue($days[5]['Online']);
        $this->assertFalse($days[0]['Online']);
    }

    public function testParkDayFields(): void
    {
        $a = $this->printParkDay($this->Y, [
            'recurrence' => 'week-of-month', 'week_day' => 'Saturday', 'week_of_month' => 2, 'month_day' => 15,
            'week_interval' => 2, 'time' => '00:00:00', 'purpose' => 'park-day', 'description' => 'Bring water',
            'alternate' => 0, 'address' => '9 Elm', 'city' => 'Rivermoor',
        ]);
        $b = $this->printParkDay($this->Y, [
            'week_day' => 'Sunday', 'time' => '13:00:00', 'alternate' => 1, 'address' => '9 Elm', 'city' => 'Rivermoor',
        ]);
        $c = $this->printParkDay($this->Y, ['week_day' => 'Sunday', 'alternate' => 1, 'address' => '', 'city' => 'Rivermoor']);
        $days = array_column($this->parkOk($this->memberY, $this->K, $this->Y)['Days'], null, 'ParkDayId');
        $this->assertSame([
            'ParkDayId' => $a, 'Recurrence' => 'week-of-month', 'WeekDay' => 'Saturday', 'WeekOfMonth' => 2,
            'MonthDay' => 15, 'WeekInterval' => 2, 'Time' => '', 'Purpose' => 'park-day', 'Description' => 'Bring water',
            'Online' => false, 'Alternate' => false, 'Place' => '',
        ], $days[$a]);
        $this->assertSame('13:00', $days[$b]['Time']);
        $this->assertTrue($days[$b]['Alternate']);
        $this->assertSame('9 Elm, Rivermoor', $days[$b]['Place']);
        $this->assertSame('Rivermoor', $days[$c]['Place']);
    }

    public function testParkDaysAreCappedAtTwelve(): void
    {
        for ($i = 0; $i < 14; $i++) {
            $this->printParkDay($this->Y, []);
        }
        $this->assertCount(ImpPrint::PARKDAY_LIMIT, $this->parkOk($this->memberY, $this->K, $this->Y)['Days']);
    }
}
