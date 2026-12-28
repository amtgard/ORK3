<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner reminder bundles (ImpPlanReminder): due_soon and due_now
 * are bundled apart and claimed under their own ledger kinds
 * ('bundle_soon:{token}', 'bundle_now:{token}'), so on a busy day the
 * day-before bundle never stands in for the "Time to post" one. The
 * due_soon bundle says "due tomorrow", the due_now bundle "due today".
 */
final class ImpPlanReminderBundleTest extends TestCase
{
    use ImpPlanFixture;

    private const DUE = '2026-12-08 10:00:00';

    private int $K = 0;
    private int $Y = 0;
    private int $yOfficer = 0;
    private int $memberY = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('PLBUN K');
        $this->Y = $this->park($this->K, 'PLBUN Y');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('plbunoff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberY = $this->player('plbunmem', $this->Y, $this->K);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                              VALUES (?, ?, ?, 'member', 0, NOW())")->execute([$this->K, $this->Y, $this->memberY]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    public function testPlanBundlesDueSoonAndDueNowApartWithTheirOwnCopy(): void
    {
        $n = ImpPlanReminder::BUNDLE_OVER + 1;
        // The day before: drafts, due tomorrow.
        $soon = ImpPlanReminder::plan($this->rows($n, 'draft'), $this->memberY, '2026-12-07 10:00:00');
        $this->assertCount(1, $soon);
        $this->assertSame('bundle', $soon[0]['Kind']);
        $this->assertSame('due_soon', $soon[0]['Of']);
        $this->assertSame(20261208, $soon[0]['Ref']);
        $this->assertSame('You have ' . $n . ' items due tomorrow in PLBUN Y', $soon[0]['Message']);
        $this->assertSame(array_fill(0, $n, 'due_soon'), array_column($soon[0]['Covers'], 'Kind'));

        // Half an hour after: ready, time to post.
        $now = ImpPlanReminder::plan($this->rows($n, 'ready'), $this->memberY, '2026-12-08 10:30:00');
        $this->assertCount(1, $now);
        $this->assertSame('due_now', $now[0]['Of']);
        $this->assertSame(20261208, $now[0]['Ref']);
        $this->assertSame('You have ' . $n . ' items due today in PLBUN Y', $now[0]['Message']);
        $this->assertSame(array_fill(0, $n, 'due_now'), array_column($now[0]['Covers'], 'Kind'));

        // A mix on one date is grouped by kind: BUNDLE_OVER + 1 drafts bundle,
        // BUNDLE_OVER ready items due at the same time stay single.
        $mixed = array_merge(
            $this->rows($n, 'draft', '2026-12-08 20:00:00'),
            $this->rows(ImpPlanReminder::BUNDLE_OVER, 'ready', '2026-12-08 09:00:00', 100)
        );
        $out = ImpPlanReminder::plan($mixed, $this->memberY, '2026-12-08 10:30:00');
        $this->assertSame(['bundle', 'due_now', 'due_now', 'due_now'], array_column($out, 'Kind'));
        $this->assertSame('due_soon', $out[0]['Of']);
    }

    public function testSweepSendsTheDayBeforeBundleAndTheTimeToPostBundle(): void
    {
        $ids = [];
        for ($i = 1; $i <= ImpPlanReminder::BUNDLE_OVER + 1; $i++) {
            $ids[] = $this->planItem($this->K, $this->Y, $this->yOfficer, [
                'title' => 'Busy ' . $i, 'plan_date' => substr(self::DUE, 0, 10), 'has_time' => 1, 'plan_time' => substr(self::DUE, 11),
                'due_utc' => self::DUE, 'overdue_utc' => self::DUE, 'assignee_id' => $this->memberY,
            ]);
        }
        $count = count($ids);

        // due - 24h: the day-before bundle, once.
        $this->assertSame(1, $this->reminderAs($this->memberY)->sweepFor($this->memberY, '2026-12-07 10:00:00')['Sent']);
        $this->assertSame(0, $this->reminderAs($this->memberY)->sweepFor($this->memberY, '2026-12-07 10:00:00')['Sent']);

        // The items are made ready; due + 30m: the "Time to post" bundle goes out too.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item SET status = 'ready' WHERE imp_plan_item_id IN (" . implode(',', $ids) . ')');
        $this->assertSame(1, $this->reminderAs($this->memberY)->sweepFor($this->memberY, '2026-12-08 10:30:00')['Sent']);
        $this->assertSame(0, $this->reminderAs($this->memberY)->sweepFor($this->memberY, '2026-12-08 10:45:00')['Sent']);

        $rows = $this->notifications($this->memberY);
        $this->assertCount(2, $rows);
        // The scope name is the park's full (fixture-prefixed) name.
        $this->assertMatchesRegularExpression('/^You have ' . $count . ' items due tomorrow in .*PLBUN Y/', (string) $rows[0]['message']);
        $this->assertMatchesRegularExpression('/^You have ' . $count . ' items due today in .*PLBUN Y/', (string) $rows[1]['message']);
        $link = ImpSuite::publicUrl('ImpPlan/index/p' . $this->Y . '&view=list&mine=1');
        $this->assertSame($link, $rows[0]['link']);
        $this->assertSame($link, $rows[1]['link']);

        // Ledger: one row per bundle kind, and each covered item claimed for both kinds.
        $st = $this->pdo->prepare('SELECT kind, ref FROM ' . DB_PREFIX . 'imp_plan_notice
                                    WHERE imp_plan_item_id = 0 AND mundane_id = ? ORDER BY kind');
        $st->execute([$this->memberY]);
        $this->assertSame([
            ['kind' => 'bundle_now:p' . $this->Y, 'ref' => '20261208'],
            ['kind' => 'bundle_soon:p' . $this->Y, 'ref' => '20261208'],
        ], array_map(static fn (array $r): array => ['kind' => (string) $r['kind'], 'ref' => (string) $r['ref']], $st->fetchAll(PDO::FETCH_ASSOC)));
        foreach ($ids as $id) {
            $st = $this->pdo->prepare('SELECT kind FROM ' . DB_PREFIX . 'imp_plan_notice WHERE imp_plan_item_id = ? AND mundane_id = ? ORDER BY kind');
            $st->execute([$id, $this->memberY]);
            $this->assertSame(['due_now', 'due_soon'], $st->fetchAll(PDO::FETCH_COLUMN), 'covered item is claimed for both kinds');
        }
    }

    // -----------------------------------------------------------------------

    /** $n pure plan() rows of Y for memberY, all due at $due with $status; ids from $firstId. */
    private function rows(int $n, string $status, string $due = self::DUE, int $firstId = 1): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = [
                'ItemId' => $firstId + $i,
                'Status' => $status,
                'Type' => 'social',
                'Title' => 'Item ' . ($firstId + $i),
                'DueUtc' => $due,
                'OverdueUtc' => $due,
                'FollowupUtc' => '1000-01-01 00:00:00',
                'FollowupDone' => 0,
                'AssigneeId' => $this->memberY,
                'CreatedBy' => $this->memberY,
                'Token' => 'p' . $this->Y,
                'ScopeName' => 'PLBUN Y',
                'LocalDate' => substr($due, 0, 10),
            ];
        }
        return $out;
    }

    private function reminderAs(int $uid): ImpPlanReminder
    {
        $r = new ImpPlanReminder();
        $r->setActor($uid);
        return $r;
    }

    /** @return list<array<string, mixed>> */
    private function notifications(int $uid): array
    {
        $st = $this->pdo->prepare('SELECT message, link FROM ' . DB_PREFIX . "notification
                                    WHERE mundane_id = ? AND type = 'imp_plan' ORDER BY notification_id");
        $st->execute([$uid]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
