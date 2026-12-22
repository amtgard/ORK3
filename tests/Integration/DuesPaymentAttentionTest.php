<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Needs attention: dues and money that are out of step, each with the fixes that clear it.
 */
final class DuesPaymentAttentionTest extends TestCase
{
    use DuesTreasuryFixture;

    private const CANT_BOOK = "These dues can't be booked here.";
    private const DEALT_WITH = 'These dues already have a payment recorded or marked.';
    private const REVOKED = 'These dues are revoked.';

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

    /** Dues made the old way, with no money recorded. */
    private function addDues(int $player = 501, array $change = []): int
    {
        return (int)$this->ok(Ork3::$Lib->player->AddDues($change + ['Token' => 'park77', 'MundaneId' => $player,
            'DuesFrom' => '2026-03-01', 'Months' => 6, 'DuesPeriodType' => 'month', 'DuesForLife' => 0]))[0];
    }

    /** Dues with their money, recorded properly: [DuesId, EntryId]. */
    private function paid(array $change = []): array
    {
        $detail = $this->ok(Ork3::$Lib->duespayment->RecordDues('park77', ['LedgerType' => 'park', 'LedgerId' => 77,
            'RequestKey' => 'attention-key-' . ++$this->keys, 'Confirm' => '', 'Rows' => [$change + ['MundaneId' => 501,
                'DuesFrom' => '2026-03-01', 'Months' => 6, 'DuesForLife' => 0, 'Payment' => 'received', 'Amount' => 6,
                'PaidOn' => '2026-03-05', 'Method' => 'cash', 'ReferenceNo' => '', 'LinkEntryId' => 0]]]));
        return [(int)$detail['Recorded'][0]['DuesId'], (int)$detail['Recorded'][0]['EntryId']];
    }

    private function typedEntry(int $player = 501, array $change = []): int
    {
        return (int)$this->ok(Ork3::$Lib->treasury->SaveEntry('park77', $change + ['owner_type' => 'park',
            'owner_id' => 77, 'entry_date' => date('Y-m-d'), 'direction' => 'credit', 'amount' => 7,
            'category' => 'dues', 'payment_method' => 'check', 'counterparty_player_id' => $player]))['Id'];
    }

    private function attention(string $token = 'park77', string $type = 'park', int $id = 77): array
    {
        return $this->ok(Ork3::$Lib->duespayment->GetAttention($token, $type, $id));
    }

    /** [[Kind, DuesId, EntryId, MatchEntryId], ...] */
    private function kinds(): array
    {
        return array_map(
            fn ($i) => [$i['Kind'], $i['DuesId'], $i['EntryId'], $i['MatchEntryId']],
            $this->attention()['Items']
        );
    }

    private function book(int $duesId, array $change = [], string $token = 'park77'): array
    {
        return Ork3::$Lib->duespayment->BookDues($token, 'park', 77, $change + ['DuesId' => $duesId, 'Amount' => 6,
            'PaidOn' => '2026-03-05', 'Method' => 'cash', 'ReferenceNo' => '9', 'LinkEntryId' => 0]);
    }

    private function settle(array $ids, string $reason = 'free', string $token = 'park77'): array
    {
        return Ork3::$Lib->duespayment->SettleWithoutEntry($token, 'park', 77, $ids, $reason);
    }

