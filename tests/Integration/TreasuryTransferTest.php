<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** What parks owe their kingdom, and the kingdom confirming what it received. */
final class TreasuryTransferTest extends TestCase
{
    use DuesTreasuryFixture;

    private mixed $realTransfer = null;
    private mixed $realDuesPayment = null;
    private int $nextDuesId = 1000;

    protected function setUp(): void
    {
        $this->setUpDues();
        $this->realTransfer = Ork3::$Lib->treasurytransfer ?? null;
        $this->realDuesPayment = Ork3::$Lib->duespayment ?? null;
        // The shared instances were built before these tables existed.
        Ork3::$Lib->treasurytransfer = new TreasuryTransfer();
        Ork3::$Lib->duespayment = new DuesPayment();
        $this->openLedger('park', 77, '2026-01-01', 100);
        $this->openLedger('kingdom', 7, '2026-01-01', 500);
    }

    protected function tearDown(): void
    {
        if ($this->realTransfer !== null) {
            Ork3::$Lib->treasurytransfer = $this->realTransfer;
        }
        if ($this->realDuesPayment !== null) {
            Ork3::$Lib->duespayment = $this->realDuesPayment;
        }
        $this->tearDownDues();
    }

    /* ---- What is owed ---- */

    public function testOwedIsSharesLessPayments(): void
    {
        $this->duesPaid(77, 12.0, 2.0);
        $this->duesPaid(77, 6.0, 1.0);

        $d = $this->parkOwed(77, 'park77');
        $this->assertTrue($d['InUse']);
        $this->assertSame(7, $d['KingdomId']);
        $this->assertSame('Kingdom Seven', $d['KingdomName']);
        $this->assertTrue($d['KingdomInUse']);
        $this->assertSame([0.0, false], [$d['SharePercent'], $d['ShareEnabled']]);
        $this->assertSame(6, $d['Period']);
        $this->assertSame('month', $d['PeriodType']);
        $this->assertSame(3.0, $d['Share']);
        $this->assertSame(0.0, $d['Sent']);
        $this->assertSame(3.0, $d['Owed']);
        $this->assertSame([], $d['Payments']);
    }

    public function testPartialExactAndOverPayment(): void
    {
        $this->duesPaid(77, 12.0, 3.0);

        $this->sent(77, 1.25);
        $this->assertSame(1.75, $this->parkOwed(77)['Owed']);
        $this->sent(77, 1.75);
        $this->assertSame(0.0, $this->parkOwed(77)['Owed']);
        $this->sent(77, 2.5);
        $d = $this->parkOwed(77);
        $this->assertSame(-2.5, $d['Owed']);
        $this->assertSame(5.5, $d['Sent']);
        $this->assertCount(3, $d['Payments']);
    }

    public function testRefundedAndVoidedDuesDropOut(): void
    {
        $this->duesPaid(77, 6.0, 1.0);
        $refunded = $this->duesPaid(77, 12.0, 2.0);
        $voided = $this->duesPaid(77, 18.0, 4.0);
        $this->assertSame(7.0, $this->parkOwed(77)['Share']);

        $refund = $this->entry('park', 77, 'debit', 'dues_refund', 12.0, '2026-03-02');
        $this->sql('UPDATE ' . DB_PREFIX . "dues_payment SET refund_entry_id = $refund WHERE entry_id = $refunded");
        $this->ok(Ork3::$Lib->treasury->DeleteEntry('park77', 'park', 77, $voided));
        $this->assertSame(1.0, $this->parkOwed(77)['Share']);

        // A voided refund was never paid back, so the share counts again.
        $this->ok(Ork3::$Lib->treasury->DeleteEntry('park77', 'park', 77, $refund));
        $this->assertSame(3.0, $this->parkOwed(77)['Share']);
    }

    public function testEntriesBeforeTheOpeningDontCount(): void
    {
        $this->duesPaid(77, 6.0, 1.0);
        $this->sent(77, 0.25, '2026-03-01');
        // The opening moves past everything already recorded.
        $this->sql('UPDATE ' . DB_PREFIX . "treasury_reconciliation SET as_of_date = '2026-04-01' WHERE owner_type = 'park'");

        $d = $this->parkOwed(77);
        $this->assertSame(0.0, $d['Share']);
        $this->assertSame(0.0, $d['Sent']);
        $this->assertSame([], $d['Payments']);
    }

