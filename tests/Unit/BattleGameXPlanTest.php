<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-05: the pure parts of the game-day plan, the analyzer and the fill proposals. */
final class BattleGameXPlanTest extends TestCase
{
    private static function item(?int $minutes, ?array $game, int $sort = 0): array
    {
        return ['sort' => $sort, 'minutes' => $minutes, 'game' => $game];
    }

    private static function game(array $o = []): array
    {
        return $o + ['title' => 'G', 'duration_min' => 20, 'setup_minutes' => 5, 'intensity' => 2, 'newcomer_ok' => 1, 'modes' => ['ditch'], 'objective_types' => ['capture_flag'], 'props' => []];
    }

    public function testMinutesFallBackToDurationPlusSetupAndNullsCountZero(): void
    {
        $a = BattleGamePlanCheck::analyze([self::item(30, self::game()), self::item(null, self::game()), self::item(null, self::game(['duration_min' => null, 'setup_minutes' => 7])), self::item(null, null), self::item(10, null)]);
        $this->assertSame(30 + 25 + 7 + 0 + 10 + 4 * 5, $a['total_minutes'], 'four default 5-minute changeovers');
        $this->assertSame(0, BattleGamePlanCheck::analyze([])['total_minutes']);
        $this->assertSame(0, BattleGamePlanCheck::minutesOf(['minutes' => -5]), 'never negative');
    }

    public function testAChangeoverListsThePropsOfTheNextGameThePreviousOneDidNotUse(): void
    {
        $bell = ['kind' => 'bell', 'label' => 'Bell'];
        $flag = ['kind' => 'flag', 'label' => 'Flag'];
        $cones = ['kind' => 'boundary', 'label' => 'Cones'];
        $a = BattleGamePlanCheck::analyze([
            self::item(null, self::game(['props' => [$bell, $cones]]), 0),
            self::item(null, self::game(['props' => [$flag, $cones]]), 1),
            self::item(null, self::game(['props' => [$bell, $flag, ['kind' => 'other', 'label' => 'bell']]]), 2),
        ]);
        $this->assertSame([['after_sort' => 0, 'props_needed' => ['Flag']], ['after_sort' => 1, 'props_needed' => ['Bell', 'bell']]], $a['changeovers']);
        $this->assertSame([], BattleGamePlanCheck::analyze([self::item(null, self::game())])['changeovers']);
    }

    public function testAHiddenGameCountsItsMinutesAndHasNoProps(): void
    {
        $a = BattleGamePlanCheck::analyze([self::item(15, null, 0), self::item(null, self::game(['props' => [['kind' => 'bell', 'label' => 'Bell']]]), 1)]);
        $this->assertSame(15 + 25 + 5, $a['total_minutes']);
        $this->assertSame(['Bell'], $a['changeovers'][0]['props_needed']);
        $this->assertSame([null, 2], [$a['variety'][0]['intensity'], $a['variety'][1]['intensity']]);
    }

    public function testThreeHardGamesInARowWarnsOnce(): void
    {
        $hard = static fn (int $s) => self::item(null, self::game(['intensity' => 5]), $s);
        $w = BattleGamePlanCheck::analyze([$hard(0), $hard(1), $hard(2), $hard(3)])['warnings'];
        $this->assertSame(1, count(array_keys($w, 'Three hard games in a row', true)));
        $broken = BattleGamePlanCheck::analyze([$hard(0), $hard(1), self::item(null, self::game(['intensity' => 2]), 2), $hard(3), $hard(4)])['warnings'];
        $this->assertNotContains('Three hard games in a row', $broken);
        $unknown = BattleGamePlanCheck::analyze([$hard(0), $hard(1), self::item(null, self::game(['intensity' => null]), 2)])['warnings'];
        $this->assertNotContains('Three hard games in a row', $unknown, 'an unknown intensity is not hard');
    }

