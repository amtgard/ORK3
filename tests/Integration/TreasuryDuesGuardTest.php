<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Treasury entries that a dues record, a refund or a confirmed kingdom payment points at:
 * what an officer may still change, void or restore, and what the ledger and statement say.
 */
final class TreasuryDuesGuardTest extends TestCase
{
    use DuesTreasuryFixture;

    private const DUES_LOCKED = "This entry is linked to a dues record, so its type, category and player can't change.";
    private const RECEIPT_LOCKED = "This entry is linked to a park's payment, so its type and category can't change.";
    private const CONFIRMED_LOCKED = 'The kingdom confirmed this payment, so only its description, method and reference can change.';

    protected function setUp(): void
    {
        $this->setUpDues();
    }

    protected function tearDown(): void
    {
        $this->tearDownDues();
    }

    /** @return array{0:string,1:string,2:int} token, owner_type, owner_id */
    private function ledgerOf(string $type): array
    {
        return $type === 'park' ? ['park77', 'park', 77] : ['king7', 'kingdom', 7];
    }

    private function save(string $type, array $data): array
    {
        [$token, $owner, $id] = $this->ledgerOf($type);
        return Ork3::$Lib->treasury->SaveEntry($token, $data + ['owner_type' => $owner, 'owner_id' => $id,
            'entry_date' => '2026-03-05', 'direction' => 'credit', 'amount' => 6, 'category' => 'dues',
            'payment_method' => 'cash']);
    }

    private function add(string $type, array $data = []): int
    {
        return (int)$this->ok($this->save($type, $data))['Id'];
    }

    private function entry(string $type, int $id): array
    {
        [$token, $owner, $org] = $this->ledgerOf($type);
        return $this->ok(Ork3::$Lib->treasury->GetEntry($token, $owner, $org, $id));
    }

    /** Save the entry as it stands with $change applied. */
    private function edit(string $type, int $id, array $change): array
    {
        $seen = $this->entry($type, $id);
        return $this->save($type, $change + ['expected_version' => $seen['version']] + $seen);
    }

    private function void(string $type, int $id): array
    {
        [$token, $owner, $org] = $this->ledgerOf($type);
        return Ork3::$Lib->treasury->DeleteEntry($token, $owner, $org, $id);
    }

    private function restore(string $type, int $id): array
    {
        [$token, $owner, $org] = $this->ledgerOf($type);
        return Ork3::$Lib->treasury->RestoreEntry($token, $owner, $org, $id);
    }

    private function live(int $id): bool
    {
        return $this->row('treasury_entry', 'id', $id)['deleted_at'] === null;
    }