    public function testAParkWithoutAnOpeningIsNotInUse(): void
    {
        $d = $this->parkOwed(78, 'park78');
        $this->assertFalse($d['InUse']);
        $this->assertSame(0.0, $d['Owed']);
        $this->assertSame([], $d['Payments']);
    }

    public function testKingdomSeesItsParksThatUseTreasury(): void
    {
        $this->openLedger('park', 88, '2026-01-01', 0);
        $this->duesPaid(77, 12.0, 2.0);
        $this->duesPaid(88, 12.0, 5.0);
        $id = $this->sent(77, 1.5, '2026-03-05', '1041');
        $this->sent(88, 1.0);

        $d = $this->kingdomOwed();
        $this->assertTrue($d['InUse']);
        // Low Ford has no opening balance; Far Watch is another kingdom's.
        $this->assertSame(
            [['ParkId' => 77, 'Name' => 'Iron Keep', 'Share' => 2.0, 'Sent' => 1.5, 'Owed' => 0.5]],
            $d['Parks']
        );
        $this->assertSame([[
            'EntryId' => $id, 'ParkId' => 77, 'ParkName' => 'Iron Keep', 'Date' => '2026-03-05', 'Amount' => 1.5,
            'Method' => 'check', 'MethodLabel' => 'Check', 'ReferenceNo' => '1041', 'State' => 'waiting',
            'ReceivedAmount' => null, 'ReceivedOn' => '',
        ]], $d['Payments']);
    }

    public function testAHandEnteredPaymentCountsAndIsListed(): void
    {
        $id = $this->entry('park', 77, 'debit', 'kingdom_dues', 9.0, '2026-02-10');

        $d = $this->parkOwed(77);
        $this->assertSame(9.0, $d['Sent']);
        $this->assertSame(-9.0, $d['Owed']);
        $this->assertSame($id, $d['Payments'][0]['EntryId']);
        $this->assertSame('waiting', $d['Payments'][0]['State']);
    }

    public function testOnlyTheOrgsOfficersSeeWhatIsOwed(): void
    {
        $lib = Ork3::$Lib->treasurytransfer;
        $this->refused($lib->GetParkOwed('park78', 77));
        $this->refused($lib->GetParkOwed('nobody', 77));
        $this->refused($lib->GetKingdomOwed('park77', 7));
        $this->ok($lib->GetParkOwed('king7', 77));
    }

    /* ---- Confirming ---- */

    public function testConfirmWithADifferentAmount(): void
    {
        $id = $this->sent(77, 10.0);
        $d = $this->ok($this->confirm($id, ['Amount' => '9.50']));
        $this->assertSame(-0.5, $d['Difference']);

        $entry = $this->row('treasury_entry', 'id', $d['EntryId']);
        $this->assertSame('kingdom', $entry['owner_type']);
        $this->assertSame(7, (int)$entry['owner_id']);
        $this->assertSame('credit', $entry['direction']);
        $this->assertSame('park_dues', $entry['category']);
        $this->assertSame(9.5, (float)$entry['amount']);
        $this->assertSame('2026-03-08', $entry['entry_date']);
        $this->assertSame('digital', $entry['payment_method']);
        $this->assertSame('TX-1', $entry['reference_no']);
        $this->assertSame('Dues from Iron Keep', $entry['description']);
        $this->assertSame('Iron Keep', $entry['counterparty']);

        // The ledger screen locks the receipt's type and category.
        $rows = $this->ok(Ork3::$Lib->treasury->GetLedger('king7', 'kingdom', 7))['Rows'];
        $this->assertSame([$d['EntryId']], array_column(array_filter($rows, fn ($r) => $r['ConfirmsPayment']), 'Id'));

        $p = $this->kingdomOwed()['Payments'][0];
        $this->assertSame('received', $p['State']);
        $this->assertSame(10.0, $p['Amount']);
        $this->assertSame(9.5, $p['ReceivedAmount']);
        $this->assertSame('2026-03-08', $p['ReceivedOn']);
        $this->assertSame('received', $this->parkOwed(77)['Payments'][0]['State']);
        // What the park sent is what it is credited with.
        $this->assertSame(10.0, $this->parkOwed(77)['Sent']);
    }

