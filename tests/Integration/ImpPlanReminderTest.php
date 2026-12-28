<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner reminder ledger (ImpPlanReminder, first pass): every
 * notice is claimed in ork_imp_plan_notice before it is sent, so it is sent
 * once; an assignee is never told about their own assignment; clearDue lets
 * a due notice go out again after a move; stored bell links are absolute and
 * built from ImpSuite::publicBase(), never from the request's Host header.
 */
final class ImpPlanReminderTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $yOfficer = 0;
    private int $memberY = 0;
    private int $item = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('PLREM K');
        $this->Y = $this->park($this->K, 'PLREM Y');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('plremoff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberY = $this->player('plremmem', $this->Y, $this->K);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                              VALUES (?, ?, ?, 'member', 0, NOW())")->execute([$this->K, $this->Y, $this->memberY]);
        $this->item = $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Spring War',
            'plan_date' => '2026-12-10',
            'assignee_id' => $this->memberY,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    public function testNotifyOnceSendsOnceAcrossTwoCalls(): void
    {
        $r = $this->reminderAs($this->yOfficer);
        $this->assertTrue($r->notifyOnce($this->item, 'due_today', 0, $this->memberY, 'Post "Spring War" today.', 'ImpPlan/item/p' . $this->Y . '&id=' . $this->item));
        $this->assertFalse($r->notifyOnce($this->item, 'due_today', 0, $this->memberY, 'Post "Spring War" today.', 'x'));
        $this->assertSame(1, $this->notificationCount($this->memberY, 'imp_plan'));
        $this->assertSame(1, $this->noticeCount($this->item, $this->memberY));
        // A second reminder object (another page load) is refused too.
        $this->assertFalse($this->reminderAs($this->memberY)->notifyOnce($this->item, 'due_today', 0, $this->memberY, 'again', 'x'));
        $this->assertSame(1, $this->notificationCount($this->memberY, 'imp_plan'));
    }

    public function testNotifyOnceKeysOnKindRefAndPerson(): void
    {
        $r = $this->reminderAs($this->yOfficer);
        $this->assertTrue($r->notifyOnce($this->item, 'due_soon', 0, $this->memberY, 'a', 'x'));
        $this->assertTrue($r->notifyOnce($this->item, 'due_now', 0, $this->memberY, 'b', 'x'));
        $this->assertTrue($r->notifyOnce($this->item, 'takedown', 7, $this->memberY, 'c', 'x'));
        $this->assertTrue($r->notifyOnce($this->item, 'takedown', 8, $this->memberY, 'd', 'x'));
        $this->assertTrue($r->notifyOnce($this->item, 'due_soon', 0, $this->yOfficer, 'e', 'x'));
        $this->assertSame(4, $this->notificationCount($this->memberY, 'imp_plan'));
        $this->assertSame(1, $this->notificationCount($this->yOfficer, 'imp_plan'));
    }

    public function testNotifyOnceRefusesBadInput(): void
    {
        $r = $this->reminderAs($this->yOfficer);
        $this->assertFalse($r->notifyOnce($this->item, 'due_soon', 0, 0, 'a', 'x'));
        $this->assertFalse($r->notifyOnce($this->item, '', 0, $this->memberY, 'a', 'x'));
        $this->assertFalse($r->notifyOnce($this->item, str_repeat('k', 33), 0, $this->memberY, 'a', 'x'));
        $this->assertFalse($r->notifyOnce(-1, 'due_soon', 0, $this->memberY, 'a', 'x'));
        $this->assertSame(0, $this->notificationCount($this->memberY, 'imp_plan'));
    }

    public function testAssignedIsNotSentToYourself(): void
    {
        $this->assertFalse($this->reminderAs($this->memberY)->notifyAssigned($this->item, $this->memberY));
        $this->assertSame(0, $this->notificationCount($this->memberY, 'imp_plan'));
        $this->assertSame(0, $this->noticeCount($this->item, $this->memberY));
    }

    public function testAssignedSendsTheBellCopyOnce(): void
    {
        $r = $this->reminderAs($this->yOfficer);
        $this->assertTrue($r->notifyAssigned($this->item, $this->memberY));
        $this->assertFalse($r->notifyAssigned($this->item, $this->memberY));
        $rows = $this->notifications($this->memberY);
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith("You're down for: Spring War · Thu 10 Dec (", $rows[0]['message']);
        $this->assertStringEndsWith(')', $rows[0]['message']);
        $this->assertStringContainsString('PLREM Y', $rows[0]['message']);
        $this->assertSame(ImpSuite::publicUrl('ImpPlan/item/p' . $this->Y . '&id=' . $this->item), $rows[0]['link']);
        $this->assertFalse($r->notifyAssigned($this->item + 1000000, $this->memberY), 'Unknown item sends nothing.');
        $this->assertFalse($r->notifyAssigned($this->item, 0), 'Nobody assigned sends nothing.');
    }

    public function testClearDueLetsADueNoticeBeSentAgainAfterAMove(): void
    {
        $r = $this->reminderAs($this->yOfficer);
        $this->assertTrue($r->notifyAssigned($this->item, $this->memberY));
        foreach (['due_soon', 'due_now', 'overdue', 'overdue_creator', 'followup_soon', 'followup_overdue'] as $kind) {
            $this->assertTrue($r->notifyOnce($this->item, $kind, 0, $this->memberY, $kind, 'x'));
        }
        $this->assertTrue($r->notifyOnce($this->item, 'takedown', 9, $this->memberY, 'td', 'x'));
        $this->assertTrue($r->notifyOnce($this->item, 'sent_back', 2, $this->memberY, 'sb', 'x'));
        $this->assertFalse($r->notifyOnce($this->item, 'due_soon', 0, $this->memberY, 'due_soon', 'x'));

        $r->clearDue($this->item);

        foreach (['due_soon', 'due_now', 'overdue', 'overdue_creator', 'followup_soon', 'followup_overdue'] as $kind) {
            $this->assertTrue($r->notifyOnce($this->item, $kind, 0, $this->memberY, $kind, 'x'), $kind . ' can go again');
        }
        // 'assigned', 'takedown' and 'sent_back' rows are kept.
        $this->assertFalse($r->notifyAssigned($this->item, $this->memberY));
        $this->assertFalse($r->notifyOnce($this->item, 'takedown', 9, $this->memberY, 'td', 'x'));
        $this->assertFalse($r->notifyOnce($this->item, 'sent_back', 2, $this->memberY, 'sb', 'x'));
    }

    public function testClearDueTouchesOnlyThatItem(): void
    {
        $other = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Other']);
        $r = $this->reminderAs($this->yOfficer);
        $this->assertTrue($r->notifyOnce($this->item, 'due_soon', 0, $this->memberY, 'a', 'x'));
        $this->assertTrue($r->notifyOnce($other, 'due_soon', 0, $this->memberY, 'b', 'x'));
        $r->clearDue($this->item);
        $this->assertFalse($r->notifyOnce($other, 'due_soon', 0, $this->memberY, 'b', 'x'));
        $r->clearDue(0); // a bundle's item id: nothing is cleared, nothing breaks
        $this->assertFalse($r->notifyOnce($other, 'due_soon', 0, $this->memberY, 'b', 'x'));
    }

    public function testNoticeLinkIsAbsolute(): void
    {
        $saved = $_SERVER['HTTP_HOST'] ?? null;
        $_SERVER['HTTP_HOST'] = 'attacker.invalid';
        try {
            $this->assertTrue($this->reminderAs($this->yOfficer)->notifyAssigned($this->item, $this->memberY));
        } finally {
            if ($saved === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $saved;
            }
        }
        $link = (string) $this->notifications($this->memberY)[0]['link'];
        $this->assertStringStartsWith(ImpSuite::publicBase(), $link);
        $this->assertMatchesRegularExpression('#^https?://[^/]+/#', $link);
        $this->assertStringNotContainsString('attacker.invalid', $link);
        if (defined('IMP_PUBLIC_URL') && trim((string) IMP_PUBLIC_URL) !== '') {
            $this->assertStringStartsWith(rtrim((string) IMP_PUBLIC_URL, '/') . '/', $link);
        }
    }

    // -----------------------------------------------------------------------
    // plan(): the pure decision (windows, recipients, caps, bundling)
    // -----------------------------------------------------------------------

    public function testPlanWindowsAndCaps(): void
    {
        $out = ImpPlanReminder::plan($this->itemsDue(['2026-12-07 19:00:00', '2026-12-07 20:00:00', '2026-12-07 21:00:00']), $this->memberY, '2026-12-07 12:00:00');
        $this->assertCount(3, $out);                                                           // exactly 3 does not bundle
        $this->assertSame(['due_soon', 'due_soon', 'due_soon'], array_column($out, 'Kind'));
        $out = ImpPlanReminder::plan($this->itemsDue(array_fill(0, 4, '2026-12-07 19:00:00')), $this->memberY, '2026-12-07 12:00:00');
        $this->assertCount(1, $out);
        $this->assertSame('bundle', $out[0]['Kind']);
        $this->assertSame(0, $out[0]['ItemId']);
        $this->assertSame(20261207, $out[0]['Ref']);
        $this->assertSame('You have 4 items due today in PLREM Y', $out[0]['Message']);        // due the same day
        $eve = ImpPlanReminder::plan($this->itemsDue(array_fill(0, 4, '2026-12-07 19:00:00')), $this->memberY, '2026-12-06 20:00:00');
        $this->assertSame('You have 4 items due tomorrow in PLREM Y', $eve[0]['Message']);
        $this->assertSame(ImpSuite::publicUrl('ImpPlan/index/p' . $this->Y . '&view=list&mine=1'), $out[0]['Link']);
        $this->assertCount(4, $out[0]['Covers']);
        $this->assertSame([], ImpPlanReminder::plan($this->itemsDue(['2026-11-20 19:00:00']), $this->memberY, '2026-12-07 12:00:00'));   // past the 14-day cap
        $this->assertSame([], ImpPlanReminder::plan($this->scheduledItemsDue(['2026-12-07 19:00:00']), $this->memberY, '2026-12-07 12:00:00'));   // scheduled gets no due_now
    }

    public function testPlanKindsRecipientsAndLinks(): void
    {
        $now = '2026-12-07 12:00:00';
        $kinds = fn (array $over, int $uid): array => array_column(ImpPlanReminder::plan([$this->rowDue('2026-12-07 10:00:00', $over)], $uid, $now), 'Kind');
        // due_now: a Ready item in its first 24 hours, to the assignee, with the kit link.
        $out = ImpPlanReminder::plan([$this->rowDue('2026-12-07 10:00:00', ['Status' => 'ready'])], $this->memberY, $now);
        $this->assertSame('due_now', $out[0]['Kind']);
        $this->assertSame('Time to post: Item 1', $out[0]['Message']);
        $this->assertStringEndsWith('&kit=1', $out[0]['Link']);
        $this->assertSame(ImpSuite::publicUrl('ImpPlan/item/p' . $this->Y . '&id=1&kit=1'), $out[0]['Link']);
        // A draft at its due time says it is not ready, and opens the item; due_soon is never sent late.
        $out = ImpPlanReminder::plan([$this->rowDue('2026-12-07 10:00:00', ['Status' => 'draft'])], $this->memberY, $now);
        $this->assertSame(['due_now'], array_column($out, 'Kind'));
        $this->assertSame('Due now: Item 1 — not ready yet', $out[0]['Message']);
        $this->assertStringNotContainsString('kit=1', $out[0]['Link']);
        // Added after its time had passed: whoever is adding it already knows.
        $this->assertSame([], $kinds(['Status' => 'draft', 'CreatedUtc' => '2026-12-07 11:00:00'], $this->memberY));
        // Nobody on it: its creator hears instead.
        $this->assertSame(['due_now'], $kinds(['Status' => 'ready', 'AssigneeId' => 0, 'CreatedBy' => $this->yOfficer], $this->yOfficer));
        // Not mine: nothing.
        $this->assertSame([], $kinds(['Status' => 'ready'], $this->yOfficer));
        // overdue at +24h to the assignee; overdue_creator at +48h to a different creator.
        $old = ['Status' => 'draft', 'CreatedBy' => $this->yOfficer];
        $this->assertSame(['overdue'], array_column(ImpPlanReminder::plan([$this->rowDue('2026-12-06 11:00:00', $old)], $this->memberY, $now), 'Kind'));
        $this->assertSame([], array_column(ImpPlanReminder::plan([$this->rowDue('2026-12-06 11:00:00', $old)], $this->yOfficer, $now), 'Kind'));
        $this->assertSame(['overdue_creator'], array_column(ImpPlanReminder::plan([$this->rowDue('2026-12-05 11:00:00', $old)], $this->yOfficer, $now), 'Kind'));
        $out = ImpPlanReminder::plan([$this->rowDue('2026-12-05 11:00:00', $old)], $this->memberY, $now);
        $this->assertSame('Did this go out? Item 1', $out[0]['Message']);
        $this->assertStringEndsWith('&kit=1', $out[0]['Link']);
        // Creator who is also the assignee gets no second (creator) notice.
        $this->assertSame(['overdue'], array_column(ImpPlanReminder::plan([$this->rowDue('2026-12-05 11:00:00', ['Status' => 'draft'])], $this->memberY, $now), 'Kind'));
        // Closed items get nothing.
        $this->assertSame([], array_column(ImpPlanReminder::plan([$this->rowDue('2026-12-05 11:00:00', ['Status' => 'posted'])], $this->memberY, $now), 'Kind'));
        // Press follow-ups.
        $press = ['Type' => 'press', 'Status' => 'todo', 'DueUtc' => '2026-12-20 00:00:00', 'OverdueUtc' => '2026-12-20 00:00:00'];
        $out = ImpPlanReminder::plan([$this->rowDue('2026-12-20 00:00:00', $press + ['FollowupUtc' => '2026-12-08 09:00:00'])], $this->memberY, $now);
        $this->assertSame(['followup_soon'], array_column($out, 'Kind'));
        $this->assertSame('Follow up tomorrow: Item 1', $out[0]['Message']);
        $out = ImpPlanReminder::plan([$this->rowDue('2026-12-20 00:00:00', $press + ['FollowupUtc' => '2026-12-06 09:00:00'])], $this->memberY, $now);
        $this->assertSame(['followup_overdue'], array_column($out, 'Kind'));
        $this->assertSame('Did you follow up? Item 1', $out[0]['Message']);
        $this->assertSame([], ImpPlanReminder::plan([$this->rowDue('2026-12-20 00:00:00', $press + ['FollowupUtc' => '2026-12-06 09:00:00', 'FollowupDone' => 1])], $this->memberY, $now));
    }

    // -----------------------------------------------------------------------
    // sweepFor(): computed on read, sent once
    // -----------------------------------------------------------------------

    public function testSweepWritesBellRowsOnceWithAbsoluteLinks(): void
    {
        $ready = $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Feast night', 'status' => 'ready', 'plan_date' => '2026-12-07', 'has_time' => 1, 'plan_time' => '19:00:00',
            'due_utc' => '2026-12-07 19:00:00', 'overdue_utc' => '2026-12-07 19:00:00', 'assignee_id' => $this->memberY,
        ]);
        $r = $this->reminderAs($this->memberY);
        $this->assertSame(1, $r->sweepFor($this->memberY, '2026-12-07 19:30:00')['Sent']);
        $this->assertSame(0, $r->sweepFor($this->memberY, '2026-12-07 19:30:00')['Sent']);
        $this->assertSame(0, $this->reminderAs($this->memberY)->sweepFor($this->memberY, '2026-12-07 19:45:00')['Sent']);
        $rows = $this->notifications($this->memberY);
        $this->assertCount(1, $rows);
        $this->assertSame('Time to post: Feast night', $rows[0]['message']);
        $this->assertSame(ImpSuite::publicUrl('ImpPlan/item/p' . $this->Y . '&id=' . $ready . '&kit=1'), $rows[0]['link']);
        $this->assertStringStartsWith(ImpSuite::publicBase(), (string) $rows[0]['link']);
    }

    public function testSweepBundlesMoreThanThreeOnADateAndClaimsTheCoveredItems(): void
    {
        $ids = [];
        for ($i = 1; $i <= 4; $i++) {
            $ids[] = $this->planItem($this->K, $this->Y, $this->yOfficer, [
                'title' => 'Bundle ' . $i, 'plan_date' => '2026-12-08', 'has_time' => 1, 'plan_time' => '10:00:00',
                'due_utc' => '2026-12-08 10:00:00', 'overdue_utc' => '2026-12-08 10:00:00', 'assignee_id' => $this->memberY,
            ]);
        }
        $r = $this->reminderAs($this->memberY);
        $this->assertSame(1, $r->sweepFor($this->memberY, '2026-12-07 12:00:00')['Sent']);
        $this->assertSame(0, $r->sweepFor($this->memberY, '2026-12-07 12:00:00')['Sent']);
        $rows = $this->notifications($this->memberY);
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith('You have 4 items due tomorrow in ', $rows[0]['message']);
        $this->assertStringContainsString('PLREM Y', $rows[0]['message']);
        $this->assertSame(ImpSuite::publicUrl('ImpPlan/index/p' . $this->Y . '&view=list&mine=1'), $rows[0]['link']);
        foreach ($ids as $id) {
            $this->assertSame(1, $this->noticeCount($id, $this->memberY), 'covered item is claimed');
        }
    }

    public function testNothingForSomeoneWhoLostAccessADisabledScopeOrALegend(): void
    {
        $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Soon', 'plan_date' => '2026-12-08', 'has_time' => 1, 'plan_time' => '10:00:00',
            'due_utc' => '2026-12-08 10:00:00', 'overdue_utc' => '2026-12-08 10:00:00', 'assignee_id' => $this->memberY,
        ]);
        $now = '2026-12-07 12:00:00';
        // Lost access: the member row is gone.
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_member WHERE mundane_id = ?')->execute([$this->memberY]);
        $this->assertSame(0, $this->reminderAs($this->memberY)->sweepFor($this->memberY, $now)['Sent']);
        // Disabled scope.
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                              VALUES (?, ?, ?, 'member', 0, NOW())")->execute([$this->K, $this->Y, $this->memberY]);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ?')->execute([$this->K]);
        $this->assertSame(0, $this->reminderAs($this->memberY)->sweepFor($this->memberY, $now)['Sent']);
        $this->assertSame(0, $this->notificationCount($this->memberY, 'imp_plan'));
        $this->assertSame(0, $this->noticeCount(0, $this->memberY));
        // Turned back on, the same person is reminded.
        $this->impEnable($this->K);
        $this->assertSame(1, $this->reminderAs($this->memberY)->sweepFor($this->memberY, $now)['Sent']);
        // A Legend gets nothing, and nothing is claimed for them.
        $legend = $this->player('plremleg', $this->Y, $this->K);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                              VALUES (?, ?, ?, 'member', 0, NOW())")->execute([$this->K, $this->Y, $legend]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1 WHERE mundane_id = ?')->execute([$legend]);
        $legendItem = $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Legend item', 'plan_date' => '2026-12-08', 'has_time' => 1, 'plan_time' => '10:00:00',
            'due_utc' => '2026-12-08 10:00:00', 'overdue_utc' => '2026-12-08 10:00:00', 'assignee_id' => $legend,
        ]);
        $this->assertSame(0, $this->reminderAs($legend)->sweepFor($legend, $now)['Sent']);
        $this->assertSame(0, $this->notificationCount($legend, 'imp_plan'));
        $this->assertSame(0, $this->noticeCount($legendItem, $legend));
    }

    // -----------------------------------------------------------------------
    // week(): the hub's list, one next action per row
    // -----------------------------------------------------------------------

    public function testWeekRowsAndTheirNextAction(): void
    {
        $ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Y Instagram');
        $noImage = $this->item('No image', '2026-12-08', 'draft', ['assignee_id' => $this->memberY], [$ig]);
        $print = $this->item('Flyers', '2026-12-09', 'todo', ['type' => 'print']);
        $press = $this->item('Press letter', '2026-12-09', 'todo', ['type' => 'press']);
        $pressKit = $this->item('Press with kit', '2026-12-09', 'todo', ['type' => 'press']);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'imp_plan_item_kit (imp_plan_item_id, kit_item_id, label, added_by, added_at)
                              VALUES (?, 77, ?, ?, UTC_TIMESTAMP())')->execute([$pressKit, 'Letter', $this->yOfficer]);
        $readyToday = $this->item('Ready today', '2026-12-07', 'ready', ['image_elsewhere' => 1], [$ig]);
        $readyLater = $this->item('Ready later', '2026-12-10', 'ready', ['image_elsewhere' => 1], [$ig]);
        $posted = $this->item('Posted', '2026-12-08', 'posted', [], [$ig]);
        $yesterday = $this->item('Yesterday', '2026-12-06', 'in_progress', ['type' => 'other']);
        $nextMonth = $this->item('Far', '2026-12-20', 'draft');

        $w = $this->reminderAs($this->memberY)->week($this->K, $this->Y, '2026-12-07 12:00:00', '2026-12-07');
        $this->assertSame(0, $w['Status']);
        $row = $this->rowIn($w['Week'], $noImage);
        foreach (['ItemId', 'Date', 'Time', 'Platform', 'ChannelLabel', 'Type', 'Title', 'OwnerPersona', 'Status', 'StatusLabel', 'Next', 'MarkPosted', 'EventId', 'PhotoId', 'SizeKey'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        $this->assertSame('make_image', $row['Next']);
        $this->assertSame('ig_portrait', $row['SizeKey']);
        $this->assertSame('instagram', $row['Platform']);
        $this->assertSame('Y Instagram', $row['ChannelLabel']);
        $this->assertSame('Draft', $row['StatusLabel']);
        $this->assertNotSame('', $row['OwnerPersona']);
        $this->assertFalse($row['MarkPosted']);
        $this->assertSame('make_flyer', $this->rowIn($w['Week'], $print)['Next']);
        $this->assertSame('add_press', $this->rowIn($w['Week'], $press)['Next']);
        $this->assertSame('open', $this->rowIn($w['Week'], $pressKit)['Next']);
        $this->assertSame('post_now', $this->rowIn($w['Week'], $readyToday)['Next']);
        $this->assertSame('open', $this->rowIn($w['Week'], $readyLater)['Next']);
        $ids = array_column($w['Week'], 'ItemId');
        $this->assertNotContains($posted, $ids);
        $this->assertNotContains($nextMonth, $ids);
        $this->assertNotContains($yesterday, $ids);
        $this->assertSame([$yesterday], array_column($w['Overdue'], 'ItemId'));
        $this->assertSame('open', $w['Overdue'][0]['Next']);
        $this->assertFalse($w['Overdue'][0]['MarkPosted']);
        // Week is in date order.
        $dates = array_column($w['Week'], 'Date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates);
    }

    public function testWeekOffersPostNowOnlyWhenDueAndMarkPostedOnlyWhenOverdue(): void
    {
        $ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Y Instagram');
        $today = $this->item('Due today', '2026-12-07', 'ready', ['image_elsewhere' => 1], [$ig]);
        $later = $this->item('In three days', '2026-12-10', 'ready', ['image_elsewhere' => 1], [$ig]);
        $late = $this->item('Two days late', '2026-12-05', 'scheduled', ['image_elsewhere' => 1], [$ig]);
        $draft = $this->item('Draft no image', '2026-12-08', 'draft', [], [$ig]);

        $w = $this->reminderAs($this->memberY)->week($this->K, $this->Y, '2026-12-07 12:00:00', '2026-12-07');
        $this->assertSame('post_now', $this->rowIn($w['Week'], $today)['Next']);
        $this->assertFalse($this->rowIn($w['Week'], $today)['MarkPosted']);
        $this->assertSame('open', $this->rowIn($w['Week'], $later)['Next']);
        $this->assertFalse($this->rowIn($w['Week'], $later)['MarkPosted']);
        $row = $this->rowIn($w['Overdue'], $late);
        $this->assertSame('post_now', $row['Next']);
        $this->assertTrue($row['MarkPosted']);
        $this->assertSame('make_image', $this->rowIn($w['Week'], $draft)['Next']);
    }

    public function testWeekUsesTheGivenLocalToday(): void
    {
        $id = $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Late night', 'plan_date' => '2026-12-07', 'has_time' => 1, 'plan_time' => '23:30:00',
            'tz' => 'America/Chicago', 'due_utc' => '2026-12-08 05:30:00', 'overdue_utc' => '2026-12-08 05:30:00',
        ]);
        $r = $this->reminderAs($this->memberY);
        $w = $r->week($this->K, $this->Y, '2026-12-08 05:30:00', '2026-12-07');
        $row = $this->rowIn($w['Week'], $id);
        $this->assertSame('2026-12-07', $row['Date']);
        $this->assertSame('23:30', $row['Time']);
        $this->assertNotContains($id, array_column($w['Overdue'], 'ItemId'));
        // Without a local today, the UTC date is used: the item is now yesterday's.
        $w = $r->week($this->K, $this->Y, '2026-12-08 05:30:00');
        $this->assertContains($id, array_column($w['Overdue'], 'ItemId'));
        $this->assertNotContains($id, array_column($w['Week'], 'ItemId'));
    }

    public function testWeekAndUpNextRefuseAnOutsider(): void
    {
        $outsider = $this->player('plremout', $this->Y, $this->K);
        $this->assertSame(3, $this->reminderAs($outsider)->week($this->K, $this->Y, '2026-12-07 12:00:00')['Status']);
        $this->assertSame(3, $this->reminderAs($outsider)->upNext($this->K, $this->Y, '2026-12-07 12:00:00')['Status']);
        $this->assertSame(0, $this->reminderAs($outsider)->badge($outsider, $this->K, $this->Y, '2026-12-07 12:00:00'));
    }

    // -----------------------------------------------------------------------
    // upNext() and badge()
    // -----------------------------------------------------------------------

    public function testBadgeCountsMineDueSoonPlusOverdue(): void
    {
        $now = '2026-12-07 12:00:00';
        $this->dueItem('Tomorrow', '2026-12-08 10:00:00', 'draft', $this->memberY);      // within 48h
        $this->dueItem('Past due', '2026-12-05 10:00:00', 'ready', $this->memberY);      // past due
        $this->dueItem('Next week', '2026-12-12 10:00:00', 'draft', $this->memberY);     // too far
        $this->dueItem('Done late', '2026-12-05 10:00:00', 'posted', $this->memberY);    // closed
        $this->dueItem('Not mine', '2026-12-08 10:00:00', 'draft', $this->yOfficer);     // someone else's
        // setUp's Spring War (2026-12-10 00:00) is 60 hours out: not counted.
        $this->assertSame(2, $this->reminderAs($this->memberY)->badge($this->memberY, $this->K, $this->Y, $now));
        $this->assertSame(1, $this->reminderAs($this->yOfficer)->badge($this->yOfficer, $this->K, $this->Y, $now));
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ?')->execute([$this->K]);
        $this->assertSame(0, $this->reminderAs($this->memberY)->badge($this->memberY, $this->K, $this->Y, $now));
    }

    public function testUpNextYoursNobodyAndAwaitingOk(): void
    {
        $now = '2026-12-07 12:00:00';
        $lost = $this->player('plremlost', $this->Y, $this->K);                           // no IMP role
        $mine = $this->dueItem('Mine', '2026-12-08 10:00:00', 'draft', $this->memberY);
        $unowned = $this->dueItem('Unowned', '2026-12-09 10:00:00', 'draft', 0);
        $orphan = $this->dueItem('Orphan', '2026-12-09 11:00:00', 'todo', $lost, 'other');
        $waiting = $this->dueItem('Waiting', '2026-12-11 10:00:00', 'awaiting_ok', $this->memberY);
        $far = $this->dueItem('Far unowned', '2026-12-30 10:00:00', 'draft', 0);

        $u = $this->reminderAs($this->memberY)->upNext($this->K, $this->Y, $now);
        $this->assertSame(0, $u['Status']);
        $yours = array_column($u['Yours'], 'ItemId');
        $this->assertSame($mine, $yours[0], 'soonest first');
        $this->assertContains($this->item, $yours);
        $this->assertContains($waiting, $yours);
        $this->assertSame([], $u['Nobody'], 'members do not see Nobody');
        $this->assertSame([], $u['AwaitingOk'], 'members do not see AwaitingOk');

        $o = $this->reminderAs($this->yOfficer)->upNext($this->K, $this->Y, $now);
        $nobody = array_column($o['Nobody'], 'ItemId');
        $this->assertContains($unowned, $nobody);
        $this->assertContains($orphan, $nobody);
        $this->assertNotContains($mine, $nobody);
        $this->assertNotContains($far, $nobody);
        $this->assertSame([$waiting], array_column($o['AwaitingOk'], 'ItemId'));
        $this->assertSame([], $o['Yours']);
    }

    // -----------------------------------------------------------------------
    // Second wave (Task 82): Needs you, asks in Up next, sign-off copy
    // -----------------------------------------------------------------------

    public function testNeedsYouListsItemsWaitingForAnOkToManagersOnly(): void
    {
        $waiting = $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Waiting post', 'status' => 'awaiting_ok', 'ok_requested_by' => $this->memberY,
            'updated_at' => '2026-12-05 09:30:00',
        ]);
        $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Just a draft']);
        $rows = $this->reminderAs($this->yOfficer)->needsYou($this->K, $this->Y);
        $this->assertCount(1, $rows);
        $this->assertSame(['Kind', 'ItemId', 'Title', 'WhoPersona', 'Since', 'Token'], array_keys($rows[0]));
        $this->assertSame(['plan_ok', $waiting, 'Waiting post'], [$rows[0]['Kind'], $rows[0]['ItemId'], $rows[0]['Title']]);
        $this->assertNotSame('', $rows[0]['WhoPersona']);
        $this->assertSame('2026-12-05 09:30:00', $rows[0]['Since']);
        $this->assertSame('p' . $this->Y, $rows[0]['Token']);
        $this->assertSame([], $this->reminderAs($this->memberY)->needsYou($this->K, $this->Y));
        $this->assertSame([], $this->reminderAs(0)->needsYou($this->K, $this->Y));
    }

    public function testUpNextCountsThisWeeksAsksFromAbove(): void
    {
        $now = '2026-12-07 12:00:00';
        $kOfficer = $this->player('plremkoff', $this->Y, $this->K);
        $this->officer($kOfficer, AUTH_KINGDOM, $this->K);
        $this->planItem($this->K, 0, $kOfficer, ['title' => 'Share soon', 'plan_date' => '2026-12-09', 'ask_share' => 1]);
        $this->planItem($this->K, 0, $kOfficer, ['title' => 'Share later', 'plan_date' => '2026-12-20', 'ask_share' => 1]);
        $u = $this->reminderAs($this->memberY)->upNext($this->K, $this->Y, $now);
        $this->assertSame(0, $u['Status']);
        $this->assertSame(1, $u['Asks']);
        $this->assertSame(0, $this->reminderAs($kOfficer)->upNext($this->K, 0, $now)['Asks']);
    }

    public function testPlanSaysWhenAnItemWaitsForAnOkOrWasSentBack(): void
    {
        $now = '2026-12-07 12:00:00';
        $out = ImpPlanReminder::plan([$this->rowDue('2026-12-08 10:00:00', ['Status' => 'awaiting_ok'])], $this->memberY, $now);
        $this->assertSame('due_soon', $out[0]['Kind']);
        $this->assertSame("Due tomorrow: Item 1 — waiting for an officer's OK", $out[0]['Message']);
        $out = ImpPlanReminder::plan([$this->rowDue('2026-12-08 10:00:00', ['SendbackNote' => 'Fix the date'])], $this->memberY, $now);
        $this->assertSame('Due tomorrow: Item 1 — sent back: Fix the date', $out[0]['Message']);
        $out = ImpPlanReminder::plan([$this->rowDue('2026-12-08 10:00:00')], $this->memberY, $now);
        $this->assertSame('Due tomorrow: Item 1 — not ready yet', $out[0]['Message']);

        // The sweep reads the note from the item.
        $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => 'Sent back post', 'status' => 'draft', 'sendback_note' => 'Use the new logo', 'assignee_id' => $this->memberY,
            'plan_date' => '2026-12-08', 'has_time' => 1, 'plan_time' => '10:00:00',
            'due_utc' => '2026-12-08 10:00:00', 'overdue_utc' => '2026-12-08 10:00:00',
        ]);
        $this->assertSame(1, $this->reminderAs($this->memberY)->sweepFor($this->memberY, $now)['Sent']);
        $this->assertContains('Due tomorrow: Sent back post — sent back: Use the new logo', array_column($this->notifications($this->memberY), 'message'));
    }

    // -----------------------------------------------------------------------

    private function reminderAs(int $uid): ImpPlanReminder
    {
        $r = new ImpPlanReminder();
        $r->setActor($uid);
        return $r;
    }

    private function notificationCount(int $uid, string $type): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ? AND type = ?');
        $st->execute([$uid, $type]);
        return (int) $st->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private function notifications(int $uid): array
    {
        $st = $this->pdo->prepare('SELECT message, link FROM ' . DB_PREFIX . "notification
                                    WHERE mundane_id = ? AND type = 'imp_plan' ORDER BY notification_id");
        $st->execute([$uid]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function noticeCount(int $itemId, int $uid): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_notice WHERE imp_plan_item_id = ? AND mundane_id = ?');
        $st->execute([$itemId, $uid]);
        return (int) $st->fetchColumn();
    }

    /** Pure plan() rows: draft social items of Y assigned to (and made by) memberY. */
    private function itemsDue(array $dues, string $status = 'draft'): array
    {
        $out = [];
        foreach (array_values($dues) as $i => $due) {
            $out[] = $this->rowDue($due, ['Status' => $status, 'ItemId' => $i + 1, 'Title' => 'Item ' . ($i + 1)]);
        }
        return $out;
    }

    private function scheduledItemsDue(array $dues): array
    {
        return $this->itemsDue($dues, 'scheduled');
    }

    private function rowDue(string $due, array $over = []): array
    {
        return $over + [
            'ItemId' => 1,
            'Status' => 'draft',
            'Type' => 'social',
            'Title' => 'Item 1',
            'DueUtc' => $due,
            'OverdueUtc' => $due,
            'FollowupUtc' => '1000-01-01 00:00:00',
            'FollowupDone' => 0,
            'AssigneeId' => $this->memberY,
            'CreatedBy' => $this->memberY,
            'Token' => 'p' . $this->Y,
            'ScopeName' => 'PLREM Y',
            'LocalDate' => substr($due, 0, 10),
        ];
    }

    /** An untimed item of Y on $date with $status, linked to $channels. */
    private function item(string $title, string $date, string $status, array $cols = [], array $channels = []): int
    {
        $id = $this->planItem($this->K, $this->Y, $this->yOfficer, $cols + ['title' => $title, 'plan_date' => $date, 'status' => $status]);
        foreach ($channels as $c) {
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state)
                                  VALUES (?, ?, '', ?)")->execute([$id, $c, $status === 'posted' ? 'posted' : 'pending']);
        }
        return $id;
    }

    /** A timed item of Y due at $dueUtc. */
    private function dueItem(string $title, string $dueUtc, string $status, int $assignee, string $type = 'social'): int
    {
        return $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'title' => $title, 'type' => $type, 'status' => $status, 'plan_date' => substr($dueUtc, 0, 10), 'has_time' => 1,
            'plan_time' => substr($dueUtc, 11), 'due_utc' => $dueUtc, 'overdue_utc' => $dueUtc, 'assignee_id' => $assignee,
        ]);
    }

    private function rowIn(array $rows, int $itemId): array
    {
        foreach ($rows as $r) {
            if ((int) $r['ItemId'] === $itemId) {
                return $r;
            }
        }
        $this->fail('Item ' . $itemId . ' is not in the list.');
    }

    public function testADueNoticeSaysTodayOrTomorrowByTheItemsOwnZone(): void
    {
        $say = function (string $now, string $tz): string {
            $it = ['Tz' => $tz] + $this->itemsDue(['2026-12-08 01:00:00'])[0];     // 7 pm on the 7th in Chicago
            return (string) ImpPlanReminder::plan([$it], $this->memberY, $now)[0]['Message'];
        };
        $this->assertStringStartsWith('Due today: ', $say('2026-12-07 14:00:00', 'America/Chicago'));
        $this->assertStringStartsWith('Due tomorrow: ', $say('2026-12-07 03:00:00', 'America/Chicago'));
        $this->assertStringStartsWith('Due tomorrow: ', $say('2026-12-07 14:00:00', 'UTC'));
    }

    public function testAPressFollowUpOutlivesDoneUntilAnOutcomeIsChosen(): void
    {
        $it = ['Type' => 'press', 'Status' => 'done', 'FollowupUtc' => '2026-12-15 18:00:00'] + $this->itemsDue(['2026-12-07 19:00:00'])[0];
        $kinds = fn (array $i, string $now): array => array_column(ImpPlanReminder::plan([$i], $this->memberY, $now), 'Kind');
        $this->assertSame(['followup_soon'], $kinds($it, '2026-12-14 20:00:00'));          // and no "Did this go out?"
        $this->assertSame(['followup_overdue'], $kinds($it, '2026-12-17 00:00:00'));
        $this->assertSame([], $kinds(['Outcome' => 'covered'] + $it, '2026-12-14 20:00:00'));
        $this->assertSame([], $kinds(['Type' => 'social'] + $it, '2026-12-14 20:00:00'));
    }

    public function testTheSweepFindsADonePitchsFollowUp(): void
    {
        $id = $this->planItem($this->K, $this->Y, $this->yOfficer, [
            'type' => 'press', 'title' => 'Pitch', 'status' => 'done', 'assignee_id' => $this->memberY,
            'due_utc' => '2026-12-01 18:00:00', 'overdue_utc' => '2026-12-01 18:00:00', 'followup_utc' => '2026-12-15 18:00:00',
        ]);
        $this->reminderAs($this->memberY)->sweepFor($this->memberY, '2026-12-14 20:00:00');
        $said = array_column($this->notifications($this->memberY), 'message');
        $this->assertContains('Follow up tomorrow: Pitch', $said);
        $this->assertGreaterThan(0, $id);
    }
}
