<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Dues Share: the percentage of each park dues payment that the kingdom is owed, set per kingdom with a rate
 * per park level. Each payment keeps the rate it was recorded at.
 */
final class DuesShareTest extends TestCase
{
    use DuesTreasuryFixture;

    private mixed $realDuesPayment = null;
    private mixed $realTransfer = null;
    private int $keys = 0;

    protected function setUp(): void
    {
        $this->setUpDues();
        $this->realDuesPayment = Ork3::$Lib->duespayment ?? null;
        $this->realTransfer = Ork3::$Lib->treasurytransfer ?? null;
        // The shared instances were built before these tables existed.
        Ork3::$Lib->duespayment = new DuesPayment();
        Ork3::$Lib->treasurytransfer = new TreasuryTransfer();
        $this->openLedger('park', 77, '2026-01-01', 100);
        $this->openLedger('park', 78, '2026-01-01', 100);
    }

    protected function tearDown(): void
    {
        if ($this->realDuesPayment !== null) {
            Ork3::$Lib->duespayment = $this->realDuesPayment;
        }
        if ($this->realTransfer !== null) {
            Ork3::$Lib->treasurytransfer = $this->realTransfer;
        }
        $this->tearDownDues();
    }

    private function record(int $player, float $amount, array $change = [], string $type = 'park', int $id = 77): array
    {
        return Ork3::$Lib->duespayment->RecordDues('king7', ['LedgerType' => $type, 'LedgerId' => $id,
            'RequestKey' => 'share-key-' . ++$this->keys, 'Confirm' => '', 'Rows' => [$change + [
                'MundaneId' => $player, 'DuesFrom' => '2026-03-01', 'Months' => 6, 'DuesForLife' => 0,
                'Payment' => 'received', 'Amount' => $amount, 'PaidOn' => '2026-03-05', 'Method' => 'cash',
                'ReferenceNo' => '', 'LinkEntryId' => 0]]]);
    }

    /** The one record saved. */
    private function paid(int $player, float $amount, array $change = [], int $park = 77): array
    {
        return $this->ok($this->record($player, $amount, $change, 'park', $park))['Recorded'][0];
    }

    private function owed(int $park = 77): array
    {
        return $this->ok(Ork3::$Lib->treasurytransfer->GetParkOwed('king7', $park));
    }

    private function percentOf(array $recorded): ?string
    {
        $value = $this->row('dues_payment', 'dues_id', $recorded['DuesId'])['share_percent'];
        return $value === null ? null : (string)$value;
    }

    private function save(array $data, string $token = 'king7', int $kingdom = 7): array
    {
        return Ork3::$Lib->duespayment->SaveShareSettings($token, $kingdom, $data
            + ['Enabled' => '1', 'Percent' => '25', 'Levels' => '{}']);
    }

    private function settings(string $token = 'king7'): array
    {
        return $this->ok(Ork3::$Lib->duespayment->GetShareSettings($token, 7));
    }

