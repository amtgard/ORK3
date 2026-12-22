<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-04: the runner's page data is a trimmed copy of the game: only what the clocks and scoreboards need. */
final class BattleGameXRunnerTest extends TestCase
{
    private function game(): array
    {
        return [
            'id' => 4, 'share_slug' => 'abcdefghij012345', 'owner' => ['id' => 9, 'persona' => 'Secret Owner'], 'html' => ['rules' => '<p>long rules</p>'],
            'core' => ['title' => 'Phoenix Ball', 'time_limit' => 40, 'round_structure' => 'halves', 'respawn_seconds' => 45, 'summary' => 'x', 'rules_md' => 'SOURCE', 'win_score_target' => 3,
                'secret_timing' => 'every 9 to 11 min', 'lives_formula' => '3 x players', 'refresh_value' => ['bad']],
            'teams' => [['id' => 1, 'name' => 'Red', 'color' => 'red', 'note' => 'private note']],
            'roles' => [['id' => 5, 'name' => 'Healer', 'point_value' => 2, 'lives_count' => 3, 'respawn_seconds' => 90, 'class_rule' => 'x']],
            'objectives' => [['type' => 'capture_flag', 'label' => '', 'points' => 3, 'params' => ['carrier_rule' => 'secret']]],
            'modes' => [['mode' => 'ditch', 'fit' => 'designed', 'rule_note' => 'n', 'respawn_seconds' => 15]],
        ];
    }

    public function testThePayloadHoldsOnlyTheRunnerFields(): void
    {
        $p = BattleGameRunner::payload($this->game());
        $json = json_encode($p);
        foreach (['abcdefghij012345', 'Secret Owner', 'SOURCE', 'long rules', 'private note', 'carrier_rule', 'rule_note', 'class_rule'] as $leak) {
            $this->assertStringNotContainsString($leak, (string) $json, $leak);
        }
        $this->assertSame('Phoenix Ball', $p['core']['title']);
        $this->assertSame(40, $p['core']['time_limit']);
        $this->assertSame('every 9 to 11 min', $p['core']['secret_timing']);
        $this->assertNull($p['core']['refresh_value'], 'a non-scalar value is dropped');
        $this->assertSame([['id' => 5, 'name' => 'Healer', 'point_value' => 2, 'lives_count' => 3, 'respawn_seconds' => 90, 'count_mode' => null]], $p['roles']);
        $this->assertSame([['label' => 'Capture the flag', 'points' => 3, 'role' => 'win', 'win_target' => null, 'stage' => null]], $p['objectives'], 'an unlabelled objective is named by its type');
        $this->assertSame([['mode' => 'ditch', 'respawn_seconds' => 15]], $p['modes']);
    }

    public function testAnEmptyGameGivesAnEmptyPayload(): void
    {
        $p = BattleGameRunner::payload([]);
        $this->assertSame('', $p['core']['title']);
        $this->assertSame([], $p['teams']);
    }

    public function testModeLabelsAreOnlyTheGamesOwnKnownModes(): void
    {
        $this->assertSame(['ditch' => 'Ditch'], BattleGameRunner::modeLabels(['modes' => [['mode' => 'ditch'], ['mode' => 'made_up']]]));
    }

    public function testTeamsCarryTheirLivesAndRespawnOverrides(): void
    {
        $g = $this->game();
        $g['teams'] = [
            ['id' => 1, 'name' => 'Defenders', 'color' => 'blue', 'lives_mode' => 'team_pool', 'lives_count' => 1, 'lives_formula' => '', 'respawn_trigger' => 'none', 'respawn_seconds' => null, 'note' => 'private note'],
            ['id' => 2, 'name' => 'Attackers', 'color' => 'red', 'lives_mode' => null, 'lives_count' => null, 'lives_formula' => '2 x players', 'respawn_trigger' => 'count', 'respawn_seconds' => '30'],
        ];
        $g['core']['respawn_trigger'] = 'timed_wave';
        $g['core']['respawn_seconds_max'] = 60;
        $g['roles'][0]['count_mode'] = 'per_team';
        $p = BattleGameRunner::payload($g);
        $this->assertSame(['id' => 1, 'name' => 'Defenders', 'color' => 'blue', 'lives_mode' => 'team_pool', 'lives_count' => 1, 'lives_formula' => null, 'respawn_trigger' => 'none', 'respawn_seconds' => null], $p['teams'][0]);
        $this->assertSame(['lives_mode' => null, 'lives_count' => null, 'lives_formula' => '2 x players', 'respawn_trigger' => 'count', 'respawn_seconds' => 30], array_slice($p['teams'][1], 3));
        $this->assertSame('timed_wave', $p['core']['respawn_trigger']);
        $this->assertSame(60, $p['core']['respawn_seconds_max']);
        $this->assertSame('per_team', $p['roles'][0]['count_mode']);
        $this->assertStringNotContainsString('private note', (string) json_encode($p));
    }

    public function testObjectivesCarryTheNumericWinTargetAndTheStage(): void
    {
        $g = $this->game();
        $g['objectives'] = [
            ['type' => 'capture_flag', 'label' => 'Flag', 'points' => 1, 'stage' => 2, 'params' => ['carrier_rule' => 'secret', 'captures_to_win' => 3]],
            ['type' => 'strike_target', 'label' => '', 'params' => ['strikes_to_win' => 'abc']],
        ];
        $o = BattleGameRunner::payload($g)['objectives'];
        $this->assertSame([3, 2], [$o[0]['win_target'], $o[0]['stage']]);
        $this->assertSame([null, null], [$o[1]['win_target'], $o[1]['stage']]);
        $this->assertStringNotContainsString('carrier_rule', (string) json_encode($o));
    }
}
