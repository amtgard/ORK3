<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * BR-061: MergePlayer must add the source's reconciled class credits to the
 * destination instead of discarding them when both players have a row.
 */
final class PlayerMergeReconciliationTest extends TestCase
{
    private PlayerProfileFixture $fixture;
    private PDO $pdo;
    /** @var list<int> */
    private array $mundaneIds = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = PlayerProfileFixture::create();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->pdo)) {
            foreach ($this->mundaneIds as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'class_reconciliation WHERE mundane_id = ' . (int) $id);
            }
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function setReconciled(int $mundaneId, int $classId, int $n): void
    {
        $this->pdo->exec(sprintf(
            'INSERT INTO %sclass_reconciliation (class_id, mundane_id, reconciled) VALUES (%d, %d, %d)',
            DB_PREFIX,
            $classId,
            $mundaneId,
            $n,
        ));
    }

    /** @return array<int,int> class_id => reconciled */
    private function rows(int $mundaneId): array
    {
        $out = [];
        $q = $this->pdo->query(
            'SELECT class_id, reconciled FROM ' . DB_PREFIX . 'class_reconciliation WHERE mundane_id = ' . $mundaneId
        );
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['class_id']] = (int) $r['reconciled'];
        }
        ksort($out);

        return $out;
    }

    /** @param array<int,int> $a @return array<int,int> */
    private function sorted(array $a): array
    {
        ksort($a);

        return $a;
    }

    public function testMergeSumsSharedClassAndMovesOthers(): void
    {
        $parkId = $this->fixture->firstParkId();
        $kingdomId = $this->fixture->kingdomIdForPark($parkId);
        $admin = $this->fixture->createPlayer($parkId, 'mrg-admin');
        $this->fixture->insertScopedAuth($admin['mundane_id'], $parkId, $kingdomId, 'admin');
        $from = $this->fixture->createPlayer($parkId, 'mrg-from');
        $to = $this->fixture->createPlayer($parkId, 'mrg-to');
        $this->mundaneIds = [$from['mundane_id'], $to['mundane_id']];

        $classIds = array_map('intval', $this->pdo->query(
            'SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id LIMIT 3'
        )->fetchAll(PDO::FETCH_COLUMN));
        if (count($classIds) < 3) {
            $this->markTestSkipped('Need at least 3 classes.');
        }
        [$shared, $onlyFrom, $onlyTo] = $classIds;
        $this->setReconciled($from['mundane_id'], $shared, 5);
        $this->setReconciled($to['mundane_id'], $shared, 3);
        $this->setReconciled($from['mundane_id'], $onlyFrom, 2);
        $this->setReconciled($to['mundane_id'], $onlyTo, 4);

        $res = (new Player())->MergePlayer([
            'Token' => $admin['token'],
            'FromMundaneId' => $from['mundane_id'],
            'ToMundaneId' => $to['mundane_id'],
        ]);
        $this->assertSame(0, $res['Status'] ?? -1, json_encode($res));

        $this->assertSame([], $this->rows($from['mundane_id']));
        $this->assertSame(
            $this->sorted([$shared => 8, $onlyFrom => 2, $onlyTo => 4]),
            $this->rows($to['mundane_id']),
        );
    }

    /** Court records follow the survivor, and every line and note that changes gets a new row_version. */
    public function testMergeMovesCourtRecords(): void
    {
        $parkId = $this->fixture->firstParkId();
        $kingdomId = $this->fixture->kingdomIdForPark($parkId);
        $admin = $this->fixture->createPlayer($parkId, 'mrg-admin');
        $this->fixture->insertScopedAuth($admin['mundane_id'], $parkId, $kingdomId, 'admin');
        $from = $this->fixture->createPlayer($parkId, 'mrg-from')['mundane_id'];
        $to = $this->fixture->createPlayer($parkId, 'mrg-to')['mundane_id'];
        $other = $this->fixture->createPlayer($parkId, 'mrg-other')['mundane_id'];
        $this->mundaneIds = [$from, $to];

        $court = $this->insert('court', [
            'kingdom_id' => $kingdomId, 'park_id' => $parkId, 'name' => 'Merge Court', 'created_by' => $from,
            'grantor_mundane_id' => $from, 'recorder_mundane_id' => $from, 'finalized_by' => $from, 'giver_snapshot' => '{"x":' . $from . '}',
        ]);
        try {
            $lines = [];
            foreach (['mundane_id', 'given_by_mundane_id', 'grantor_mundane_id', 'scroll_maker_id'] as $column) {
                $lines[$column] = $this->insert('court_award', [$column => $from] + ['court_id' => $court, 'mundane_id' => $other]);
            }
            $two = $this->insert('court_award', ['court_id' => $court, 'mundane_id' => $from, 'scroll_maker_id' => $from]);
            $made = $this->insert('court_award', ['court_id' => $court, 'mundane_id' => $other]);
            $artisan = $this->insert('court_award_artisan', ['court_award_id' => $made, 'mundane_id' => $from]);
            $untouched = $this->insert('court_award', ['court_id' => $court, 'mundane_id' => $to]);
            $written = $this->insert('court_note', ['court_id' => $court, 'title' => 'Written', 'created_by' => $from]);
            $named = $this->insert('court_note', ['court_id' => $court, 'title' => 'Named', 'created_by' => $other]);
            $shared = $this->insert('court_note', ['court_id' => $court, 'title' => 'Shared', 'created_by' => $other]);
            $plain = $this->insert('court_note', ['court_id' => $court, 'title' => 'Plain', 'created_by' => $to]);
            foreach ([[$named, $from], [$shared, $from], [$shared, $to]] as [$note, $person]) {
                $this->insert('court_note_person', ['court_note_id' => $note, 'mundane_id' => $person]);
            }

            $res = (new Player())->MergePlayer(['Token' => $admin['token'], 'FromMundaneId' => $from, 'ToMundaneId' => $to]);
            $this->assertSame(0, $res['Status'] ?? -1, (string) json_encode($res));

            foreach ($lines as $column => $line) {
                $row = $this->fetch('court_award', $line);
                $this->assertSame([$to, 1], [(int) $row[$column], (int) $row['row_version']], $column);
            }
            $row = $this->fetch('court_award', $two);
            $this->assertSame([$to, $to, 1], [(int) $row['mundane_id'], (int) $row['scroll_maker_id'], (int) $row['row_version']]);
            $this->assertSame(1, (int) $this->fetch('court_award', $made)['row_version']);
            $this->assertSame($to, (int) $this->fetch('court_award_artisan', $artisan)['mundane_id']);
            $this->assertSame(0, (int) $this->fetch('court_award', $untouched)['row_version']);

            $row = $this->fetch('court', $court);
            foreach (['created_by', 'grantor_mundane_id', 'recorder_mundane_id', 'finalized_by'] as $column) {
                $this->assertSame($to, (int) $row[$column], $column);
            }
            $this->assertSame('{"x":' . $from . '}', $row['giver_snapshot'], 'the record of the day stays');

            $this->assertSame($to, (int) $this->fetch('court_note', $written)['created_by']);
            $this->assertSame([1, 1, 1, 0], array_map(
                fn (int $note): int => (int) $this->fetch('court_note', $note)['row_version'],
                [$written, $named, $shared, $plain]
            ));
            $this->assertSame([[$named, $to], [$shared, $to]], array_map(
                static fn (array $r): array => [(int) $r['court_note_id'], (int) $r['mundane_id']],
                $this->pdo->query('SELECT court_note_id, mundane_id FROM ' . DB_PREFIX . "court_note_person WHERE court_note_id IN ({$named}, {$shared}) ORDER BY court_note_id, mundane_id")->fetchAll(PDO::FETCH_ASSOC)
            ));
        } finally {
            $p = DB_PREFIX;
            $this->pdo->exec("DELETE FROM {$p}court_note_person WHERE court_note_id IN (SELECT court_note_id FROM {$p}court_note WHERE court_id = {$court})");
            $this->pdo->exec("DELETE FROM {$p}court_award_artisan WHERE court_award_id IN (SELECT court_award_id FROM {$p}court_award WHERE court_id = {$court})");
            foreach (['court_note', 'court_award', 'court'] as $table) {
                $this->pdo->exec("DELETE FROM {$p}{$table} WHERE court_id = {$court}");
            }
        }
    }

    /** @param array<string, int|string> $row */
    private function insert(string $table, array $row): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES ('
            . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function fetch(string $table, int $id): array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "{$table} WHERE {$table}_id = {$id}")->fetch(PDO::FETCH_ASSOC);
    }
}