    private function rows(string $table): int
    {
        return $this->scalar('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . $table);
    }

    private function parkPercent(int $park = 77): float
    {
        return $this->ok(Ork3::$Lib->duespayment->GetLedgerContext('king7', 'park', $park))['SharePercent'];
    }

    public function testOffByDefaultEarmarksNothing(): void
    {
        $r = $this->paid(501, 12);
        $this->assertSame(0.0, $r['KingdomShare']);
        $this->assertSame('0.00', $this->percentOf($r));
        $this->assertSame([0.0, 0.0, false], [$this->owed()['Share'], $this->owed()['Owed'], $this->owed()['ShareEnabled']]);
        $this->assertSame(0.0, $this->parkPercent());
        $this->assertSame(0.0, $this->ok(Ork3::$Lib->duespayment->GetPlayerContext('king7', 501))['SharePercent']);
    }

    public function testQuarterOfTwelveIsThree(): void
    {
        $this->ok($this->save([]));
        $this->assertSame(25.0, $this->parkPercent());
        $this->assertSame(3.0, $this->paid(501, 12)['KingdomShare']);
        $this->assertSame(9.0, $this->paid(502, 36, ['Months' => 36])['KingdomShare']);
        $this->assertSame([12.0, true], [$this->owed()['Share'], $this->owed()['ShareEnabled']]);
    }

    public function testEachPaymentIsRoundedToTheCent(): void
    {
        $this->shareOn(7, 16.67);
        // 1.000200 and 0.500100 and 0.000500 -> 0.00
        $this->assertSame(1.0, $this->paid(501, 6)['KingdomShare']);
        $this->assertSame(0.5, $this->paid(502, 3)['KingdomShare']);
        $this->shareOn(7, 0.5);
        // Exactly half a cent goes up, the same in the reply as in what is owed.
        $this->assertSame(0.01, $this->paid(503, 1)['KingdomShare']);
        $this->assertSame(1.51, $this->owed()['Share']);
    }

    public function testLevelRateOverridesDefault(): void
    {
        $this->shareOn(7, 25, [2 => 10]);
        $this->assertSame([25.0, 10.0], [$this->parkPercent(77), $this->parkPercent(78)]);
        $this->assertSame(1.2, $this->paid(504, 12, [], 78)['KingdomShare']);
        $this->assertSame(1.2, $this->owed(78)['Share']);
    }

    public function testLevelZeroExempts(): void
    {
        $this->shareOn(7, 25, [2 => 0]);
        $this->assertSame(0.0, $this->parkPercent(78));
        $this->assertSame(0.0, $this->paid(504, 12, [], 78)['KingdomShare']);
    }

    public function testNoLevelUsesDefault(): void
    {
        $this->shareOn(7, 25, [1 => 10, 3 => 50]);
        $this->sql('UPDATE ' . DB_PREFIX . 'park SET parktitle_id = 0 WHERE park_id = 77');
        $this->assertSame(25.0, $this->parkPercent());
        // A level that belongs to another kingdom, or that this one has deleted, is no level here.
        $this->sql('UPDATE ' . DB_PREFIX . 'park SET parktitle_id = 3 WHERE park_id = 77');
        $this->assertSame(25.0, $this->parkPercent());
        $this->sql('UPDATE ' . DB_PREFIX . 'park SET parktitle_id = 1 WHERE park_id = 77');
        $this->sql('DELETE FROM ' . DB_PREFIX . 'parktitle WHERE parktitle_id = 1');
        $this->assertSame(25.0, $this->parkPercent());
    }

    public function testAKingdomLedgerEarmarksNothing(): void
    {
        $this->shareOn(7, 25);
        $this->openLedger('kingdom', 7, '2026-01-01', 0);
        $this->assertSame(0.0, $this->ok(Ork3::$Lib->duespayment->GetLedgerContext('king7', 'kingdom', 7))['SharePercent']);
        $r = $this->ok($this->record(501, 12, [], 'kingdom', 7))['Recorded'][0];
        $this->assertSame([0.0, '0.00'], [$r['KingdomShare'], $this->percentOf($r)]);
    }

    public function testRateChangeAndLevelChangeKeepOldShares(): void
    {
        $this->shareOn(7, 25, [2 => 10]);
        $first = $this->paid(501, 12);
        $this->shareOn(7, 50, [2 => 10]);
        $this->assertSame(3.0, $this->owed()['Share']);
        $this->sql('UPDATE ' . DB_PREFIX . 'park SET parktitle_id = 2 WHERE park_id = 77');
        $second = $this->paid(502, 12);
        $this->assertSame(['25.00', '10.00'], [$this->percentOf($first), $this->percentOf($second)]);
        $this->assertSame(4.2, $this->owed()['Share']);
    }

    public function testAmountCorrectionFollowsStoredRate(): void
    {
        $this->shareOn(7, 25);
        $r = $this->paid(501, 12);
        $this->shareOn(7, 50);
        foreach ([[20, 5.0], [8, 2.0]] as [$amount, $share]) {
            $saved = $this->ok(Ork3::$Lib->treasury->GetEntry('park77', 'park', 77, $r['EntryId']));
            $this->ok(Ork3::$Lib->treasury->SaveEntry('park77', ['owner_type' => 'park', 'owner_id' => 77,
                'id' => $r['EntryId'], 'entry_date' => '2026-03-05', 'direction' => 'credit', 'amount' => $amount,
                'category' => 'dues', 'payment_method' => 'cash', 'counterparty_player_id' => 501,
                'expected_version' => $saved['version']]));
            $this->assertSame($share, $this->owed()['Share']);
        }
    }

    public function testASavedFormSentAgainReportsTheStoredShare(): void
    {
        $this->shareOn(7, 25);
        $data = ['RequestKey' => 'share-repeat-key', 'LedgerType' => 'park', 'LedgerId' => 77, 'Confirm' => '',
            'Rows' => [['MundaneId' => 501, 'DuesFrom' => '2026-03-01', 'Months' => 6, 'DuesForLife' => 0,
                'Payment' => 'received', 'Amount' => 12, 'PaidOn' => '2026-03-05', 'Method' => 'cash']]];
        $this->ok(Ork3::$Lib->duespayment->RecordDues('park77', $data));
        $this->shareOn(7, 50);
        $again = $this->ok(Ork3::$Lib->duespayment->RecordDues('park77', $data));
        $this->assertSame([true, 3.0], [$again['Repeated'], $again['Recorded'][0]['KingdomShare']]);
    }

    public function testBookedAndLinkedMoneyTakeTheRateOfTheDayTheyAreBooked(): void
    {
        $this->shareOn(7, 25);
        $dues = (int)$this->ok(Ork3::$Lib->player->AddDues(['Token' => 'park77', 'MundaneId' => 501,
            'DuesFrom' => '2026-03-01', 'Months' => 6, 'DuesPeriodType' => 'month', 'DuesForLife' => 0]))[0];
        $this->ok(Ork3::$Lib->duespayment->BookDues('park77', 'park', 77, ['DuesId' => $dues, 'Amount' => 12,
            'PaidOn' => '2026-03-05', 'Method' => 'cash', 'LinkEntryId' => 0]));
        $this->assertSame('25.00', (string)$this->row('dues_payment', 'dues_id', $dues)['share_percent']);
        $this->assertSame(3.0, $this->owed()['Share']);
    }

    public function testAPaymentRecordedBeforeRatesKeepsItsShare(): void
    {
        $this->shareOn(7, 25);
        $r = $this->paid(501, 12);
        $this->sql('UPDATE ' . DB_PREFIX . "dues_payment SET share_percent = NULL, kingdom_share = 20
            WHERE dues_id = {$r['DuesId']}");
        // Capped at the amount, as before.
        $this->assertSame(12.0, $this->owed()['Share']);
    }

    public function testTurningShareOffKeepsWhatIsOwedPayable(): void
    {
        $this->shareOn(7, 25);
        $this->openLedger('kingdom', 7, '2026-01-01', 0);
        $this->paid(501, 12);
        $this->ok($this->save(['Enabled' => '0']));
        $this->assertSame(0.0, $this->paid(502, 12)['KingdomShare']);
        $owed = $this->owed();
        $this->assertSame([3.0, 3.0, false], [$owed['Share'], $owed['Owed'], $owed['ShareEnabled']]);
        $kingdom = $this->ok(Ork3::$Lib->treasurytransfer->GetKingdomOwed('king7', 7));
        $this->assertFalse($kingdom['ShareEnabled']);
        $this->assertSame(3.0, $kingdom['Parks'][0]['Owed']);
    }

    public function testLifetimeDuesShare(): void
    {
        $this->shareOn(7, 25);
        $r = $this->paid(501, 100, ['DuesForLife' => 1]);
        $this->assertSame(25.0, $r['KingdomShare']);
        $this->assertSame(25.0, $this->owed()['Share']);
    }

    public function testSettingsSaveAndReadBack(): void
    {
        $before = $this->settings();
        $this->assertSame(
            [false, 0.0, false, 6.0],
            [$before['Enabled'], $before['Percent'], $before['Configured'], $before['DuesAmount']]
        );
        $this->assertSame([['ParkTitleId' => 2, 'Title' => 'Barony', 'Percent' => null],
            ['ParkTitleId' => 1, 'Title' => 'Shire', 'Percent' => null]], $before['Levels']);

        $this->ok($this->save(['Percent' => '12.5', 'Levels' => ['1' => '0', '2' => '']]));
        $after = $this->settings();
        $this->assertSame(
            [true, 12.5, true, null],
            [$after['Enabled'], $after['Percent'], $after['Configured'], $after['SuggestedPercent']]
        );
        $this->assertSame([null, 0.0], array_column($after['Levels'], 'Percent'));

        $this->ok($this->save(['Percent' => 100, 'Levels' => '{"2":"33.33"}']));
        $again = $this->settings();
        $this->assertSame([100.0, [33.33, null]], [$again['Percent'], array_column($again['Levels'], 'Percent')]);
        $this->assertSame(1, $this->rows('dues_share'));
    }

    public function testParkOfficerCannotSaveSettings(): void
    {
        foreach (['park77', 'park78', 'nobody'] as $token) {
            $this->refused($this->save([], $token));
            $this->refused(Ork3::$Lib->duespayment->GetShareSettings($token, 7));
        }
        $this->refused($this->save([], 'king7', 8));
        $this->assertSame(0, $this->rows('dues_share'));
    }

    public function testForeignParkTitleRefused(): void
    {
        foreach (['{"3":"10"}', '{"3":""}', '{"1abc":"10"}', '{"99":"10"}'] as $levels) {
            $this->refused($this->save(['Levels' => $levels]));
        }
        $this->assertSame(0, $this->rows('dues_share'));
    }

    public function testPercentOutOfRangeRefused(): void
    {
        foreach (['-1', '100.01', 'abc', '12.345', '', ['5']] as $bad) {
            $this->refused($this->save(['Percent' => $bad]));
        }
        foreach (['{"1":"-1"}', '{"1":"101"}', '{"1":"x"}', '{"1":"1.001"}', 'not json', '5'] as $bad) {
            $this->refused($this->save(['Levels' => $bad]));
        }
        foreach (['maybe', '', null] as $bad) {
            $this->refused($this->save(['Enabled' => $bad]));
        }
        $this->assertSame(0, $this->rows('dues_share'));
    }

    public function testASettingsSaveThatDoesNotLandIsReported(): void
    {
        $this->refuse('dues_share', 'percent < 10');
        $this->refused($this->save(['Percent' => '25']));
        $this->assertSame(0, $this->rows('dues_share'));
    }

    public function testFailedSettingsReadRefusesRecord(): void
    {
        $this->shareOn(7, 25);
        $this->intercept('/dues_share/');
        $this->refused($this->record(501, 12));
        $this->assertSame(1, $this->stopIntercepting());
        foreach (['dues', 'dues_payment', 'treasury_entry'] as $table) {
            $this->assertSame(0, $this->rows($table), $table);
        }

        $dues = (int)$this->ok(Ork3::$Lib->player->AddDues(['Token' => 'park77', 'MundaneId' => 501,
            'DuesFrom' => '2026-03-01', 'Months' => 6, 'DuesPeriodType' => 'month', 'DuesForLife' => 0]))[0];
        $this->intercept('/dues_share/');
        $this->refused(Ork3::$Lib->duespayment->BookDues('park77', 'park', 77, ['DuesId' => $dues, 'Amount' => 12,
            'PaidOn' => '2026-03-05', 'Method' => 'cash', 'LinkEntryId' => 0]));
        $this->assertSame(1, $this->stopIntercepting());
        $this->assertSame([0, 0], [$this->rows('dues_payment'), $this->rows('treasury_entry')]);
    }

    public function testFailedReadsAreNotShownAsNoShare(): void
    {
        $this->shareOn(7, 25);
        $calls = [
            fn () => Ork3::$Lib->duespayment->GetLedgerContext('king7', 'park', 77),
            fn () => Ork3::$Lib->duespayment->GetPlayerContext('king7', 501),
            fn () => Ork3::$Lib->duespayment->GetShareSettings('king7', 7),
            fn () => Ork3::$Lib->treasurytransfer->GetParkOwed('king7', 77),
            fn () => Ork3::$Lib->treasurytransfer->GetKingdomOwed('king7', 7),
        ];
        foreach ($calls as $call) {
            $this->intercept('/dues_share/');
            $this->refused($call());
            $this->assertSame(1, $this->stopIntercepting());
        }
    }

    public function testSuggestedPercent(): void
    {
        $this->assertSame(16.67, $this->settings()['SuggestedPercent']);
        $this->sql('UPDATE ' . DB_PREFIX . "configuration SET value = '\"0\"' WHERE `key` = 'KingdomDuesTake'");
        $this->assertNull($this->settings()['SuggestedPercent']);
    }
}
