<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A draft event's date is not shown to an actor who can't see the draft
 * (ImpPlanAnchor context / drift): when visibleEvent() is null and the event
 * is still there as a draft, NewDate is not read for that actor, the panel
 * shows no Moved, drift() shows no New date, and shift() refuses — unless the
 * actor manages the event's own scope.
 *
 * Org tree: kingdom K (IMP on) with park Y. A K officer, a Y officer and a
 * member at Y.
 */
final class ImpPlanAnchorDraftTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $kOfficer = 0;
    private int $yOfficer = 0;
    private int $memberY = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('ancdK');
        $this->Y = $this->park($this->K, 'ancdY');
        $this->impEnable($this->K);
        $this->kOfficer = $this->player('ancdKOff', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K);
        $this->yOfficer = $this->player('ancdYOff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberY = $this->player('ancdYMem', $this->Y, $this->K);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$this->K, $this->Y, $this->memberY]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    public function testAMovedDraftIsHiddenFromAMemberAndCannotBeShiftedByThem(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Draft', '2026-12-10', '2026-12-10', 'draft');
        $item = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -7));
        $this->moveEvent($detail, '2026-12-17');

        // The member can't see the draft: the panel opens through the linked item, without the new date.
        $this->assertNull($this->anchorAs($this->memberY)->visibleEvent($detail, $this->K, $this->Y));
        $r = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y, '2026-12-01 12:00:00');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertNull($r['Panel']['Event']);
        $this->assertNull($r['Panel']['Moved']);
        $this->assertSame(0, $r['Panel']['ShiftDays']);
        $this->assertSame(0, $r['Panel']['ShiftCount']);
        $this->assertFalse($r['Panel']['Cancelled'], 'a never-published draft is not cancelled');
        $this->assertStringNotContainsString('2026-12-17', json_encode($r['Panel']));

        // drift() (ImpPlanItem::get's Event.Moved) shows no new date either.
        $d = $this->anchorAs($this->memberY)->drift($this->itemRow($item));
        $this->assertEquals(['Moved' => false, 'Days' => 0, 'Cancelled' => false, 'Old' => '2026-12-10', 'New' => ''], $d);

        // shift() refuses and moves nothing.
        $s = $this->anchorAs($this->memberY)->shift($detail, $this->K, $this->Y);
        $this->assertSame(1, $s['Status']);
        $this->assertSame("This event isn't published yet, so its items can't be shifted.", $s['Error']);
        $this->assertSame('2026-12-03', $this->itemRow($item)['plan_date']);
        $this->assertSame('2026-12-10', $this->itemRow($item)['anchor_date']);
    }

    public function testAManagerOfTheEventsScopeSeesTheMoveAndShifts(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Draft', '2026-12-10', '2026-12-10', 'draft');
        $item = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -7));
        $this->moveEvent($detail, '2026-12-17');

        $p = $this->anchorAs($this->yOfficer)->panel($detail, $this->K, $this->Y, '2026-12-01 12:00:00')['Panel'];
        $this->assertNotNull($p['Event']);
        $this->assertTrue($p['Event']['Draft']);
        $this->assertSame(['Old' => '2026-12-10', 'New' => '2026-12-17', 'Days' => 7, 'Count' => 1], $p['Moved']);
        $d = $this->anchorAs($this->yOfficer)->drift($this->itemRow($item));
        $this->assertSame([true, 7, '2026-12-17'], [$d['Moved'], $d['Days'], $d['New']]);

        $r = $this->anchorAs($this->yOfficer)->shift($detail, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame([1, 7], [$r['Shifted'], $r['Days']]);
        $this->assertSame('2026-12-10', $this->itemRow($item)['plan_date']);
        $this->assertSame('2026-12-17', $this->itemRow($item)['anchor_date']);
    }

    public function testAKingdomDraftLinkedFromAParkFollowsTheEventsOwnScope(): void
    {
        // K's draft, linked from Y: the Y officer does not manage K, the K officer does.
        [$event, $detail] = $this->planEvent($this->K, 0, 'K Draft', '2026-12-12', '2026-12-12', 'draft');
        $item = $this->planItem($this->K, $this->Y, $this->yOfficer, $this->link($event, $detail, '2026-12-12', -2));
        $this->moveEvent($detail, '2026-12-19');

        $p = $this->anchorAs($this->yOfficer)->panel($detail, $this->K, $this->Y)['Panel'];
        $this->assertNull($p['Event']);
        $this->assertNull($p['Moved']);
        $this->assertSame('', $this->anchorAs($this->yOfficer)->drift($this->itemRow($item))['New']);
        $this->assertSame(1, $this->anchorAs($this->yOfficer)->shift($detail, $this->K, $this->Y)['Status']);
        $this->assertSame('2026-12-10', $this->itemRow($item)['plan_date']);

        $r = $this->anchorAs($this->kOfficer)->shift($detail, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('2026-12-17', $this->itemRow($item)['plan_date']);
    }

    public function testOncePublishedTheMoveShowsToEveryone(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Draft', '2026-12-10', '2026-12-10', 'draft');
        $item = $this->planItem($this->K, $this->Y, $this->memberY, $this->link($event, $detail, '2026-12-10', -7));
        $this->moveEvent($detail, '2026-12-17');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event SET status = 'published' WHERE event_id = " . $event);

        $p = $this->anchorAs($this->memberY)->panel($detail, $this->K, $this->Y)['Panel'];
        $this->assertSame(['Old' => '2026-12-10', 'New' => '2026-12-17', 'Days' => 7, 'Count' => 1], $p['Moved']);
        $this->assertSame('2026-12-17', $this->anchorAs($this->memberY)->drift($this->itemRow($item))['New']);
        $r = $this->anchorAs($this->memberY)->shift($detail, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('2026-12-10', $this->itemRow($item)['plan_date']);
    }

    // -----------------------------------------------------------------------

    private function anchorAs(int $uid): ImpPlanAnchor
    {
        $a = new ImpPlanAnchor();
        $a->setActor($uid);
        return $a;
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
            'plan_date' => gmdate('Y-m-d', strtotime($anchorDate . ' 00:00:00 UTC') + $offset * 86400),
        ];
    }

    private function moveEvent(int $detailId, string $date): void
    {
        $this->pdo->prepare(
            'UPDATE ' . DB_PREFIX . 'event_calendardetail SET event_start = ?, event_end = ? WHERE event_calendardetail_id = ?'
        )->execute([$date . ' 10:00:00', $date . ' 18:00:00', $detailId]);
    }

    private function itemRow(int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ?');
        $st->execute([$itemId]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }
}
