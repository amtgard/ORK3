<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner anchors (ImpPlanAnchor, planner-design §5.6 read cases,
 * spec PL-M4 / PL-M5): ORK events and park days on the calendar, and the
 * drift a linked item sees when its event moves or is cancelled.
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
        $this->member($this->K, 0, $this->memberK);
        $this->memberY = $this->player('ancYMem', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->memberY);
        $this->memberX = $this->player('ancXMem', $this->X, $this->P);
        $this->member($this->P, $this->X, $this->memberX);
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
    // Helpers
    // -----------------------------------------------------------------------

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

    private function member(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$k, $p, $uid]);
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
