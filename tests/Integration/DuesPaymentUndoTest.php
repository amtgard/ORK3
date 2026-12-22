<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Undoing dues or their money: revoke, void, restore and "keep as is", each leaving the dues row,
 * the Treasury entry and the link saying the same thing.
 */
final class DuesPaymentUndoTest extends TestCase
{
    use DuesTreasuryFixture;

    private const ALREADY = 'These dues are already revoked.';
    private const CANT_CHANGE = "You can't change that treasury. Choose to leave the money as it is.";
    private const VOIDED_REFUND = 'An earlier refund was voided. Restore it in the ledger instead.';
    private const NOT_LINKED = "This entry isn't linked to dues.";
    private const REFUNDED = 'These dues were refunded. Void the refund first.';
    private const NOTHING = 'There is nothing to settle here.';

    private mixed $realDuesPayment = null;
    private int $keys = 0;

    protected function setUp(): void
    {
        $this->setUpDues();
        $this->realDuesPayment = Ork3::$Lib->duespayment ?? null;
        // The shared instance was built before these tables existed.
        Ork3::$Lib->duespayment = new DuesPayment();
        $this->openLedger('park', 77, '2026-01-01', 100);
    }

    protected function tearDown(): void
    {
        if ($this->realDuesPayment !== null) {
            Ork3::$Lib->duespayment = $this->realDuesPayment;
        }
        $this->tearDownDues();
    }

    /** Six months of dues for 501, paid $6 in cash into the park ledger: [DuesId, EntryId]. */
    private function paid(string $payment = 'received'): array
    {
        $detail = $this->ok(Ork3::$Lib->duespayment->RecordDues('park77', ['LedgerType' => 'park', 'LedgerId' => 77,
            'RequestKey' => 'undo-test-key-' . ++$this->keys, 'Confirm' => '', 'Rows' => [['MundaneId' => 501,
                'DuesFrom' => '2026-03-01', 'Months' => 6, 'DuesForLife' => 0, 'Payment' => $payment, 'Amount' => 6,
                'PaidOn' => '2026-03-05', 'Method' => 'cash', 'ReferenceNo' => '', 'LinkEntryId' => 0]]]));
        return [(int)$detail['Recorded'][0]['DuesId'], (int)$detail['Recorded'][0]['EntryId']];
    }

    private function revoke(int $duesId, string $money, string $token = 'park77', array $change = []): array
    {
        return Ork3::$Lib->duespayment->RevokeDues($token, $change + ['DuesId' => $duesId, 'Money' => $money,
            'RefundDate' => '2026-04-01', 'RefundMethod' => 'check']);
    }

    private function voidEntry(int $entryId, bool $alsoRevoke, string $token = 'park77'): array
    {
        return Ork3::$Lib->duespayment->VoidEntry($token, 'park', 77, $entryId, $alsoRevoke);
    }

    private function restore(int $entryId, string $token = 'park77'): array
    {
        return Ork3::$Lib->duespayment->RestoreEntry($token, 'park', 77, $entryId);
    }

    private function keep(int $duesId, string $token = 'park77'): array
    {
        return Ork3::$Lib->duespayment->KeepAsIs($token, 'park', 77, $duesId);
    }

    private function movePlayer(int $player, int $park): void
    {
        $this->sql('UPDATE ' . DB_PREFIX . "mundane SET park_id = $park WHERE mundane_id = $player");
    }

    private function balance(): float
    {
        return (float)$this->ok(Ork3::$Lib->treasury->GetBalanceAsOf('park77', 'park', 77, date('Y-m-d')))['Balance'];
    }

    /** What the three tables say about one dues record and its money. */
    private function state(int $duesId): array
    {
        $dues = $this->row('dues', 'dues_id', $duesId);
        $link = $this->row('dues_payment', 'dues_id', $duesId);
        $entry = $link && $link['entry_id'] ? $this->row('treasury_entry', 'id', (int)$link['entry_id']) : null;
        return [
            'revoked'  => (int)$dues['revoked'],
            'voided'   => $entry ? $entry['deleted_at'] !== null : null,
            'refund'   => $link ? (int)$link['refund_entry_id'] : 0,
            'accepted' => $link ? (string)$link['accepted'] : '',
            'paired'   => $link ? (int)$link['revoked_with_void'] : 0,
        ];
    }

    private function is(int $revoked, ?bool $voided, string $accepted = '', int $paired = 0, int $refund = 0): array
    {
        return ['revoked' => $revoked, 'voided' => $voided, 'refund' => $refund, 'accepted' => $accepted,
            'paired' => $paired];
    }

