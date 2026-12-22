<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Treasury ledger: voided entries never move a balance, a void can be undone, the
 * audit trail tells the two apart, and the term-end statement adds up.
 *
 * The treasury tables are created as TEMPORARY tables from their migrations, so the
 * test neither needs them deployed nor leaves anything behind.
 */
final class TreasuryLedgerTest extends TestCase
{
    private const TABLES = ['treasury_entry', 'treasury_reconciliation', 'treasury_audit', 'dues_payment', 'treasury_transfer'];
    private const ORG = 987654;

    private Treasury $treasury;
    private mixed $realAuth = null;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $sql = file_get_contents(ORK3_ROOT . '/db-migrations/2026-06-06-treasury.sql')
            . file_get_contents(ORK3_ROOT . '/db-migrations/2026-06-07-treasury-counterparty-player.sql')
            . file_get_contents(ORK3_ROOT . '/db-migrations/2026-12-22-dues-payment.sql');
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
                return (int)$id === 987654;
            }
        };
        $this->treasury = new Treasury();
    }

    protected function tearDown(): void
    {
        if ($this->realAuth !== null) {
            Ork3::$Lib->authorization = $this->realAuth;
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

    private function open(string $date, float $balance): void
    {
        $this->ok($this->treasury->SaveReconciliation('officer', [
            'owner_type' => 'park', 'owner_id' => self::ORG, 'as_of_date' => $date, 'actual_balance' => $balance,
        ]));
    }

    private function add(string $date, string $dir, float $amount, string $category, array $extra = []): int
    {
        return (int)$this->ok($this->treasury->SaveEntry('officer', $extra + [
            'owner_type' => 'park', 'owner_id' => self::ORG, 'entry_date' => $date, 'direction' => $dir,
            'amount' => $amount, 'category' => $category, 'payment_method' => 'cash',
        ]))['Id'];
    }

    private function void(int $id): void
    {
        $r = $this->treasury->DeleteEntry('officer', 'park', self::ORG, $id);
        $this->assertSame(0, $r['Status']);
    }

    private function ledger(array $filters = []): array
    {
        return $this->ok($this->treasury->GetLedger('officer', 'park', self::ORG, $filters + ['per' => 1000]));
    }

    private function ok(array $response): array
    {
        $this->assertSame(0, $response['Status'], json_encode($response));
        return $response['Detail'];
    }

    public function testVoidedRowsAreHiddenUnlessAskedForAndNeverCount(): void
    {
        $this->open('2026-01-01', 100);
        $this->add('2026-01-05', 'credit', 50, 'dues');
        $gone = $this->add('2026-01-06', 'debit', 20, 'supplies');
        $last = $this->add('2026-01-07', 'debit', 10, 'supplies');
        $this->void($gone);

        $plain = $this->ledger();
        $this->assertNotContains($gone, array_column($plain['Rows'], 'Id'));
        $this->assertSame(1, $plain['VoidedCount']);

        $all = $this->ledger(['include_deleted' => true]);
        $rows = array_column($all['Rows'], null, 'Id');
        $this->assertCount(3, $rows);
        $this->assertTrue($rows[$gone]['Voided']);
        $this->assertNull($rows[$gone]['RunningBalance']);
        $this->assertSame(140.0, $rows[$last]['RunningBalance']);
        $this->assertSame(50.0, $all['TotalIn']);
        $this->assertSame(10.0, $all['TotalOut']);
        $this->assertSame(140.0, $all['CurrentBalance']);
        $this->assertSame(100.0, $all['OpeningBalance']);
        $this->assertSame('2026-01-01', $all['OpeningDate']);
    }

    public function testFiltersNarrowRowsAndTotalsButNotRunningBalances(): void
    {
        $this->open('2026-01-01', 100);
        $this->add('2026-01-05', 'credit', 50, 'dues');
        $this->add('2026-01-06', 'debit', 20, 'supplies', ['description' => 'Foam and TAPE']);

        $d = $this->ledger(['q' => 'tape']);
        $this->assertCount(1, $d['Rows']);
        $this->assertSame(130.0, $d['Rows'][0]['RunningBalance']);
        $this->assertSame(0.0, $d['TotalIn']);
        $this->assertSame(20.0, $d['TotalOut']);
        $this->assertSame(100.0, $d['OpeningBalance']);
        $this->assertCount(1, $this->ledger(['q' => '50.00'])['Rows']);
        $this->assertCount(1, $this->ledger(['q' => 'Dues'])['Rows']);
    }

    public function testRestoreUndoesAVoidAndTheHistorySaysSo(): void
    {
        $id = $this->add('2026-01-05', 'credit', 50, 'dues');
        $this->assertNotSame(0, $this->treasury->RestoreEntry('officer', 'park', self::ORG, $id)['Status']);
        $this->void($id);
        $this->assertSame(0.0, $this->ledger()['CurrentBalance']);
        $this->ok($this->treasury->RestoreEntry('officer', 'park', self::ORG, $id));
        $this->assertSame(50.0, $this->ledger()['CurrentBalance']);

        $h = $this->ok($this->treasury->GetEntryHistory('officer', 'park', self::ORG, $id));
        $this->assertSame(['create', 'delete', 'restore'], array_column($h['Rows'], 'Action'));
    }

    public function testRestoreRefusesAnEntryDatedBeforeTheOpeningBalance(): void
    {
        $id = $this->add('2026-01-05', 'credit', 50, 'dues');
        $this->void($id);
        $this->open('2026-02-01', 10);
        $this->assertNotSame(0, $this->treasury->RestoreEntry('officer', 'park', self::ORG, $id)['Status']);
    }

    public function testDatesBeforeTheOpeningBalanceAndImpossibleDatesAreRefused(): void
    {
        $this->open('2026-02-01', 10);
        $base = ['owner_type' => 'park', 'owner_id' => self::ORG];
        foreach (['2026-01-31', '2026-02-31'] as $date) {
            $entry = $this->treasury->SaveEntry('officer', $base + ['entry_date' => $date, 'direction' => 'credit',
                'amount' => 5, 'category' => 'dues', 'payment_method' => 'cash']);
            $this->assertNotSame(0, $entry['Status']);
            $recon = $this->treasury->SaveReconciliation('officer', $base + ['as_of_date' => $date, 'actual_balance' => 10]);
            $this->assertNotSame(0, $recon['Status']);
        }
    }

    public function testNewMethodsRefuseCallersWithoutAuthorityOverTheOrg(): void
    {
        $id = $this->add('2026-01-05', 'credit', 50, 'dues');
        $refused = NoAuthorization()['Status'];
        foreach ([['nobody', self::ORG], ['officer', 5]] as [$token, $org]) {
            $this->assertSame($refused, $this->treasury->RestoreEntry($token, 'park', $org, $id)['Status']);
            $this->assertSame($refused, $this->treasury->GetEntryHistory($token, 'park', $org, $id)['Status']);
            $this->assertSame($refused, $this->treasury->GetStatement($token, 'park', $org, '2026-01-01', '2026-02-01')['Status']);
        }
        // Same numeric id, other org type: not this org's entry.
        $this->assertNotSame(0, $this->treasury->GetEntryHistory('officer', 'kingdom', self::ORG, $id)['Status']);
        $this->assertNotSame(0, $this->treasury->RestoreEntry('officer', 'kingdom', self::ORG, $id)['Status']);
    }

    public function testStatementCarriesTheEarlierBalanceAndAddsUp(): void
    {
        $this->open('2026-01-01', 100);
        $this->add('2026-01-05', 'credit', 50, 'dues');
        $this->add('2026-02-05', 'credit', 30, 'donation');
        $this->add('2026-02-06', 'credit', 40, 'dues');
        $this->add('2026-02-07', 'debit', 25, 'supplies');
        $this->add('2026-03-01', 'debit', 5, 'supplies');
        $void = $this->add('2026-02-08', 'debit', 7, 'equipment');
        $this->void($void);
        $this->ok($this->treasury->SaveReconciliation('officer', ['owner_type' => 'park', 'owner_id' => self::ORG,
            'as_of_date' => '2026-02-20', 'actual_balance' => 190, 'explanation' => 'Miscounted cash box']));

        $s = $this->ok($this->treasury->GetStatement('officer', 'park', self::ORG, '2026-02-01', '2026-02-28'));
        $this->assertSame(150.0, $s['OpeningBalance']);
        $this->assertSame(70.0, $s['TotalIn']);
        $this->assertSame(25.0, $s['TotalOut']);
        $this->assertSame(195.0, $s['ClosingBalance']);
        $this->assertSame(3, $s['EntryCount']);
        $this->assertSame(['Dues', 'Donation'], array_column($s['InByCategory'], 'Label'));
        $this->assertSame(['Miscounted cash box'], array_column($s['Reconciliations'], 'Explanation'));
        $this->assertSame([$void], array_column($s['Voided'], 'Id'));

        // A period reaching back past the opening balance starts at it.
        $early = $this->ok($this->treasury->GetStatement('officer', 'park', self::ORG, '2025-06-01', '2026-01-31'));
        $this->assertSame('2026-01-01', $early['From']);
        $this->assertSame(100.0, $early['OpeningBalance']);
        $this->assertSame(150.0, $early['ClosingBalance']);

        foreach ([['2025-01-01', '2025-12-31'], ['2026-02-02', '2026-02-01'], ["2026-01-01' OR 1=1", '2026-02-01']] as [$f, $t]) {
            $this->assertNotSame(0, $this->treasury->GetStatement('officer', 'park', self::ORG, $f, $t)['Status']);
        }
    }

    private function recon(string $method, string $date, mixed $balance, array $extra = []): array
    {
        return $this->treasury->$method('officer', $extra + ['owner_type' => 'park', 'owner_id' => self::ORG,
            'as_of_date' => $date, 'actual_balance' => $balance]);
    }

    private function openingRow(): array
    {
        $rows = $this->ok($this->treasury->GetReconciliations('officer', 'park', self::ORG))['Rows'];
        $open = array_values(array_filter($rows, fn ($r) => $r['IsOpening'] === 1));
        $this->assertCount(1, $open);
        return $open[0];
    }

    private function edit(int $id, string $version, array $change = []): array
    {
        return $this->treasury->SaveEntry('officer', $change + ['id' => $id, 'expected_version' => $version,
            'owner_type' => 'park', 'owner_id' => self::ORG, 'entry_date' => '2026-01-05', 'direction' => 'credit',
            'amount' => 50, 'category' => 'dues', 'payment_method' => 'cash']);
    }

    private function entry(int $id): array
    {
        return $this->ok($this->treasury->GetEntry('officer', 'park', self::ORG, $id));
    }

    /** Make the database refuse some writes to a table from here on, the way a real failure would: silently. */
    private function refuse(string $table, string $unless): void
    {
        $this->exec('ALTER TABLE ' . DB_PREFIX . $table . " ADD CONSTRAINT ck_test CHECK ($unless)");
    }

    private function rowsIn(string $table): int
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . $table);
        $this->assertTrue($rs->Next());
        return (int)$rs->n;
    }

    public function testAnOpeningThatDropsEntriesNeedsConfirmationAndCountsItsOwnDay(): void
    {
        $this->add('2026-01-05', 'credit', 50, 'dues');
        $this->add('2026-01-09', 'debit', 5, 'supplies');
        $this->void($this->add('2026-01-06', 'credit', 7, 'dues'));   // voided: never counted, so not reported
        $this->add('2026-01-10', 'credit', 20, 'dues');

        $ask = $this->recon('SaveReconciliation', '2026-01-10', 100);
        $this->assertNotSame(0, $ask['Status']);
        $this->assertTrue($ask['Detail']['NeedsConfirm']);
        $this->assertSame(2, $ask['Detail']['Dropped']);
        $this->assertStringContainsString('2 entries', $ask['Detail']['Message']);
        $this->assertSame(0, $this->rowsIn('treasury_reconciliation'));
        $this->assertSame(65.0, $this->ledger()['CurrentBalance']);

        // The acknowledgement is for these numbers only.
        $this->add('2026-01-08', 'credit', 1, 'dues');
        $again = $this->recon('SaveReconciliation', '2026-01-10', 100, ['confirm' => $ask['Detail']['ConfirmKey']]);
        $this->assertSame(3, $again['Detail']['Dropped']);

        $this->ok($this->recon('SaveReconciliation', '2026-01-10', 100, ['confirm' => $again['Detail']['ConfirmKey']]));
        $this->assertSame(120.0, $this->ledger()['CurrentBalance']);
    }

    public function testBalancesAreBoundedNumericAndNotInTheFuture(): void
    {
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        foreach ([[$tomorrow, 5], ['2026-01-01', 1e10], ['2026-01-01', -1e10], ['2026-01-01', 'abc'], ['2026-01-01', '']] as [$d, $b]) {
            $this->assertNotSame(0, $this->recon('SaveReconciliation', $d, $b)['Status']);
        }
        $this->open('2026-01-01', -9999999999.99);
        $id = $this->openingRow()['Id'];
        $this->assertNotSame(0, $this->recon('EditOpeningBalance', $tomorrow, 5, ['expected_id' => $id, 'explanation' => 'x'])['Status']);
        $this->assertNotSame(0, $this->recon('SaveReconciliation', '2026-01-02', 5, ['set_opening' => true, 'explanation' => 'x'])['Status']);
    }

    public function testTheOpeningCanBeCorrectedAndKeepsWhatItReplaced(): void
    {
        $this->open('2026-01-10', 100);
        $this->add('2026-01-10', 'credit', 20, 'dues');
        $this->add('2026-01-15', 'credit', 3, 'dues');
        $first = $this->openingRow();
        $rev = $this->treasury->GetRevision('officer', 'park', self::ORG)['Detail']['Rev'];
        $why = ['expected_id' => $first['Id'], 'explanation' => 'Miscounted'];

        $this->assertNotSame(0, $this->recon('EditOpeningBalance', '2026-01-10', 110, ['expected_id' => $first['Id']])['Status'], 'needs a reason');
        $this->assertNotSame(0, $this->recon('EditOpeningBalance', '2026-01-10', 100, $why)['Status'], 'nothing changed');
        $this->ok($this->recon('EditOpeningBalance', '2026-01-10', 110, $why));
        $this->assertSame(133.0, $this->ledger()['CurrentBalance']);
        $row = $this->openingRow();
        $this->assertSame('Changed from $100.00 on Jan 10, 2026. Miscounted', $row['Explanation']);
        $this->assertSame(2, $this->rowsIn('treasury_reconciliation'));
        $this->assertNotSame($rev, $this->treasury->GetRevision('officer', 'park', self::ORG)['Detail']['Rev']);
        $this->assertNotSame(0, $this->recon('EditOpeningBalance', '2026-01-10', 90, $why)['Status'], 'based on the old row');

        // Later: one entry drops out. Back again: it returns. Both are asked about.
        $why['expected_id'] = $row['Id'];
        $ask = $this->recon('EditOpeningBalance', '2026-01-12', 110, $why)['Detail'];
        $this->assertSame([1, 0], [$ask['Dropped'], $ask['Returned']]);
        $this->assertSame($row['Id'], $this->openingRow()['Id']);
        $this->ok($this->recon('EditOpeningBalance', '2026-01-12', 110, $why + ['confirm' => $ask['ConfirmKey']]));
        $this->assertSame(113.0, $this->ledger()['CurrentBalance']);
        $why['expected_id'] = $this->openingRow()['Id'];
        $ask = $this->recon('EditOpeningBalance', '2026-01-10', 110, $why)['Detail'];
        $this->assertSame([0, 1], [$ask['Dropped'], $ask['Returned']]);

        $refused = NoAuthorization()['Status'];
        $this->assertSame($refused, $this->treasury->EditOpeningBalance('nobody', ['owner_type' => 'park', 'owner_id' => self::ORG])['Status']);
        $this->assertSame($refused, $this->treasury->EditOpeningBalance('officer', ['owner_type' => 'park', 'owner_id' => 5])['Status']);
    }

    public function testAnEditBasedOnAnOldCopyIsRefused(): void
    {
        $id = $this->add('2026-01-05', 'credit', 50, 'dues');
        $seen = $this->entry($id)['version'];
        // Both edits land within the same second, which updated_at could not tell apart.
        $this->ok($this->edit($id, $seen, ['description' => 'Theirs']));
        $stale = $this->edit($id, $seen, ['description' => 'Mine']);
        $this->assertNotSame(0, $stale['Status']);
        $this->assertStringContainsString('Reload', $stale['Detail']);
        $this->assertNotSame(0, $this->edit($id, '', ['description' => 'Mine'])['Status']);
        $this->assertSame('Theirs', $this->entry($id)['description']);

        // A repeat of the save that did land is not a conflict, and is not logged twice.
        $this->ok($this->edit($id, $seen, ['description' => 'Theirs']));
        $this->assertSame(2, $this->rowsIn('treasury_audit'));
        $this->ok($this->edit($id, $this->entry($id)['version'], ['description' => 'Mine']));
    }

    public function testAFailedUpdateIsNotReportedAsSaved(): void
    {
        $id = $this->add('2026-01-05', 'credit', 50, 'dues');
        $this->refuse('treasury_entry', "deleted_at IS NULL AND payment_method <> 'check' AND COALESCE(reference_no,'') <> 'x'");
        $v = $this->entry($id)['version'];
        $this->assertNotSame(0, $this->edit($id, $v, ['payment_method' => 'check'])['Status']);
        $this->assertNotSame(0, $this->edit($id, $v, ['reference_no' => 'x'])['Status']);
        $this->assertNotSame(0, $this->treasury->DeleteEntry('officer', 'park', self::ORG, $id)['Status']);
        $this->assertSame($v, $this->entry($id)['version']);
        $this->assertSame(1, $this->rowsIn('treasury_audit'));
    }

    public function testNothingIsSavedWhenItsAuditRowIsNot(): void
    {
        $id = $this->add('2026-01-05', 'credit', 50, 'dues');
        $gone = $this->add('2026-01-06', 'credit', 9, 'dues');
        $this->void($gone);
        $this->exec('UPDATE ' . DB_PREFIX . 'treasury_audit SET changed_by = 0');
        $this->refuse('treasury_audit', 'changed_by = 0');   // every new row is by officer 1
        $v = $this->entry($id)['version'];
        $this->assertNotSame(0, $this->treasury->DeleteEntry('officer', 'park', self::ORG, $id)['Status']);
        $this->assertNotSame(0, $this->treasury->RestoreEntry('officer', 'park', self::ORG, $gone)['Status']);
        $this->assertNotSame(0, $this->edit($id, $v, ['amount' => 60])['Status']);
        $this->assertSame($v, $this->entry($id)['version']);
        $this->assertSame(50.0, $this->ledger()['CurrentBalance']);
    }

    public function testAFailedReconciliationIsNotReportedAsSaved(): void
    {
        $this->open('2026-01-01', 100);
        $this->refuse('treasury_reconciliation', 'actual_balance = 100');
        $this->assertNotSame(0, $this->recon('SaveReconciliation', '2026-01-02', 90, ['explanation' => 'Short'])['Status']);
        // The old opening must survive a replacement that could not be written.
        $id = $this->openingRow()['Id'];
        $this->assertNotSame(0, $this->recon('EditOpeningBalance', '2026-01-01', 90, ['expected_id' => $id, 'explanation' => 'x'])['Status']);
        $this->assertSame($id, $this->openingRow()['Id']);
    }

    public function testLedgerRowsCarryOnScreenLabels(): void
    {
        $this->add('2026-01-05', 'debit', 50, 'site_rental', ['payment_method' => 'digital']);
        $r = $this->ledger()['Rows'][0];
        $this->assertSame(['Site / Rental', 'Money out', 'Digital'], [$r['CategoryLabel'], $r['DirectionLabel'], $r['PaymentMethodLabel']]);
    }
}