    private function link(int $duesId, int $entryId, ?int $refundId = null): void
    {
        $this->sql('INSERT INTO ' . DB_PREFIX . "dues_payment (dues_id, entry_id, refund_entry_id, created_by, created_at)
            VALUES ($duesId, $entryId, " . ($refundId ?? 'NULL') . ', 1, NOW())');
    }

    /** A dues entry and its refund, both linked to dues record $duesId. */
    private function refunded(int $duesId = 1): array
    {
        $original = $this->add('park', ['counterparty_player_id' => 501]);
        $refund = $this->add('park', ['direction' => 'debit', 'category' => 'dues_refund', 'counterparty_player_id' => 501]);
        $this->link($duesId, $original, $refund);
        return [$original, $refund];
    }

    /** A park's payment and the kingdom's receipt for it. */
    private function confirmed(): array
    {
        $payment = $this->add('park', ['direction' => 'debit', 'category' => 'kingdom_dues']);
        $receipt = $this->add('kingdom', ['category' => 'park_dues']);
        $this->sql('INSERT INTO ' . DB_PREFIX . "treasury_transfer (park_entry_id, kingdom_entry_id, created_by, created_at)
            VALUES ($payment, $receipt, 2, NOW())");
        return [$payment, $receipt];
    }

    public function testEachKindOfLedgerHasItsOwnDuesCategories(): void
    {
        $park = Treasury::categoriesFor('park');
        $kingdom = Treasury::categoriesFor('kingdom');
        $this->assertArrayNotHasKey('park_dues', $park['income']);
        $this->assertSame('Dues sent to kingdom', $park['expense']['kingdom_dues']);
        $this->assertSame('Dues from parks', $kingdom['income']['park_dues']);
        $this->assertArrayNotHasKey('kingdom_dues', $kingdom['expense']);
        $this->assertSame('Dues refund', $park['expense']['dues_refund']);
        $this->assertSame('Dues refund', $kingdom['expense']['dues_refund']);

        $refusal = "That category isn't used in this ledger.";
        $this->assertSame($refusal, $this->refused($this->save('park', ['category' => 'park_dues'])));
        $this->assertSame($refusal, $this->refused($this->save('kingdom', ['category' => 'kingdom_dues', 'direction' => 'debit'])));
        $id = $this->add('park');
        $this->assertSame($refusal, $this->refused($this->edit('park', $id, ['category' => 'park_dues'])));
        $this->add('kingdom', ['category' => 'park_dues']);
        $this->add('kingdom', ['category' => 'dues_refund', 'direction' => 'debit']);
    }

    public function testAnUnlinkedEntryCanStillBeChangedVoidedAndRestored(): void
    {
        $id = $this->add('park', ['counterparty_player_id' => 501]);
        $this->ok($this->edit('park', $id, ['direction' => 'debit', 'category' => 'supplies', 'amount' => 9,
            'entry_date' => '2026-03-09', 'counterparty_player_id' => 502]));
        $this->ok($this->void('park', $id));
        $this->ok($this->restore('park', $id));
        $this->assertTrue($this->live($id));
    }

    public function testADuesEntryKeepsItsTypeCategoryAndPlayer(): void
    {
        $original = $this->add('park', ['counterparty_player_id' => 501]);
        $refund = $this->add('park', ['direction' => 'debit', 'category' => 'dues_refund', 'counterparty_player_id' => 501]);
        $this->link(1, $original, $refund);
        foreach ([$original, $refund] as $id) {
            $direction = $this->entry('park', $id)['direction'];
            foreach ([['direction' => $direction === 'credit' ? 'debit' : 'credit'], ['category' => 'donation'],
                ['counterparty_player_id' => 502], ['counterparty_player_id' => 0]] as $change) {
                $this->assertSame(self::DUES_LOCKED, $this->refused($this->edit('park', $id, $change)), json_encode($change));
            }
            $this->ok($this->edit('park', $id, ['amount' => 7, 'entry_date' => '2026-03-06', 'payment_method' => 'check',
                'description' => 'Dues', 'reference_no' => '12']));
        }
    }

    public function testAConfirmedPaymentOnlyTakesDescriptionMethodAndReference(): void
    {
        [$payment, $receipt] = $this->confirmed();
        foreach ([['amount' => 7], ['entry_date' => '2026-03-06'], ['direction' => 'credit'], ['category' => 'supplies']] as $change) {
            $this->assertSame(self::CONFIRMED_LOCKED, $this->refused($this->edit('park', $payment, $change)), json_encode($change));
        }
        $this->ok($this->edit('park', $payment, ['description' => 'Spring', 'payment_method' => 'check', 'reference_no' => '7']));

        foreach ([['direction' => 'debit'], ['category' => 'donation']] as $change) {
            $this->assertSame(self::RECEIPT_LOCKED, $this->refused($this->edit('kingdom', $receipt, $change)), json_encode($change));
        }
        // The kingdom records what actually arrived.
        $this->ok($this->edit('kingdom', $receipt, ['amount' => 5, 'entry_date' => '2026-03-07']));

        $this->assertSame(
            'The kingdom confirmed this payment. It has to void its entry first.',
            $this->refused($this->void('park', $payment))
        );
        $this->assertTrue($this->live($payment));

        $this->ok($this->void('kingdom', $receipt));
        $this->ok($this->edit('park', $payment, ['amount' => 8]));
        $this->ok($this->void('park', $payment));

        $this->assertSame(
            "The park voided or changed this payment, so it can't be restored here.",
            $this->refused($this->restore('kingdom', $receipt))
        );
        $this->assertFalse($this->live($receipt));
        $this->ok($this->restore('park', $payment));
        $this->ok($this->restore('kingdom', $receipt));
    }

    public function testRefundedDuesAreVoidedRefundFirstAndRestoredOriginalFirst(): void
    {
        [$original, $refund] = $this->refunded();
        $this->assertSame('These dues were refunded. Void the refund first.', $this->refused($this->void('park', $original)));
        $this->assertTrue($this->live($original));
        $this->ok($this->void('park', $refund));
        $this->ok($this->void('park', $original));

        $this->assertSame(
            'The dues entry this refunded is voided. Restore that one first.',
            $this->refused($this->restore('park', $refund))
        );
        $this->assertFalse($this->live($refund));
        $this->ok($this->restore('park', $original));
        $this->ok($this->restore('park', $refund));
    }

    public function testAnEntrySaysWhichFieldsItsLinksFix(): void
    {
        [$original, $refund] = $this->refunded();
        [$payment, $receipt] = $this->confirmed();
        $dues = ['Fields' => ['direction', 'category', 'counterparty_player_id'], 'Reason' => self::DUES_LOCKED];
        $this->assertSame($dues, $this->entry('park', $original)['locked']);
        $this->assertSame($dues, $this->entry('park', $refund)['locked']);
        $this->assertSame(
            ['Fields' => ['direction', 'category', 'entry_date', 'amount'], 'Reason' => self::CONFIRMED_LOCKED],
            $this->entry('park', $payment)['locked']
        );
        $this->assertSame(
            ['Fields' => ['direction', 'category'], 'Reason' => self::RECEIPT_LOCKED],
            $this->entry('kingdom', $receipt)['locked']
        );
        $this->assertSame(['Fields' => [], 'Reason' => ''], $this->entry('park', $this->add('park'))['locked']);
    }

    public function testNothingChangesWhenTheLinksCantBeRead(): void
    {
        $id = $this->add('park');
        $gone = $this->add('park');
        $this->ok($this->void('park', $gone));
        $seen = $this->entry('park', $id);
        $this->sql('DROP TEMPORARY TABLE ' . DB_PREFIX . 'dues_payment');
        $this->refused(Ork3::$Lib->treasury->GetEntry('park77', 'park', 77, $id));
        $this->refused($this->save('park', ['expected_version' => $seen['version'], 'amount' => 9] + $seen));
        $this->refused($this->void('park', $id));
        $this->refused($this->restore('park', $gone));
        $this->assertSame('6.00', $this->row('treasury_entry', 'id', $id)['amount']);
        $this->assertTrue($this->live($id));
        $this->assertFalse($this->live($gone));
    }

    private function ledger(string $type): array
    {
        [$token, $owner, $org] = $this->ledgerOf($type);
        return array_column($this->ok(Ork3::$Lib->treasury->GetLedger($token, $owner, $org, ['per' => 100]))['Rows'], null, 'Id');
    }

    private function flags(array $row): array
    {
        return [$row['DuesId'], $row['DuesRevoked'], $row['RefundOf'], $row['Refunded'], $row['Received']];
    }

    public function testLedgerRowsSayWhatTheyAreLinkedTo(): void
    {
        $this->sql('INSERT INTO ' . DB_PREFIX . "dues (dues_id, mundane_id, kingdom_id, park_id, created_by, terms, revoked)
            VALUES (1, 501, 7, 77, 1, 1, 0), (2, 502, 7, 77, 1, 1, 1)");
        [$original, $refund] = $this->refunded(1);
        $revoked = $this->add('park', ['counterparty_player_id' => 502]);
        $this->link(2, $revoked);
        [$payment, $receipt] = $this->confirmed();
        $plain = $this->add('park');

        $rows = $this->ledger('park');
        $this->assertCount(5, $rows);
        $this->assertSame([1, false, 0, true, false], $this->flags($rows[$original]));
        $this->assertSame([0, false, 1, false, false], $this->flags($rows[$refund]));
        $this->assertSame([2, true, 0, false, false], $this->flags($rows[$revoked]));
        $this->assertSame([0, false, 0, false, true], $this->flags($rows[$payment]));
        $this->assertSame([0, false, 0, false, false], $this->flags($rows[$plain]));
        $this->assertSame([0, false, 0, false, false], $this->flags($this->ledger('kingdom')[$receipt]));

        $this->ok($this->void('park', $refund));
        $this->ok($this->void('kingdom', $receipt));
        $rows = $this->ledger('park');
        $this->assertFalse($rows[$original]['Refunded']);
        $this->assertFalse($rows[$payment]['Received']);
    }

    public function testTheStatementDoesNotNamePlayersBehindVoidedDues(): void
    {
        $dues = $this->add('park', ['counterparty' => 'Aldric', 'counterparty_player_id' => 501]);
        $refund = $this->add('park', ['direction' => 'debit', 'category' => 'dues_refund', 'counterparty' => 'Aldric',
            'counterparty_player_id' => 501]);
        $typed = $this->add('park', ['counterparty' => 'Gate takings']);
        $other = $this->add('park', ['category' => 'donation', 'counterparty' => 'Bera', 'counterparty_player_id' => 502]);
        foreach ([$dues, $refund, $typed, $other] as $id) {
            $this->ok($this->void('park', $id));
        }
        $s = $this->ok(Ork3::$Lib->treasury->GetStatement('park77', 'park', 77, '2026-03-01', '2026-03-31'));
        $this->assertSame(
            [$dues => 'A player', $refund => 'A player', $typed => 'Gate takings', $other => 'Bera'],
            array_column($s['Voided'], 'Counterparty', 'Id')
        );
    }

    public function testALedgerThatCannotBeReadIsNotEmpty(): void
    {
        $this->add('park');
        $this->intercept('/ORDER BY e\.entry_date ASC/');
        $response = Ork3::$Lib->treasury->GetLedger('park77', 'park', 77);
        $this->assertSame(1, $this->stopIntercepting());
        $this->assertNotSame(0, $response['Status']);
        $this->assertCount(1, $this->ledger('park'));
    }

    public function testTheOtherEntryIsLockedBeforeItsStateDecides(): void
    {
        [$original, $refund] = $this->refunded();
        [$payment, $receipt] = $this->confirmed();
        $locks = function (int $id, callable $act): void {
            $this->intercept("/treasury_entry WHERE id=$id LIMIT 1 FOR UPDATE/", fn () => null);
            $act();
            $this->assertSame(1, $this->stopIntercepting(), "entry $id was not locked");
        };
        $locks($refund, fn () => $this->refused($this->void('park', $original)));
        $locks($receipt, fn () => $this->refused($this->void('park', $payment)));
        $this->ok($this->void('park', $refund));
        $this->ok($this->void('kingdom', $receipt));
        $locks($original, fn () => $this->ok($this->restore('park', $refund)));
        $locks($payment, fn () => $this->ok($this->restore('kingdom', $receipt)));
    }
}
