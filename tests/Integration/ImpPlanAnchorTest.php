<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner anchors (ImpPlanAnchor, planner-design §5.6 read cases,
 * spec PL-M4 / PL-M5): ORK events and park days on the calendar, and the
 * drift a linked item sees when its event moves or is cancelled; reusing
 * last time's plan (PL-S4) and the quiet-groups signal (PL-S8).
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z; principality P (parent K,
 * IMP on) with park X. A K officer, a Y officer, a member at K, a member at
 * Y, a member at X, an ORK admin and an outsider.
 */
final class ImpPlanAnchorTest extends TestCase
{
    use ImpPlanFixture;

    private const FROM = '2026-12-01';
    private const TO = '2026-12-31';

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $P = 0;
    private int $X = 0;
    private int $kOfficer = 0;
    private int $yOfficer = 0;
    private int $memberK = 0;
    private int $memberY = 0;
    private int $memberX = 0;
    private int $admin = 0;
    private int $outsider = 0;
    /** Set when this test turned IMP on for Amtgard (row 0), so tearDown removes it. */
    private bool $amtgardEnabledHere = false;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('ancK');
        $this->Y = $this->park($this->K, 'ancY');
        $this->Z = $this->park($this->K, 'ancZ');
        $this->P = $this->kingdom('ancP', $this->K);
        $this->X = $this->park($this->P, 'ancX');
        $this->impEnable($this->K);
        $this->impEnable($this->P);

        $this->kOfficer = $this->player('ancKOff', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K);
        $this->yOfficer = $this->player('ancYOff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberK = $this->player('ancKMem', $this->Y, $this->K);
        $this->impMember($this->K, 0, $this->memberK);
        $this->memberY = $this->player('ancYMem', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->memberX = $this->player('ancXMem', $this->X, $this->P);
        $this->impMember($this->P, $this->X, $this->memberX);
        $this->admin = $this->player('ancAdm', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->outsider = $this->player('ancOut', $this->Z, $this->K);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            if ($this->amtgardEnabledHere) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0');
            }
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // anchors
    // -----------------------------------------------------------------------

    public function testAnchorsPerScopeKind(): void
    {
        [$eY, $dY] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-05 10:00:00', '2026-12-05 18:00:00');
        [$eK, $dK] = $this->planEvent($this->K, 0, 'K Crown', '2026-12-12', '2026-12-13 17:00:00');
        [$eZ] = $this->planEvent($this->K, $this->Z, 'Z Day', '2026-12-06', '2026-12-06');
        [$eP] = $this->planEvent($this->P, 0, 'P Midreign', '2026-12-19', '2026-12-20');
        [$eX] = $this->planEvent($this->P, $this->X, 'X Demo', '2026-12-08', '2026-12-08');
        [$eU] = $this->planEvent(0, 0, 'Unit only', '2026-12-09', '2026-12-09');
        [$eLate] = $this->planEvent($this->K, $this->Y, 'Y January', '2027-01-09', '2027-01-09');

        // Park Y: its own events, plus kingdom K's, marked as kingdom events.
        $r = $this->anchorAs($this->memberY)->anchors($this->K, $this->Y, self::FROM, self::TO);
        $this->assertSame(0, $r['Status']);
        $this->assertSame([$eY, $eK], $this->eventIds($r));
        $y = $this->byEvent($r, $eY);
        $this->assertSame('own', $y['Source']);
        $this->assertSame($dY, $y['DetailId']);
        $this->assertSame('Y Feast', $y['Name']);
        $this->assertFalse($y['Draft']);
        $this->assertFalse($y['MultiDay']);
        $this->assertSame('Event/detail/' . $eY . '/' . $dY, substr($y['Url'], -strlen('Event/detail/' . $eY . '/' . $dY)));
        $this->assertStringContainsString('ancY', $y['Place'], 'the host park names the place');
        $k = $this->byEvent($r, $eK);
        $this->assertSame('kingdom', $k['Source']);
        $this->assertStringContainsString('ancK', $k['SourceName']);
        $this->assertTrue($k['MultiDay']);
        $this->assertSame($dK, $k['DetailId']);

        // A principality park: its own, the principality's and the parent kingdom's.
        $r = $this->anchorAs($this->memberX)->anchors($this->P, $this->X, self::FROM, self::TO);
        $this->assertSame([$eX, $eK, $eP], $this->eventIds($r));
        $this->assertSame('kingdom', $this->byEvent($r, $eP)['Source']);
        $this->assertSame('kingdom', $this->byEvent($r, $eK)['Source']);

        // Kingdom K: only kingdom-level events; with roll-up, its children's too.
        $r = $this->anchorAs($this->memberK)->anchors($this->K, 0, self::FROM, self::TO);
        $this->assertSame([$eK], $this->eventIds($r));
        $this->assertSame([], $r['ParkDays'], 'park days are for park scopes');
        $r = $this->anchorAs($this->memberK)->anchors($this->K, 0, self::FROM, self::TO, true);
        $this->assertSame([$eY, $eZ, $eX, $eK, $eP], $this->eventIds($r));
        $this->assertSame('child', $this->byEvent($r, $eZ)['Source']);
        $this->assertStringContainsString('ancZ', $this->byEvent($r, $eZ)['SourceName']);
        $this->assertStringContainsString('ancP', $this->byEvent($r, $eP)['SourceName']);
        $this->assertSame('own', $this->byEvent($r, $eK)['Source']);

        // Amtgard: none; with roll-up, kingdom-level events of kingdoms where IMP is on.
        $this->enableAmtgard();
        $this->assertSame([], $this->anchorAs($this->admin)->anchors(0, 0, self::FROM, self::TO)['Events']);
        $r = $this->anchorAs($this->admin)->anchors(0, 0, self::FROM, self::TO, true);
        $ids = $this->eventIds($r);
        $this->assertContains($eK, $ids);
        $this->assertContains($eP, $ids);
        $this->assertNotContains($eY, $ids);

        foreach ([$this->anchorAs($this->admin)->anchors($this->K, 0, self::FROM, self::TO, true), $r] as $any) {
            $this->assertNotContains($eU, $this->eventIds($any), 'unit-only events are never anchors');
            $this->assertNotContains($eLate, $this->eventIds($any));
        }
    }

    public function testLinkedAndMovedOnTheAnchor(): void
    {
        [$eY, $dY] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-10', '2026-12-10');
        $this->planItem($this->K, $this->Y, $this->memberY, $this->link($eY, $dY, '2026-12-10', -7));
        $this->planItem($this->K, $this->Y, $this->memberY, $this->link($eY, $dY, '2026-12-10', -1));
        // Another scope's item does not count here.
        $this->planItem($this->K, $this->Z, $this->outsider, $this->link($eY, $dY, '2026-12-10', -3));

        $a = $this->byEvent($this->anchorAs($this->memberY)->anchors($this->K, $this->Y, self::FROM, self::TO), $eY);
        $this->assertSame(2, $a['Linked']);
        $this->assertFalse($a['Moved']);

        $this->moveEvent($dY, '2026-12-17');
        $a = $this->byEvent($this->anchorAs($this->memberY)->anchors($this->K, $this->Y, self::FROM, self::TO), $eY);
        $this->assertTrue($a['Moved']);
    }

    public function testDraftEventsAreAnchorsOnlyForManagersOfTheEventsScope(): void
    {
        [$eY] = $this->planEvent($this->K, $this->Y, 'Y Secret', '2026-12-05', '2026-12-05', 'draft');
        [$eK] = $this->planEvent($this->K, 0, 'K Secret', '2026-12-06', '2026-12-06', 'draft');

        $this->assertSame([], $this->eventIds($this->anchorAs($this->memberY)->anchors($this->K, $this->Y, self::FROM, self::TO)));

        $r = $this->anchorAs($this->yOfficer)->anchors($this->K, $this->Y, self::FROM, self::TO);
        $this->assertSame([$eY], $this->eventIds($r), 'a park officer does not manage the kingdom\'s draft');
        $this->assertTrue($this->byEvent($r, $eY)['Draft']);

        $r = $this->anchorAs($this->kOfficer)->anchors($this->K, $this->Y, self::FROM, self::TO);
        $this->assertSame([$eY, $eK], $this->eventIds($r), 'a kingdom officer manages both by climbed authority');
        $this->assertTrue($this->byEvent($r, $eK)['Draft']);

        $this->assertNull($this->anchorAs($this->memberY)->visibleEvent($this->detailOf($eY), $this->K, $this->Y));
        $this->assertTrue($this->anchorAs($this->yOfficer)->visibleEvent($this->detailOf($eY), $this->K, $this->Y)['Draft']);
    }

    public function testAnchorsRefuseOutsidersAndBadRanges(): void
    {
        $this->assertSame(3, $this->anchorAs($this->outsider)->anchors($this->K, $this->Y, self::FROM, self::TO)['Status']);
        $this->assertSame(1, $this->anchorAs($this->memberY)->anchors($this->K, $this->Y, '2026-13-01', self::TO)['Status']);
        $this->assertSame(1, $this->anchorAs($this->memberY)->anchors($this->K, $this->Y, self::TO, self::FROM)['Status']);
        $this->assertSame(1, $this->anchorAs($this->memberY)->anchors($this->K, $this->Y, '2026-01-01', '2027-06-01')['Status'], 'more than a year');
    }

    // -----------------------------------------------------------------------
    // visibleEvent
    // -----------------------------------------------------------------------

    public function testVisibleEventFollowsTheAnchorRules(): void
    {
        [$eY, $dY] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-05', '2026-12-05');
        [, $dZ] = $this->planEvent($this->K, $this->Z, 'Z Day', '2026-12-06', '2026-12-06');
        [$eK, $dK] = $this->planEvent($this->K, 0, 'K Crown', '2026-12-12', '2026-12-12');

        $v = $this->anchorAs($this->memberY)->visibleEvent($dY, $this->K, $this->Y);
        $this->assertSame($eY, $v['EventId']);
        $this->assertSame('own', $v['Source']);
        $this->assertSame('kingdom', $this->anchorAs($this->memberY)->visibleEvent($dK, $this->K, $this->Y)['Source']);
        $this->assertSame($eK, $this->anchorAs($this->memberY)->visibleEvent($dK, $this->K, $this->Y)['EventId']);
        $this->assertNull($this->anchorAs($this->memberY)->visibleEvent($dZ, $this->K, $this->Y), 'a sibling park\'s event');
        $this->assertNull($this->anchorAs($this->outsider)->visibleEvent($dY, $this->K, $this->Y), 'no role at Y');
        $this->assertNull($this->anchorAs($this->memberY)->visibleEvent(999999999, $this->K, $this->Y));
        $this->assertNull($this->anchorAs($this->memberK)->visibleEvent($dY, $this->K, 0), 'kingdom scope sees only its own');
    }

    // -----------------------------------------------------------------------
    // drift
    // -----------------------------------------------------------------------

    public function testDriftSeesAMovedAndACancelledEvent(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-10', '2026-12-10');
        $item = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -7) + ['anchor_published' => 1]);

        $this->assertSame(['Moved' => false, 'Days' => 0, 'Cancelled' => false], $this->driftCore($item));

        $this->moveEvent($detail, '2026-12-17');                                  // was 2026-12-10
        $this->assertSame([true, 7, false], array_values($this->driftCore($item)));
        $d = $this->anchorAs($this->memberY)->drift($this->itemRow($item));
        $this->assertSame('2026-12-10', $d['Old']);
        $this->assertSame('2026-12-17', $d['New']);

        $this->moveEvent($detail, '2026-12-08');
        $this->assertSame([true, -2, false], array_values($this->driftCore($item)));

        $this->deleteEvent($event);
        $this->assertSame([false, 0, true], array_values($this->driftCore($item)));
    }