    public function testNothingForNewcomersOnlyWhenAGameIsVisibleAndNoneFits(): void
    {
        $vet = self::game(['newcomer_ok' => 0]);
        $this->assertContains('Nothing here for newcomers', BattleGamePlanCheck::analyze([self::item(null, $vet)])['warnings']);
        $this->assertNotContains('Nothing here for newcomers', BattleGamePlanCheck::analyze([self::item(null, $vet), self::item(null, self::game(['newcomer_ok' => 1]), 1)])['warnings']);
        $this->assertNotContains('Nothing here for newcomers', BattleGamePlanCheck::analyze([self::item(null, self::game(['newcomer_ok' => '1']))])['warnings'], 'a DB string 1 counts');
        $this->assertSame([], BattleGamePlanCheck::analyze([])['warnings']);
        $this->assertNotContains('Nothing here for newcomers', BattleGamePlanCheck::analyze([self::item(20, null)])['warnings'], 'a plan of hidden games says nothing');
        $this->assertContains('Nothing here for newcomers', BattleGamePlanCheck::analyze([self::item(null, self::game(['newcomer_ok' => null]))])['warnings'], 'not stated is not a newcomer game');
    }

    public function testOverFourHoursWarns(): void
    {
        $this->assertContains('This plan runs over four hours', BattleGamePlanCheck::analyze([self::item(241, self::game())])['warnings']);
        $this->assertNotContains('This plan runs over four hours', BattleGamePlanCheck::analyze([self::item(240, self::game())])['warnings']);
    }

    public function testVarietyCarriesIntensityModesAndObjectives(): void
    {
        $v = BattleGamePlanCheck::analyze([self::item(null, self::game(['intensity' => 3, 'modes' => ['ditch', 'militia'], 'objective_types' => ['kill_count']]), 4)])['variety'];
        $this->assertSame([['sort' => 4, 'intensity' => 3, 'modes' => ['ditch', 'militia'], 'objective_types' => ['kill_count']]], $v);
    }

    public function testFillProposesAWarmUpTheBestMainGameAndAFillerEachOnce(): void
    {
        $rows = [
            ['id' => 1, 'title' => 'A', 'purposes' => ['filler']],
            ['id' => 2, 'title' => 'B', 'purposes' => ['casual'], 'tier' => 'great'],
            ['id' => 3, 'title' => 'C', 'purposes' => ['warm_up', 'filler']],
            ['id' => 4, 'title' => 'D', 'purposes' => ['casual']],
        ];
        $p = BattleGamePlan::proposals($rows);
        $this->assertSame([['warm_up', 3], ['main', 2], ['filler', 1]], array_map(static fn ($x) => [$x['slot'], $x['game']['id']], $p));
        $this->assertSame('great', $p[1]['game']['tier']);
        $this->assertSame([['main', 4]], array_map(static fn ($x) => [$x['slot'], $x['game']['id']], BattleGamePlan::proposals([['id' => 4, 'title' => 'D']])));
        $this->assertSame([], BattleGamePlan::proposals([]));
        $this->assertSame([['filler', 1]], array_map(static fn ($x) => [$x['slot'], $x['game']['id']], BattleGamePlan::proposals([['id' => 1, 'purposes' => ['filler']]])));
    }

    // ---- game-wright-19 and head-reeve-17: briefings, ranges, changeovers, reeves, headcount, backups ----

    private static function richGame(array $o = []): array
    {
        return $o + ['title' => 'G', 'duration_min' => 15, 'duration_max' => 30, 'setup_minutes' => 0, 'briefing_minutes' => 5, 'reeves_min' => null,
            'intensity' => 2, 'newcomer_ok' => 1, 'modes' => [], 'objective_types' => [], 'props' => []];
    }

    private static function richItem(?array $game, array $o = []): array
    {
        return $o + ['sort' => 0, 'minutes' => null, 'game' => $game];
    }

