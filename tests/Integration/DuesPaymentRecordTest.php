<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Recording dues and their money together: the dues row, the Treasury entry and the link are saved
 * as one or not at all.
 */
final class DuesPaymentRecordTest extends TestCase
{
    use DuesTreasuryFixture;

    private const USED = 'This form was already used. Reload the page and try again.';
    private const NOT_SAVED = 'The dues could not be saved. Nothing was recorded.';
    private const CANT_LINK = "That entry can't be linked to these dues.";
    private const NOT_YOUR_TREASURY = "You can't record money in that treasury.";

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

    /** A paid six months for $player, with $change applied. */
    private function payRow(int $player = 501, array $change = []): array
    {
        return $change + ['MundaneId' => $player, 'DuesFrom' => '2026-03-01', 'Months' => 6, 'DuesForLife' => 0,
            'Payment' => 'received', 'Amount' => 6, 'PaidOn' => '2026-03-05', 'Method' => 'cash',
            'ReferenceNo' => '', 'LinkEntryId' => 0];
    }

    private function record(array $rows, array $change = [], string $token = 'park77'): array
    {
        return Ork3::$Lib->duespayment->RecordDues($token, $change + ['LedgerType' => 'park', 'LedgerId' => 77,
            'RequestKey' => 'request-key-' . ++$this->keys, 'Confirm' => '', 'Rows' => $rows]);
    }

    /** The one record a successful single-row call reports. */
    private function recorded(array $response): array
    {
        $detail = $this->ok($response);
        $this->assertFalse($detail['Repeated']);
        $this->assertCount(1, $detail['Recorded']);
        return $detail['Recorded'][0];
    }