    public function testConfirmTwice(): void
    {
        $id = $this->sent(77, 10.0);
        $this->ok($this->confirm($id));
        $this->assertSame('This payment was already confirmed.', $this->refused($this->confirm($id)));
        $this->assertSame(1, $this->kingdomEntries());
        $this->assertSame(510.0, $this->kingdomBalance());
    }

    public function testConfirmingAgainAfterAVoidReusesTheEntry(): void
    {
        $id = $this->sent(77, 10.0);
        $first = $this->ok($this->confirm($id))['EntryId'];
        $this->ok(Ork3::$Lib->treasury->DeleteEntry('king7', 'kingdom', 7, $first));
        $p = $this->kingdomOwed()['Payments'][0];
        $this->assertSame('waiting', $p['State']);
        $this->assertNull($p['ReceivedAmount']);

        $d = $this->ok($this->confirm($id, ['Amount' => '8', 'Method' => 'cash', 'ReferenceNo' => '']));
        $this->assertSame($first, $d['EntryId']);
        $this->assertSame(-2.0, $d['Difference']);
        $this->assertSame(1, $this->kingdomEntries());
        $this->assertSame(508.0, $this->kingdomBalance());
        $entry = $this->row('treasury_entry', 'id', $first);
        $this->assertSame('cash', $entry['payment_method']);
        $this->assertSame('', (string)$entry['reference_no']);
    }