    /** Everything a refused call must leave alone. */
    private function snapshot(): array
    {
        global $DB;
        $out = [];
        foreach (['dues', 'dues_payment', 'treasury_entry', 'treasury_audit', 'danger_audit'] as $t) {
            $DB->Clear();
            $rs = $DB->DataSet('SELECT * FROM ' . DB_PREFIX . $t);
            $out[$t] = [];
            while ($rs && $rs->Next()) {
                $out[$t][] = $rs->CurrentFieldSet();
            }
        }
        return $out;
    }

    public function testRevokingWithVoidTakesTheMoneyOutOfTheBalance(): void
    {
        [$dues, $entry] = $this->paid();
        $this->assertSame(106.0, $this->balance());

        $this->assertSame(
            ['DuesId' => $dues, 'EntryId' => $entry, 'RefundEntryId' => 0, 'Money' => 'void'],
            $this->ok($this->revoke($dues, 'void'))
        );
        $this->assertSame($this->is(1, true, '', 1), $this->state($dues));
        $this->assertSame(100.0, $this->balance());
        $row = $this->row('dues', 'dues_id', $dues);
        $this->assertSame([1, date('Y-m-d')], [(int)$row['revoked_by'], $row['revoked_on']]);
    }

    public function testARefundKeepsTheEntryAndNetsToZero(): void
    {
        [$dues, $entry] = $this->paid();
        $detail = $this->ok($this->revoke($dues, 'refund'));

        $this->assertSame('refund', $detail['Money']);
        $this->assertSame($this->is(1, false, '', 0, $detail['RefundEntryId']), $this->state($dues));
        $this->assertSame(100.0, $this->balance());
        $refund = $this->row('treasury_entry', 'id', $detail['RefundEntryId']);
        $this->assertSame(
            ['park', '77', '2026-04-01', 'debit', '6.00', 'dues_refund', 'check', 'Dues refund', 'Aldric', '501'],
            array_map('strval', [$refund['owner_type'], $refund['owner_id'], $refund['entry_date'], $refund['direction'],
                $refund['amount'], $refund['category'], $refund['payment_method'], $refund['description'],
                $refund['counterparty'], $refund['counterparty_player_id']])
        );
        $this->assertNotSame($entry, $detail['RefundEntryId']);
    }

    public function testKeepingTheMoneyAcceptsIt(): void
    {
        [$dues] = $this->paid();
        $this->assertSame('keep', $this->ok($this->revoke($dues, 'keep'))['Money']);
        $this->assertSame($this->is(1, false, 'money_only'), $this->state($dues));
        $this->assertSame(106.0, $this->balance());
    }

    public function testNoMoneyChoiceLeavesTheMoneyForLater(): void
    {
        [$dues] = $this->paid();
        $this->assertSame('', $this->ok($this->revoke($dues, ''))['Money']);
        $this->assertSame($this->is(1, false), $this->state($dues));

        // The money step alone, from Needs attention: nothing is paired with a revoke made earlier.
        $this->assertSame(self::ALREADY, $this->refused($this->revoke($dues, '')));
        $this->assertSame('void', $this->ok($this->revoke($dues, 'void'))['Money']);
        $this->assertSame($this->is(1, true), $this->state($dues));
        $this->assertSame(self::ALREADY, $this->refused($this->revoke($dues, 'void')));
    }

    public function testDuesWithoutAnEntryIgnoreTheMoneyChoice(): void
    {
        [$dues] = $this->paid('none');
        $this->assertSame(
            ['DuesId' => $dues, 'EntryId' => 0, 'RefundEntryId' => 0, 'Money' => ''],
            $this->ok($this->revoke($dues, 'refund'))
        );
        $this->assertSame($this->is(1, null), $this->state($dues));
        $this->assertSame(self::ALREADY, $this->refused($this->revoke($dues, 'void')));
    }

    public function testAVoidedRefundIsNotReplaced(): void
    {
        [$dues] = $this->paid();
        $refund = $this->ok($this->revoke($dues, 'refund'))['RefundEntryId'];
        $this->assertSame(self::ALREADY, $this->refused($this->revoke($dues, 'refund')));
        $this->ok(Ork3::$Lib->treasury->DeleteEntry('park77', 'park', 77, $refund));

        $before = $this->snapshot();
        $this->assertSame(self::VOIDED_REFUND, $this->refused($this->revoke($dues, 'refund')));
        $this->assertSame($before, $this->snapshot());
    }