    private function links(): int
    {
        return $this->scalar('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'dues_payment');
    }

    public function testALedgerWithoutAnOpeningBalanceListsNothing(): void
    {
        $this->addDues(504, ['Token' => 'park78']);
        $this->assertSame(
            ['InUse' => false, 'Items' => [], 'Count' => 0, 'Truncated' => false],
            $this->attention('park78', 'park', 78)
        );
        $this->refused(Ork3::$Lib->duespayment->GetAttention('park78', 'park', 77));
        $this->refused(Ork3::$Lib->duespayment->GetAttention('nobody', 'park', 77));
    }

    public function testDuesWithoutMoneyAreListedAndCanBeBooked(): void
    {
        $dues = $this->addDues();
        $detail = $this->attention();
        $this->assertSame([true, 1, false], [$detail['InUse'], $detail['Count'], $detail['Truncated']]);
        $this->assertSame([[
            'Kind' => 'dues_unbooked', 'DuesId' => $dues, 'EntryId' => 0, 'MatchEntryId' => 0, 'MundaneId' => 501,
            'Persona' => 'Aldric', 'DuesFrom' => '2026-03-01', 'DuesUntil' => '2026-09-01', 'Lifetime' => false,
            'RecordedOn' => date('Y-m-d'), 'Amount' => null, 'EntryDate' => '', 'SuggestedAmount' => 6.0, 'RefundVoided' => false,
            'MatchEntryDate' => '', 'Method' => '',
        ]], $detail['Items']);

        $booked = $this->ok($this->book($dues));
        $this->assertSame($dues, $booked['DuesId']);
        $this->assertSame([], $this->kinds());

        $entry = $this->row('treasury_entry', 'id', $booked['EntryId']);
        $this->assertSame(
            ['2026-03-05', 'credit', '6.00', 'dues', 'cash', 'Dues, 6 months through Sep 1, 2026', 'Aldric', '501', '9'],
            array_map('strval', [$entry['entry_date'], $entry['direction'], $entry['amount'], $entry['category'],
                $entry['payment_method'], $entry['description'], $entry['counterparty'],
                $entry['counterparty_player_id'], $entry['reference_no']])
        );
        $link = $this->row('dues_payment', 'dues_id', $dues);
        $this->assertSame(
            [$booked['EntryId'], '0.00', '', null],
            [(int)$link['entry_id'], $link['share_percent'], $link['no_entry_reason'], $link['request_key']]
        );
    }

    public function testBookingTwiceIsRefused(): void
    {
        $dues = $this->addDues();
        $this->ok($this->book($dues));
        $this->assertSame(self::DEALT_WITH, $this->refused($this->book($dues)));
        $this->assertSame(1, $this->scalar('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'treasury_entry'));
    }

    public function testTheMatchingEntryIsOfferedOnceAndCanBeLinked(): void
    {
        $older = $this->addDues();
        $newer = $this->addDues(501, ['DuesFrom' => '2026-09-01']);
        $entry = $this->typedEntry();

        $this->assertSame(
            [['dues_unbooked', $newer, 0, $entry], ['dues_unbooked', $older, 0, 0]],
            $this->kinds()
        );
        $this->assertSame([date('Y-m-d'), ''], array_column($this->attention()['Items'], 'MatchEntryDate'));

        // Amount, date and method are the entry's own.
        $this->assertSame(
            ['DuesId' => $newer, 'EntryId' => $entry],
            $this->ok($this->book($newer, ['LinkEntryId' => $entry, 'Amount' => '', 'PaidOn' => '', 'Method' => '']))
        );
        $this->assertSame([['dues_unbooked', $older, 0, 0]], $this->kinds());
        $this->assertSame("That entry can't be linked to these dues.", $this->refused($this->book($older, ['LinkEntryId' => $entry])));
    }

    public function testAnEntryFarFromTheDuesIsNotAMatch(): void
    {
        $dues = $this->addDues();
        $entry = $this->typedEntry(501, ['entry_date' => date('Y-m-d', strtotime('-15 days'))]);
        $this->assertSame(
            [['dues_unbooked', $dues, 0, 0], ['entry_no_dues', 0, $entry, 0]],
            $this->kinds()
        );
    }

    public function testDuesFromBeforeTheOpeningAreNotListed(): void
    {
        $this->addDues(501, ['DuesFrom' => '2025-12-01']);
        $old = $this->addDues(502);
        $this->sql('UPDATE ' . DB_PREFIX . "dues SET created_on = '2025-12-31' WHERE dues_id = $old");
        $this->assertSame([], $this->kinds());
    }

    public function testMarkingDuesAsNotNeedingAnEntry(): void
    {
        $a = $this->addDues(501);
        $b = $this->addDues(502);
        $this->assertSame(['Settled' => 2, 'Skipped' => 0], $this->ok($this->settle([$a, $b], 'counted')));
        $this->assertSame([], $this->kinds());
        $link = $this->row('dues_payment', 'dues_id', $a);
        $this->assertSame([null, 'counted'], [$link['entry_id'], $link['no_entry_reason']]);

        $c = $this->addDues(503);
        $this->assertSame(['Settled' => 1, 'Skipped' => 2], $this->ok($this->settle([$a, $b, $c], 'other')));
        $this->assertSame('counted', $this->row('dues_payment', 'dues_id', $a)['no_entry_reason']);
    }

    public function testMarkingInBulkIsAllOrNothing(): void
    {
        $good = $this->addDues(501);
        $elsewhere = $this->addDues(504, ['Token' => 'park78']);
        $gone = $this->addDues(502);
        $this->ok(Ork3::$Lib->player->RevokeDues(['Token' => 'park77', 'DuesId' => $gone]));

        $this->assertSame(self::CANT_BOOK, $this->refused($this->settle([$good, $elsewhere])));
        $this->assertSame(self::CANT_BOOK, $this->refused($this->settle([$good, 9999])));
        $this->assertSame(self::REVOKED, $this->refused($this->settle([$good, $gone])));
        $this->refused($this->settle([], 'free'));
        $this->refused($this->settle(range(1, 501)));
        $this->refused($this->settle([$good], ''));
        $this->refused($this->settle([$good], 'free', 'park78'));
        $this->assertSame(0, $this->links());

        $second = $this->addDues(503);
        $this->refuse('dues_payment', "dues_id <> $second");
        $this->assertNotSame(0, $this->settle([$good, $second])['Status']);
        $this->assertSame(0, $this->links());
    }

    public function testBookingChecksTheDuesAndThePayment(): void
    {
        $dues = $this->addDues();
        $elsewhere = $this->addDues(504, ['Token' => 'park78']);
        $gone = $this->addDues(502);
        $this->ok(Ork3::$Lib->player->RevokeDues(['Token' => 'park77', 'DuesId' => $gone]));

        $this->assertSame(self::CANT_BOOK, $this->refused($this->book($elsewhere)));
        $this->assertSame(self::REVOKED, $this->refused($this->book($gone)));
        foreach ([['PaidOn' => '2025-12-31'], ['PaidOn' => date('Y-m-d', strtotime('+1 day'))], ['PaidOn' => ''],
            ['Amount' => 0], ['Amount' => 'six'], ['Method' => 'barter'], ['LinkEntryId' => 9999]] as $change) {
            $this->refused($this->book($dues, $change));
        }
        $this->refused($this->book($dues, [], 'park78'));
        $this->openLedger('kingdom', 7, '2026-01-01', 0);
        $this->refused(Ork3::$Lib->duespayment->BookDues('king7', 'kingdom', 7, ['DuesId' => $dues, 'Amount' => 6,
            'PaidOn' => '2026-03-05', 'Method' => 'cash']));
        $this->refused(Ork3::$Lib->duespayment->SettleWithoutEntry('king7', 'kingdom', 7, [$dues], 'free'));

        $this->refuse('dues_payment', 'dues_id < 0');
        $this->assertNotSame(0, $this->book($dues)['Status']);
        $this->assertSame(0, $this->scalar('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'treasury_entry'));
        $this->assertSame(0, $this->links());
    }

    public function testAKingdomLedgerNeverListsUnbookedDues(): void
    {
        $this->openLedger('kingdom', 7, '2026-01-01', 0);
        $this->addDues();
        $this->assertSame([], $this->attention('king7', 'kingdom', 7)['Items']);
    }

    public function testAVoidedEntryIsListedUntilItIsDealtWith(): void
    {
        $void = function (int $entry): void {
            $this->ok(Ork3::$Lib->treasury->DeleteEntry('park77', 'park', 77, $entry));
        };

        [$dues, $entry] = $this->paid();
        $this->assertSame([], $this->kinds());
        $void($entry);
        $item = $this->attention()['Items'][0];
        $this->assertSame(
            ['entry_voided', $dues, $entry, 501, 'Aldric', 6.0, '2026-03-05', '2026-03-01', '2026-09-01', null],
            [$item['Kind'], $item['DuesId'], $item['EntryId'], $item['MundaneId'], $item['Persona'], $item['Amount'],
                $item['EntryDate'], $item['DuesFrom'], $item['DuesUntil'], $item['SuggestedAmount']]
        );

        $this->ok(Ork3::$Lib->duespayment->RestoreEntry('park77', 'park', 77, $entry));
        $this->assertSame([], $this->kinds());

        $void($entry);
        $this->ok(Ork3::$Lib->duespayment->RevokeDues('park77', ['DuesId' => $dues, 'Money' => '']));
        $this->assertSame([], $this->kinds());

        [$kept, $other] = $this->paid(['MundaneId' => 502]);
        $void($other);
        $this->ok(Ork3::$Lib->duespayment->KeepAsIs('park77', 'park', 77, $kept));
        $this->assertSame([], $this->kinds());
    }

    public function testRevokedDuesWithMoneyAreListedUntilItIsDealtWith(): void
    {
        // Made and revoked outside the new screens.
        $revoke = function (int $dues): void {
            $this->ok(Ork3::$Lib->player->RevokeDues(['Token' => 'park77', 'DuesId' => $dues]));
        };
        $money = function (int $dues, string $choice): void {
            $this->ok(Ork3::$Lib->duespayment->RevokeDues('park77', ['DuesId' => $dues, 'Money' => $choice,
                'RefundDate' => '2026-04-01', 'RefundMethod' => 'cash']));
        };

        [$a, $entryA] = $this->paid();
        $revoke($a);
        $this->assertSame([['dues_revoked', $a, $entryA, 0]], $this->kinds());
        $money($a, 'void');
        $this->assertSame([], $this->kinds());

        [$b] = $this->paid(['MundaneId' => 502]);
        $revoke($b);
        $money($b, 'refund');
        $this->assertSame([], $this->kinds());

        // A voided refund can only be restored, so the screen must not offer to record another.
        $refund = (int)$this->row('dues_payment', 'dues_id', $b)['refund_entry_id'];
        $this->ok(Ork3::$Lib->treasury->DeleteEntry('park77', 'park', 77, $refund));
        $this->assertSame([true], array_column($this->attention()['Items'], 'RefundVoided'));
        $this->ok(Ork3::$Lib->treasury->RestoreEntry('park77', 'park', 77, $refund));

        [$c] = $this->paid(['MundaneId' => 503]);
        $revoke($c);
        $this->ok(Ork3::$Lib->duespayment->KeepAsIs('park77', 'park', 77, $c));
        $this->assertSame([], $this->kinds());
    }

    public function testADirectAddAndRevokeShowUpOnceBooked(): void
    {
        $dues = $this->addDues();
        $entry = (int)$this->ok($this->book($dues))['EntryId'];
        $this->ok(Ork3::$Lib->player->RevokeDues(['Token' => 'park77', 'DuesId' => $dues]));
        $this->assertSame([['dues_revoked', $dues, $entry, 0]], $this->kinds());
    }

    public function testADuesEntryWithoutDuesIsListedUntilLinkedOrEdited(): void
    {
        $entry = $this->typedEntry(501, ['entry_date' => '2026-03-10']);
        $typed = $this->typedEntry(502, ['entry_date' => '2026-03-10']);
        $this->typedEntry(0);
        $item = $this->attention()['Items'][1];
        $this->assertSame(
            ['entry_no_dues', 0, $entry, 501, 'Aldric', 7.0, '2026-03-10', '', '', false, '', null],
            [$item['Kind'], $item['DuesId'], $item['EntryId'], $item['MundaneId'], $item['Persona'], $item['Amount'],
                $item['EntryDate'], $item['DuesFrom'], $item['DuesUntil'], $item['Lifetime'], $item['RecordedOn'],
                $item['SuggestedAmount']]
        );
        $this->assertSame('check', $item['Method']);
        $this->assertSame(0.0, $this->attention()['SharePercent']);
        $this->assertSame([['entry_no_dues', 0, $typed, 0], ['entry_no_dues', 0, $entry, 0]], $this->kinds());

        $this->paid(['LinkEntryId' => $entry]);
        $this->assertSame([['entry_no_dues', 0, $typed, 0]], $this->kinds());

        $saved = $this->ok(Ork3::$Lib->treasury->GetEntry('park77', 'park', 77, $typed));
        $this->ok(Ork3::$Lib->treasury->SaveEntry('park77', ['owner_type' => 'park', 'owner_id' => 77, 'id' => $typed,
            'entry_date' => '2026-03-10', 'direction' => 'credit', 'amount' => 7, 'category' => 'donation',
            'payment_method' => 'check', 'counterparty_player_id' => 502, 'expected_version' => $saved['version']]));
        $this->assertSame([], $this->kinds());
    }

    public function testTheSuggestedAmountFollowsTheLengthOfTheDuesNotItsTerms(): void
    {
        // The profile stores months in terms; mORK stores periods (here two of six months).
        $profile = $this->addDues(501, ['Months' => 12]);
        $mork = $this->addDues(502, ['Months' => 0, 'Terms' => 2]);
        $life = $this->addDues(503, ['DuesForLife' => 1]);
        $suggested = array_column($this->attention()['Items'], 'SuggestedAmount', 'DuesId');
        $this->assertSame([12.0, 12.0, null], [$suggested[$profile], $suggested[$mork], $suggested[$life]]);
        $this->assertSame(2, $this->row('dues', 'dues_id', $mork)['terms'] + 0);

        // Every payment takes the rate in force, lifetime dues included.
        $this->shareOn(7, 25);
        $this->ok($this->book($mork, ['Amount' => 12]));
        $this->ok($this->book($life, ['Amount' => 50]));
        $this->assertSame('25.00', $this->row('dues_payment', 'dues_id', $mork)['share_percent']);
        $this->assertSame('25.00', $this->row('dues_payment', 'dues_id', $life)['share_percent']);
    }

    public function testWeeklyDuesAreCountedInWeeks(): void
    {
        $this->sql('UPDATE ' . DB_PREFIX . "configuration SET value = '{\"Type\":\"week\",\"Period\":4}' WHERE `key` = 'DuesPeriod'");
        $dues = $this->addDues(501, ['Months' => 8, 'DuesPeriodType' => 'week']);
        $this->assertSame(12.0, $this->attention()['Items'][0]['SuggestedAmount']);

        $entry = $this->ok($this->book($dues))['EntryId'];
        $this->assertSame('Dues, 8 weeks through Apr 26, 2026', $this->row('treasury_entry', 'id', $entry)['description']);
    }

    public static function attentionReads(): array
    {
        return ['opening' => ['/treasury_reconciliation/'], 'unbooked' => ['/match_entry_id/'],
            'half undone' => ['/AS voided/'], 'entries without dues' => ['/e\.counterparty_player_id AS mundane_id/']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('attentionReads')]
    public function testAFailedReadIsNotNothingToDo(string $pattern): void
    {
        $this->intercept($pattern);
        $response = Ork3::$Lib->duespayment->GetAttention('park77', 'park', 77);
        $this->assertSame(1, $this->stopIntercepting());
        $this->assertNotSame(0, $response['Status']);
        $this->assertSame([], $this->attention()['Items']);
    }

    public function testAFailedContextReadIsNotAnUnusedTreasury(): void
    {
        foreach ([fn () => Ork3::$Lib->duespayment->GetPlayerContext('park77', 501),
            fn () => Ork3::$Lib->duespayment->GetLedgerContext('park77', 'park', 77)] as $context) {
            $this->intercept('/treasury_reconciliation/');
            $response = $context();
            $this->assertSame(1, $this->stopIntercepting());
            $this->assertNotSame(0, $response['Status']);
        }
    }

    public function testDuesFromBeforeTheOpeningCannotBeBookedOrMarked(): void
    {
        $early = $this->addDues(501, ['DuesFrom' => '2025-12-01']);
        $old = $this->addDues(502);
        $this->sql('UPDATE ' . DB_PREFIX . "dues SET created_on = '2025-12-31' WHERE dues_id = $old");
        $good = $this->addDues(503);
        foreach ([$early, $old] as $dues) {
            $this->assertStringContainsString('before your opening balance', $this->refused($this->book($dues)));
            $this->assertStringContainsString('before your opening balance', $this->refused($this->settle([$good, $dues])));
        }
        $this->assertSame(0, $this->links());

        $entry = $this->typedEntry(503, ['entry_date' => '2026-02-01']);
        $this->sql('UPDATE ' . DB_PREFIX . "treasury_reconciliation SET as_of_date = '2026-03-01'");
        $this->refused($this->book($good, ['LinkEntryId' => $entry]));
        $this->assertSame(0, $this->links());
    }

    public function testBookingAsksWhenTheMoneyMayAlreadyBeThere(): void
    {
        $dues = $this->addDues();
        $entry = $this->typedEntry(501, ['entry_date' => '2026-03-10']);

        $asked = $this->book($dues);
        $this->assertSame('Some of these may already be recorded.', $asked['Error']);
        $this->assertSame([true, 'entry_exists', $entry, 0], [$asked['Detail']['NeedsConfirm'],
            $asked['Detail']['Items'][0]['Kind'], $asked['Detail']['Items'][0]['EntryId'], $asked['Detail']['Items'][0]['Row']]);
        $this->assertSame(0, $this->links());

        $this->ok($this->book($dues, ['Confirm' => $asked['Detail']['ConfirmKey']]));
        $this->assertSame(2, $this->scalar('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'treasury_entry'));
    }

    public function testBookingOrMarkingStopsWhenTheLinkCannotBeRead(): void
    {
        $dues = $this->addDues();
        foreach ([fn () => $this->book($dues), fn () => $this->settle([$dues])] as $write) {
            $this->intercept('/dues_payment.*FOR UPDATE/s');
            $response = $write();
            $this->assertSame(1, $this->stopIntercepting());
            $this->assertNotSame(0, $response['Status']);
            $this->assertSame(0, $this->links());
        }
    }
}
