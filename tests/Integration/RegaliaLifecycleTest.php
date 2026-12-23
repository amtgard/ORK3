<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Regalia data through a player merge and through Legend (In Memoriam) status
 * (spec §6 and §8): the survivor of a merge keeps their own values and gains
 * what they lack, and a Legend's assignments end for good.
 */
final class RegaliaLifecycleTest extends TestCase
{
    private RegaliaFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;

    /** @var list<int> players handed to MergePlayer, for the audit rows it writes */
    private array $merged = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = RegaliaFixture::create();
        $this->park = $this->fixture->firstParkId();
        $this->kingdom = $this->fixture->kingdomIdForPark($this->park);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->fixture)) {
            if ($this->merged) {
                $this->fixture->pdo()->exec(
                    'DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Player::MergePlayer' AND entity_id IN ("
                    . implode(',', $this->merged) . ')'
                );
            }
            $this->fixture->cleanup();
        }
    }

    private function player(string $suffix = 'wearer'): int
    {
        $id = $this->fixture->addPlayer($this->park, $suffix)['mundane_id'];
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET penalty_box = 0, suspended = 0 WHERE mundane_id = ' . $id);

        return $id;
    }

    private function officer(): int
    {
        $id = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET penalty_box = 0, suspended = 0 WHERE mundane_id = ' . $id);

        return $id;
    }

    /** @param array<string, mixed> $input */
    private function save(int $playerId, array $input): void
    {
        $this->assertSame(0, Regalia::save($playerId, $playerId, $input)['Status']);
    }

    private function pick(int $playerId, int $makerId): void
    {
        $this->fixture->pdo()->exec('INSERT INTO ' . DB_PREFIX . "regalia_maker (mundane_id, maker_id) VALUES ({$playerId}, {$makerId})");
    }

    private function coordinator(int $kingdomId, int $mundaneId, int $appointedBy = 0): void
    {
        $this->fixture->pdo()->exec(
            'INSERT INTO ' . DB_PREFIX . "regalia_coordinator (kingdom_id, mundane_id, appointed_by) VALUES ({$kingdomId}, {$mundaneId}, {$appointedBy})"
        );
    }

    /** An assignment row written as it stands; $expires is days from now. */
    private function assignment(int $playerId, int $makerId, string $piece, int $createdBy, int $expires = 100, int $courtAwardId = 0, int $itemId = 0): int
    {
        $this->fixture->pdo()->exec(
            'INSERT INTO ' . DB_PREFIX . "regalia_assignment (mundane_id, maker_id, piece, court_award_id, item_id, created_by, expires_at)
             VALUES ({$playerId}, {$makerId}, '{$piece}', {$courtAwardId}, {$itemId}, {$createdBy}, NOW() + INTERVAL {$expires} DAY)"
        );

        return (int) $this->fixture->pdo()->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function row(int $assignmentId): array
    {
        return $this->fixture->pdo()
            ->query('SELECT * FROM ' . DB_PREFIX . 'regalia_assignment WHERE assignment_id = ' . $assignmentId)
            ->fetch(PDO::FETCH_ASSOC);
    }

    private function assertOpen(int $assignmentId, int $playerId, int $makerId, string $why = ''): void
    {
        $row = $this->row($assignmentId);
        $this->assertNull($row['ended_at'], $why);
        $this->assertSame([$playerId, $makerId], [(int) $row['mundane_id'], (int) $row['maker_id']], $why);
    }

    private function assertEnded(int $assignmentId, string $reason, int $endedBy, string $why = ''): void
    {
        $row = $this->row($assignmentId);
        $this->assertNotNull($row['ended_at'], $why);
        $this->assertSame([$reason, $endedBy], [(string) $row['end_reason'], (int) $row['ended_by']], $why);
    }

    private function assertNothingLeft(int $mundaneId): void
    {
        foreach ([
            'regalia_profile' => "mundane_id = {$mundaneId}",
            'regalia_value' => "mundane_id = {$mundaneId}",
            'regalia_maker' => "mundane_id = {$mundaneId} OR maker_id = {$mundaneId}",
            'regalia_coordinator' => "mundane_id = {$mundaneId} OR appointed_by = {$mundaneId}",
            'regalia_assignment' => "mundane_id = {$mundaneId} OR maker_id = {$mundaneId} OR created_by = {$mundaneId} OR ended_by = {$mundaneId}",
        ] as $table => $where) {
            $this->assertSame(0, $this->fixture->count($table, $where), $table);
        }
    }

    public function testMergeKeepsTheSurvivorsValuesAndGainsTheOnesTheyLack(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $this->save($from, ['Silhouette' => 'tapered', 'Unit' => 'cm', 'Fields' => ['chest' => '100', 'waist' => '80', 'general_notes' => "wool \u{1F411}"]]);
        $this->save($to, ['Silhouette' => 'full', 'Unit' => 'in', 'Fields' => ['chest' => '44']]);
        $mine = Regalia::load($to);

        $this->assertTrue(Regalia::mergePlayers($from, $to));

        $after = Regalia::load($to);
        $this->assertSame(['full', 'in'], [$after['Silhouette'], $after['Unit']]);
        $this->assertSame($mine['Values']['chest'], $after['Values']['chest']);
        $this->assertSame('80.00000', $after['Values']['waist']['Cm']);
        $this->assertSame("wool \u{1F411}", $after['Values']['general_notes']['Value']);
        $this->assertNothingLeft($from);
    }

    public function testMergeGivesASurvivorWithoutAProfileTheMergedOne(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $this->save($from, ['Silhouette' => 'curved', 'Unit' => 'cm', 'Fields' => ['chest' => '100']]);

        $this->assertTrue(Regalia::mergePlayers($from, $to));

        $after = Regalia::load($to);
        $this->assertSame(['curved', 'cm', '100.00000'], [$after['Silhouette'], $after['Unit'], $after['Values']['chest']['Cm']]);
        $this->assertNothingLeft($from);
    }

    public function testMergeRepointsPicksBothWaysWithoutDuplicatesOrSelfPicks(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $shared = $this->player('shared');
        $only = $this->player('only');
        $this->pick($from, $shared);
        $this->pick($to, $shared);
        $this->pick($from, $only);
        $this->pick($from, $to);
        $this->pick($to, $from);
        $this->pick($shared, $from);
        $this->pick($shared, $to);
        $this->pick($only, $from);

        $this->assertTrue(Regalia::mergePlayers($from, $to));

        $this->assertSame(2, $this->fixture->count('regalia_maker', "mundane_id = {$to}"));
        $this->assertSame(1, $this->fixture->count('regalia_maker', "mundane_id = {$to} AND maker_id = {$shared}"));
        $this->assertSame(1, $this->fixture->count('regalia_maker', "mundane_id = {$to} AND maker_id = {$only}"));
        $this->assertSame(1, $this->fixture->count('regalia_maker', "mundane_id = {$shared} AND maker_id = {$to}"));
        $this->assertSame(1, $this->fixture->count('regalia_maker', "mundane_id = {$only} AND maker_id = {$to}"));
        $this->assertNothingLeft($from);
    }

    public function testMergeRepointsCoordinatorRowsWithoutDuplicates(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $other = $this->player('other');
        $elsewhere = $this->kingdom + 100000;
        $this->coordinator($this->kingdom, $from);
        $this->coordinator($this->kingdom, $to);
        $this->coordinator($elsewhere, $from);
        $this->coordinator($this->kingdom, $other, $from);

        $this->assertTrue(Regalia::mergePlayers($from, $to));

        $this->assertSame(1, $this->fixture->count('regalia_coordinator', "mundane_id = {$to} AND kingdom_id = {$this->kingdom}"));
        $this->assertSame(1, $this->fixture->count('regalia_coordinator', "mundane_id = {$to} AND kingdom_id = {$elsewhere}"));
        $this->assertSame($to, (int) $this->fixture->value('regalia_coordinator', 'appointed_by', "mundane_id = {$other}"));
        $this->assertNothingLeft($from);
    }

    public function testMergeRepointsAssignmentsWithoutDuplicateOpenRows(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $maker = $this->player('maker');
        $wearer = $this->player('other');
        $officer = $this->officer();

        // The same piece from both records: the longer-running row stays.
        $beltShort = $this->assignment($from, $maker, 'belt', $officer, 30);
        $beltLong = $this->assignment($to, $maker, 'belt', $officer, 90);
        $madeShort = $this->assignment($wearer, $to, 'hood', $officer, 30);
        $madeLong = $this->assignment($wearer, $from, 'hood', $officer, 90);
        // Different pieces and sources stay apart.
        $sash = $this->assignment($from, $maker, 'sash', $from);
        $courtBelt = $this->assignment($from, $maker, 'belt', $officer, 30, 2000000000);
        // An expired row is not open, so it is only re-pointed.
        $expired = $this->assignment($from, $maker, 'belt', $officer, -1);
        $history = $this->assignment($from, $maker, 'circlet', $from);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "regalia_assignment SET ended_at = NOW(), ended_by = {$from}, end_reason = 'removed' WHERE assignment_id = {$history}");

        $this->assertTrue(Regalia::mergePlayers($from, $to));

        $this->assertOpen($beltLong, $to, $maker);
        $this->assertEnded($beltShort, 'merged', 0);
        $this->assertOpen($madeLong, $wearer, $to);
        $this->assertEnded($madeShort, 'merged', 0);
        $this->assertOpen($sash, $to, $maker);
        $this->assertSame($to, (int) $this->row($sash)['created_by']);
        $this->assertOpen($courtBelt, $to, $maker);
        $this->assertOpen($expired, $to, $maker);
        $this->assertEnded($history, 'removed', $to);
        $this->assertNothingLeft($from);
    }

    /** A self job shows no sizes, so it must not replace a job that does. */
    public function testMergeKeepsAGivenJobBesideALongerSelfJob(): void
    {
        [$from, $to, $wearer] = [$this->player('from'), $this->player('to'), $this->player('other')];
        $given = $this->assignment($wearer, $to, 'hood', $this->officer(), 30);
        $self = $this->assignment($wearer, $from, 'hood', $from, 90);

        $this->assertTrue(Regalia::mergePlayers($from, $to));

        $this->assertOpen($given, $wearer, $to);
        $this->assertSame(['hood'], Regalia::access($to, $wearer)['Pieces']);
        $this->assertSame($to, (int) $this->row($self)['created_by']);
    }

    public function testMergeEndsAssignmentsThatWouldMakeTheSurvivorTheirOwnMaker(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $officer = $this->officer();
        $one = $this->assignment($from, $to, 'belt', $officer);
        $other = $this->assignment($to, $from, 'sash', $officer);
        $expired = $this->assignment($from, $to, 'hood', $officer, -1);

        $this->assertTrue(Regalia::mergePlayers($from, $to));

        foreach ([$one, $other, $expired] as $id) {
            $this->assertEnded($id, 'merged', 0);
        }
        $this->assertNothingLeft($from);
    }

    public function testMergeKeepsACourtAssignmentAliveByMovingTheCreditToo(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $wearer = $this->player('other');
        $line = $this->fixture->addCourtLine($this->fixture->addCourt($this->kingdom, $this->park), $wearer);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET regalia_maker_id = {$from} WHERE court_award_id = {$line}");
        $version = (int) $this->fixture->value('court_award', 'row_version', "court_award_id = {$line}");
        $item = $this->fixture->addItem($line, 'belt', ['maker_id' => $from, 'status' => 1, 'created_by' => $from]);
        $id = $this->assignment($wearer, $from, 'belt', $this->officer(), 100, $line, $item);

        $this->assertTrue(Regalia::mergePlayers($from, $to));

        $this->assertSame($to, (int) $this->fixture->value('court_award', 'regalia_maker_id', "court_award_id = {$line}"));
        $this->assertSame([$to, $to], [
            (int) $this->fixture->value('court_regalia_item', 'maker_id', "item_id = {$item}"),
            (int) $this->fixture->value('court_regalia_item', 'created_by', "item_id = {$item}"),
        ]);
        $this->assertGreaterThan($version, (int) $this->fixture->value('court_award', 'row_version', "court_award_id = {$line}"));
        $this->assertSame(['belt'], Regalia::access($to, $wearer)['Pieces']);
        $this->assertOpen($id, $wearer, $to);
    }

    public function testMergeNeverLeavesALineCreditingItsRecipientAsTheirOwnMaker(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $court = $this->fixture->addCourt($this->kingdom, $this->park);
        // The survivor's line made by the merged player, and the merged player's
        // line made by the survivor: after the merge both would credit the wearer.
        $toLine = $this->fixture->addCourtLine($court, $to);
        $fromLine = $this->fixture->addCourtLine($court, $from);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET regalia_maker_id = {$from} WHERE court_award_id = {$toLine}");
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET regalia_maker_id = {$to} WHERE court_award_id = {$fromLine}");
        $id = $this->assignment($to, $from, 'belt', $this->officer(), 100, $toLine);

        $this->assertTrue(Regalia::mergePlayers($from, $to));

        foreach ([$toLine, $fromLine] as $line) {
            $this->assertNull($this->fixture->value('court_award', 'regalia_maker_id', "court_award_id = {$line}"));
        }
        $this->assertEnded($id, 'merged', 0);
    }

    /** The survivor becomes recipient and maker: unfinished credits go, given lines keep theirs. */
    public function testMergeClearsItemCreditsThatBecomeTheRecipientsOwnExceptOnGivenLines(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $other = $this->player('other');
        $court = $this->fixture->addCourt($this->kingdom, $this->park);
        $open = $this->fixture->addCourtLine($court, $to);
        $given = $this->fixture->addCourtLine($court, $from, 0, 'given');
        $bareGiven = $this->fixture->addCourtLine($court, $to, 0, 'given');
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET regalia_maker_id = {$from} WHERE court_award_id = {$bareGiven}");
        $cleared = $this->fixture->addItem($open, 'belt', ['maker_id' => $from, 'status' => Court::REGALIA_ASSIGNED]);
        $kept = $this->fixture->addItem($open, 'favor', ['maker_id' => $other, 'status' => Court::REGALIA_IN_PROGRESS]);
        $credit = $this->fixture->addItem($given, 'sash', ['maker_id' => $to, 'status' => Court::REGALIA_COMPLETE]);

        $this->assertTrue(Regalia::mergePlayers($from, $to));

        $item = fn (int $id): array => array_map('intval', $this->fixture->pdo()->query(
            'SELECT maker_id, status FROM ' . DB_PREFIX . "court_regalia_item WHERE item_id = {$id}"
        )->fetch(PDO::FETCH_NUM));
        $this->assertSame([0, Court::REGALIA_PENDING], $item($cleared));
        $this->assertSame([$other, Court::REGALIA_IN_PROGRESS], $item($kept));
        $this->assertSame([$to, Court::REGALIA_COMPLETE], $item($credit));
        $this->assertSame([$other, 0], [
            (int) $this->fixture->value('court_award', 'regalia_maker_id', "court_award_id = {$open}"),
            (int) $this->fixture->value('court_award', 'regalia_status', "court_award_id = {$open}"),
        ]);
        $this->assertGreaterThan(0, (int) $this->fixture->value('court_award', 'row_version', "court_award_id = {$open}"));
        $this->assertSame($to, (int) $this->fixture->value('court_award', 'regalia_maker_id', "court_award_id = {$bareGiven}"));
    }

    public function testMergeRefusesAPlayerWithThemselfOrNobody(): void
    {
        $me = $this->player();
        $this->save($me, ['Fields' => ['chest' => '44']]);

        $this->assertFalse(Regalia::mergePlayers($me, $me));
        $this->assertFalse(Regalia::mergePlayers(0, $me));
        $this->assertFalse(Regalia::mergePlayers($me, 0));
        $this->assertSame(1, $this->fixture->count('regalia_value', "mundane_id = {$me}"));
    }

    public function testInsideACallersTransactionTheMoveOpensNoneOfItsOwn(): void
    {
        global $DB;
        $from = $this->player('from');
        $to = $this->player('to');
        $this->save($from, ['Fields' => ['chest' => '44']]);

        $DB->BeginTrans();
        try {
            $this->assertTrue(Regalia::mergePlayers($from, $to));
        } finally {
            $DB->RollbackTrans();
        }
        $this->assertSame(1, $this->fixture->count('regalia_value', "mundane_id = {$from}"), 'the caller rolled the move back');

        // The commit has to happen before the trigger is dropped: the drop waits
        // for any transaction still using the table.
        [$moved, $committed] = $this->refusingUpdates('regalia_value', static function () use ($DB, $from, $to): array {
            $DB->BeginTrans();
            $moved = Regalia::mergePlayers($from, $to);

            // A nested transaction's rollback would have poisoned the caller's commit.
            return [$moved, $DB->CommitTrans()];
        });

        $this->assertFalse($moved);
        $this->assertTrue($committed);
        $this->assertFalse($DB->InTrans());
    }

    /** @return array<string, mixed> MergePlayer's answer */
    private function mergePlayer(int $from, int $to): array
    {
        $admin = $this->fixture->addOrkAdmin($this->park);
        $token = $this->fixture->addSession($admin);
        array_push($this->merged, $from, $to);

        return (new Player())->MergePlayer(['Token' => $token, 'FromMundaneId' => $from, 'ToMundaneId' => $to]);
    }

    public function testMergePlayerCarriesRegaliaData(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $this->save($from, ['Fields' => ['chest' => '44']]);

        $result = $this->mergePlayer($from, $to);

        $this->assertSame(0, $result['Status'] ?? -1, (string) json_encode($result));
        $this->assertArrayHasKey('chest', Regalia::load($to)['Values']);
        $this->assertNothingLeft($from);
    }

    public function testAFailedRegaliaMoveStopsTheMergeWithNothingMoved(): void
    {
        $from = $this->player('from');
        $to = $this->player('to');
        $legend = $this->fixture->addPlayer($this->park, 'legend', 2001)['mundane_id'];
        $this->save($from, ['Fields' => ['chest' => '44']]);
        $this->pick($from, $to);
        $pdo = $this->fixture->pdo();
        $pdo->exec('INSERT INTO ' . DB_PREFIX . "legend_memory (mundane_id, author_id, body, created) VALUES ({$legend}, {$from}, 'x', NOW())");

        $result = $this->refusingUpdates('regalia_value', fn (): array => $this->mergePlayer($from, $to));

        $this->assertNotSame(0, $result['Status'] ?? -1);
        $this->assertStringContainsString('regalia', (string) json_encode($result));
        $this->assertSame(1, $this->fixture->count('mundane', "mundane_id = {$from}"));
        $this->assertSame(1, $this->fixture->count('legend_memory', "author_id = {$from}"));
        $this->assertSame(1, $this->fixture->count('regalia_value', "mundane_id = {$from}"));
        $this->assertSame(1, $this->fixture->count('regalia_maker', "mundane_id = {$from}"));
    }

    /**
     * Run $work while every update of $table fails.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function refusingUpdates(string $table, callable $work)
    {
        $pdo = $this->fixture->pdo();
        $trigger = 'regalia_test_refuse';
        $pdo->exec('DROP TRIGGER IF EXISTS ' . $trigger);
        $pdo->exec('CREATE TRIGGER ' . $trigger . ' BEFORE UPDATE ON ' . DB_PREFIX . $table . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused for the test'");
        $errorLog = ini_set('error_log', '/dev/null');
        // PDO runs in ERRMODE_WARNING: the refused statement also raises a warning.
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            return $work();
        } finally {
            restore_error_handler();
            ini_set('error_log', (string) $errorLog);
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $trigger);
        }
    }

    public function testConvertingToALegendEndsTheirAssignmentsAndHidesTheProfile(): void
    {
        $officer = $this->officer();
        $legend = $this->player('legend');
        $maker = $this->player('maker');
        $wearer = $this->player('other');
        $this->save($legend, ['Fields' => ['chest' => '44']]);
        $received = $this->assignment($legend, $maker, 'belt', $officer);
        $making = $this->assignment($wearer, $legend, 'sash', $officer);
        $expired = $this->assignment($legend, $maker, 'hood', $officer, -1);
        $unrelated = $this->assignment($wearer, $maker, 'belt', $officer);

        $this->assertSame(0, Legend::convert($officer, $legend, 2020)['Status']);

        foreach ([$received, $making, $expired] as $id) {
            $this->assertEnded($id, 'legend', $officer);
        }
        $this->assertOpen($unrelated, $wearer, $maker);
        foreach ([$officer, $maker, $legend] as $viewer) {
            $this->assertSame(3, Regalia::view($viewer, $legend)['Status']);
        }

        $this->assertSame(0, Legend::undo($officer, $legend)['Status']);

        $this->assertArrayHasKey('chest', Regalia::view($officer, $legend)['Values']);
        $this->assertSame('none', Regalia::access($maker, $legend)['Level']);
        foreach ([$received, $making, $expired] as $id) {
            $this->assertEnded($id, 'legend', $officer, 'undo restores no assignment');
        }
    }

    public function testAConversionRollsBackWhenAssignmentsCannotBeEnded(): void
    {
        $officer = $this->officer();
        $legend = $this->player('legend');
        $id = $this->assignment($legend, $this->player('maker'), 'belt', $officer);

        $result = $this->refusingUpdates('regalia_assignment', static fn (): array => Legend::convert($officer, $legend, 2020));

        $this->assertSame(1, $result['Status']);
        $this->assertFalse(Legend::isLegend($legend));
        $this->assertNull($this->row($id)['ended_at']);
    }

    public function testALegendCannotSaveAProfile(): void
    {
        $legend = $this->fixture->addPlayer($this->park, 'legend', 2001)['mundane_id'];

        $result = Regalia::save($legend, $legend, ['Silhouette' => 'full', 'Fields' => ['chest' => '44']]);

        $this->assertSame(3, $result['Status']);
        $this->assertSame(0, $this->fixture->count('regalia_profile', "mundane_id = {$legend}"));
        $this->assertSame(0, $this->fixture->count('regalia_value', "mundane_id = {$legend}"));
    }
}
