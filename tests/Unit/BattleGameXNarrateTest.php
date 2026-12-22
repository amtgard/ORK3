<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-02: the automatic rules summary is built only from structured fields, one sentence per known fact. */
final class BattleGameXNarrateTest extends TestCase
{
    private static function example(string $name): array
    {
        foreach (json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/battlegames/research-examples.json'), true) as $ex) {
            if ($ex['name'] === $name) {
                $d = $ex['doc'];
                return ['core' => $d['core'], 'teams' => $d['teams'], 'objectives' => $d['objectives'], 'restrictions' => $d['restrictions'], 'zones' => $d['zones']];
            }
        }
        self::fail("no example $name");
    }

    public static function pinned(): array
    {
        return [
            'Ring the Bell' => ['Ring the Bell', 'Two teams: Red and Blue. Everyone has unlimited lives. A player who is out comes back at their base after a 15 count. Strike the target three times to win.'],
            'Capture the Flag' => ['Capture the Flag', "Two teams: Red and Blue. Everyone has unlimited lives. A player who is out comes back at their base after a 60 count. Carry the other side's flag home three times to win."],
            'Castle Defense' => ['Castle Defense', 'Attackers against Defenders: one side attacks and the other defends. The Attackers share a pool of lives (2 × players). The Defenders have unlimited lives. Defend the structure to win.'],
            'Jugging' => ['Jugging', 'Two teams: Red and Blue. Everyone has five lives. Refresh every 100 count. Score the most points to win.'],
            'Assassin Game' => ['Assassin Game', 'Everyone plays for themselves. Everyone has one life. A player who is out stays out. The last player standing wins.'],
            'Phoenix Ball' => ['Phoenix Ball', 'Two teams: Red and Blue. Everyone has unlimited lives. A player who is out comes back after a 45 count. Everyone refreshes at half time. Score the most points to win.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pinned')]
    public function testSummaryMatchesThePinnedSentences(string $name, string $expected): void
    {
        $this->assertSame($expected, BattleGameNarrator::summary(self::example($name)));
    }

    public function testNothingUnsetIsMentioned(): void
    {
        $g = self::example('Ring the Bell');
        $g['core']['lives_mode'] = 'unset';
        $g['core']['respawn_trigger'] = 'unset';
        $s = BattleGameNarrator::summary($g);
        $this->assertStringNotContainsString('lives', $s);
        $this->assertStringNotContainsString('comes back', $s);
        $this->assertSame('', BattleGameNarrator::summary(['core' => ['title' => 'x']]), 'too little is known for a summary');
        $this->assertSame('', BattleGameNarrator::summary([]));
    }

    public function testOnlyNumericAndEnumParamsAreUsedNeverTextParams(): void
    {
        $g = self::example('Capture the Flag');
        $g['objectives'][0]['params']['carrier_rule'] = '<b>must hop</b>';
        $g['objectives'][0]['params']['captures_to_win'] = '3<script>';
        $s = BattleGameNarrator::summary($g);
        $this->assertStringNotContainsString('hop', $s);
        $this->assertStringNotContainsString('<', $s);
        $this->assertStringContainsString("flag home to win", $s, 'a non-integer number is ignored, not echoed');
    }

    public function testNumbersAreWordsUpToTenThenDigits(): void
    {
        $this->assertSame('ten', BattleGameNarrator::word(10));
        $this->assertSame('11', BattleGameNarrator::word(11));
        $g = self::example('Ring the Bell');
        $g['objectives'][0]['params']['strikes_to_win'] = 12;
        $this->assertStringContainsString('Strike the target 12 times to win.', BattleGameNarrator::summary($g));
    }

    public function testThePitchAddsHowItIsWonAndTheOneRuleToRememberWithinOneTwentyWords(): void
    {
        $g = self::example('Phoenix Ball');
        $g['objectives'] = [];
        $g['restrictions'] = [['kind' => 'equipment', 'rule' => 'banned', 'subject' => 'Hard-core weapons']];
        $p = BattleGameNarrator::pitch($g);
        $this->assertStringContainsString('Whoever has the most points when time is up wins.', $p);
        $this->assertStringEndsWith('One rule to remember: Hard-core weapons is not allowed.', $p);
        $g['zones'] = [['kind' => 'other', 'name' => 'x', 'effect' => str_repeat('word ', 200)]];
        $g['restrictions'] = [];
        $this->assertLessThanOrEqual(121, count(preg_split('/\s+/', BattleGameNarrator::pitch($g))));
        $this->assertSame(BattleGameNarrator::summary(self::example('Ring the Bell')), BattleGameNarrator::pitch(self::example('Ring the Bell')), 'an objective sentence is not repeated as a win line');
    }

    private static function exampleR(string $name): array
    {
        foreach (json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/battlegames/research-examples.json'), true) as $ex) {
            if ($ex['name'] === $name) {
                $d = $ex['doc'];
                return ['core' => $d['core'], 'teams' => $d['teams'], 'roles' => $d['roles'] ?? [], 'objectives' => $d['objectives'], 'restrictions' => $d['restrictions'], 'zones' => $d['zones']];
            }
        }
        self::fail("no example $name");
    }

    private static function docR(array $core, array $more = []): array
    {
        return $more + ['core' => $core + ['team_structure' => 'two_team'], 'teams' => [['id' => 1, 'name' => 'Reds'], ['id' => 2, 'name' => 'Blues']], 'objectives' => [['type' => 'elimination', 'role' => 'win']]];
    }

    public function testRegicideSaysTheCaptainsHaveThreeLives(): void
    {
        $s = BattleGameNarrator::summary(self::exampleR('Regicide'));
        $this->assertStringContainsString('Every other player has unlimited lives.', $s);
        $this->assertStringContainsString('Captains have three lives.', $s);
        $this->assertStringNotContainsString('Everyone has unlimited lives', $s);
        $this->assertSame(1, substr_count($s, 'Captains have three lives.'), 'two Captain roles, one a side, say it once');
    }

    public function testAZombiesTeamThatIsUnlimitedIsNamed(): void
    {
        $g = self::docR(['lives_mode' => 'single'], ['teams' => [['id' => 1, 'name' => 'Survivors'], ['id' => 2, 'name' => 'Zombies', 'lives_mode' => 'unlimited']]]);
        $s = BattleGameNarrator::summary($g);
        $this->assertStringContainsString('The Survivors have one life.', $s);
        $this->assertStringContainsString('The Zombies have unlimited lives.', $s);
        $this->assertStringNotContainsString('Everyone has one life', $s);
    }

    public function testATeamThatRepeatsTheCoreIsNotAnOverride(): void
    {
        $g = self::docR(['lives_mode' => 'single'], ['teams' => [['id' => 1, 'name' => 'Reds', 'lives_mode' => 'single'], ['id' => 2, 'name' => 'Blues']]]);
        $this->assertStringContainsString('Everyone has one life.', BattleGameNarrator::summary($g));
    }

    public function testCastleDefenseRendersItsTeamLivesInsteadOfSayingNothing(): void
    {
        $g = self::exampleR('Castle Defense');
        $g['teams'][0]['lives_count'] = 12;
        $s = BattleGameNarrator::summary($g);
        $this->assertStringContainsString('The Attackers share a pool of 12 lives.', $s);
        $this->assertStringContainsString('The Defenders have unlimited lives.', $s);
    }

    public function testCastleDefenseAttackersLivesComeFromTheFormula(): void
    {
        $s = BattleGameNarrator::summary(self::exampleR('Castle Defense'));
        $this->assertStringContainsString('The Attackers share a pool of lives (2 × players).', $s);
    }

    public function testACountOnlyRoleUnderUnlimitedCoreHasThatCount(): void
    {
        $g = self::docR(['lives_mode' => 'unlimited'], ['roles' => [['name' => 'Captain', 'lives_count' => 3]]]);
        $s = BattleGameNarrator::summary($g);
        $this->assertStringContainsString('Captains have three lives.', $s);
        $this->assertStringNotContainsString('Captains have unlimited', $s);
    }

    public function testARestrictionNamesItsTeamInThePitch(): void
    {
        $g = self::docR([], ['teams' => [['id' => 7, 'name' => 'Defenders']], 'restrictions' => [['rule' => 'banned', 'subject' => 'Wizard', 'team_id' => 7]]]);
        $this->assertStringContainsString('Wizard is not allowed for the Defenders.', BattleGameNarrator::pitch($g));
    }

    public function testARoleSpecificGameListsEachRole(): void
    {
        $g = self::docR(['lives_mode' => 'role_specific'], ['roles' => [['name' => 'Knight', 'lives_count' => 3], ['name' => 'Mercenary', 'lives_mode' => 'single']]]);
        $s = BattleGameNarrator::summary($g);
        $this->assertStringContainsString('Knights have three lives.', $s);
        $this->assertStringContainsString('Mercenaries have one life.', $s);
    }

    public function testAnObjectiveThatBelongsToATeamSaysSo(): void
    {
        $g = self::docR(['lives_mode' => 'unlimited'], ['objectives' => [
            ['type' => 'strike_target', 'role' => 'win', 'team_id' => 1], ['type' => 'defend_structure', 'role' => 'win', 'team_id' => 2],
        ]]);
        $s = BattleGameNarrator::summary($g);
        $this->assertStringContainsString('Reds: strike the target to win.', $s);
        $this->assertStringContainsString('Blues: defend the structure to win.', $s);
        $g['objectives'] = [['type' => 'vip_assassination', 'role' => 'win', 'team_id' => 1]];
        $this->assertStringContainsString("Reds: kill the other side's VIP to win.", BattleGameNarrator::summary($g));
        // An objective with no team, or one that names no known team, stays an unattributed sentence.
        $g['objectives'] = [['type' => 'elimination', 'role' => 'win', 'team_id' => 99]];
        $this->assertStringContainsString('Eliminate the other side to win.', BattleGameNarrator::summary($g));
    }

    public function testWhoRefreshesFollowsTheScope(): void
    {
        $line = static fn (array $core) => BattleGameNarrator::summary(self::docR($core + ['lives_mode' => 'unlimited']));
        $this->assertStringContainsString('Everyone refreshes after each point.', $line(['refresh_trigger' => 'per_point_scored']));
        $this->assertStringContainsString('Everyone refreshes after each point.', $line(['refresh_trigger' => 'per_point_scored', 'refresh_scope' => 'all']));
        $this->assertStringContainsString('The losing side refreshes after each point.', $line(['refresh_trigger' => 'per_point_scored', 'refresh_scope' => 'losing_team']));
        $this->assertStringContainsString('The side that scored refreshes after each point.', $line(['refresh_trigger' => 'per_point_scored', 'refresh_scope' => 'scoring_team']));
        $this->assertStringContainsString('Each team refreshes at half time.', $line(['refresh_trigger' => 'half_time', 'refresh_scope' => 'per_team_threshold']));
        $this->assertStringContainsString('The losing side refreshes to catch up.', $line(['refresh_trigger' => 'catch_up_losing_team', 'refresh_scope' => 'losing_team']));
        $this->assertStringContainsString('Refresh every 30 count.', $line(['refresh_trigger' => 'count_interval', 'refresh_value' => 30]));
        $this->assertStringContainsString('Refresh as the rules of play say.', $line(['refresh_trigger' => 'standard_rules']));
        $this->assertStringNotContainsString('Refresh every', $line(['refresh_trigger' => 'count_interval']), 'no number, no sentence');
    }

    public function testStagedObjectivesReadFirstThen(): void
    {
        $g = self::docR(['lives_mode' => 'unlimited'], ['objectives' => [
            ['type' => 'defend_structure', 'role' => 'win', 'stage' => 2],
            ['type' => 'capture_flag', 'role' => 'win', 'stage' => 1],
            ['type' => 'control_points', 'role' => 'win', 'stage' => 2],
        ]]);
        $s = BattleGameNarrator::summary($g);
        $this->assertStringContainsString("First, carry the other side's flag home to win. Then, defend the structure to win. At the same time, take and hold the control points to win.", $s);
        $g['objectives'] = [['type' => 'defend_structure', 'role' => 'win'], ['type' => 'capture_flag', 'role' => 'win']];
        $this->assertStringNotContainsString('First,', BattleGameNarrator::summary($g), 'no stage, no grouping');
    }

    /** Review game-wright-23: round robin and winner stays say who meets whom, as the runner names its rounds. */
    public function testRoundRobinAndWinnerStaysSayWhoMeetsWhom(): void
    {
        $teams = ['teams' => [['id' => 1, 'name' => 'Reds'], ['id' => 2, 'name' => 'Blues'], ['id' => 3, 'name' => 'Greens']]];
        $rr = BattleGameNarrator::summary(self::docR(['lives_mode' => 'unlimited', 'round_structure' => 'round_robin'], $teams));
        $this->assertStringContainsString('Every team plays every other team: Reds v Blues, Reds v Greens and Blues v Greens.', $rr);
        $ws = BattleGameNarrator::summary(self::docR(['lives_mode' => 'unlimited', 'round_structure' => 'winner_stays'], $teams));
        $this->assertStringContainsString('Reds v Blues first, then the winner plays Greens.', $ws);
        $four = $teams;
        $four['teams'][] = ['id' => 4, 'name' => 'Golds'];
        $this->assertStringContainsString('Reds v Blues first, then the winner plays Greens, then Golds.', BattleGameNarrator::summary(self::docR(['lives_mode' => 'unlimited', 'round_structure' => 'winner_stays'], $four)));
        $two = ['teams' => [['id' => 1, 'name' => 'Reds'], ['id' => 2, 'name' => 'Blues']]];
        $this->assertStringContainsString('The winner of each round stays on to meet the next team.', BattleGameNarrator::summary(self::docR(['lives_mode' => 'unlimited', 'round_structure' => 'winner_stays'], $two)));
        $this->assertStringNotContainsString(' v ', BattleGameNarrator::summary(self::docR(['lives_mode' => 'unlimited', 'round_structure' => 'timed_rounds'], $teams)), 'other structures say nothing of pairings');
    }
}
