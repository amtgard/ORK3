<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * db-migrations/2026-12-22b-court-regalia-items-backfill.sql: released Court
 * Planner regalia (the court_award columns) becomes one unnamed item per line,
 * on every run, without ever looking at piece names.
 */
final class CourtRegaliaBackfillTest extends TestCase
{
    private const FILE = __DIR__ . '/../../db-migrations/2026-12-22b-court-regalia-items-backfill.sql';

    private RegaliaFixture $fixture;
    private int $court = 0;
    private int $park = 0;
    private int $wearer = 0;
    private int $maker = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = RegaliaFixture::create();
        $this->park = $this->fixture->firstParkId();
        $this->court = $this->fixture->addCourt($this->fixture->kingdomIdForPark($this->park), $this->park);
        $this->wearer = $this->fixture->addPlayer($this->park, 'wearer')['mundane_id'];
        $this->maker = $this->fixture->addPlayer($this->park, 'maker')['mundane_id'];
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function run_(): void
    {
        $sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(self::FILE));
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->assertNotFalse($this->fixture->pdo()->exec($statement), $statement);
        }
    }

    private function line(?int $maker, int $status): int
    {
        $id = $this->fixture->addCourtLine($this->court, $this->wearer);
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'court_award SET regalia_maker_id = ?, regalia_status = ? WHERE court_award_id = ?')
            ->execute([$maker, $status, $id]);

        return $id;
    }

    /** @return list<array{piece: string, maker_id: int, status: int}> */
    private function items(int $line): array
    {
        $rows = $this->fixture->pdo()
            ->query('SELECT piece, maker_id, status FROM ' . DB_PREFIX . 'court_regalia_item WHERE court_award_id = ' . $line . ' ORDER BY item_id')
            ->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => ['piece' => $r['piece'], 'maker_id' => (int) $r['maker_id'], 'status' => (int) $r['status']], $rows);
    }

    private static function item(int $maker, int $status): array
    {
        return ['piece' => 'other', 'maker_id' => $maker, 'status' => $status];
    }

    public function testEachReleasedStateBecomesTheRightItems(): void
    {
        $nothing = $this->line(null, Court::REGALIA_PENDING);
        $notNeeded = $this->line(null, Court::REGALIA_NOT_NEEDED);
        $withMaker = [];
        foreach ([Court::REGALIA_PENDING, Court::REGALIA_ASSIGNED, Court::REGALIA_COMPLETE, Court::REGALIA_IN_PROGRESS, Court::REGALIA_NOT_NEEDED] as $status) {
            $withMaker[$status] = $this->line($this->maker, $status);
        }
        $bare = [];
        foreach ([Court::REGALIA_ASSIGNED, Court::REGALIA_COMPLETE, Court::REGALIA_IN_PROGRESS] as $status) {
            $bare[$status] = $this->line(null, $status);
        }

        $this->run_();

        $this->assertSame([], $this->items($nothing));
        $this->assertSame([], $this->items($notNeeded));
        foreach ($withMaker as $status => $line) {
            $this->assertSame([self::item($this->maker, $status)], $this->items($line), "maker, status {$status}");
        }
        foreach ($bare as $status => $line) {
            $this->assertSame([self::item(0, $status)], $this->items($line), "no maker, status {$status}");
        }

        $count = $this->fixture->count('court_regalia_item', 'court_award_id IN (' . implode(',', [...$withMaker, ...$bare]) . ')');
        $this->run_();
        $this->assertSame($count, $this->fixture->count('court_regalia_item', 'court_award_id IN (' . implode(',', [...$withMaker, ...$bare]) . ')'));
        $this->assertSame([self::item($this->maker, Court::REGALIA_PENDING)], $this->items($withMaker[Court::REGALIA_PENDING]));
    }

    public function testAnOldCodeEditBetweenRunsIsPickedUp(): void
    {
        $line = $this->line($this->maker, Court::REGALIA_ASSIGNED);
        $this->run_();

        $other = $this->fixture->addPlayer($this->park, 'other')['mundane_id'];
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET regalia_maker_id = {$other}, regalia_status = 2 WHERE court_award_id = {$line}");
        $this->run_();

        $this->assertSame([self::item($other, 2)], $this->items($line));
    }

    public function testALineEmptiedByNewCodeStaysEmpty(): void
    {
        $line = $this->line($this->maker, Court::REGALIA_ASSIGNED);
        $this->run_();
        // What new code does when the last item is removed.
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "court_regalia_item WHERE court_award_id = {$line}");
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET regalia_maker_id = NULL, regalia_status = 0 WHERE court_award_id = {$line}");

        $this->run_();

        $this->assertSame([], $this->items($line));
    }

    public function testAnOpenSurcoatJobSurvives(): void
    {
        $line = $this->line($this->maker, Court::REGALIA_ASSIGNED);
        $this->fixture->pdo()->exec(
            'INSERT INTO ' . DB_PREFIX . "regalia_assignment (mundane_id, maker_id, piece, court_award_id, created_by, expires_at)
             VALUES ({$this->wearer}, {$this->maker}, 'surcoat', {$line}, {$this->maker}, NOW() + INTERVAL 1 MONTH)"
        );

        $this->run_();
        $this->run_();

        $this->assertSame(1, $this->fixture->count('regalia_assignment', "mundane_id = {$this->wearer} AND piece = 'surcoat' AND ended_at IS NULL"));
    }
}