    public function testBriefingsAndTheRangeAreCounted(): void
    {
        $r = BattleGamePlanCheck::minutesRange(['minutes' => null, 'game' => self::richGame(['setup_minutes' => 3])]);
        $this->assertSame([23, 38], $r);
        $this->assertSame(23, BattleGamePlanCheck::minutesOf(['game' => self::richGame(['setup_minutes' => 3])]));
        $this->assertSame([20, 20], BattleGamePlanCheck::minutesRange(['game' => self::richGame(['duration_max' => null])]), 'no max: the min is both ends');
        $this->assertSame([25, 25], BattleGamePlanCheck::minutesRange(['minutes' => 25, 'game' => self::richGame()]), 'the organiser figure is both');
        $this->assertSame([0, 0], BattleGamePlanCheck::minutesRange(['minutes' => null, 'game' => null]));
    }

    public function testFiveGamesReportARangeWithNoChangeover(): void
    {
        $items = [];
        for ($i = 0; $i < 5; $i++) {
            $items[] = self::richItem(self::richGame(), ['sort' => $i]);
        }
        $a = BattleGamePlanCheck::analyze($items, ['changeover' => 0]);
        $this->assertSame(100, $a['total_minutes']);
        $this->assertSame(175, $a['total_minutes_max']);
        $a = BattleGamePlanCheck::analyze($items);
        $this->assertSame([120, 195], [$a['total_minutes'], $a['total_minutes_max']], 'default 5 minute changeover, four of them');
        $this->assertSame(5, $a['changeover_minutes']);
    }

    public function testFourHourWarningUsesTheHighEnd(): void
    {
        $one = [self::richItem(self::richGame(['duration_min' => 100, 'duration_max' => 241, 'briefing_minutes' => 0]))];
        $this->assertContains('This plan runs over four hours', BattleGamePlanCheck::analyze($one)['warnings']);
        $two = [self::richItem(self::richGame(['duration_min' => 100, 'duration_max' => 240, 'briefing_minutes' => 0]))];
        $this->assertNotContains('This plan runs over four hours', BattleGamePlanCheck::analyze($two)['warnings']);
    }

    public function testChangeoverIsEditableAndClamped(): void
    {
        $items = [self::richItem(self::richGame(['duration_max' => null]), ['sort' => 0]), self::richItem(self::richGame(['duration_max' => null]), ['sort' => 1])];
        $this->assertSame(40 + 12, BattleGamePlanCheck::analyze($items, ['changeover' => 12])['total_minutes']);
        $this->assertSame(40, BattleGamePlanCheck::analyze($items, ['changeover' => 0])['total_minutes']);
        $this->assertSame(40 + 60, BattleGamePlanCheck::analyze($items, ['changeover' => 999])['total_minutes']);
        $this->assertSame(5, BattleGamePlanCheck::cleanChangeover('abc'));
        $this->assertSame(5, BattleGamePlanCheck::cleanChangeover(null));
        $this->assertSame(7, BattleGamePlanCheck::cleanChangeover('7'));
    }

    public function testABackupGameIsLeftOutOfTheTotalAndTheReevesAndTheChangeovers(): void
    {
        $items = [
            self::richItem(self::richGame(['duration_max' => null, 'reeves_min' => 2]), ['sort' => 0]),
            self::richItem(self::richGame(['duration_max' => null, 'reeves_min' => 6]), ['sort' => 1, 'backup' => true]),
        ];
        $a = BattleGamePlanCheck::analyze($items);
        $this->assertSame(20, $a['total_minutes']);
        $this->assertSame(2, $a['reeves_needed']);
        $this->assertSame(6, BattleGamePlanCheck::analyze([$items[0], ['backup' => false] + $items[1]])['reeves_needed']);
        $this->assertNull(BattleGamePlanCheck::analyze([self::richItem(self::richGame())])['reeves_needed']);
    }