    public function testAVoidedReceiptFromBeforeTheKingdomsOpeningIsReplaced(): void
    {
        $id = $this->sent(77, 10.0);
        $first = $this->ok($this->confirm($id))['EntryId'];
        $this->ok(Ork3::$Lib->treasury->DeleteEntry('king7', 'kingdom', 7, $first));
        $this->sql('UPDATE ' . DB_PREFIX . "treasury_reconciliation SET as_of_date = '2026-04-01' WHERE owner_type = 'kingdom'");

        $second = $this->ok($this->confirm($id, ['ReceivedOn' => '2026-04-02']))['EntryId'];
        $this->assertNotSame($first, $second);
        $this->assertSame($second, $this->scalar('SELECT kingdom_entry_id AS n FROM ' . DB_PREFIX . 'treasury_transfer'));
        $this->assertSame(1, $this->scalar('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'treasury_transfer'));
        $this->assertSame(510.0, $this->kingdomBalance());
    }

    public function testTheParkCantVoidAfterConfirmation(): void
    {
        $id = $this->sent(77, 10.0);
        $this->ok($this->confirm($id));
        $this->assertStringContainsString(
            'kingdom confirmed',
            $this->refused(Ork3::$Lib->treasury->DeleteEntry('park77', 'park', 77, $id))
        );
    }

    public function testAnotherKingdomsParkIsRefused(): void
    {
        $this->openLedger('park', 88, '2026-01-01', 0);
        $id = $this->sent(88, 10.0);
        $this->assertSame('That payment was not found.', $this->refused($this->confirm($id)));
        $this->assertSame(0, $this->kingdomEntries());
    }

    public function testOnlyALiveParkPaymentCanBeConfirmed(): void
    {
        $voided = $this->sent(77, 10.0);
        $this->ok(Ork3::$Lib->treasury->DeleteEntry('park77', 'park', 77, $voided));
        $other = $this->entry('park', 77, 'debit', 'supplies', 4.0, '2026-03-05');
        foreach ([$voided, $other, 999999, 0] as $id) {
            $this->assertSame('That payment was not found.', $this->refused($this->confirm($id)));
        }
    }

    public function testAParkOfficerCantConfirm(): void
    {
        $id = $this->sent(77, 10.0);
        $this->refused($this->confirm($id, [], 'park77'));
        $this->assertSame(0, $this->kingdomEntries());
    }

    public function testConfirmingNeedsAKingdomOpening(): void
    {
        $id = $this->sent(77, 10.0);
        $this->sql('DELETE FROM ' . DB_PREFIX . "treasury_reconciliation WHERE owner_type = 'kingdom'");
        $this->assertStringContainsString('opening balance', $this->refused($this->confirm($id)));
        $this->assertSame(0, $this->kingdomEntries());
    }

    public function testTreasurysOwnRefusalsAreReturned(): void
    {
        $id = $this->sent(77, 10.0);
        $this->assertStringContainsString('greater than zero', $this->refused($this->confirm($id, ['Amount' => '0'])));
        $this->assertStringContainsString('greater than zero', $this->refused($this->confirm($id, ['Amount' => '9abc'])));
        $this->assertStringContainsString('Payment method', $this->refused($this->confirm($id, ['Method' => ''])));
        $this->assertStringContainsString('Invalid date', $this->refused($this->confirm($id, ['ReceivedOn' => ['x']])));
        $this->assertStringContainsString(
            'before your opening balance',
            $this->refused($this->confirm($id, ['ReceivedOn' => '2025-12-31']))
        );
        $this->assertSame(0, $this->kingdomEntries());
    }

    public function testNothingIsSavedWhenTheLinkCantBeWritten(): void
    {
        global $DB;
        $id = $this->sent(77, 10.0);
        $this->refuse('treasury_transfer', 'created_by <> 2');
        $this->refused($this->confirm($id));
        $this->assertSame(0, $this->kingdomEntries());
        $this->assertFalse((bool)$DB->InTrans());
    }

    public function testReceivedIsBetweenThePaymentAndToday(): void
    {
        $id = $this->sent(77, 10.0);
        foreach (['2026-03-04', date('Y-m-d', strtotime('+1 day'))] as $date) {
            $this->refused($this->confirm($id, ['ReceivedOn' => $date]));
        }
        $this->assertSame(0, $this->kingdomEntries());
        $this->ok($this->confirm($id, ['ReceivedOn' => '2026-03-05']));
    }

    public function testAPaymentBeforeTheParksOpeningCantBeConfirmed(): void
    {
        $id = $this->sent(77, 10.0);
        $this->sql('UPDATE ' . DB_PREFIX . "treasury_reconciliation SET as_of_date = '2026-04-01' WHERE owner_type = 'park'");
        $this->assertSame('That payment was not found.', $this->refused($this->confirm($id, ['ReceivedOn' => '2026-04-02'])));
        $this->assertSame(0, $this->kingdomEntries());
    }

    public function testAReceiptIsNotRestoredForAPaymentThatBecameSomethingElse(): void
    {
        $id = $this->sent(77, 10.0);
        $receipt = $this->ok($this->confirm($id))['EntryId'];
        $treasury = Ork3::$Lib->treasury;
        $this->ok($treasury->DeleteEntry('king7', 'kingdom', 7, $receipt));
        $seen = $this->ok($treasury->GetEntry('park77', 'park', 77, $id));
        $this->ok($treasury->SaveEntry('park77', ['category' => 'supplies', 'expected_version' => $seen['version']] + $seen));

        $this->refused($treasury->RestoreEntry('king7', 'kingdom', 7, $receipt));
        $this->assertSame(500.0, $this->kingdomBalance());
    }

    public function testAFailedReadIsNotNothingOwed(): void
    {
        $this->duesPaid(77, 6.0, 1.0);
        $lib = Ork3::$Lib->treasurytransfer;
        foreach (['/AS openings/', '/AS share/', '/AS kingdom_entry_id/'] as $pattern) {
            foreach ([fn () => $lib->GetKingdomOwed('king7', 7), fn () => $lib->GetParkOwed('park77', 77)] as $read) {
                $this->intercept($pattern);
                $response = $read();
                $this->assertSame(1, $this->stopIntercepting());
                $this->assertNotSame(0, $response['Status'], $pattern);
            }
        }
        $this->assertSame(1.0, $this->parkOwed(77)['Owed']);
    }

    public function testTheShareFollowsACorrectedAmount(): void
    {
        $this->shareOn(7, 25);
        $detail = $this->ok(Ork3::$Lib->duespayment->RecordDues('park77', ['LedgerType' => 'park', 'LedgerId' => 77,
            'RequestKey' => 'share-test-key', 'Confirm' => '', 'Rows' => [['MundaneId' => 501, 'DuesFrom' => '2026-03-01',
                'Months' => 12, 'Payment' => 'received', 'Amount' => '1.20', 'PaidOn' => '2026-03-05', 'Method' => 'cash']]]));
        $id = $detail['Recorded'][0]['EntryId'];
        $this->assertSame([0.3, 0.3], [$detail['Recorded'][0]['KingdomShare'], $this->parkOwed(77)['Share']]);
        // The stored rate applies to whatever the amount is corrected to.
        foreach ([[12, 3.0], [0.5, 0.13]] as [$amount, $share]) {
            $seen = $this->ok(Ork3::$Lib->treasury->GetEntry('park77', 'park', 77, $id));
            $this->ok(Ork3::$Lib->treasury->SaveEntry('park77', ['amount' => $amount, 'expected_version' => $seen['version']] + $seen));
            $this->assertSame($share, $this->parkOwed(77)['Share']);
        }
    }

    /* ---- Helpers ---- */

    private function entry(
        string $type,
        int $id,
        string $direction,
        string $category,
        float $amount,
        string $date,
        string $reference = ''
    ): int {
        $token = $type === 'kingdom' || $id === 88 ? 'king7' : "park$id";
        // No test officer covers park 88, so its rows go in directly.
        if ($id === 88) {
            $this->sql('INSERT INTO ' . DB_PREFIX . "treasury_entry
                (owner_type, owner_id, entry_date, direction, amount, category, payment_method, created_by, created_at)
                VALUES ('park', 88, '$date', '$direction', $amount, '$category', 'check', 9, NOW())");
            return $this->scalar('SELECT MAX(id) AS n FROM ' . DB_PREFIX . 'treasury_entry');
        }
        return (int)$this->ok(Ork3::$Lib->treasury->SaveEntry($token, [
            'owner_type' => $type, 'owner_id' => $id, 'entry_date' => $date, 'direction' => $direction,
            'amount' => $amount, 'category' => $category, 'payment_method' => 'check', 'reference_no' => $reference,
        ]))['Id'];
    }

    /** A park's Dues entry with its kingdom share, as recording dues leaves it. */
    private function duesPaid(int $park, float $amount, float $share): int
    {
        $entry = $this->entry('park', $park, 'credit', 'dues', $amount, '2026-03-01');
        $dues = $this->nextDuesId++;
        $this->sql('INSERT INTO ' . DB_PREFIX . "dues_payment (dues_id, entry_id, kingdom_share, created_by, created_at)
            VALUES ($dues, $entry, $share, 1, NOW())");
        return $entry;
    }

    /** A park's payment to the kingdom. */
    private function sent(int $park, float $amount, string $date = '2026-03-05', string $reference = ''): int
    {
        return $this->entry('park', $park, 'debit', 'kingdom_dues', $amount, $date, $reference);
    }

    private function confirm(int $entry_id, array $data = [], string $token = 'king7'): array
    {
        return Ork3::$Lib->treasurytransfer->ConfirmReceipt($token, 7, $data + [
            'EntryId' => (string)$entry_id, 'Amount' => '10', 'ReceivedOn' => '2026-03-08', 'Method' => 'digital',
            'ReferenceNo' => 'TX-1',
        ]);
    }

    private function parkOwed(int $park, string $token = 'king7'): array
    {
        return $this->ok(Ork3::$Lib->treasurytransfer->GetParkOwed($token, $park));
    }

    private function kingdomOwed(): array
    {
        return $this->ok(Ork3::$Lib->treasurytransfer->GetKingdomOwed('king7', 7));
    }

    private function kingdomEntries(): int
    {
        return $this->scalar('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . "treasury_entry WHERE owner_type = 'kingdom'");
    }

    private function kingdomBalance(): float
    {
        return (float)$this->ok(Ork3::$Lib->treasury->GetBalanceAsOf('king7', 'kingdom', 7, '2026-12-31'))['Balance'];
    }
}