    public function testABadRefundLeavesTheDuesActive(): void
    {
        [$dues] = $this->paid();
        $before = $this->snapshot();
        $this->refused($this->revoke($dues, 'refund', 'park77', ['RefundDate' => 'soon']));
        $this->refused($this->revoke($dues, 'refund', 'park77', ['RefundMethod' => 'barter']));
        $this->refused($this->revoke($dues, 'shred'));
        $this->refused($this->revoke(9999, 'void'));
        $this->assertSame($before, $this->snapshot());
    }

    public function testAMovedPlayersNewParkCanRevokeButNotTouchTheOldParksMoney(): void
    {
        [$dues, $entry] = $this->paid();
        $this->movePlayer(501, 78);

        $before = $this->snapshot();
        $this->assertSame(self::CANT_CHANGE, $this->refused($this->revoke($dues, 'void', 'park78')));
        $this->assertSame(self::CANT_CHANGE, $this->refused($this->revoke($dues, 'refund', 'park78')));
        $this->assertSame($before, $this->snapshot());

        $this->assertSame(
            ['DuesId' => $dues, 'EntryId' => $entry, 'RefundEntryId' => 0, 'Money' => ''],
            $this->ok($this->revoke($dues, 'keep', 'park78'))
        );
        $this->assertSame($this->is(1, false), $this->state($dues));
        // The money step alone needs the ledger.
        $this->refused($this->revoke($dues, 'void', 'park78'));
        // And the old park, which has the money, can still deal with it.
        $this->ok($this->revoke($dues, 'keep'));
        $this->assertSame($this->is(1, false, 'money_only'), $this->state($dues));
    }

    public function testTheOldParkCannotRevokeAMovedPlayersDues(): void
    {
        [$dues, $entry] = $this->paid();
        $this->movePlayer(501, 78);
        $before = $this->snapshot();
        foreach ([$this->revoke($dues, 'void'), $this->voidEntry($entry, true)] as $response) {
            $this->assertStringContainsString('keep the dues', $this->refused($response));
        }
        $this->assertSame($before, $this->snapshot());

        $this->ok($this->voidEntry($entry, false));
        $this->assertSame($this->is(0, true, 'dues_only'), $this->state($dues));
    }

    public function testVoidingAnEntryCanRevokeTheDuesToo(): void
    {
        [$dues, $entry] = $this->paid();
        $this->assertSame('void', $this->ok($this->voidEntry($entry, true))['Money']);
        $this->assertSame($this->is(1, true, '', 1), $this->state($dues));
        $this->refused($this->voidEntry($entry, true));
    }

    public function testVoidingAnEntryCanKeepTheDues(): void
    {
        [$dues, $entry] = $this->paid();
        $this->ok($this->voidEntry($entry, false));
        $this->assertSame($this->is(0, true, 'dues_only'), $this->state($dues));
        $this->assertSame(100.0, $this->balance());
    }

    public function testOnlyADuesEntryOfThisLedgerCanBeVoidedOrRestored(): void
    {
        [$dues, $entry] = $this->paid();
        $refund = $this->ok($this->revoke($dues, 'refund'))['RefundEntryId'];
        $this->openLedger('kingdom', 7, '2026-01-01', 0);
        $before = $this->snapshot();

        foreach ([$refund, 9999] as $id) {
            $this->assertSame(self::NOT_LINKED, $this->refused($this->voidEntry($id, false)));
            $this->assertSame(self::NOT_LINKED, $this->refused($this->restore($id)));
        }
        $this->assertSame(self::NOT_LINKED, $this->refused(
            Ork3::$Lib->duespayment->VoidEntry('king7', 'kingdom', 7, $entry, false)
        ));
        $this->assertSame($before, $this->snapshot());
    }

    public function testARefundedEntryCannotBeVoided(): void
    {
        [$dues, $entry] = $this->paid();
        $this->ok($this->revoke($dues, 'refund'));
        $before = $this->snapshot();
        $this->assertSame(self::REFUNDED, $this->refused($this->voidEntry($entry, false)));
        $this->assertSame(self::REFUNDED, $this->refused($this->voidEntry($entry, true)));
        $this->assertSame($before, $this->snapshot());
    }

