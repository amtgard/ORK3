<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * MergePlayer keeps names on money: a Treasury entry's player and an inventory item's holder
 * follow the surviving record. The two tables are TEMPORARY copies made from the migrations.
 */
final class PlayerMergeTreasuryTest extends TestCase
{
    private const TABLES = ['treasury_entry', 'treasury_reconciliation', 'treasury_audit', 'inventory_item', 'inventory_audit'];

    private PlayerProfileFixture $fixture;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = PlayerProfileFixture::create();

        $sql = '';
        foreach (['2026-06-06-treasury', '2026-06-07-treasury-counterparty-player', '2026-06-07-inventory'] as $m) {
            $sql .= file_get_contents(ORK3_ROOT . "/db-migrations/$m.sql");
        }
        $sql = preg_replace('/^--.*$/m', '', str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql));
        $this->dropTables();
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->sql($statement);
        }
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->fixture)) {
            $this->dropTables();
            $this->fixture->cleanup();
        }
    }

    private function sql(string $sql): void
    {
        global $DB;
        $DB->Clear();
        $this->assertTrue($DB->ExecuteChecked($sql), "SQL failed: $sql");
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $t) {
            $this->sql('DROP TEMPORARY TABLE IF EXISTS ' . DB_PREFIX . $t);
        }
    }

    /** @return list<int> the column's values in id order */
    private function column(string $table, string $column): array
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet('SELECT ' . $column . ' AS n FROM ' . DB_PREFIX . $table . ' ORDER BY id');
        $out = [];
        while ($rs && $rs->Next()) {
            $out[] = (int)$rs->n;
        }
        return $out;
    }

    public function testMoneyAndInventoryFollowTheSurvivor(): void
    {
        $parkId = $this->fixture->firstParkId();
        $kingdomId = $this->fixture->kingdomIdForPark($parkId);
        $admin = $this->fixture->createPlayer($parkId, 'mrg-admin');
        $this->fixture->insertScopedAuth($admin['mundane_id'], $parkId, $kingdomId, 'admin');
        $from = $this->fixture->createPlayer($parkId, 'mrg-from')['mundane_id'];
        $to = $this->fixture->createPlayer($parkId, 'mrg-to')['mundane_id'];
        $other = $admin['mundane_id'];

        foreach ([$from, $to, $other, 0] as $player) {
            $this->sql('INSERT INTO ' . DB_PREFIX . "treasury_entry
                (owner_type, owner_id, entry_date, direction, amount, category, payment_method, counterparty_player_id, created_by, created_at)
                VALUES ('park', $parkId, '2026-03-05', 'credit', 6, 'dues', 'cash', $player, 1, NOW())");
            $this->sql('INSERT INTO ' . DB_PREFIX . "inventory_item
                (owner_type, owner_id, name, category, held_by_player_id, created_by, created_at)
                VALUES ('park', $parkId, 'Pavilion', 'tentage', $player, 1, NOW())");
        }

        $res = (new Player())->MergePlayer([
            'Token' => $admin['token'],
            'FromMundaneId' => $from,
            'ToMundaneId' => $to,
        ]);
        $this->assertSame(0, $res['Status'] ?? -1, json_encode($res));

        $this->assertSame([$to, $to, $other, 0], $this->column('treasury_entry', 'counterparty_player_id'));
        $this->assertSame([$to, $to, $other, 0], $this->column('inventory_item', 'held_by_player_id'));
    }
}
