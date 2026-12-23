<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Court Planner scroll/regalia tracking: explicit status writes (not a cycle),
 * the Scrollery Print value, and the guarded bulk "complete printed scrolls".
 */
final class CourtTrackingStatusTest extends TestCase
{
    private CourtFixture $fixture;
    private Court $court;
    private int $kid;
    private int $courtId;
    private int $playerId;
    /** When this test's print run "started": prints logged after it count. */
    private string $runStart;
    /** @var list<int> ork_scroll_print rows this test wrote */
    private array $printIds = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture  = CourtFixture::create();
        $this->court    = new Court();
        $this->kid      = $this->fixture->firstKingdomId();
        $this->courtId  = $this->fixture->createCourt(['kingdom_id' => $this->kid, 'status' => 'draft']);
        $this->playerId = $this->fixture->createPlayer('trk', $this->kid)['mundane_id'];
        $this->runStart = date('Y-m-d H:i:s', time() - 5);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            if ($this->printIds) {
                $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'scroll_print WHERE scroll_print_id IN ('
                    . implode(',', $this->printIds) . ')');
            }
            $this->fixture->cleanup();
        }
    }

    /**
     * Log these court lines as printed now, as a court print run does. Completing a
     * run only completes lines the print log saw printed since the run started.
     */
    private function printed(array $ids, ?int $courtId = null): void
    {
        $st = $this->fixture->pdo()->prepare('INSERT INTO ' . DB_PREFIX . "scroll_print
            (court_id, court_award_id, mundane_id, printed_by_id, scope_type, printed_at)
            VALUES (?, ?, ?, 1, 'kingdom', ?)");
        foreach (array_unique($ids) as $id) {
            $st->execute([$courtId ?? $this->courtId, $id, $this->playerId, date('Y-m-d H:i:s')]);
            $this->printIds[] = (int)$this->fixture->pdo()->lastInsertId();
        }
    }

    private function complete(array $lines, bool $dryRun = false): array
    {
        return $this->court->completePrintedScrolls($this->courtId, $lines, $this->runStart, $dryRun);
    }

    private function award(array $o = [], ?int $courtId = null): int
    {
        return $this->fixture->createAward($courtId ?? $this->courtId, $this->playerId, $o);
    }

    private function row(int $id): array
    {
        return $this->fixture->fetchAward($id);
    }

    private function setScroll(int $id, int $status): array
    {
        return $this->court->setAwardTrackingStatus($id, 'scroll', $status, (int)$this->row($id)['row_version']);
    }

    public function testSetsEachAllowedScrollStatus(): void
    {
        $id = $this->award();
        $rv = (int)$this->row($id)['row_version'];
        foreach ([0, 1, 2, 3, 4, 5] as $status) {
            $r = $this->court->setAwardTrackingStatus($id, 'scroll', $status, $rv);
            $this->assertSame(0, $r['status']);
            $this->assertSame($status, $r['newStatus']);
            $rv = $r['RowVersion'];
            $this->assertSame($status, (int)$this->row($id)['scroll_status']);
        }
    }

    public function testDefinitionsListStatusesInDisplayOrder(): void
    {
        $d = Court::trackingStatusDefinitions();
        $this->assertSame([0, 3, 1, 4, 2, 5], array_column($d['scroll'], 'value'));
        $this->assertSame([0, 1, 4, 2, 5], array_column($d['regalia'], 'value'));
        $this->assertSame(
            ['Pending', 'Scrollery Print', 'Assigned', 'In Progress', 'Complete', 'Not Needed'],
            array_column($d['scroll'], 'label')
        );
        $this->assertSame(
            ['pending', 'print', 'assigned', 'inprogress', 'done', 'notneeded'],
            array_column($d['scroll'], 'group')
        );
        $this->assertSame(['Pending', 'Assigned', 'In Progress', 'Complete', 'Not Needed'], array_column($d['regalia'], 'label'));
        $this->assertSame(['pending', 'assigned', 'inprogress', 'done', 'notneeded'], array_column($d['regalia'], 'group'));
        $this->assertSame(
            ['Needed — nobody has it yet', 'Goes in the bulk print', 'An artisan has agreed to make it', 'Being made', '', "This line doesn't get one"],
            array_map(fn ($r) => (string)($r['hint'] ?? ''), $d['scroll'])
        );
        $this->assertSame([0, 3, 1, 4, 2, 5], $this->court->allowedTrackingStatuses('scroll'));
        $this->assertSame([0, 1, 4, 2, 5], $this->court->allowedTrackingStatuses('regalia'));
        $this->assertSame([], $this->court->allowedTrackingStatuses('bogus'));
    }

    public function testSetsEachAllowedRegaliaStatus(): void
    {
        $id = $this->award();
        $this->fixture->pdo()->exec('INSERT INTO ' . DB_PREFIX . "court_regalia_item (court_award_id, piece) VALUES ({$id}, 'hood')");
        $rv = (int)$this->row($id)['row_version'];
        foreach ([1, 2, 4, 5, 0] as $status) {
            $r = $this->court->setAwardTrackingStatus($id, 'regalia', $status, $rv);
            $this->assertSame(0, $r['status']);
            $this->assertSame($status, $r['Regalia']['Items'][0]['Status']);
            $rv = $r['RowVersion'];
            $this->assertSame($status, (int)$this->row($id)['regalia_status']);
        }
    }

    /** With no piece chosen there is nothing to be assigned, made or complete. */
    public function testALineWithNoPiecesTakesOnlyNotChosenAndNotNeeded(): void
    {
        $id = $this->award();
        $before = $this->row($id);
        foreach ([1, 2, 4] as $status) {
            $r = $this->court->setAwardTrackingStatus($id, 'regalia', $status, 0);
            $this->assertSame(['status' => 1, 'error' => 'Choose which piece first.'], $r);
        }
        $this->assertSame($before, $this->row($id));
        $this->assertSame(1, $this->court->setAwardTrackingStatus($id, 'regalia', 5, 0)['RowVersion']);
        $this->assertSame(5, (int)$this->row($id)['regalia_status']);
        $this->assertSame(['status' => 9, 'stale' => true], $this->court->setAwardTrackingStatus($id, 'regalia', 0, 0));
        $this->assertSame(0, $this->court->setAwardTrackingStatus($id, 'regalia', 0, 1)['status']);
        $this->assertSame(0, (int)$this->row($id)['regalia_status']);
    }

    public function testRejectsUnknownStatus(): void
    {
        $id = $this->award();
        $before = $this->row($id);
        foreach (['scroll', 'regalia'] as $type) {
            $r = $this->court->setAwardTrackingStatus($id, $type, 6, (int)$before['row_version']);
            $this->assertSame(1, $r['status']);
        }
        $this->assertSame($before, $this->row($id));
    }

    public function testBackfillMovesUnmakeredAssignedToPending(): void
    {
        $a = $this->award(['scroll_status' => 1]);
        $b = $this->award(['scroll_status' => 1, 'scroll_maker_id' => $this->playerId]);
        $c = $this->award();
        $d = $this->award(['regalia_maker_id' => $this->playerId]);
        // The fixture has no regalia_status override.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'court_award SET regalia_status = 1 WHERE court_award_id IN (' . $c . ',' . $d . ')');
        $e = $this->award(['scroll_status' => 2]);
        // Legacy rows store "no maker" as 0 as well as NULL.
        $f = $this->award(['scroll_status' => 1]);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'court_award SET scroll_maker_id = 0 WHERE court_award_id = ' . $f);
        $before = [];
        foreach ([$b, $d, $e] as $i) {
            $before[$i] = $this->row($i);
        }
        $rvA = (int)$this->row($a)['row_version'];

        $sql = file_get_contents(__DIR__ . '/../../db-migrations/2026-10-26-court-tracking-pending-backfill.sql');
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            $this->fixture->pdo()->exec($stmt);
        }

        $this->assertSame(0, (int)$this->row($a)['scroll_status']);
        $this->assertSame($rvA + 1, (int)$this->row($a)['row_version']);
        $this->assertSame(0, (int)$this->row($c)['regalia_status']);
        $this->assertSame(0, (int)$this->row($f)['scroll_status']);
        foreach ([$b, $d, $e] as $i) {
            $this->assertSame($before[$i], $this->row($i));
        }
    }

    public function testRegaliaRejectsScrolleryValue(): void
    {
        $id  = $this->award();
        $before = $this->row($id);
        $r = $this->court->setAwardTrackingStatus($id, 'regalia', 3, (int)$before['row_version']);
        $this->assertSame(1, $r['status']);
        $this->assertSame($before, $this->row($id));
    }

    public function testScrolleryPrintClearsScrollMaker(): void
    {
        $id = $this->award(['scroll_maker_id' => $this->playerId]);
        $this->assertSame(0, $this->setScroll($id, 3)['status']);
        $this->assertNull($this->row($id)['scroll_maker_id']);
        $this->assertSame(0, $this->setScroll($id, 1)['status']);
        $this->assertNull($this->row($id)['scroll_maker_id']);
    }

    public function testStaleRowVersionIsRefused(): void
    {
        $id = $this->award();
        $before = $this->row($id);
        $r = $this->court->setAwardTrackingStatus($id, 'scroll', 2, (int)$before['row_version'] + 1);
        $this->assertSame(['status' => 9, 'stale' => true], $r);
        $this->assertSame($before, $this->row($id));
    }

    public function testEveryWriteBumpsRowVersion(): void
    {
        $id = $this->award();
        $rv = (int)$this->row($id)['row_version'];
        foreach ([1, 2, 0] as $status) {
            $r = $this->court->setAwardTrackingStatus($id, 'scroll', $status, $rv);
            $this->assertSame($rv + 1, $r['RowVersion']);
            $this->assertSame($rv + 1, (int)$this->row($id)['row_version']);
            $rv++;
        }
    }

    private function lines(array $ids): array
    {
        return array_map(fn ($i) => ['CourtAwardId' => $i, 'RowVersion' => (int)$this->row($i)['row_version']], $ids);
    }

    public function testCompleteMarksOnlyListedScrolleryLines(): void
    {
        $a = [$this->award(), $this->award(), $this->award()];
        foreach ($a as $id) {
            $this->setScroll($id, 3);
        }
        $this->printed($a);
        $r = $this->complete($this->lines([$a[0], $a[1]]));
        $this->assertSame(0, $r['status']);
        $this->assertEqualsCanonicalizing([$a[0], $a[1]], $r['Completed']);
        $this->assertSame([], $r['Stale']);
        $this->assertSame(2, (int)$this->row($a[0])['scroll_status']);
        $this->assertSame(2, (int)$this->row($a[1])['scroll_status']);
        $this->assertSame(3, (int)$this->row($a[2])['scroll_status']);
    }

    public function testCompleteSkipsLinesWhoseRowVersionMoved(): void
    {
        $a = [$this->award(), $this->award()];
        foreach ($a as $id) {
            $this->setScroll($id, 3);
        }
        $this->printed($a);
        $lines = $this->lines($a);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'court_award SET row_version = row_version + 1 WHERE court_award_id = ' . $a[1]);
        $r = $this->complete($lines);
        $this->assertSame([$a[0]], $r['Completed']);
        $this->assertSame([$a[1]], $r['Stale']);
        $this->assertSame(3, (int)$this->row($a[1])['scroll_status']);
    }

    public function testCompleteIgnoresLinesFromAnotherCourt(): void
    {
        $other = $this->fixture->createCourt(['kingdom_id' => $this->kid, 'status' => 'draft']);
        $id = $this->award([], $other);
        $this->setScroll($id, 3);
        // Printed, but in the other court's run: this court's print log never saw it.
        $this->printed([$id], $other);
        $r = $this->complete($this->lines([$id]));
        $this->assertSame([], $r['Completed']);
        $this->assertSame([$id], $r['NotPrinted']);
        $this->assertSame(3, (int)$this->row($id)['scroll_status']);
    }

    public function testCompleteIgnoresLinesNoLongerScrolleryPrint(): void
    {
        $id = $this->award();
        $this->setScroll($id, 3);
        $this->setScroll($id, 1);
        $this->printed([$id]);
        $r = $this->complete($this->lines([$id]));
        $this->assertSame([], $r['Completed']);
        $this->assertSame([$id], $r['Stale']);
        $this->assertSame(1, (int)$this->row($id)['scroll_status']);
    }

    public function testCompleteDeduplicatesIds(): void
    {
        $id = $this->award();
        $this->setScroll($id, 3);
        $rv    = (int)$this->row($id)['row_version'];
        $lines = $this->lines([$id, $id]);
        $this->printed([$id]);
        $r = $this->complete($lines);
        $this->assertSame([$id], $r['Completed']);
        $this->assertSame([], $r['Stale']);
        $this->assertSame(2, (int)$this->row($id)['scroll_status']);
        $this->assertSame($rv + 1, (int)$this->row($id)['row_version']);
    }

    public function testCompleteIgnoresNonArrayElements(): void
    {
        $id = $this->award();
        $this->setScroll($id, 3);
        $lines = array_merge(['junk', 7, null], $this->lines([$id]), [false]);
        $this->printed([$id]);
        // phpunit.xml sets failOnWarning="false", so trap any warning ourselves. Before
        // the fix each junk element was read as line 0 and reported in Stale. Warnings
        // and notices only: the print-log read goes through Yapo, whose result sets
        // raise PHP 8.2 dynamic-property deprecations that are not this test's subject.
        set_error_handler(static function (int $no, string $msg): bool {
            throw new ErrorException($msg, 0, $no);
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
        try {
            $r = $this->complete($lines);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([$id], $r['Completed']);
        $this->assertSame([], $r['Stale']);
        $this->assertSame(2, (int)$this->row($id)['scroll_status']);
    }

    /** A line the print run never printed is reported, not completed. */
    public function testCompleteLeavesUnprintedLinesAtScrolleryPrint(): void
    {
        $a = [$this->award(), $this->award()];
        foreach ($a as $id) {
            $this->setScroll($id, 3);
        }
        $this->printed([$a[0]]);
        $r = $this->complete($this->lines($a));
        $this->assertSame([$a[0]], $r['Completed']);
        $this->assertSame([$a[1]], $r['NotPrinted']);
        $this->assertSame(3, (int)$this->row($a[1])['scroll_status']);
    }

    /** The dry run answers "K of N printed" and writes nothing. */
    public function testDryRunCountsWithoutCompleting(): void
    {
        $a = [$this->award(), $this->award()];
        foreach ($a as $id) {
            $this->setScroll($id, 3);
        }
        $this->printed([$a[1]]);
        $r = $this->complete($this->lines($a), true);
        $this->assertSame([$a[1]], $r['Printed']);
        $this->assertSame([$a[0]], $r['NotPrinted']);
        $this->assertSame(3, (int)$this->row($a[1])['scroll_status']);
    }

    /** No run start, no completion: there is nothing to compare the print log against. */
    public function testCompleteRefusesARunWithoutAStartTime(): void
    {
        $id = $this->award();
        $this->setScroll($id, 3);
        $this->printed([$id]);
        $r = $this->court->completePrintedScrolls($this->courtId, $this->lines([$id]), 'not-a-time');
        $this->assertSame(1, $r['status']);
        $this->assertSame(3, (int)$this->row($id)['scroll_status']);
    }
}
