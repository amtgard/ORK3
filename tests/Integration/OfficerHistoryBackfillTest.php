<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class OfficerHistoryBackfillTest extends TestCase
{
    private const MARKER = 'zzbackfill';
    private const KINGDOM_ID = 100051;

    private PDO $pdo;
    private RbacRoleFixture $rbac;
    /** @var array<string,int> */
    private array $seededPositions = [];
    /** @var list<int> */
    private array $seededMundanes = [];
    private int $historySnapshotId = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->pdo = ork3_test_pdo();
        $this->rbac = new RbacRoleFixture($this->pdo, self::MARKER, self::KINGDOM_ID);
        // runBackfill() executes the real, unscoped migration against the whole
        // sandbox -- every seated officer without an open term anywhere in the
        // test database gets a new history row, not just this test's own
        // marker-tagged fixtures. Snapshot the high-water mark now so tearDown
        // can remove everything the migration run created, not just the rows
        // this test explicitly seeded.
        $this->historySnapshotId = (int) $this->pdo
            ->query('SELECT COALESCE(MAX(officer_history_id), 0) FROM ork_officer_history')
            ->fetchColumn();
        $this->seededPositions['crown_a'] = $this->seedPosition('crown_a', 'crown');
        $this->seededPositions['crown_b'] = $this->seedPosition('crown_b', 'crown');
        $this->seededMundanes[] = $this->seedMundane('holder');
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        // Catches every row the migration created for pre-existing sandbox
        // officers this test never marked, plus this test's own rows.
        $this->pdo->exec('DELETE FROM ork_officer_history WHERE officer_history_id > ' . $this->historySnapshotId);
        $this->pdo->exec("DELETE FROM ork_officer_history WHERE role LIKE '" . self::MARKER . "%'");
        $this->pdo->exec("DELETE FROM ork_officer WHERE role LIKE '" . self::MARKER . "%'");
        $this->pdo->exec("DELETE FROM ork_officer_position WHERE canonical_key LIKE '" . self::MARKER . "%'");
        $this->rbac->cleanup();
    }

    /**
     * RULING 16 (spec-level override): start_date is written as NULL for every
     * row, including one with a usable ork_officer.modified. Commit 52f729f7
     * already reached this in words -- "Any history backfill has to treat
     * pre-existing rows as start-date-unknown rather than reading this
     * column" -- and the data confirms it: 42 rows share modified =
     * 2022-11-17 across 42 distinct parks, 17 share modified = 2024-09-10
     * across 17 distinct parks. Nobody takes office in dozens of parks on the
     * same day; those are bulk row-creation artifacts, not appointment dates.
     * Reading modified would fabricate a date and present it as recorded fact.
     */
    public function testSeatedOfficerWithUsableModifiedStillGetsANullStartDate(): void
    {
        $positionId = $this->seededPositions['crown_a'];
        $mundaneId  = $this->seededMundanes[0];
        $this->seatOfficer($positionId, $mundaneId, '2024-05-01 12:00:00');

        $this->runBackfill();

        $row = $this->openTerm($positionId, $mundaneId);
        self::assertNotNull($row, 'a seated officer must end up with an open term');
        self::assertNull(
            $row['start_date'],
            'start_date is never derived from ork_officer.modified -- unknown means NULL, always'
        );
        self::assertNull($row['end_date']);
    }

    public function testSeatedOfficerWithZeroModifiedGetsANullStartDate(): void
    {
        $positionId = $this->seededPositions['crown_b'];
        $mundaneId  = $this->seededMundanes[0];
        $this->seatOfficer($positionId, $mundaneId, '0000-00-00 00:00:00');

        $this->runBackfill();

        $row = $this->openTerm($positionId, $mundaneId);
        self::assertNotNull($row);
        self::assertNull(
            $row['start_date'],
            'an unknown start must stay NULL -- never a derived date presented as recorded fact'
        );
    }

    public function testRunningTwiceDoesNotDuplicate(): void
    {
        $positionId = $this->seededPositions['crown_a'];
        $mundaneId  = $this->seededMundanes[0];
        $this->seatOfficer($positionId, $mundaneId, '2024-05-01 12:00:00');

        $this->runBackfill();
        $this->runBackfill();

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ork_officer_history WHERE position_id = :pid AND is_current = 1'
        );
        $stmt->execute([':pid' => $positionId]);
        self::assertSame(1, (int) $stmt->fetchColumn(), 'the migration must be idempotent');
    }

    /**
     * F3: this must assert the OPEN-TERM COUNT, not merely that one exists.
     * Under the wrong statement order (INSERT before UPDATE) the officer
     * ends up with TWO open rows -- the pre-existing future-dated one (now
     * reopened) and a fresh one from the INSERT, whose NOT EXISTS guard ran
     * before the reopen and saw no open term yet. assertNotNull() with
     * LIMIT 1 cannot see that second row; COUNT(*) can.
     */
    public function testAFutureEndDateOnASeatedOfficerIsReopened(): void
    {
        $positionId = $this->seededPositions['crown_a'];
        $mundaneId  = $this->seededMundanes[0];
        $this->seatOfficer($positionId, $mundaneId, '2026-08-29 16:06:01');
        $future = date('Y-m-d', strtotime('+90 days'));
        $this->pdo->prepare(
            'INSERT INTO ork_officer_history (kingdom_id, park_id, mundane_id, role,
                 position_id, display_label, start_date, end_date, changed_by, created_at)
             VALUES (:kid, 0, :mid, :role, :pid, "Test", "2026-08-29", :end, NULL, NOW())'
        )->execute([
            ':kid' => self::KINGDOM_ID, ':mid' => $mundaneId,
            ':role' => self::MARKER . '_crown_a', ':pid' => $positionId, ':end' => $future,
        ]);

        $this->runBackfill();

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ork_officer_history WHERE position_id = :pid AND mundane_id = :mid AND is_current = 1'
        );
        $stmt->execute([':pid' => $positionId, ':mid' => $mundaneId]);
        self::assertSame(
            1,
            (int) $stmt->fetchColumn(),
            'a future end date on a still-seated officer must reopen to exactly ONE open term, never a second'
        );
    }

    /**
     * F4: the holder is deliberately NOT seated (no ork_officer row), so this
     * exercises the JOIN to a still-seated officer -- not the date
     * comparison. A future end_date with no matching seated officer must
     * stay closed; only the JOIN, not CURDATE(), can tell the two cases
     * apart.
     */
    public function testALegitimatelyClosedTermIsNotReopened(): void
    {
        $positionId = $this->seededPositions['crown_b'];
        $formerId   = $this->seedMundane('former');
        $future = date('Y-m-d', strtotime('+90 days'));
        $this->pdo->prepare(
            'INSERT INTO ork_officer_history (kingdom_id, park_id, mundane_id, role,
                 position_id, display_label, start_date, end_date, changed_by, created_at)
             VALUES (:kid, 0, :mid, :role, :pid, "Test", "2025-01-01", :end, NULL, NOW())'
        )->execute([
            ':kid' => self::KINGDOM_ID, ':mid' => $formerId,
            ':role' => self::MARKER . '_crown_b', ':pid' => $positionId, ':end' => $future,
        ]);

        $this->runBackfill();

        self::assertNull(
            $this->openTerm($positionId, $formerId),
            'a person who is no longer seated must stay closed even with a future end date'
        );
    }

    /**
     * The 2026-08-29 backfill predates the explicit is_current marker, so it
     * opens terms by end_date alone. Production then ran 2026-11-04's
     * is_current backfill, which is what makes those open terms current; run
     * both, in deploy order, so the assertions can read is_current.
     */
    private function runBackfill(): void
    {
        $root = dirname(__DIR__, 2) . '/db-migrations/';
        $this->runStatements((string) file_get_contents($root . '2026-08-29-officer-history-backfill.sql'));
        $rolls = (string) file_get_contents($root . '2026-11-04-officer-history-rolls.sql');
        $this->runStatements(substr($rolls, (int) strpos($rolls, '-- is_current backfill')));
    }

    private function runStatements(string $sql): void
    {
        foreach (explode(';', $sql) as $statement) {
            // Each chunk between semicolons carries its leading `--` doc
            // comment along with the real statement, so a whole-chunk
            // str_starts_with('--') check would skip every statement here.
            // Strip comment-only lines first, then judge what remains.
            $lines = array_filter(
                array_map('trim', explode("\n", $statement)),
                static fn (string $line): bool => $line !== '' && !str_starts_with($line, '--')
            );
            $cleaned = trim(implode("\n", $lines));
            if ($cleaned === '') {
                continue;
            }
            $this->pdo->exec($cleaned);
        }
    }

    /** @return array<string,mixed>|null */
    private function openTerm(int $positionId, int $mundaneId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT start_date, end_date FROM ork_officer_history
             WHERE position_id = :pid AND mundane_id = :mid AND is_current = 1 LIMIT 1'
        );
        $stmt->execute([':pid' => $positionId, ':mid' => $mundaneId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function seatOfficer(int $positionId, int $mundaneId, string $modified): void
    {
        $this->pdo->prepare(
            'INSERT INTO ork_officer (kingdom_id, park_id, mundane_id, role, system,
                                      authorization_id, position_id, modified)
             VALUES (:kid, 0, :mid, :role, 0, 0, :pid, :mod)'
        )->execute([
            ':kid' => self::KINGDOM_ID, ':mid' => $mundaneId,
            ':role' => self::MARKER . '_crown_a', ':pid' => $positionId, ':mod' => $modified,
        ]);
    }

    private function seedPosition(string $suffix, string $classification): int
    {
        return OfficerPositionSeeder::seed($this->pdo, self::KINGDOM_ID, self::MARKER . '_' . $suffix, 'Test ' . $suffix, ['classification' => $classification]);
    }

    private function seedMundane(string $suffix): int
    {
        return $this->rbac->seedPlayer($suffix)[0];
    }
}
