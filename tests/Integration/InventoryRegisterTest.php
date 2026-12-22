<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Inventory register: an officer can't silently undo another's change, undoing a restore
 * keeps the sale tied to its one Treasury entry, and a count is a change other pages see.
 *
 * Like TreasuryLedgerTest, the tables are TEMPORARY copies made from the migrations.
 */
final class InventoryRegisterTest extends TestCase
{
    private const TABLES = ['inventory_item', 'inventory_audit', 'treasury_entry', 'treasury_reconciliation', 'treasury_audit',
        'dues_payment', 'treasury_transfer'];
    private const ORG = 987654;
    private const OTHER_ORG = 987655;

    private Inventory $inventory;
    private mixed $realAuth = null;
    private mixed $realTreasury = null;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $sql = '';
        foreach (['2026-06-06-treasury', '2026-06-07-treasury-counterparty-player', '2026-06-07-inventory', '2026-12-22-dues-payment'] as $m) {
            $sql .= file_get_contents(ORK3_ROOT . "/db-migrations/$m.sql");
        }
        $sql = preg_replace('/^--.*$/m', '', str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql));
        $this->dropTables();
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->exec($statement);
        }

        $this->realAuth = Ork3::$Lib->authorization;
        Ork3::$Lib->authorization = new class () {
            public function IsAuthorized($token)
            {
                return $token === 'officer' ? 1 : 0;
            }

            public function HasAuthority($mundane_id, $type, $id, $role)
            {
                return in_array((int)$id, [987654, 987655], true);
            }
        };
        // RemoveItem posts sales through the shared Treasury, which was built before these tables existed.
        $this->realTreasury = Ork3::$Lib->treasury;
        Ork3::$Lib->treasury = new Treasury();
        $this->inventory = new Inventory();
    }

    protected function tearDown(): void
    {
        if ($this->realAuth !== null) {
            Ork3::$Lib->authorization = $this->realAuth;
            Ork3::$Lib->treasury = $this->realTreasury;
            $this->dropTables();
        }
    }

    private function exec(string $sql): void
    {
        global $DB;
        $DB->Clear();
        $DB->Execute($sql);
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $t) {
            $this->exec('DROP TEMPORARY TABLE IF EXISTS ' . DB_PREFIX . $t);
        }
    }

    private function scalar(string $sql): int
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet($sql);
        $this->assertTrue($rs->Next());
        return (int)$rs->n;
    }

    private function rowsIn(string $table): int
    {
        return $this->scalar('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . $table);
    }

    private function ok(array $response): array
    {
        $this->assertSame(0, $response['Status'], json_encode($response));
        return $response['Detail'];
    }

    private function save(array $change = [], int $org = self::ORG): array
    {
        return $this->inventory->SaveItem('officer', $change + ['owner_type' => 'park', 'owner_id' => $org, 'name' => 'Pavilion',
            'category' => 'tentage', 'quantity' => 2, 'condition' => 'good', 'unit_value' => 100, 'location' => 'Shed']);
    }

    private function add(array $change = [], int $org = self::ORG): int
    {
        return (int)$this->ok($this->save($change, $org))['Id'];
    }

    private function item(int $id): array
    {
        return $this->ok($this->inventory->GetItem('officer', 'park', self::ORG, $id));
    }

    private function hand(int $id, int $units, int $qty, array $change, string $version): array
    {
        return $this->inventory->HandOverItem('officer', 'park', self::ORG, $id, $units, $qty, $change, $version);
    }

    private function sell(int $id, array $extra = [], int $units = 0): array
    {
        return $this->inventory->RemoveItem('officer', 'park', self::ORG, $id, 'sold', '', $units, $extra + [
            'disposal_date' => '2026-02-01', 'disposal_value' => '80', 'disposed_to' => 'Bob']);
    }

    private function linkOf(int $id): int
    {
        return $this->scalar('SELECT treasury_entry_id AS n FROM ' . DB_PREFIX . "inventory_item WHERE id = $id");
    }

    private function rev(): string
    {
        return $this->ok($this->inventory->GetRevision('officer', 'park', self::ORG))['Rev'];
    }

    public function testAnEditBasedOnAnOldCopyCantUndoAHandOver(): void
    {
        $id = $this->add();
        $seen = $this->item($id)['version'];
        $rows = $this->ok($this->inventory->GetItems('officer', 'park', self::ORG))['Rows'];
        $this->assertSame($seen, $rows[0]['Version'], 'the list and the edit form agree on the version');
        $this->ok($this->hand($id, 2, 2, ['held_by' => 'Ann'], $seen));

        $stale = $this->save(['id' => $id, 'notes' => 'Patched', 'expected_version' => $seen]);
        $this->assertNotSame(0, $stale['Status']);
        $this->assertStringContainsString('Reload', $stale['Detail']);
        $this->assertNotSame(0, $this->save(['id' => $id, 'notes' => 'Patched'])['Status'], 'the version is required');
        $this->assertSame('Ann', $this->item($id)['held_by']);

        $fresh = ['id' => $id, 'notes' => 'Patched', 'held_by' => 'Ann', 'expected_version' => $this->item($id)['version']];
        $this->ok($this->save($fresh));
        $audits = $this->rowsIn('inventory_audit');
        $this->ok($this->save($fresh));   // a repeat after a lost answer
        $this->assertSame($audits, $this->rowsIn('inventory_audit'));
        $this->assertNotSame(0, $this->hand($id, 2, 2, ['held_by' => 'Cid'], $seen)['Status'], 'Hand to checks it as well');
    }

    public function testAHandOverCanBeUndoneOnceAndARepeatOffersNoUndo(): void
    {
        $id = $this->add();
        $seen = $this->item($id)['version'];
        $first = $this->ok($this->hand($id, 2, 2, ['held_by' => 'Ann'], $seen));
        $this->assertSame('', $first['Before']['held_by']);
        $audits = $this->rowsIn('inventory_audit');

        $repeat = $this->ok($this->hand($id, 2, 2, ['held_by' => 'Ann'], $seen));
        $this->assertArrayNotHasKey('Before', $repeat);
        $this->assertTrue($repeat['Unchanged']);
        $this->assertSame($audits, $this->rowsIn('inventory_audit'));

        $undo = ['held_by' => '', 'held_by_player_id' => 0, 'location' => 'Shed'];
        $this->ok($this->hand($id, 2, 2, $undo, $first['Version']));
        $this->assertSame('', $this->item($id)['held_by']);

        // Handing over part of a line still splits it, and a repeat is refused.
        $seen = $this->item($id)['version'];
        $part = $this->ok($this->hand($id, 1, 2, ['held_by' => 'Ann'], $seen));
        $this->assertNotSame($id, $part['Id']);
        $this->assertNotSame(0, $this->hand($id, 1, 2, ['held_by' => 'Ann'], $seen)['Status']);
        $this->assertSame(2, $this->rowsIn('inventory_item'));
    }

    public function testUndoingARestoreKeepsTheSaleOnItsTreasuryEntry(): void
    {
        $id = $this->add();
        $this->ok($this->sell($id, ['record_treasury' => '1', 'treasury_method' => 'cash']));
        $entry = $this->linkOf($id);
        $this->assertGreaterThan(0, $entry);
        $restored = $this->ok($this->inventory->RestoreItem('officer', 'park', self::ORG, $id));
        $this->assertSame($entry, $restored['TreasuryEntryId']);
        $this->assertSame(0, $this->linkOf($id));

        $relink = ['relink_treasury_entry_id' => $entry];
        $this->assertNotSame(0, $this->sell($id, ['relink_treasury_entry_id' => $entry + 1])['Status'], 'not its entry');
        $this->assertNotSame(0, $this->sell($id, $relink, 1)['Status'], 'only the whole line');
        $this->assertNotSame(0, $this->sell($id, $relink + ['record_treasury' => '1', 'treasury_method' => 'cash'])['Status']);
        $this->assertNotSame(0, $this->sell($this->add(), $relink)['Status'], 'never linked to that item');
        $this->assertNull($this->item($id)['removed_at']);

        $this->ok($this->sell($id, $relink));
        $this->assertSame($entry, $this->linkOf($id));
        $this->assertSame(1, $this->rowsIn('treasury_entry'));
    }

    public function testAnEntryOfAnotherOrgOrOnAnotherItemCantBeLinkedAgain(): void
    {
        $id = $this->add();
        $this->ok($this->sell($id, ['record_treasury' => '1', 'treasury_method' => 'cash']));
        $entry = $this->linkOf($id);
        $this->ok($this->inventory->RestoreItem('officer', 'park', self::ORG, $id));
        $relink = ['relink_treasury_entry_id' => $entry];

        $this->exec('UPDATE ' . DB_PREFIX . 'treasury_entry SET owner_id = ' . self::OTHER_ORG);
        $this->assertNotSame(0, $this->sell($id, $relink)['Status']);
        $this->exec('UPDATE ' . DB_PREFIX . 'treasury_entry SET owner_id = ' . self::ORG);

        $other = $this->add();
        $this->exec('UPDATE ' . DB_PREFIX . "inventory_item SET treasury_entry_id = $entry WHERE id = $other");
        $this->assertNotSame(0, $this->sell($id, $relink)['Status']);
        $this->assertNull($this->item($id)['removed_at']);
    }

    public function testASaleAndItsTreasuryEntryAreSavedTogetherOrNotAtAll(): void
    {
        $id = $this->add();
        // Treasury's own writes work; the item's audit row, written after them, does not.
        $this->exec('ALTER TABLE ' . DB_PREFIX . "inventory_audit ADD CONSTRAINT ck_test CHECK (action <> 'remove')");
        $this->assertNotSame(0, $this->sell($id, ['record_treasury' => '1', 'treasury_method' => 'cash'])['Status']);
        $this->assertSame(0, $this->rowsIn('treasury_entry'));
        $this->assertSame(0, $this->rowsIn('treasury_audit'));
        $this->assertNull($this->item($id)['removed_at']);

        // And the other way round: the Treasury half fails.
        $this->exec('ALTER TABLE ' . DB_PREFIX . 'inventory_audit DROP CONSTRAINT ck_test');
        $this->exec('ALTER TABLE ' . DB_PREFIX . "treasury_audit ADD CONSTRAINT ck_test CHECK (action <> 'create')");
        $this->assertNotSame(0, $this->sell($id, ['record_treasury' => '1', 'treasury_method' => 'cash'])['Status']);
        $this->assertSame(0, $this->rowsIn('treasury_entry'));
        $this->assertNull($this->item($id)['removed_at']);
    }

    public function testACountChangesTheRevisionButNotTheVersion(): void
    {
        $a = $this->add();
        $b = $this->add();
        $version = $this->item($a)['version'];
        $before = $this->rev();
        $this->ok($this->inventory->VerifyItems('officer', 'park', self::ORG, [$a]));
        $one = $this->rev();
        $this->assertNotSame($before, $one);
        $this->ok($this->inventory->VerifyItems('officer', 'park', self::ORG, [$b]));   // same second: the newest stamp doesn't move
        $this->assertNotSame($one, $this->rev());
        $this->assertSame($version, $this->item($a)['version'], 'a count must not block an open Edit dialog');
    }
}
