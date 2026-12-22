<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 11 migration: columns, index, and the idempotent backfill. */
final class BattleGameOrgMigrationTest extends TestCase
{
    use BattleGameFixture;

    private const FILE = __DIR__ . '/../../db-migrations/2026-12-18-battle-game-org-owned-games.sql';

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    /** The backfill statement, read from the migration file. */
    private function backfillSql(): string
    {
        $this->assertSame(1, preg_match('/^(UPDATE ork_battlegame SET owner_id[^;]*);/m', (string) file_get_contents(self::FILE), $m));
        return str_replace('ork_battlegame', DB_PREFIX . 'battlegame', $m[1]);
    }

    public function testColumnsAndIndexExist(): void
    {
        $cols = $this->pdo->query('SHOW COLUMNS FROM ' . DB_PREFIX . 'battlegame')->fetchAll(PDO::FETCH_ASSOC);
        $by = [];
        foreach ($cols as $c) {
            $by[$c['Field']] = $c;
        }
        $this->assertStringContainsString("enum('player','park','kingdom')", $by['owner_type']['Type']);
        $this->assertSame('player', $by['owner_type']['Default']);
        $this->assertSame('0', $by['owner_id']['Default']);
        $this->assertSame('YES', $by['updated_by']['Null']);
        $names = array_keys($by);
        $this->assertSame(array_search('owner_mundane_id', $names, true) + 1, array_search('owner_type', $names, true));
        $idx = $this->pdo->query("SHOW INDEX FROM " . DB_PREFIX . "battlegame WHERE Key_name = 'idx_owner_org'")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(['owner_type', 'owner_id', 'status', 'updated_at'], array_column($idx, 'Column_name'));
        $this->assertNotEmpty($this->pdo->query("SHOW INDEX FROM " . DB_PREFIX . "battlegame WHERE Key_name = 'idx_owner'")->fetchAll());
        $this->assertNotEmpty($this->pdo->query("SHOW INDEX FROM " . DB_PREFIX . "battlegame WHERE Key_name = 'idx_owner_created'")->fetchAll());
    }

    public function testBackfillIsIdempotentAndOnlyTouchesUnfilledPlayerRows(): void
    {
        $k = $this->kingdom('K');
        $a = $this->park($k, 'A');
        $u = $this->player('au', $a, $k);
        $legacy = $this->game($u, [], ['owner_id' => 0]);
        $filled = $this->game($u, [], ['owner_id' => $u]);
        $park   = $this->game($u, [], ['owner_type' => 'park', 'owner_id' => 0]);
        $parkOk = $this->game($u, [], ['owner_type' => 'park', 'owner_id' => $a]);
        $sql = $this->backfillSql();
        $before = $this->gameRow($park);
        for ($run = 1; $run <= 2; $run++) {
            $this->pdo->exec($sql);
            $this->assertSame($u, (int) $this->gameRow($legacy)['owner_id'], "run $run");
            $this->assertSame($u, (int) $this->gameRow($filled)['owner_id'], "run $run");
            $this->assertSame(0, (int) $this->gameRow($park)['owner_id'], "run $run: an org row is never touched");
            $this->assertSame($a, (int) $this->gameRow($parkOk)['owner_id'], "run $run");
        }
        $this->assertSame($before['owner_type'], $this->gameRow($park)['owner_type']);
        // The whole file runs again without error (ALTER ... IF NOT EXISTS), still leaving the data alone.
        $this->pdo->exec((string) file_get_contents(self::FILE));
        $this->assertSame($u, (int) $this->gameRow($legacy)['owner_id']);
        $this->assertSame($a, (int) $this->gameRow($parkOk)['owner_id']);
    }

    public function testValidateCoreDropsOwnerColumns(): void
    {
        [$clean] = BattleGameCatalog::validateCore(['title' => 'x', 'owner_type' => 'park', 'owner_id' => 9, 'updated_by' => 3, 'owner_mundane_id' => 5]);
        foreach (['owner_type', 'owner_id', 'updated_by', 'owner_mundane_id'] as $k) {
            $this->assertArrayNotHasKey($k, $clean);
        }
    }
}
