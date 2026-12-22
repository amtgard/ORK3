<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** BattleGame::shareProblems: what a game needs before it can leave "private" (README 6), including the numbers a reeve asks first. */
final class BattleGameShareTest extends TestCase
{
    private static function game(array $core = [], array $extra = []): array
    {
        return $extra + [
            'core' => $core + [
                'title' => 'Ring the Bell', 'summary' => 'Strike the bell first', 'players_min' => 6, 'team_structure' => 'two_team',
                'lives_mode' => 'single', 'respawn_trigger' => 'none', 'is_modifier' => 0,
            ],
            'modes'      => [['mode' => 'ditch']],
            'objectives' => [['type' => 'strike_target', 'role' => 'win']],
        ];
    }

    private static function fields(array $doc): array
    {
        return array_column(BattleGame::shareProblems($doc), 'field');
    }

    public function testALinkNeedsTitleSummaryAndRulesInThatOrder(): void
    {
        $this->assertSame([
            ['field' => 'core.title', 'message' => 'Add a title.'],
            ['field' => 'core.summary', 'message' => 'Add the objective in one line.'],
            ['field' => 'core.rules_md', 'message' => 'Write the rules text.'],
        ], BattleGame::linkProblems([]));
        $core = ['title' => 'Ring the Bell', 'summary' => 'Strike the bell first', 'rules_md' => 'Strike it.'];
        $this->assertSame([], BattleGame::linkProblems(['core' => $core]));
        $this->assertSame(['core.rules_md'], array_column(BattleGame::linkProblems(['core' => ['rules_md' => "  \n "] + $core]), 'field'));
        $this->assertSame(['core.rules_md'], array_column(BattleGame::linkProblems(['core' => ['is_modifier' => 1, 'title' => 'x', 'summary' => 'y']]), 'field'));
        $this->assertSame(
            ['modes', 'core.players_min', 'core.team_structure', 'core.lives_mode', 'core.respawn_trigger', 'objectives'],
            array_column(BattleGame::shareProblems(['core' => $core]), 'field')
        );
    }

    public function testCompleteGameHasNoProblems(): void
    {
        $this->assertSame([], BattleGame::shareProblems(self::game()));
    }

    public function testFixedLivesNeedANumber(): void
    {
        $this->assertSame(['core.lives_count'], self::fields(self::game(['lives_mode' => 'fixed_per_player', 'lives_count' => null])));
        $this->assertSame([], self::fields(self::game(['lives_mode' => 'fixed_per_player', 'lives_count' => 3])));
        $p = BattleGame::shareProblems(self::game(['lives_mode' => 'fixed_per_player']));
        $this->assertSame('Say how many lives.', $p[0]['message']);
    }

    public function testTeamPoolNeedsASizeOrAFormula(): void
    {
        $p = BattleGame::shareProblems(self::game(['lives_mode' => 'team_pool']));
        $this->assertSame([['field' => 'core.lives_count', 'message' => 'Say how big the pool is.']], $p);
        $this->assertSame([], self::fields(self::game(['lives_mode' => 'team_pool', 'lives_count' => 20])));
        $this->assertSame([], self::fields(self::game(['lives_mode' => 'team_pool', 'lives_formula' => 'two per player'])));
        $this->assertSame(['core.lives_count'], self::fields(self::game(['lives_mode' => 'team_pool', 'lives_formula' => '  '])));
    }

    public function testACountedRespawnNeedsItsSeconds(): void
    {
        foreach (['count', 'count_by_hit_severity', 'timed_wave'] as $t) {
            $this->assertSame(['core.respawn_seconds'], self::fields(self::game(['respawn_trigger' => $t])), $t);
            $this->assertSame([], self::fields(self::game(['respawn_trigger' => $t, 'respawn_seconds' => 30])), $t);
            $this->assertSame([], self::fields(self::game(['respawn_trigger' => $t, 'respawn_seconds' => 0])), $t . ' with a zero count is still a number');
        }
        $this->assertSame([], self::fields(self::game(['respawn_trigger' => 'instant'])));
    }

    public function testGroupRespawnNeedsAGroupSize(): void
    {
        $this->assertSame(['core.respawn_group'], self::fields(self::game(['respawn_trigger' => 'group_size'])));
        $this->assertSame([], self::fields(self::game(['respawn_trigger' => 'group_size', 'respawn_group' => 4])));
    }

    public function testAModifierNeedsOnlyTitleSummaryAndAMode(): void
    {
        $mod = ['core' => ['title' => 'Blood and Steel', 'summary' => 'Hits count double.', 'is_modifier' => 1, 'lives_mode' => 'unset', 'team_structure' => 'unset', 'respawn_trigger' => 'unset'], 'modes' => [['mode' => 'militia']]];
        $this->assertSame([], BattleGame::shareProblems($mod));
        $mod['modes'] = [];
        $this->assertSame(['modes'], self::fields($mod));
        $this->assertSame(['core.title', 'core.summary', 'modes'], self::fields(['core' => ['title' => '', 'summary' => '', 'is_modifier' => '1']]));
        // The same bare game, not a modifier, is missing the lot.
        $bare = ['core' => ['title' => 'x', 'summary' => 'y', 'is_modifier' => 0, 'lives_mode' => 'unset', 'team_structure' => 'unset', 'respawn_trigger' => 'unset'], 'modes' => [['mode' => 'militia']]];
        $this->assertContains('objectives', self::fields($bare));
        $this->assertContains('core.lives_mode', self::fields($bare));
    }
}