    public function testRestoringUndoesAPairedRevoke(): void
    {
        [$dues, $entry] = $this->paid();
        $this->ok($this->revoke($dues, 'void'));

        $this->assertSame(['DuesRestored' => true], $this->ok($this->restore($entry)));
        $this->assertSame($this->is(0, false), $this->state($dues));
        $row = $this->row('dues', 'dues_id', $dues);
        $this->assertNull($row['revoked_on']);
        $this->assertNull($row['revoked_by']);

        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet('SELECT * FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'DuesPayment::RestoreEntry'");
        $this->assertTrue($rs && $rs->Next());
        $this->assertSame([501, 1], [(int)$rs->entity_id, (int)$rs->by_whom_id]);
        $this->assertStringNotContainsString('park77', $rs->parameters . $rs->prior_state . $rs->post_state);
        $this->assertStringContainsString('"revoked":0', str_replace('"0"', '0', $rs->post_state));
    }

    public function testRestoringLeavesASeparateRevokeAlone(): void
    {
        [$dues, $entry] = $this->paid();
        $this->ok($this->voidEntry($entry, false));
        $this->ok($this->revoke($dues, ''));

        $this->assertSame(['DuesRestored' => false], $this->ok($this->restore($entry)));
        $this->assertSame($this->is(1, false), $this->state($dues));
    }

    public function testRestoringWithoutThePlayerRestoresTheMoneyOnly(): void
    {
        [$dues, $entry] = $this->paid();
        $this->ok($this->revoke($dues, 'void'));
        $this->movePlayer(501, 78);

        $this->assertSame(['DuesRestored' => false], $this->ok($this->restore($entry)));
        $this->assertSame($this->is(1, false), $this->state($dues));
    }

    public function testKeepAsIsSettlesEitherHalfDoneUndo(): void
    {
        [$dues, $entry] = $this->paid();
        $this->assertSame(self::NOTHING, $this->refused($this->keep($dues)));

        $this->ok(Ork3::$Lib->treasury->DeleteEntry('park77', 'park', 77, $entry));
        $this->ok($this->keep($dues));
        $this->assertSame($this->is(0, true, 'dues_only'), $this->state($dues));

        $this->ok(Ork3::$Lib->treasury->RestoreEntry('park77', 'park', 77, $entry));
        $this->ok(Ork3::$Lib->player->RevokeDues(['Token' => 'park77', 'DuesId' => $dues]));
        $this->ok($this->keep($dues));
        $this->assertSame($this->is(1, false, 'money_only'), $this->state($dues));

        [$refunded] = $this->paid();
        $this->ok($this->revoke($refunded, 'refund'));
        $this->assertSame(self::NOTHING, $this->refused($this->keep($refunded)));
        [$free] = $this->paid('none');
        $this->assertSame(self::NOTHING, $this->refused($this->keep($free)));
    }

    public function testGetPaymentSaysWhatThereIsToUndo(): void
    {
        [$dues, $entry] = $this->paid();
        $this->assertSame(
            ['MundaneId' => 501, 'Linked' => true, 'EntryId' => $entry, 'Voided' => false, 'Refunded' => false,
                'LedgerType' => 'park', 'LedgerId' => 77, 'LedgerName' => 'Iron Keep', 'CanEditLedger' => true,
                'DuesRevoked' => false, 'Amount' => 6.0, 'EntryDate' => '2026-03-05', 'Method' => 'cash'],
            $this->ok(Ork3::$Lib->duespayment->GetPayment('park77', $dues))
        );

        $this->movePlayer(501, 78);
        $seen = $this->ok(Ork3::$Lib->duespayment->GetPayment('park78', $dues));
        $this->assertSame([true, 'Iron Keep', false], [$seen['Linked'], $seen['LedgerName'], $seen['CanEditLedger']]);
        foreach (['Amount', 'EntryDate', 'Method'] as $key) {
            $this->assertArrayNotHasKey($key, $seen);
        }
        // The ledger's officers still can, though the player has left.
        $this->assertTrue($this->ok(Ork3::$Lib->duespayment->GetPayment('park77', $dues))['CanEditLedger']);

        $this->movePlayer(501, 77);
        $this->ok($this->revoke($dues, 'refund'));
        $after = $this->ok(Ork3::$Lib->duespayment->GetPayment('park77', $dues));
        $this->assertSame([true, true, false], [$after['Refunded'], $after['DuesRevoked'], $after['Voided']]);

        [$free] = $this->paid('none');
        $none = $this->ok(Ork3::$Lib->duespayment->GetPayment('park77', $free));
        $this->assertSame([false, 0, '', 0, false], [$none['Linked'], $none['EntryId'], $none['LedgerType'],
            $none['LedgerId'], $none['CanEditLedger']]);
    }

    public function testEveryMethodRefusesTheWrongToken(): void
    {
        [$dues, $entry] = $this->paid();
        $before = $this->snapshot();
        foreach (['nobody', 'park78'] as $token) {
            $this->refused(Ork3::$Lib->duespayment->GetPayment($token, $dues));
            foreach (['', 'void', 'refund', 'keep'] as $money) {
                $this->refused($this->revoke($dues, $money, $token));
            }
            $this->refused($this->voidEntry($entry, false, $token));
            $this->refused($this->voidEntry($entry, true, $token));
            $this->refused($this->restore($entry, $token));
            $this->refused($this->keep($dues, $token));
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function refusedUndos(): array
    {
        return [
            'void'    => ['revoked_with_void = 0', 'void'],
            'refund'  => ['refund_entry_id IS NULL', 'refund'],
            'keep'    => ["accepted = ''", 'keep'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedUndos')]
    public function testARefusedLinkWriteRollsBothSidesBack(string $unless, string $money): void
    {
        [$dues] = $this->paid();
        $this->refuse('dues_payment', $unless);
        $before = $this->snapshot();

        $this->assertNotSame(0, $this->revoke($dues, $money)['Status']);
        global $DB;
        $this->assertFalse($DB->InTrans());
        $this->assertSame($before, $this->snapshot());
    }

    public function testARefusedLinkWriteUndoesAVoidOrRestore(): void
    {
        [$dues, $entry] = $this->paid();
        $this->refuse('dues_payment', "accepted = ''");
        $before = $this->snapshot();
        $this->assertNotSame(0, $this->voidEntry($entry, false)['Status']);
        $this->assertSame($before, $this->snapshot());

        $this->sql('ALTER TABLE ' . DB_PREFIX . 'dues_payment DROP CONSTRAINT ck_test');
        $this->ok($this->revoke($dues, 'void'));
        $this->refuse('dues_payment', 'revoked_with_void = 1');
        $before = $this->snapshot();
        $this->assertNotSame(0, $this->restore($entry)['Status']);
        $this->assertSame($before, $this->snapshot());
    }

    public function testARefundIsDatedBetweenThePaymentAndToday(): void
    {
        [$dues] = $this->paid();
        $before = $this->snapshot();
        foreach (['2026-03-04', date('Y-m-d', strtotime('+1 day')), ''] as $date) {
            $this->refused($this->revoke($dues, 'refund', 'park77', ['RefundDate' => $date]));
        }
        $this->assertSame($before, $this->snapshot());
        $this->ok($this->revoke($dues, 'refund', 'park77', ['RefundDate' => '2026-03-05']));
    }

    public static function readsBeforeUndoing(): array
    {
        return ['link' => ['/dues_payment.*FOR UPDATE/s'], 'entry' => ['/treasury_entry.*FOR UPDATE/s']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('readsBeforeUndoing')]
    public function testMoneyThatCannotBeReadIsNotTakenForNoMoney(string $pattern): void
    {
        [$dues, $entry] = $this->paid();
        $before = $this->snapshot();
        foreach ([fn () => $this->revoke($dues, 'void'), fn () => $this->revoke($dues, 'keep'),
            fn () => $this->voidEntry($entry, true), fn () => $this->voidEntry($entry, false)] as $undo) {
            $this->intercept($pattern);
            $response = $undo();
            $this->assertSame(1, $this->stopIntercepting());
            $this->assertNotSame(0, $response['Status']);
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function testGetPaymentSaysWhenItCannotRead(): void
    {
        [$dues] = $this->paid();
        foreach (['/FROM ork_dues_payment/', '/FROM ork_treasury_entry/'] as $pattern) {
            $this->intercept($pattern);
            $response = Ork3::$Lib->duespayment->GetPayment('park77', $dues);
            $this->assertSame(1, $this->stopIntercepting());
            $this->assertNotSame(0, $response['Status'], $pattern);
        }
    }

    public function testAPlainRestoreForgetsHowTheEntryWasVoided(): void
    {
        $treasury = Ork3::$Lib->treasury;
        [$kept, $entry] = $this->paid();
        $this->ok($this->voidEntry($entry, false));
        $this->ok($treasury->RestoreEntry('park77', 'park', 77, $entry));
        $this->ok($treasury->DeleteEntry('park77', 'park', 77, $entry));
        // Nobody has accepted this second void.
        $this->assertSame($this->is(0, true), $this->state($kept));
        $items = $this->ok(Ork3::$Lib->duespayment->GetAttention('park77', 'park', 77))['Items'];
        $this->assertSame([['entry_voided', $kept]], array_map(fn ($i) => [$i['Kind'], $i['DuesId']], $items));

        $this->ok($this->revoke($kept, ''));
        [$dues, $entry] = $this->paid();
        $this->ok($this->revoke($dues, 'void'));
        $this->ok($treasury->RestoreEntry('park77', 'park', 77, $entry));
        $this->assertSame($this->is(1, false), $this->state($dues));
    }
}