    public function testHeadcountWarnsForGamesOutsideTheirRange(): void
    {
        $items = [
            self::richItem(self::richGame(['title' => 'Big']), ['sort' => 0, 'players' => ['min' => 20, 'max' => null]]),
            self::richItem(self::richGame(['title' => 'Small']), ['sort' => 1, 'players' => ['min' => 4, 'max' => 10]]),
            self::richItem(self::richGame(['title' => 'Fine']), ['sort' => 2, 'players' => ['min' => 8, 'max' => 40]]),
            self::richItem(self::richGame(['title' => 'Spare']), ['sort' => 3, 'players' => ['min' => 99, 'max' => null], 'backup' => true]),
            self::richItem(null, ['sort' => 4, 'minutes' => 10]),
        ];
        $a = BattleGamePlanCheck::analyze($items, ['headcount' => 14]);
        $this->assertContains('Big needs 20 or more players; you expect 14', $a['warnings']);
        $this->assertContains('Small holds 10 players at most; you expect 14', $a['warnings']);
        $this->assertSame(2, count(array_filter($a['warnings'], static fn ($w) => str_contains($w, 'you expect'))));
        $this->assertSame([0, 1], array_column($a['item_notes'], 'sort'));
        $this->assertSame(14, $a['headcount']);
        $none = BattleGamePlanCheck::analyze($items);
        $this->assertSame([], $none['item_notes'], 'no headcount, no check');
        $this->assertNull($none['headcount']);
    }

    // ---- domain-engineer-06: the shared transaction-aware helpers ----

    public function testTheSharedDbTraitRoutesTransactionsToYapoMysqlAndReportsAFailedCommit(): void
    {
        $this->assertTrue(trait_exists('BattleGameDb'));
        $db = new class () {
            public array $log = [];
            public bool $commitOk = true;
            public bool $in = false;
            public function Clear(): void
            {
            }
            public function BeginTrans(): bool
            {
                $this->log[] = 'begin';
                $this->in = true;
                return true;
            }
            public function InTrans(): bool
            {
                return $this->in;
            }
            public function CommitTrans(): bool
            {
                $this->log[] = 'commit';
                $this->in = false;
                return $this->commitOk;
            }
            public function RollbackTrans(): bool
            {
                $this->log[] = 'rollback';
                $this->in = false;
                return true;
            }
            public function ExecuteChecked($sql): bool
            {
                $this->log[] = $sql;
                return $sql !== 'BAD';
            }
        };
        $h = new class ($db) {
            use BattleGameDb;
            private $db;
            public function __construct($db)
            {
                $this->db = $db;
            }
            public function run(string $sql): bool
            {
                return $this->exec($sql);
            }
            public function all(array $s): bool
            {
                return $this->execAll($s);
            }
            public function bail(string $e): array
            {
                return $this->abort($e);
            }
            public function envelopes(): array
            {
                return [$this->ok(['A' => 1]), $this->fail('f'), $this->denied('d')];
            }
        };
        $this->assertTrue($h->run('START TRANSACTION'));
        $this->assertTrue($h->run('COMMIT'));
        $this->assertSame(['begin', 'commit'], $db->log, 'no literal START TRANSACTION or COMMIT reaches ExecuteChecked');
        $db->commitOk = false;
        $this->assertFalse($h->run('COMMIT'), 'a failed commit is reported');
        $this->assertFalse($h->all(['SELECT 1', 'BAD', 'SELECT 2']));
        $this->assertSame(['Status' => 1, 'Error' => 'x'], $h->bail('x'));
        $this->assertSame('rollback', end($db->log) === 'rollback' ? 'rollback' : end($db->log));
        [$ok, $fail, $denied] = $h->envelopes();
        $this->assertSame([0, 1, 3], [$ok['Status'], $fail['Status'], $denied['Status']]);
    }

    public function testTheTraitFileIsNotInstantiatedByStartup(): void
    {
        // startup.php does `new X()` for every class.X.php in system/lib/ork3: the trait file must not be named that way.
        $this->assertFileExists(dirname(__DIR__, 2) . '/system/lib/ork3/BattleGameDb.php');
        $this->assertSame([], glob(dirname(__DIR__, 2) . '/system/lib/ork3/*.BattleGameDb.php') ?: []);
        $this->assertSame('php', explode('.', 'BattleGameDb.php')[1]);
    }
}