    private function rowCount(string $table): int
    {
        return $this->scalar('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . $table);
    }

    private function counts(): array
    {
        $out = [];
        foreach (['dues', 'dues_payment', 'treasury_entry', 'treasury_audit', 'danger_audit'] as $t) {
            $out[$t] = $this->rowCount($t);
        }
        return $out;
    }

    private function assertNothingSaved(): void
    {
        global $DB;
        $this->assertFalse($DB->InTrans());
        $this->assertSame(['dues' => 0, 'dues_payment' => 0, 'treasury_entry' => 0, 'treasury_audit' => 0,
            'danger_audit' => 0], $this->counts());
    }

    private function linkRow(int $duesId): ?array
    {
        return $this->row('dues_payment', 'dues_id', $duesId);
    }

    /** A plain Dues entry an officer typed into the park ledger. */
    private function typedEntry(int $player = 501, array $change = []): int
    {
        return (int)$this->ok(Ork3::$Lib->treasury->SaveEntry('park77', $change + ['owner_type' => 'park',
            'owner_id' => 77, 'entry_date' => '2026-03-10', 'direction' => 'credit', 'amount' => 7,
            'category' => 'dues', 'payment_method' => 'check', 'counterparty_player_id' => $player]))['Id'];
    }

    public function testOneRowSavesTheDuesTheEntryAndTheLink(): void
    {
        $this->shareOn(7, 16.67);
        $r = $this->recorded($this->record([$this->payRow(501, ['ReferenceNo' => '44'])]));

        $this->assertSame(
            [501, 'Aldric', '2026-09-01', 1.0, ''],
            [$r['MundaneId'], $r['Persona'], $r['DuesUntil'], $r['KingdomShare'], $r['Reason']]
        );
        $dues = $this->row('dues', 'dues_id', $r['DuesId']);
        $this->assertSame([501, 77, 7, 6, 0], array_map('intval', [$dues['mundane_id'], $dues['park_id'],
            $dues['kingdom_id'], $dues['terms'], $dues['revoked']]));

        $entry = $this->row('treasury_entry', 'id', $r['EntryId']);
        $this->assertSame(
            ['park', '77', '2026-03-05', 'credit', '6.00', 'dues', 'cash', 'Dues, 6 months through Sep 1, 2026',
                'Aldric', '501', '44'],
            array_map('strval', [$entry['owner_type'], $entry['owner_id'], $entry['entry_date'], $entry['direction'],
                $entry['amount'], $entry['category'], $entry['payment_method'], $entry['description'],
                $entry['counterparty'], $entry['counterparty_player_id'], $entry['reference_no']])
        );

        $link = $this->linkRow($r['DuesId']);
        $this->assertSame($r['EntryId'], (int)$link['entry_id']);
        $this->assertSame('16.67', $link['share_percent']);
        $this->assertSame(['', 'request-key-1:0', 1], [$link['no_entry_reason'], $link['request_key'], (int)$link['created_by']]);
    }

    public function testTheKingdomShareFollowsTheAmountPaid(): void
    {
        $this->shareOn(7, 16.67);
        $year = $this->recorded($this->record([$this->payRow(501, ['Months' => 12, 'Amount' => 12])]));
        $this->assertSame(2.0, $year['KingdomShare']);
        $this->assertSame('16.67', $this->linkRow($year['DuesId'])['share_percent']);

        $cheap = $this->recorded($this->record([$this->payRow(502, ['Months' => 12, 'Amount' => 1.5])]));
        $this->assertSame(0.25, $cheap['KingdomShare']);
    }

    public function testAKingdomLedgerOwesNoShare(): void
    {
        $this->openLedger('kingdom', 7, '2026-01-01', 0);
        $r = $this->recorded($this->record([$this->payRow(504)], ['LedgerType' => 'kingdom', 'LedgerId' => 7], 'king7'));
        $this->assertSame(0.0, $r['KingdomShare']);
        $this->assertSame('kingdom', $this->row('treasury_entry', 'id', $r['EntryId'])['owner_type']);
    }

    public function testLifetimeDuesSaveInStrictModeAndOweNoShare(): void
    {
        $r = $this->recorded($this->record([$this->payRow(501, ['DuesForLife' => 1, 'Months' => null, 'Amount' => 50])]));
        $this->assertSame(0.0, $r['KingdomShare']);
        $dues = $this->row('dues', 'dues_id', $r['DuesId']);
        $this->assertSame([1, 6], [(int)$dues['dues_for_life'], (int)$dues['terms']]);
        $this->assertSame('Lifetime dues', $this->row('treasury_entry', 'id', $r['EntryId'])['description']);
    }

    public function testFreeDuesAndMoneyFromBeforeTheOpeningHaveNoEntry(): void
    {
        $free = $this->recorded($this->record([$this->payRow(501, ['Payment' => 'none', 'Amount' => '', 'PaidOn' => '', 'Method' => ''])]));
        $old = $this->recorded($this->record([$this->payRow(502, ['PaidOn' => '2025-12-31', 'Amount' => '', 'Method' => ''])]));

        $this->assertSame([0, 'free', 0.0], [$free['EntryId'], $free['Reason'], $free['KingdomShare']]);
        $this->assertSame([0, 'counted', 0.0], [$old['EntryId'], $old['Reason'], $old['KingdomShare']]);
        foreach ([$free, $old] as $r) {
            $link = $this->linkRow($r['DuesId']);
            $this->assertNull($link['entry_id']);
            $this->assertSame($r['Reason'], $link['no_entry_reason']);
        }
        $this->assertSame(0, $this->rowCount('treasury_entry'));
    }

    public function testWithoutALedgerOnlyTheDuesAreSaved(): void
    {
        $r = $this->recorded($this->record(
            [$this->payRow(501, ['Payment' => '', 'Amount' => 'x'])],
            ['LedgerType' => '', 'LedgerId' => 0]
        ));
        $this->assertSame(0, $r['EntryId']);
        $this->assertSame([1, 0, 0], [$this->rowCount('dues'), $this->rowCount('dues_payment'), $this->rowCount('treasury_entry')]);
    }

    public function testTheDuesRowIsTheOneAddDuesWrites(): void
    {
        $r = $this->recorded($this->record([$this->payRow()]));
        $direct = $this->ok(Ork3::$Lib->player->AddDues(['Token' => 'park77', 'MundaneId' => 501,
            'DuesFrom' => '2026-03-01', 'Months' => 6, 'DuesPeriodType' => 'month', 'DuesForLife' => 0]));

        $ours = $this->row('dues', 'dues_id', $r['DuesId']);
        $theirs = $this->row('dues', 'dues_id', (int)$direct[0]);
        unset($ours['dues_id'], $theirs['dues_id']);
        $this->assertSame($theirs, $ours);
    }

    public function testSendingTheSameFormAgainAddsNothing(): void
    {
        $data = ['RequestKey' => 'same-form-key'];
        $first = $this->recorded($this->record([$this->payRow()], $data));
        $before = $this->counts();

        $again = $this->ok($this->record([$this->payRow()], $data));
        $this->assertTrue($again['Repeated']);
        $this->assertSame([$first], $again['Recorded']);
        $this->assertSame($before, $this->counts());

        $this->assertSame(self::USED, $this->refused($this->record([$this->payRow(), $this->payRow(502)], $data)));
        $this->assertSame(self::USED, $this->refused($this->record([$this->payRow(502)], $data)));
        $this->assertSame($before, $this->counts());
    }

    public function testAnUnlinkedDuesEntryNearTheDateAsksFirst(): void
    {
        $entry = $this->typedEntry();
        $before = $this->counts();

        $asked = $this->record([$this->payRow()]);
        $this->assertSame('Some of these may already be recorded.', $asked['Error']);
        $this->assertNotSame(0, $asked['Status']);
        $this->assertTrue($asked['Detail']['NeedsConfirm']);
        $this->assertSame([['Row' => 0, 'Kind' => 'entry_exists', 'MundaneId' => 501, 'Persona' => 'Aldric',
            'EntryId' => $entry, 'DuesId' => 0, 'Amount' => 7.0, 'Date' => '2026-03-10']], $asked['Detail']['Items']);
        $this->assertSame($before, $this->counts());

        $this->assertNotSame(0, $this->record([$this->payRow()], ['Confirm' => 'something else'])['Status']);
        $this->assertSame($before, $this->counts());

        $this->recorded($this->record([$this->payRow()], ['Confirm' => $asked['Detail']['ConfirmKey']]));
        $this->assertSame(2, $this->rowCount('treasury_entry'));
    }

    public function testEntriesFarAwayVoidedOrForSomeoneElseDoNotAsk(): void
    {
        $this->typedEntry(501, ['entry_date' => '2026-03-20']);
        $this->typedEntry(502);
        $this->typedEntry(501, ['category' => 'donation']);
        $this->ok(Ork3::$Lib->treasury->DeleteEntry('park77', 'park', 77, $this->typedEntry()));
        $this->recorded($this->record([$this->payRow()]));
    }

    public function testDuesAlreadyRecordedTodayAskFirstEvenWithoutALedger(): void
    {
        $none = ['LedgerType' => '', 'LedgerId' => 0];
        $first = $this->recorded($this->record([$this->payRow()], $none));

        $asked = $this->record([$this->payRow()], $none);
        $this->assertNotSame(0, $asked['Status']);
        $this->assertSame('dues_exist', $asked['Detail']['Items'][0]['Kind']);
        $this->assertSame(501, $asked['Detail']['Items'][0]['MundaneId']);
        $this->assertSame(1, $this->rowCount('dues'));

        $this->recorded($this->record([$this->payRow()], $none + ['Confirm' => $asked['Detail']['ConfirmKey']]));
        $this->assertSame(2, $this->rowCount('dues'));
        $this->assertNotSame(0, $first['DuesId']);
    }

    public function testAnExistingEntryCanBeLinked(): void
    {
        $this->shareOn(7, 100);
        $entry = $this->typedEntry(501, ['amount' => 0.75]);
        // Amount, method and date on the form are not used: the entry already says.
        $r = $this->recorded($this->record([$this->payRow(501, ['LinkEntryId' => $entry, 'Amount' => '', 'Method' => ''])]));

        $this->assertSame($entry, $r['EntryId']);
        $this->assertSame(0.75, $r['KingdomShare']);
        $this->assertSame($entry, (int)$this->linkRow($r['DuesId'])['entry_id']);
        $this->assertSame(1, $this->rowCount('treasury_entry'));
    }

    public function testAnEntryThatDoesNotFitCannotBeLinked(): void
    {
        $others = $this->typedEntry(502);
        $mine = $this->typedEntry(501);
        $donation = $this->typedEntry(501, ['category' => 'donation']);
        $voided = $this->typedEntry(501);
        $this->ok(Ork3::$Lib->treasury->DeleteEntry('park77', 'park', 77, $voided));

        foreach ([$others, $donation, $voided, 9999] as $id) {
            $response = $this->record([$this->payRow(501, ['LinkEntryId' => $id])]);
            $this->assertSame([0 => self::CANT_LINK], $response['Detail']['Rows'], "entry $id");
        }
        $this->assertSame(0, $this->rowCount('dues'));

        $this->recorded($this->record([$this->payRow(501, ['LinkEntryId' => $mine])]));
        $again = $this->record([$this->payRow(501, ['LinkEntryId' => $mine, 'DuesFrom' => '2026-09-01'])]);
        $this->assertSame(self::CANT_LINK, $again['Error']);
        $this->assertSame(1, $this->rowCount('dues'));
    }

    public function testAPlayerOfAnotherParkIsRefused(): void
    {
        $response = $this->record([$this->payRow(504)]);
        $this->assertSame([0 => "Dag belongs to another park, so their dues can't be recorded here."], $response['Detail']['Rows']);
        // Nor without a ledger: the officer has no authority over that park.
        $response = $this->record([$this->payRow(504)], ['LedgerType' => '', 'LedgerId' => 0]);
        $this->assertSame([0 => "You can't record dues for Dag."], $response['Detail']['Rows']);
        $this->assertNothingSaved();
    }

    public function testTheLedgerNeedsAuthorityAndAnOpeningBalance(): void
    {
        $this->openLedger('kingdom', 7, '2026-01-01', 0);
        $this->assertSame(
            self::NOT_YOUR_TREASURY,
            $this->refused($this->record([$this->payRow()], ['LedgerType' => 'kingdom', 'LedgerId' => 7]))
        );
        $this->assertSame(
            'That treasury has no opening balance yet.',
            $this->refused($this->record([$this->payRow(504)], ['LedgerId' => 78], 'king7'))
        );
        $this->assertNotSame(0, $this->record([$this->payRow()], [], 'nobody')['Status']);
        $this->assertNothingSaved();
    }

    public function testTheFormIsChecked(): void
    {
        $this->refused($this->record([]));
        $this->refused($this->record(array_fill(0, 51, $this->payRow())));
        $this->refused($this->record([$this->payRow(), $this->payRow()]));
        $this->refused($this->record([$this->payRow()], ['RequestKey' => 'short']));
        $this->refused($this->record([$this->payRow()], ['RequestKey' => "has spaces'--"]));
        $this->refused($this->record([$this->payRow()], ['LedgerType' => 'event']));

        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        foreach ([['DuesFrom' => '2026-02-30'], ['Months' => 0], ['Months' => 521], ['Months' => '1.5'],
            ['Payment' => ''], ['PaidOn' => $tomorrow], ['PaidOn' => 'soon'], ['Amount' => 0], ['Amount' => 0.001],
            ['Amount' => 'six'], ['Amount' => 1e11], ['Method' => 'barter'], ['MundaneId' => 9999]] as $change) {
            $response = $this->record([$this->payRow(501, $change)]);
            $this->assertNotSame(0, $response['Status'], json_encode($change));
            $this->assertArrayHasKey(0, $response['Detail']['Rows'], json_encode($change));
        }
        $this->assertNothingSaved();
    }

    public function testALegendsDuesAreRefused(): void
    {
        $this->sql("SET SESSION sql_mode=''");
        $this->sql('INSERT INTO ' . DB_PREFIX . "mundane (mundane_id, persona, username, park_id, kingdom_id, active, is_legend)
            VALUES (591, 'Old Guard', 'oldguard', 77, 7, 1, 1)");
        $this->sql("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $this->assertSame([0 => Legend::REFUSED], $this->record([$this->payRow(591)])['Detail']['Rows']);
        $this->assertNothingSaved();
    }

    public function testOneBadRowSavesNothing(): void
    {
        $response = $this->record([$this->payRow(501), $this->payRow(502), $this->payRow(503, ['Amount' => -1])]);
        $this->assertSame([2], array_keys($response['Detail']['Rows']));
        $this->assertNothingSaved();
    }

    public function testARefusedLaterRowRollsBackTheEarlierOnes(): void
    {
        $this->refuse('dues', 'mundane_id <> 503');
        $response = $this->record([$this->payRow(501), $this->payRow(502), $this->payRow(503)]);
        $this->assertSame([2 => self::NOT_SAVED], $response['Detail']['Rows']);
        $this->assertNothingSaved();
    }

    public static function refusedTables(): array
    {
        return [['dues', 'mundane_id < 0'], ['dues_payment', 'dues_id < 0'], ['treasury_entry', 'amount < 0'],
            ['treasury_audit', 'entry_id < 0']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedTables')]
    public function testAWriteTheDatabaseRefusesLeavesNothingBehind(string $table, string $unless): void
    {
        $this->refuse($table, $unless);
        $response = $this->record([$this->payRow()]);
        $this->assertNotSame(0, $response['Status'], json_encode($response));
        $this->assertArrayHasKey(0, $response['Detail']['Rows']);
        $this->assertNothingSaved();
    }

    public function testThePlayerContextOffersTheTreasuriesTheOfficerCanUse(): void
    {
        $this->openLedger('kingdom', 7, '2026-02-01', 0);
        $park = ['Type' => 'park', 'Id' => 77, 'Name' => 'Iron Keep', 'OpeningDate' => '2026-01-01'];
        $context = $this->ok(Ork3::$Lib->duespayment->GetPlayerContext('park77', 501));
        $this->assertSame(['Aldric', 77, 7, 'month', 6, 6.0, 0.0, '', 0], [$context['Persona'], $context['ParkId'],
            $context['KingdomId'], $context['PeriodType'], $context['Period'], $context['DuesAmount'],
            $context['SharePercent'], $context['DuesUntil'], $context['DuesForLife']]);
        $this->assertSame([$park], $context['Ledgers']);
        $this->assertSame(520, $context['MaxMonths']);

        $context = $this->ok(Ork3::$Lib->duespayment->GetPlayerContext('king7', 501));
        $this->assertSame([$park, ['Type' => 'kingdom', 'Id' => 7, 'Name' => 'Kingdom Seven',
            'OpeningDate' => '2026-02-01']], $context['Ledgers']);

        $this->refused(Ork3::$Lib->duespayment->GetPlayerContext('park78', 501));
        $this->refused(Ork3::$Lib->duespayment->GetPlayerContext('nobody', 501));
    }

    public function testAParkWithoutAnOpeningBalanceIsOfferedNoTreasury(): void
    {
        $this->openLedger('kingdom', 7, '2026-02-01', 0);
        $this->assertSame([], $this->ok(Ork3::$Lib->duespayment->GetPlayerContext('king7', 504))['Ledgers']);
    }

    public function testTheLedgerContextSaysWhetherItIsInUseAndWhatDuesCost(): void
    {
        $this->assertSame(
            ['InUse' => true, 'OpeningDate' => '2026-01-01', 'KingdomId' => 7, 'PeriodType' => 'month', 'Period' => 6,
                'DuesAmount' => 6.0, 'SharePercent' => 0.0, 'MaxRows' => 50, 'MaxMonths' => 520],
            $this->ok(Ork3::$Lib->duespayment->GetLedgerContext('park77', 'park', 77))
        );
        $context = $this->ok(Ork3::$Lib->duespayment->GetLedgerContext('king7', 'kingdom', 7));
        $this->assertSame([false, '', 7], [$context['InUse'], $context['OpeningDate'], $context['KingdomId']]);
        $this->refused(Ork3::$Lib->duespayment->GetLedgerContext('park77', 'kingdom', 7));

        // Kingdom 8 has set nothing up.
        $this->sql('DELETE FROM ' . DB_PREFIX . 'configuration');
        $context = $this->ok(Ork3::$Lib->duespayment->GetLedgerContext('park77', 'park', 77));
        $this->assertSame(['month', 6, null, 0.0], [$context['PeriodType'], $context['Period'], $context['DuesAmount'],
            $context['SharePercent']]);
    }

    public function testAConfirmedFormSentAgainAsksAgain(): void
    {
        // Without a ledger no request key is stored, so the confirm key has to stop the repeat.
        $none = ['LedgerType' => '', 'LedgerId' => 0];
        $this->recorded($this->record([$this->payRow()], $none));
        $confirm = $none + ['Confirm' => $this->record([$this->payRow()], $none)['Detail']['ConfirmKey']];
        $this->recorded($this->record([$this->payRow()], $confirm));

        $this->assertNotSame(0, $this->record([$this->payRow()], $confirm)['Status']);
        $this->assertSame(2, $this->rowCount('dues'));
    }

    public function testASecondClickWaitsForTheFirstAndReturnsItsResult(): void
    {
        $data = ['RequestKey' => 'double-click-key'];
        $first = null;
        $this->intercept('/mundane.*FOR UPDATE/s', function () use (&$first, $data): void {
            $first = (new DuesPayment())->RecordDues('park77', $data + ['LedgerType' => 'park', 'LedgerId' => 77,
                'Confirm' => '', 'Rows' => [$this->payRow()]]);
        });
        $second = $this->record([$this->payRow()], $data);
        $this->assertSame(1, $this->stopIntercepting(), 'The players were not locked before the checks.');
        $this->assertTrue($this->ok($second)['Repeated']);
        $this->assertSame($first['Detail']['Recorded'], $second['Detail']['Recorded']);
    }

    public function testAnEntryFromBeforeTheOpeningCannotBeLinked(): void
    {
        $entry = $this->typedEntry();
        $this->sql('UPDATE ' . DB_PREFIX . "treasury_reconciliation SET as_of_date = '2026-04-01'");
        $response = $this->record([$this->payRow(501, ['LinkEntryId' => $entry])]);
        $this->assertSame(self::CANT_LINK, $response['Error']);
        $this->assertSame(0, $this->rowCount('dues'));
    }

    public static function readsBeforeRecording(): array
    {
        return ['players' => ['/mundane.*FOR UPDATE/s'], 'request key' => ['/request_key IN/'],
            'similar entries' => ['/entry_date BETWEEN/'], 'similar dues' => ['/ork_dues WHERE mundane_id/']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('readsBeforeRecording')]
    public function testACheckThatCannotBeMadeSavesNothing(string $pattern): void
    {
        $this->intercept($pattern);
        $response = $this->record([$this->payRow()]);
        $this->assertSame(1, $this->stopIntercepting());
        $this->assertNotSame(0, $response['Status']);
        $this->assertNothingSaved();
    }
}
