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
        $this->assertSame([['id' => 5, 'name' => 'Healer', 'point_value' => 2, 'lives_count' => 3, 'respawn_seconds' => 90]], $p['roles']);
        $this->assertSame([['label' => 'Capture the flag', 'points' => 3]], $p['objectives'], 'an unlabelled objective is named by its type');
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
}
