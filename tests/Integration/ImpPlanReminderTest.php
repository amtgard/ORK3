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
}