    public function testDriftSeesADeletedOccurrence(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-10', '2026-12-10');
        $item = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -7));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = ' . $detail);
        $this->assertTrue($this->driftCore($item)['Cancelled']);
    }

    public function testANeverPublishedDraftIsNotCancelled(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Draft', '2026-12-10', '2026-12-10', 'draft');
        $never = $this->planItem($this->K, $this->Y, $this->yOfficer, $this->link($event, $detail, '2026-12-10', -7));
        $this->assertFalse($this->driftCore($never)['Cancelled'], 'still a draft, never seen published');

        // An item that saw the event published: unpublishing it reads as cancelled.
        $seen = $this->planItem($this->K, $this->Y, $this->yOfficer, $this->link($event, $detail, '2026-12-10', -3) + ['anchor_published' => 1]);
        $this->assertTrue($this->driftCore($seen)['Cancelled']);

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event SET status = 'published' WHERE event_id = " . $event);
        $this->assertFalse($this->driftCore($seen)['Cancelled']);
        $this->assertFalse($this->driftCore($never)['Cancelled']);
    }

    public function testDriftOfAnUnlinkedItemIsQuiet(): void
    {
        $item = $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-12-03']);
        $this->assertSame(['Moved' => false, 'Days' => 0, 'Cancelled' => false], $this->driftCore($item));
    }

    // -----------------------------------------------------------------------
    // unplanned / plannedCounts
    // -----------------------------------------------------------------------

    public function testUnplannedAndPlannedCounts(): void
    {
        $now = '2026-12-01 12:00:00';
        [$eY, $dY] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-10', '2026-12-10');
        [$eFar] = $this->planEvent($this->K, $this->Y, 'Y Far', '2027-02-10', '2027-02-10');
        [$eK] = $this->planEvent($this->K, 0, 'K Crown', '2026-12-12', '2026-12-12');
        [$ePast] = $this->planEvent($this->K, $this->Y, 'Y Past', '2026-11-20', '2026-11-20');

        $r = $this->anchorAs($this->memberY)->unplanned($this->K, $this->Y, 30, $now);
        $this->assertSame(0, $r['Status']);
        $this->assertSame([$eY], array_column($r['Events'], 'EventId'), 'own only, within 30 days, not past');
        $this->assertSame(['DetailId', 'EventId', 'Name', 'Start', 'Place'], array_keys($r['Events'][0]));
        $this->assertSame($dY, $r['Events'][0]['DetailId']);
        $this->assertSame([$eY, $eFar], array_column($this->anchorAs($this->memberY)->unplanned($this->K, $this->Y, 90, $now)['Events'], 'EventId'));

        $this->assertSame([$eY => 0, $eK => 0], $this->anchorAs($this->memberY)->plannedCounts($this->K, $this->Y, [$eY, $eK]));

        $this->planItem($this->K, $this->Y, $this->memberY, $this->link($eY, $dY, '2026-12-10', -7));
        $this->planItem($this->K, $this->Z, $this->outsider, $this->link($eY, $dY, '2026-12-10', -2));
        $this->assertSame([], $this->anchorAs($this->memberY)->unplanned($this->K, $this->Y, 30, $now)['Events']);
        $counts = $this->anchorAs($this->memberY)->plannedCounts($this->K, $this->Y, [$eY, $eK, $ePast]);
        $this->assertSame(1, $counts[$eY], 'only this scope\'s items');
        $this->assertSame(0, $counts[$eK]);

        // Kingdom K plans its own event.
        $this->assertSame([$eK], array_column($this->anchorAs($this->memberK)->unplanned($this->K, 0, 30, $now)['Events'], 'EventId'));

        $this->assertSame(3, $this->anchorAs($this->outsider)->unplanned($this->K, $this->Y, 30, $now)['Status']);
        $this->assertSame([], $this->anchorAs($this->outsider)->plannedCounts($this->K, $this->Y, [$eY]));
    }

    // -----------------------------------------------------------------------
    // eventFacts
    // -----------------------------------------------------------------------

    public function testEventFacts(): void
    {
        [$eY, $dY] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-12 10:00:00', '2026-12-12 18:00:00');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event_calendardetail SET price = 12 WHERE event_calendardetail_id = ' . $dY);
        [, $dZ] = $this->planEvent($this->K, $this->Z, 'Z Day', '2026-12-06', '2026-12-06');
        [, $dK] = $this->planEvent($this->K, 0, 'K Crown', '2026-12-19', '2026-12-19');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_calendardetail SET at_park_id = 0, city = 'Austin', province = 'TX' WHERE event_calendardetail_id = " . $dK);

        $r = $this->anchorAs($this->memberY)->eventFacts($dY, $this->K, $this->Y);
        $this->assertSame(0, $r['Status']);
        $f = $r['Facts'];
        $this->assertSame('Y Feast', $f['Name']);
        $this->assertSame('Saturday, December 12', $f['DateLabel']);
        $this->assertSame('$12.00', $f['Price']);
        $this->assertStringContainsString('ancY', $f['Place']);
        $this->assertStringEndsWith('Event/detail/' . $eY . '/' . $dY, $f['Url']);
        $this->assertStringContainsString('ancY', $f['GroupName']);

        $f = $this->anchorAs($this->memberY)->eventFacts($dK, $this->K, $this->Y)['Facts'];
        $this->assertSame('', $f['Price']);
        $this->assertSame('Austin, TX', $f['Place']);

        $this->assertSame(1, $this->anchorAs($this->memberY)->eventFacts($dZ, $this->K, $this->Y)['Status'], 'not visible from Y');
        $this->assertSame(3, $this->anchorAs($this->outsider)->eventFacts($dY, $this->K, $this->Y)['Status']);
    }

    // -----------------------------------------------------------------------
    // Promotion planning: suggest / addSuggested
    // -----------------------------------------------------------------------

    public function testSuggestIsOnlyASuggestion(): void
    {
        [$ig, $group, $discord] = $this->channelsY();
        [, $detail] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-10 10:00:00', '2026-12-10 18:00:00');
        $before = $this->itemCount($this->K, $this->Y);

        $r = $this->anchorAs($this->memberY)->suggest($detail, $this->K, $this->Y, '', '2026-11-01 12:00:00');
        $this->assertSame(0, $r['Status']);
        $this->assertSame($before, $this->itemCount($this->K, $this->Y), 'suggesting writes nothing');
        $this->assertSame('day', $r['Template'], 'a one-day event of no special type');
        $this->assertContains(['Key' => 'major', 'Label' => 'Major event'], $r['Templates']);
        $this->assertNotContains('parkday', array_column($r['Templates'], 'Key'));
        $this->assertSame(['day.1', 'day.2', 'day.3', 'day.4', 'day.5'], array_column($r['Rows'], 'Key'));

        $row = $r['Rows'][0];
        foreach (['Key', 'Offset', 'OffsetLabel', 'Date', 'Type', 'Title', 'SizeKey', 'ChannelIds', 'TooLate', 'Exists'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        $this->assertSame(-21, $row['Offset']);
        $this->assertSame('3 weeks before', $row['OffsetLabel']);
        $this->assertSame('2026-11-19', $row['Date']);
        $this->assertSame('social', $row['Type']);
        $this->assertSame('Announce Y Feast', $row['Title']);
        $this->assertSame('ig_portrait', $row['SizeKey']);
        $this->assertEqualsCanonicalizing([$ig, $group, $discord], $row['ChannelIds'], 'the announcement goes to every feed and Discord');
        $this->assertStringContainsString('Y Feast is Thursday, December 10 at 10 AM', $row['Caption']);
        $this->assertStringContainsString('New players are welcome', $row['Caption']);
        $this->assertSame('', $r['Rows'][1]['Caption'], 'a listing has notes, not a caption');
        $this->assertSame([false, false], [$row['Late'], $row['Crowded']]);
        $this->assertFalse($row['TooLate']);
        $this->assertFalse($row['Exists']);
        $this->assertSame('Reminder: Y Feast is coming up', $r['Rows'][2]['Title']);
        $this->assertEqualsCanonicalizing([$ig, $group, $discord], $r['Rows'][2]['ChannelIds']);
        $this->assertSame('Tomorrow! · Y Feast', $r['Rows'][3]['Title']);
        $this->assertSame([], $r['Rows'][1]['ChannelIds'], 'a listing has no channels');
        $this->assertSame('listing', $r['Rows'][1]['Type']);

        // A day before the event, the announcement and the listing move up to today; the reminder's day has passed.
        $late = $this->anchorAs($this->memberY)->suggest($detail, $this->K, $this->Y, '', '2026-12-09 12:00:00')['Rows'];
        $byKey = array_column($late, null, 'Key');
        $this->assertTrue($byKey['day.3']['TooLate']);
        foreach (['day.1', 'day.2'] as $key) {
            $this->assertSame(['2026-12-09', 'Today', false, true], [$byKey[$key]['Date'], $byKey[$key]['OffsetLabel'], $byKey[$key]['TooLate'], $byKey[$key]['Late']], $key);
        }
        $this->assertFalse($byKey['day.4']['TooLate'], 'due today is not too late');
        $this->assertTrue($byKey['day.4']['Crowded'], 'the announcement took its day');
        $this->assertSame($before, $this->itemCount($this->K, $this->Y));

        // TooLate is measured in the caller's zone, the one addSuggested checks dates in.
        // 03:00 UTC on the 10th is still the 9th in Chicago: the day-before row (the 9th) is due today there.
        $utc = $this->anchorAs($this->memberY)->suggest($detail, $this->K, $this->Y, '', '2026-12-10 03:00:00')['Rows'];
        $dayBefore = static fn (array $rows): array => array_column($rows, null, 'Key')['day.4'];
        $this->assertTrue($dayBefore($utc)['TooLate'], 'no tz: UTC');
        $chicago = $this->anchorAs($this->memberY)->suggest($detail, $this->K, $this->Y, '', '2026-12-10 03:00:00', 'America/Chicago')['Rows'];
        $this->assertFalse($dayBefore($chicago)['TooLate'], 'still the 9th in Chicago');
        // 12:00 UTC on the 9th is already the 10th in Auckland: the day-before row has passed there.
        $auckland = $this->anchorAs($this->memberY)->suggest($detail, $this->K, $this->Y, '', '2026-12-09 12:00:00', 'Pacific/Auckland')['Rows'];
        $this->assertTrue($dayBefore($auckland)['TooLate'], 'already the 10th in Auckland');
        $this->assertFalse(array_column($auckland, null, 'Key')['day.5']['TooLate'], 'two days after it');
        $this->assertSame($late[0]['TooLate'], $this->anchorAs($this->memberY)->suggest($detail, $this->K, $this->Y, '', '2026-12-09 12:00:00', 'Not/AZone')['Rows'][0]['TooLate'], 'unknown tz: UTC');

        // A chosen template; kingdom-only rows are dropped at a park.
        $major = $this->anchorAs($this->memberY)->suggest($detail, $this->K, $this->Y, 'major', '2026-10-01 12:00:00');
        $this->assertSame('major', $major['Template']);
        $this->assertNotContains('major.5', array_column($major['Rows'], 'Key'));
        $this->assertNotContains('major.11', array_column($major['Rows'], 'Key'));
        $this->assertSame('8 weeks before', $major['Rows'][0]['OffsetLabel']);

        [, $dK] = $this->planEvent($this->K, 0, 'K Crown', '2026-12-12', '2026-12-13');
        $k = $this->anchorAs($this->memberK)->suggest($dK, $this->K, 0, '', '2026-11-01 12:00:00');
        $this->assertSame('major', $k['Template'], 'a multi-day event');
        $this->assertContains('major.5', array_column($k['Rows'], 'Key'));
        $this->assertTrue($k['Rows'][array_search('major.5', array_column($k['Rows'], 'Key'), true)]['AskShare']);

        // Refusals.
        $this->assertSame(1, $this->anchorAs($this->memberY)->suggest($detail, $this->K, $this->Y, 'nope')['Status']);
        $this->assertSame(1, $this->anchorAs($this->memberY)->suggest($detail, $this->K, $this->Y, 'parkday')['Status']);
        [, $dZ] = $this->planEvent($this->K, $this->Z, 'Z Day', '2026-12-06', '2026-12-06');
        $this->assertSame(1, $this->anchorAs($this->memberY)->suggest($dZ, $this->K, $this->Y)['Status'], 'not an anchor at Y');
        $this->assertSame(3, $this->anchorAs($this->outsider)->suggest($detail, $this->K, $this->Y)['Status']);
    }

    public function testAddSuggestedCreatesDraftsWithOffsetsAndRevalidates(): void
    {
        [$ig, $group] = $this->channelsY();
        $foreign = $this->planChannel($this->K, $this->Z, 'instagram', 'Z Instagram');
        $start = $this->daysFromToday(60);
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Feast', $start . ' 10:00:00', $start . ' 18:00:00');
        $d1 = $this->addDays($start, -21);
        $d4 = $this->addDays($start, -1);
        $a = $this->anchorAs($this->memberY);
        $before = $this->itemCount($this->K, $this->Y);

        // Unknown keys, kingdom-only rows at a park, foreign channels, past dates and too many rows: nothing is written.
        $good = ['Key' => 'day.1', 'Date' => $d1, 'Time' => '', 'ChannelIds' => [$ig]];
        foreach ([
            'unknown key' => [$good, ['Key' => 'day.99', 'Date' => $d4, 'Time' => '', 'ChannelIds' => []]],
            'kingdom only' => [$good, ['Key' => 'major.5', 'Date' => $d4, 'Time' => '', 'ChannelIds' => []]],
            'foreign channel' => [$good, ['Key' => 'day.4', 'Date' => $d4, 'Time' => '', 'ChannelIds' => [$foreign]]],
            // Yesterday where the call is: addSuggested measures today in the tz it is given.
            'past date' => [$good, ['Key' => 'day.4', 'Date' => $this->localDaysFromToday('America/Chicago', -1), 'Time' => '', 'ChannelIds' => []]],
            'bad date' => [['Key' => 'day.4', 'Date' => 'soon', 'Time' => '', 'ChannelIds' => []]],
            'none' => [],
            'too many' => array_fill(0, ImpPlanAnchor::MAX_SUGGESTED + 1, $good),
        ] as $why => $rows) {
            $this->assertSame(1, $a->addSuggested($detail, $this->K, $this->Y, $rows, 'America/Chicago')['Status'], $why);
            $this->assertSame($before, $this->itemCount($this->K, $this->Y), $why . ': nothing written');
        }
        $this->assertSame(3, $this->anchorAs($this->outsider)->addSuggested($detail, $this->K, $this->Y, [$good], 'UTC')['Status']);

        $r = $a->addSuggested($detail, $this->K, $this->Y, [
            $good + ['Title' => 'Announce it, our way'],
            ['Key' => 'day.2', 'Date' => $d1, 'Time' => '', 'ChannelIds' => []],
            ['Key' => 'day.4', 'Date' => $d4, 'Time' => '19:30', 'ChannelIds' => [$ig, $group]],
        ], 'America/Chicago');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame(3, $r['Created']);
        $this->assertCount(3, $r['ItemIds']);

        [$i1, $i2, $i4] = array_map(fn (int $id): array => $this->itemRow($id), $r['ItemIds']);
        $this->assertSame('draft', $i1['status']);
        $this->assertSame('Announce it, our way', $i1['title'], 'the user\'s edited title wins');
        $this->assertSame('day.1', $i1['template_key']);
        $this->assertSame($detail, (int) $i1['event_calendardetail_id']);
        $this->assertSame($event, (int) $i1['event_id']);
        $this->assertSame(-21, (int) $i1['anchor_offset_days']);
        $this->assertSame($start, $i1['anchor_date']);
        $this->assertSame(1, (int) $i1['has_time'], 'untimed rows take the scope\'s default post time');
        $this->assertSame('18:00:00', $i1['plan_time']);
        $this->assertSame('America/Chicago', $i1['tz']);
        $this->assertSame('ig_portrait', json_decode($i1['details'], true)['size']);
        $this->assertSame([$ig], $this->channelIdsOf((int) $i1['imp_plan_item_id']));

        $this->assertSame('todo', $i2['status'], 'a listing is other work');
        $this->assertSame('listing', $i2['type']);
        $this->assertSame('Create the Facebook event · Y Feast', $i2['title']);
        $this->assertSame('facebook_event', json_decode($i2['details'], true)['venue']);

        $this->assertSame(-1, (int) $i4['anchor_offset_days']);
        $this->assertSame('19:30:00', $i4['plan_time']);
        $this->assertSame('Tomorrow! · Y Feast', $i4['title']);

        // A second suggest marks them as already planned; adding one again creates nothing.
        $rows = $a->suggest($detail, $this->K, $this->Y)['Rows'];
        $this->assertSame([true, true, false, true, false], array_column($rows, 'Exists'));
        $again = $a->addSuggested($detail, $this->K, $this->Y, [$good], 'UTC');
        $this->assertSame(0, $again['Status']);
        $this->assertSame(0, $again['Created']);
        $this->assertSame($before + 3, $this->itemCount($this->K, $this->Y));
    }

    public function testAPlanMadeLateStartsWithTheAnnouncementAndEveryItemHasWordsAndAnOwner(): void
    {
        $this->channelsY();
        $start = $this->daysFromToday(21);
        $end = $this->addDays($start, 2);
        [, $detail] = $this->planEvent($this->K, $this->Y, 'Harvest Quest', $start . ' 18:00:00', $end . ' 12:00:00');
        $a = $this->anchorAs($this->memberY);
        $r = $a->suggest($detail, $this->K, $this->Y, '', null, 'UTC');
        $this->assertSame('major', $r['Template']);
        $today = $this->daysFromToday(0);
        $first = $r['Rows'][0];
        $this->assertSame(['major.1', $today, 'Announce Harvest Quest', false], [$first['Key'], $first['Date'], $first['Title'], $first['TooLate']]);
        $byKey = array_column($r['Rows'], null, 'Key');
        $this->assertSame($this->addDays($end, 2), $byKey['major.10']['Date'], 'thanks go out after the last day');
        $this->assertSame([], array_filter(array_column($r['Rows'], 'TooLate')), 'three weeks is enough for every step');

        $rows = array_map(static fn (array $x): array => ['Key' => $x['Key'], 'Date' => $x['Date'], 'Time' => '', 'ChannelIds' => $x['ChannelIds']], $r['Rows']);
        $added = $a->addSuggested($detail, $this->K, $this->Y, $rows, 'UTC');
        $this->assertSame(0, $added['Status'], (string) ($added['Error'] ?? ''));
        $this->assertSame(count($rows), $added['Created']);
        foreach ($added['ItemIds'] as $id) {
            $row = $this->itemRow($id);
            $words = $row['type'] === 'social' ? $row['caption'] : $row['notes'];
            $this->assertStringContainsString('Harvest Quest', $words, $row['title']);
            $this->assertDoesNotMatchRegularExpression('/[{}\[\]]/', $words, $row['title']);
            $this->assertSame($this->memberY, (int) $row['assignee_id'], $row['title']);
        }
        $post = $this->itemRow($added['ItemIds'][0]);
        $this->assertSame('Announce Harvest Quest', $post['title']);
        // The default post time may have gone by today; then the post is for any time today.
        $this->assertTrue((int) $post['has_time'] === 0 || substr($post['plan_time'], 0, 5) > gmdate('H:i', time() - 60));
    }

    public function testIdeasAreFilledFromTheEventAndNeedARole(): void
    {
        [, $detail] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-10 10:00:00', '2026-12-10 18:00:00');
        $a = $this->anchorAs($this->memberY);
        $plain = $a->ideas($this->K, $this->Y, '2026-12-01');
        $this->assertSame(0, $plain['Status']);
        $this->assertNotContains('event_announce', array_column($plain['Ideas'], 'Key'), 'no event, no event ideas');
        $with = $a->ideas($this->K, $this->Y, '2026-12-01', $detail);
        $idea = array_column($with['Ideas'], null, 'Key')['event_announce'];
        $this->assertSame('Announce Y Feast', $idea['Title']);
        $this->assertStringContainsString('Thursday, December 10 at 10 AM', $idea['Caption']);
        $this->assertSame(3, $this->anchorAs($this->outsider)->ideas($this->K, $this->Y, '2026-12-01', $detail)['Status']);
    }

    public function testPreviousItemKeysNeverLeakAPrivateItem(): void
    {
        $start = $this->daysFromToday(60);
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Feast', $start . ' 10:00:00', $start . ' 18:00:00');
        $lastYear = $this->addDays($start, -364);
        $old = $this->occurrence($event, $this->Y, $lastYear);
        $open = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $old, $lastYear, -7)
            + ['title' => 'Last year\'s teaser', 'caption' => 'Open caption']);
        $secret = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $old, $lastYear, -3)
            + ['title' => 'Surprise knighting', 'caption' => 'Secret caption', 'is_private' => 1]);
        $date = $this->addDays($start, -7);
        $row = fn (int $id): array => ['Key' => 'prev.' . $id, 'Date' => $date, 'Time' => '', 'ChannelIds' => []];

        // A kingdom officer sees Y by climbed authority: a private item is only a reduced chip to them.
        $officer = $this->anchorAs($this->kOfficer);
        $before = $this->itemCount($this->K, $this->Y);
        $this->assertSame(1, $officer->addSuggested($detail, $this->K, $this->Y, [$row($secret)], 'UTC')['Status']);
        $this->assertSame(1, $officer->addSuggested($detail, $this->K, $this->Y, [$row($open), $row($secret)], 'UTC')['Status']);
        $this->assertSame($before, $this->itemCount($this->K, $this->Y), 'nothing written');
        $r = $officer->addSuggested($detail, $this->K, $this->Y, [$row($open)], 'UTC');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $copy = $this->itemRow($r['ItemIds'][0]);
        $this->assertSame('Last year\'s teaser', $copy['title']);
        $this->assertSame('Open caption', $copy['caption']);
        $this->assertSame(0, (int) $copy['is_private']);

        // Its creator (exact-scope team) may copy it, and the copy stays private.
        $r = $this->anchorAs($this->memberY)->addSuggested($detail, $this->K, $this->Y, [$row($secret)], 'UTC');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $copy = $this->itemRow($r['ItemIds'][0]);
        $this->assertSame('Surprise knighting', $copy['title']);
        $this->assertSame(1, (int) $copy['is_private'], 'a private item\'s copy stays private');
    }

    public function testNoCalendarEverFillsWithOverdueAutoItems(): void
    {
        $this->channelsY();
        $start = $this->daysFromToday(2);
        [, $detail] = $this->planEvent($this->K, $this->Y, 'Soon Feast', $start . ' 10:00:00', $start . ' 18:00:00');
        $today = gmdate('Y-m-d');
        $rows = $this->anchorAs($this->memberY)->suggest($detail, $this->K, $this->Y)['Rows'];
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertSame($row['Date'] < $today, $row['TooLate'], $row['Key']);
        }
        $byKey = array_column($rows, null, 'Key');
        $this->assertTrue($byKey['day.3']['TooLate'], 'a week before an event two days out');
        $this->assertSame($today, $byKey['day.1']['Date'], 'the announcement moves up to today');

        $before = $this->itemCount($this->K, $this->Y);
        $r = $this->anchorAs($this->memberY)->addSuggested($detail, $this->K, $this->Y, [
            ['Key' => 'day.3', 'Date' => $byKey['day.3']['Date'], 'Time' => '', 'ChannelIds' => []],
        ], 'UTC');
        $this->assertSame(1, $r['Status']);
        $this->assertSame($before, $this->itemCount($this->K, $this->Y));
    }

    // -----------------------------------------------------------------------
    // Promotion planning: panel / shift / skip / cancellation notice
    // -----------------------------------------------------------------------

    public function testPanelShowsTheEventItsItemsAndPublishesTheLink(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-10', '2026-12-10');
        $open = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -7));
        $this->planItem($this->K, $this->Z, $this->outsider, $this->link($event, $detail, '2026-12-10', -3));

        $r = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y, '2026-12-01 12:00:00');
        $this->assertSame(0, $r['Status']);
        $p = $r['Panel'];
        foreach (['Event', 'Items', 'Moved', 'ShiftDays', 'ShiftCount', 'Cancelled'] as $key) {
            $this->assertArrayHasKey($key, $p);
        }
        $this->assertSame($event, $p['Event']['EventId']);
        $this->assertSame('Y Feast', $p['AnchorName']);
        $this->assertSame([$open], array_column($p['Items'], 'ItemId'), 'this scope\'s linked items only');
        $this->assertNull($p['Moved']);
        $this->assertSame(0, $p['ShiftCount']);
        $this->assertFalse($p['Cancelled']);
        $this->assertSame(1, $p['OpenCount']);
        $this->assertNotEmpty($p['Templates']);
        $this->assertSame(1, (int) $this->itemRow($open)['anchor_published'], 'the panel saw the event published');
        $this->assertNull($p['Attendance'], 'before the event');

        // Attendance shows once the end day is over everywhere (End is local wall clock, no zone).
        $evening = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y, '2026-12-10 20:00:00')['Panel'];
        $this->assertNull($evening['Attendance'], 'the end day may still be running somewhere');
        $nextDay = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y, '2026-12-11 12:00:00')['Panel'];
        $this->assertSame(0, $nextDay['Attendance'], 'over everywhere: a count, here nobody');

        $this->assertSame(3, $this->anchorAs($this->outsider)->panel($detail, $this->K, $this->Y)['Status']);
        [, $dZ] = $this->planEvent($this->K, $this->Z, 'Z Day', '2026-12-06', '2026-12-06');
        $this->assertSame(1, $this->anchorAs($this->memberY)->panel($dZ, $this->K, $this->Y)['Status'], 'not an anchor at Y, nothing linked');
    }

    public function testPanelShowsHowTheEventWentWithoutACampaign(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Revel', '2026-12-10', '2026-12-10');
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event_calendardetail (event_id, event_start, event_end) VALUES (?, '2025-12-10 10:00:00', '2025-12-10 18:00:00')")->execute([$event]);
        $last = (int) $this->pdo->lastInsertId();
        $attend = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "attendance
             (mundane_id, class_id, date, date_year, date_month, date_week3, date_week6, park_id, kingdom_id, event_id,
              event_calendardetail_id, credits, persona, flavor, note, by_whom_id, entered_at)
             VALUES (?, 1, ?, 0, 0, 0, 0, ?, ?, ?, ?, 1, '', '', '', 0, UTC_TIMESTAMP())"
        );
        try {
            $attend->execute([$this->memberY, '2025-12-10', $this->Y, $this->K, $event, $last]);
            $attend->execute([$this->memberY, '2026-12-10', $this->Y, $this->K, $event, $detail]);
            $attend->execute([$this->outsider, '2026-12-10', $this->Y, $this->K, $event, $detail]);

            $before = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y, '2026-12-01 12:00:00')['Panel'];
            $this->assertSame([null, null, null], [$before['Attendance'], $before['FirstTimers'], $before['LastTime']]);
            $p = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y, '2026-12-12 12:00:00')['Panel'];
            $this->assertSame([2, 1], [$p['Attendance'], $p['FirstTimers']]);
            $this->assertSame(['Date' => '2025-12-10', 'Attendance' => 1], $p['LastTime']);
        } finally {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'attendance WHERE event_id = ' . $event);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = ' . $last);
        }
    }

    public function testShiftMovesOpenItemsNeverPostedOnes(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-10', '2026-12-10');
        $draft = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -7));
        $todo = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -1) + ['type' => 'print', 'status' => 'todo', 'followup_date' => '2026-12-14', 'followup_utc' => '2026-12-14 15:00:00']);
        $posted = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -7) + ['status' => 'posted']);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_plan_notice (imp_plan_item_id, mundane_id, kind, ref, claim, sent_at) VALUES (?, ?, 'due_soon', 0, 'anchortest', UTC_TIMESTAMP())"
        )->execute([$draft, $this->memberY]);
        $dueBefore = $this->itemRow($draft)['due_utc'];

        $this->assertSame(1, $this->anchorAs($this->memberY)->shift($detail, $this->K, $this->Y)['Status'], 'nothing has moved yet');

        $this->moveEvent($detail, '2026-12-17');                                              // 7 days later
        $p = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y)['Panel'];
        $this->assertSame(['Old' => '2026-12-10', 'New' => '2026-12-17', 'Days' => 7, 'Count' => 2], $p['Moved']);
        $this->assertSame(7, $p['ShiftDays']);
        $this->assertSame(2, $p['ShiftCount']);

        $this->assertSame(3, $this->anchorAs($this->outsider)->shift($detail, $this->K, $this->Y)['Status']);
        $r = $this->anchorAs($this->memberY)->shift($detail, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame([2, 7], [$r['Shifted'], $r['Days']]);

        $this->assertSame('2026-12-10', $this->itemRow($draft)['plan_date']);
        $this->assertSame('2026-12-16', $this->itemRow($todo)['plan_date']);
        $this->assertSame('2026-12-21', $this->itemRow($todo)['followup_date'], 'the follow-up moves with it');
        $this->assertStringStartsWith('2026-12-2', (string) $this->itemRow($todo)['followup_utc']);
        $this->assertSame($this->itemRow($draft)['followup_date'], $this->itemRow($posted)['followup_date'], 'no follow-up stays none');
        $this->assertSame('2026-12-03', $this->itemRow($posted)['plan_date'], 'a posted item never moves');
        foreach ([$draft, $todo, $posted] as $id) {
            $this->assertSame('2026-12-17', $this->itemRow($id)['anchor_date']);
        }
        $this->assertSame(-7, (int) $this->itemRow($draft)['anchor_offset_days']);
        $this->assertSame(-14, (int) $this->itemRow($posted)['anchor_offset_days'], 'the offset stays plan_date - anchor_date');
        $this->assertNotSame($dueBefore, $this->itemRow($draft)['due_utc']);
        $this->assertSame(0, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_notice WHERE imp_plan_item_id = ' . $draft
        )->fetchColumn(), 'due reminders are cleared');
        $this->assertSame(2, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_log WHERE action = 'shift' AND entity_id IN ({$draft}, {$todo})"
        )->fetchColumn());

        $after = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y)['Panel'];
        $this->assertNull($after['Moved']);
        $this->assertSame(0, $after['ShiftCount']);
        $this->assertSame(1, $this->anchorAs($this->memberY)->shift($detail, $this->K, $this->Y)['Status']);
    }

    public function testSkipRemainingAndTheCancellationNotice(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-10', '2026-12-10');
        $seen = ['anchor_published' => 1];
        $a = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -7) + $seen);
        $b = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -1) + $seen + ['status' => 'ready']);
        $posted = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -14) + $seen + ['status' => 'posted']);

        // Unpublished after it was seen published reads as cancelled.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event SET status = 'draft' WHERE event_id = " . $event);
        $p = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y)['Panel'];
        $this->assertTrue($p['Cancelled']);
        $this->assertNull($p['Moved']);

        $this->deleteEvent($event);
        $r = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], 'a deleted event still opens through its linked items');
        $p = $r['Panel'];
        $this->assertTrue($p['Cancelled']);
        $this->assertNull($p['Event']);
        $this->assertSame('Linked event', $p['AnchorName']);
        $this->assertSame(2, $p['OpenCount']);
        $this->assertCount(3, $p['Items']);

        $this->assertSame(3, $this->anchorAs($this->outsider)->skipRemaining($detail, $this->K, $this->Y)['Status']);
        $r = $this->anchorAs($this->memberY)->skipRemaining($detail, $this->K, $this->Y);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(2, $r['Skipped']);
        foreach ([$a, $b] as $id) {
            $this->assertSame('skipped', $this->itemRow($id)['status']);
            $this->assertNotNull($this->itemRow($id)['closed_at']);
        }
        $this->assertSame('posted', $this->itemRow($posted)['status']);
        $this->assertSame(0, $this->anchorAs($this->memberY)->skipRemaining($detail, $this->K, $this->Y)['Skipped']);

        $before = $this->itemCount($this->K, $this->Y);
        $r = $this->anchorAs($this->memberY)->cancellationNotice($detail, $this->K, $this->Y, 'America/Chicago');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame($before + 1, $this->itemCount($this->K, $this->Y));
        $n = $this->itemRow($r['ItemId']);
        $this->assertSame('social', $n['type']);
        $this->assertSame('draft', $n['status']);
        $this->assertSame('Cancelled: Linked event', $n['title']);
        $this->assertSame('Linked event on Thursday, December 10 is cancelled. We\'re sorry for the change. Please pass it on to anyone who was planning to come.', $n['caption']);
        $this->assertSame(0, (int) $n['event_calendardetail_id'], 'linked to nothing');
        $this->assertSame(0, (int) $n['has_time']);
        $this->assertSame((new DateTimeImmutable('now', new DateTimeZone('America/Chicago')))->format('Y-m-d'), $n['plan_date']);

        $this->assertSame(3, $this->anchorAs($this->outsider)->cancellationNotice($detail, $this->K, $this->Y, 'UTC')['Status']);
        $this->assertSame(1, $this->anchorAs($this->memberY)->cancellationNotice(999999999, $this->K, $this->Y, 'UTC')['Status']);
    }

    // -----------------------------------------------------------------------
    // Reuse last time's plan (PL-S4)
    // -----------------------------------------------------------------------

    public function testSuggestFromPreviousCopiesLastOccurrencesPlanAsSuggestionsWithItsRetroNote(): void
    {
        [$ig] = $this->channelsY();
        $gone = $this->planChannel($this->K, $this->Y, 'x', 'Y X (archived)');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'imp_plan_channel SET active = 0 WHERE imp_plan_channel_id = ' . $gone);
        $start = $this->daysFromToday(60);
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Feast', $start . ' 10:00:00', $start . ' 18:00:00');
        $lastYear = $this->addDays($start, -364);
        $old = $this->occurrence($event, $this->Y, $lastYear);

        $teaser = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $old, $lastYear, -7) + [
            'title' => 'Last year\'s teaser', 'caption' => 'See you there', 'status' => 'posted',
            'has_time' => 1, 'plan_time' => '19:30:00', 'details' => '{"size":"ig_square"}',
        ]);
        $this->linkChannel($teaser, $ig);
        $this->linkChannel($teaser, $gone);
        $early = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $old, $lastYear, -70) + ['title' => 'Save the date', 'status' => 'posted']);
        $secret = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $old, $lastYear, -3) + ['title' => 'Surprise knighting', 'is_private' => 1]);
        $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $old, $lastYear, -2) + ['title' => 'Dropped', 'status' => 'skipped']);
        $this->planItem($this->K, $this->Z, $this->outsider, $this->link($event, $old, $lastYear, -5) + ['title' => 'Z item']);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_plan_campaign (kingdom_id, park_id, name, start_date, end_date, retro_note, created_by, created_at, updated_at)
             VALUES (?, ?, 'Feast push', ?, ?, 'Post the teaser earlier.', 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        )->execute([$this->K, $this->Y, $this->addDays($lastYear, -80), $lastYear]);
        $campaign = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'imp_plan_campaign_event (imp_plan_campaign_id, event_calendardetail_id, event_id) VALUES (?, ?, ?)')
            ->execute([$campaign, $old, $event]);

        $before = $this->itemCount($this->K, $this->Y);
        $r = $this->anchorAs($this->memberY)->suggestFromPrevious($detail, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame($before, $this->itemCount($this->K, $this->Y), 'nothing is created');
        $this->assertSame('Post the teaser earlier.', $r['RetroNote']);
        $this->assertSame($lastYear, $r['FromDate']);
        $this->assertSame(['prev.' . $early, 'prev.' . $teaser, 'prev.' . $secret], array_column($r['Rows'], 'Key'), 'skipped items and other scopes are left out');

        $row = $r['Rows'][1];
        $this->assertSame($teaser, $row['FromItemId']);
        $this->assertSame(-7, $row['OffsetDays']);
        $this->assertSame(-7, $row['Offset']);
        $this->assertSame(ImpPlanTemplate::offsetLabel(-7), $row['OffsetLabel']);
        $this->assertSame($this->addDays($start, -7), $row['Date'], 'the same offset from this year\'s start');
        $this->assertSame('19:30', $row['Time']);
        $this->assertSame('social', $row['Type']);
        $this->assertSame('Last year\'s teaser', $row['Title']);
        $this->assertSame('ig_square', $row['SizeKey']);
        $this->assertSame([$ig], $row['ChannelIds'], 'only channels still active');
        $this->assertFalse($row['TooLate']);
        $this->assertFalse($row['Exists']);
        $this->assertTrue($r['Rows'][0]['TooLate'], 'seventy days before an event sixty days out');
        $this->assertSame('', $r['Rows'][0]['Time']);

        // A kingdom officer reading Y by climbed authority never gets the private item.
        $officer = $this->anchorAs($this->kOfficer)->suggestFromPrevious($detail, $this->K, $this->Y);
        $this->assertSame(['prev.' . $early, 'prev.' . $teaser], array_column($officer['Rows'], 'Key'));

        // Ticking a row creates it through addSuggested; the next suggestion says it exists.
        $add = $this->anchorAs($this->memberY)->addSuggested($detail, $this->K, $this->Y, [
            ['Key' => $row['Key'], 'Date' => $row['Date'], 'Time' => $row['Time'], 'ChannelIds' => $row['ChannelIds']],
        ], 'UTC');
        $this->assertSame(0, $add['Status'], (string) ($add['Error'] ?? ''));
        $copy = $this->itemRow($add['ItemIds'][0]);
        $this->assertSame('See you there', $copy['caption']);
        $this->assertSame($detail, (int) $copy['event_calendardetail_id']);
        $again = $this->anchorAs($this->memberY)->suggestFromPrevious($detail, $this->K, $this->Y);
        $this->assertTrue($again['Rows'][1]['Exists']);

        // No previous occurrence with items: nothing to copy.
        [, $fresh] = $this->planEvent($this->K, $this->Y, 'New Feast', $start, $start);
        $none = $this->anchorAs($this->memberY)->suggestFromPrevious($fresh, $this->K, $this->Y);
        $this->assertSame(0, $none['Status']);
        $this->assertSame(['Rows' => [], 'RetroNote' => '', 'FromDate' => ''], array_intersect_key($none, array_flip(['Rows', 'RetroNote', 'FromDate'])));

        $this->assertSame(3, $this->anchorAs($this->outsider)->suggestFromPrevious($detail, $this->K, $this->Y)['Status']);
        $this->assertSame(1, $this->anchorAs($this->memberY)->suggestFromPrevious(999999999, $this->K, $this->Y)['Status']);
    }

    // -----------------------------------------------------------------------
    // Quiet groups (PL-S8)
    // -----------------------------------------------------------------------

    public function testQuietGroupsNamesChildrenWithNothingPosted(): void
    {
        $q = $this->park($this->K, 'ancQ');                          // never used the Planner
        $retired = $this->park($this->K, 'ancR');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "park SET active = 'Retired' WHERE park_id = " . $retired);

        // Y: used, nothing in the next 14 days (a skipped item doesn't count), next item in a month.
        $this->planChannel($this->K, $this->Y, 'instagram', 'Y Instagram');
        $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => $this->daysFromToday(5), 'status' => 'skipped']);
        $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => $this->daysFromToday(30)]);
        // Z: something in three days, and its event in five days has a plan.
        $this->planItem($this->K, $this->Z, $this->outsider, ['plan_date' => $this->daysFromToday(3)]);
        [$eZ, $dZ] = $this->planEvent($this->K, $this->Z, 'Z Day', $this->daysFromToday(5), $this->daysFromToday(5));
        $this->planItem($this->K, $this->Z, $this->outsider, $this->link($eZ, $dZ, $this->daysFromToday(5), -1));
        // P (a principality): a channel only.
        $this->planChannel($this->P, 0, 'discord', 'P Discord');
        // Events with no plan: X in ten days, Y in twenty; not X's draft, not Y's in forty, not K's own.
        [, $dX] = $this->planEvent($this->P, $this->X, 'X Demo', $this->daysFromToday(10), $this->daysFromToday(10));
        $this->planEvent($this->P, $this->X, 'X Draft', $this->daysFromToday(12), $this->daysFromToday(12), 'draft');
        [, $dY] = $this->planEvent($this->K, $this->Y, 'Y Feast', $this->daysFromToday(20), $this->daysFromToday(20));
        $this->planEvent($this->K, $this->Y, 'Y Later', $this->daysFromToday(40), $this->daysFromToday(40));
        [, $dK] = $this->planEvent($this->K, 0, 'K Crown', $this->daysFromToday(8), $this->daysFromToday(8));

        $r = $this->anchorAs($this->memberK)->quietGroups($this->K, 0);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $quiet = array_column($r['Quiet'], null, 'Token');
        $this->assertEqualsCanonicalizing(['p' . $this->Y, 'k' . $this->P], array_keys($quiet));
        $this->assertSame($this->daysFromToday(30), $quiet['p' . $this->Y]['LastItemDate']);
        $this->assertSame('', $quiet['k' . $this->P]['LastItemDate']);
        $this->assertStringContainsString('ancY', $quiet['p' . $this->Y]['Name']);

        $this->assertSame(['p' . $this->X, 'p' . $this->Y], array_column($r['EventNoPlan'], 'Token'), 'soonest first');
        $this->assertSame([$dX, $dY], array_column($r['EventNoPlan'], 'DetailId'));
        $this->assertSame('X Demo', $r['EventNoPlan'][0]['EventName']);
        $this->assertStringContainsString('ancX', $r['EventNoPlan'][0]['Name']);
        $this->assertSame(2, $r['NotUsing'], 'X and Q; a retired park is not a child');

        // Parks have no children; outsiders are refused.
        $park = $this->anchorAs($this->memberY)->quietGroups($this->K, $this->Y);
        $this->assertSame(0, $park['Status']);
        $this->assertSame([[], [], 0], [$park['Quiet'], $park['EventNoPlan'], $park['NotUsing']]);
        $this->assertSame(3, $this->anchorAs($this->outsider)->quietGroups($this->K, 0)['Status']);

        // Amtgard: the kingdoms and principalities where IMP is on.
        $this->enableAmtgard();
        $a = $this->anchorAs($this->admin)->quietGroups(0, 0);
        $this->assertSame(0, $a['Status'], (string) ($a['Error'] ?? ''));
        $tokens = array_column($a['Quiet'], 'Token');
        $this->assertContains('k' . $this->P, $tokens);
        $this->assertNotContains('k' . $this->K, $tokens, 'K has never used the Planner at kingdom level');
        $this->assertNotContains('p' . $this->Y, $tokens, 'parks are not Amtgard\'s children');
        $this->assertContains($dK, array_column($a['EventNoPlan'], 'DetailId'));
        $this->assertGreaterThanOrEqual(1, $a['NotUsing']);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** Y's channels: Instagram, a Facebook group and Discord. @return array{0:int, 1:int, 2:int} */
    private function channelsY(): array
    {
        return [
            $this->planChannel($this->K, $this->Y, 'instagram', 'Y Instagram'),
            $this->planChannel($this->K, $this->Y, 'facebook_group', 'Y Group'),
            $this->planChannel($this->K, $this->Y, 'discord', 'Y Discord'),
        ];
    }

    private function linkChannel(int $itemId, int $channelId): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state) VALUES (?, ?, '', 'pending')"
        )->execute([$itemId, $channelId]);
    }

    private function itemCount(int $k, int $p): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_item WHERE kingdom_id = ? AND park_id = ?');
        $st->execute([$k, $p]);
        return (int) $st->fetchColumn();
    }

    /** @return list<int> */
    private function channelIdsOf(int $itemId): array
    {
        return array_map('intval', $this->pdo->query(
            'SELECT imp_plan_channel_id FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_item_id = ' . $itemId . ' ORDER BY imp_plan_channel_id'
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    private function daysFromToday(int $days): string
    {
        return gmdate('Y-m-d', strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC') + $days * 86400);
    }

    /** Today + $days as a date in $tz (where a call that takes a tz measures today). */
    private function localDaysFromToday(string $tz, int $days): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($tz)))->modify(($days < 0 ? '' : '+') . $days . ' days')->format('Y-m-d');
    }

    /** Another occurrence of $eventId at $date (10:00 to 18:00); → its detail id. Removed with the event in tearDown. */
    private function occurrence(int $eventId, int $p, string $date): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "event_calendardetail
             (event_id, at_park_id, current, price, event_start, event_end, description, url, url_name, address,
              province, postal_code, city, country, map_url, map_url_name, google_geocode, location, latitude, longitude, event_type)
             VALUES (?, ?, 0, 0, ?, ?, '', '', '', '', '', '', '', '', '', '', '', '', 0, 0, NULL)"
        )->execute([$eventId, $p, $date . ' 10:00:00', $date . ' 18:00:00']);
        return (int) $this->pdo->lastInsertId();
    }

    private function addDays(string $date, int $days): string
    {
        return gmdate('Y-m-d', strtotime($date . ' 00:00:00 UTC') + $days * 86400);
    }

    private function anchorAs(int $uid): ImpPlanAnchor
    {
        $a = new ImpPlanAnchor();
        $a->setActor($uid);
        return $a;
    }

    private function enableAmtgard(): void
    {
        if ($this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0')->fetchColumn() == 0) {
            $this->impEnable(0);
            $this->amtgardEnabledHere = true;
        }
    }

    /** Item columns linking to an occurrence whose start date is $anchorDate. */
    private function link(int $eventId, int $detailId, string $anchorDate, int $offset): array
    {
        return [
            'event_id' => $eventId,
            'event_calendardetail_id' => $detailId,
            'anchor_date' => $anchorDate,
            'anchor_offset_days' => $offset,
            'anchor_name' => 'Linked event',
            'plan_date' => date('Y-m-d', strtotime($anchorDate . ' ' . $offset . ' days')),
        ];
    }

    private function moveEvent(int $detailId, string $date): void
    {
        $this->pdo->prepare(
            'UPDATE ' . DB_PREFIX . 'event_calendardetail SET event_start = ?, event_end = ? WHERE event_calendardetail_id = ?'
        )->execute([$date . ' 10:00:00', $date . ' 18:00:00', $detailId]);
    }

    private function deleteEvent(int $eventId): void
    {
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . $eventId);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . $eventId);
    }

    private function detailOf(int $eventId): int
    {
        return (int) $this->pdo->query(
            'SELECT event_calendardetail_id FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . $eventId
        )->fetchColumn();
    }

    private function itemRow(int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ?');
        $st->execute([$itemId]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }

    /** drift() cut to its three core keys, in order. */
    private function driftCore(int $itemId): array
    {
        $d = $this->anchorAs($this->memberY)->drift($this->itemRow($itemId));
        return ['Moved' => $d['Moved'], 'Days' => $d['Days'], 'Cancelled' => $d['Cancelled']];
    }

    /** @return list<int> */
    private function eventIds(array $r): array
    {
        return array_map('intval', array_column($r['Events'], 'EventId'));
    }

    private function byEvent(array $r, int $eventId): array
    {
        foreach ($r['Events'] as $e) {
            if ((int) $e['EventId'] === $eventId) {
                return $e;
            }
        }
        $this->fail('event ' . $eventId . ' is not an anchor');
    }
}
