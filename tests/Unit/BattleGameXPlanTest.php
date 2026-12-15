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
        return $o + ['title' => 'G', 'duration_min' => 20, 'setup_minutes' => 5, 'intensity' => 2, 'audience' => 'all_ages', 'modes' => ['ditch'], 'objective_types' => ['capture_flag'], 'props' => []];
    }

    public function testMinutesFallBackToDurationPlusSetupAndNullsCountZero(): void
    {
        $a = BattleGamePlanCheck::analyze([self::item(30, self::game()), self::item(null, self::game()), self::item(null, self::game(['duration_min' => null, 'setup_minutes' => 7])), self::item(null, null), self::item(10, null)]);
        $this->assertSame(30 + 25 + 7 + 0 + 10, $a['total_minutes']);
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
        $this->assertSame(15 + 25, $a['total_minutes']);
        $this->assertSame(['Bell'], $a['changeovers'][0]['props_needed']);
        $this->assertSame([null, 2], [$a['variety'][0]['intensity'], $a['variety'][1]['intensity']]);
    }

    public function testThreeHardGamesInARowWarnsOnce(): void
    {
        $hard = static fn(int $s) => self::item(null, self::game(['intensity' => 5]), $s);
        $w = BattleGamePlanCheck::analyze([$hard(0), $hard(1), $hard(2), $hard(3)])['warnings'];
        $this->assertSame(1, count(array_keys($w, 'Three hard games in a row', true)));
        $broken = BattleGamePlanCheck::analyze([$hard(0), $hard(1), self::item(null, self::game(['intensity' => 2]), 2), $hard(3), $hard(4)])['warnings'];
        $this->assertNotContains('Three hard games in a row', $broken);
        $unknown = BattleGamePlanCheck::analyze([$hard(0), $hard(1), self::item(null, self::game(['intensity' => null]), 2)])['warnings'];
        $this->assertNotContains('Three hard games in a row', $unknown, 'an unknown intensity is not hard');
    }

    public function testNothingForNewcomersOnlyWhenAGameIsVisibleAndNoneFits(): void
    {
        $vet = self::game(['audience' => 'veteran']);
        $this->assertContains('Nothing here for newcomers', BattleGamePlanCheck::analyze([self::item(null, $vet)])['warnings']);
        foreach (['all_ages', 'newcomer', 'teaching'] as $aud) {
            $this->assertNotContains('Nothing here for newcomers', BattleGamePlanCheck::analyze([self::item(null, $vet), self::item(null, self::game(['audience' => $aud]), 1)])['warnings'], $aud);
        }
        $this->assertSame([], BattleGamePlanCheck::analyze([])['warnings']);
        $this->assertNotContains('Nothing here for newcomers', BattleGamePlanCheck::analyze([self::item(20, null)])['warnings'], 'a plan of hidden games says nothing');
        $this->assertContains('Nothing here for newcomers', BattleGamePlanCheck::analyze([self::item(null, self::game(['audience' => null]))])['warnings'], 'an unstated audience is not a newcomer game');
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
        $this->assertSame([['warm_up', 3], ['main', 2], ['filler', 1]], array_map(static fn($x) => [$x['slot'], $x['game']['id']], $p));
        $this->assertSame('great', $p[1]['game']['tier']);
        $this->assertSame([['main', 4]], array_map(static fn($x) => [$x['slot'], $x['game']['id']], BattleGamePlan::proposals([['id' => 4, 'title' => 'D']])));
        $this->assertSame([], BattleGamePlan::proposals([]));
        $this->assertSame([['filler', 1]], array_map(static fn($x) => [$x['slot'], $x['game']['id']], BattleGamePlan::proposals([['id' => 1, 'purposes' => ['filler']]])));
    }
}
