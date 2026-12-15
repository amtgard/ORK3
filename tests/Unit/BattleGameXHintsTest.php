<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-08: one fixture per hint code, a game that triggers none, one entry per code, readers' payloads. */
final class BattleGameXHintsTest extends TestCase
{
    private static function codes(array $game): array
    {
        return array_column(BattleGameHints::for($game), 'code');
    }

    private static function texts(array $game): array
    {
        return array_column(BattleGameHints::for($game), 'text', 'code');
    }

    private static function quiet(array $core = []): array
    {
        return ['core' => $core + ['respawn_trigger' => 'instant', 'lives_mode' => 'unlimited', 'round_structure' => 'timed_rounds', 'rules_md' => 'Short rules.', 'win_md' => 'Most points.']];
    }

    public function testAQuietGameTriggersNothing(): void
    {
        $this->assertSame([], BattleGameHints::for(self::quiet()));
        $this->assertSame([], BattleGameHints::for([]));
        $this->assertSame([], BattleGameHints::for(['core' => 'nonsense']));
    }

    public function testSitOutPerDeath(): void
    {
        $t = self::texts(self::quiet(['respawn_trigger' => 'count', 'respawn_seconds' => 60]));
        $this->assertSame('Each death sits a player out about 60 seconds plus the walk back.', $t['sitout_per_death']);
        $this->assertSame('Each death sits a player out about 2 minutes plus the walk back.', self::texts(self::quiet(['respawn_trigger' => 'count', 'respawn_seconds' => 120]))['sitout_per_death']);
        $this->assertSame('Each death sits a player out about 2.5 minutes plus the walk back.', self::texts(self::quiet(['respawn_trigger' => 'count', 'respawn_seconds' => 150]))['sitout_per_death']);
        $this->assertSame('Each death sits a player out about 90 seconds plus the walk back.', self::texts(self::quiet(['respawn_trigger' => 'count', 'respawn_seconds' => '90']))['sitout_per_death']);
        $this->assertSame([], self::codes(self::quiet(['respawn_trigger' => 'count'])), 'a count with no seconds says nothing');
        $this->assertSame([], self::codes(self::quiet(['respawn_trigger' => 'count', 'respawn_seconds' => 0])));
        $this->assertSame([], self::codes(self::quiet(['respawn_trigger' => 'instant', 'respawn_seconds' => 60])));
    }

    public function testOneLifeAndNoRounds(): void
    {
        $this->assertContains('one_life_long_wait', self::codes(self::quiet(['lives_mode' => 'single', 'round_structure' => 'single_continuous'])));
        $this->assertContains('one_life_long_wait', self::codes(self::quiet(['lives_mode' => 'single', 'round_structure' => 'unset'])));
        $this->assertContains('one_life_long_wait', self::codes(['core' => ['lives_mode' => 'single']]), 'a missing structure is unset');
        $this->assertNotContains('one_life_long_wait', self::codes(self::quiet(['lives_mode' => 'single', 'round_structure' => 'timed_rounds'])));
        $this->assertNotContains('one_life_long_wait', self::codes(self::quiet(['lives_mode' => 'single_per_round', 'round_structure' => 'single_continuous'])));
    }

    public function testAPoolSmallerThanTheTeam(): void
    {
        $this->assertSame('A pool of 10 for up to 20 players is under one life each.', self::texts(self::quiet(['lives_mode' => 'team_pool', 'lives_count' => 10, 'players_max' => 20]))['pool_vs_players']);
        $this->assertSame('A pool of 5 for up to 10 players a side is under one life each.', self::texts(self::quiet(['lives_mode' => 'team_pool', 'lives_count' => 5, 'players_max' => 20, 'team_count_max' => 2]))['pool_vs_players']);
        $this->assertNotContains('pool_vs_players', self::codes(self::quiet(['lives_mode' => 'team_pool', 'lives_count' => 10, 'players_max' => 20, 'team_count_max' => 2])), '10 each side of 10');
        $this->assertNotContains('pool_vs_players', self::codes(self::quiet(['lives_mode' => 'team_pool', 'lives_count' => 20, 'players_max' => 20])));
        $this->assertNotContains('pool_vs_players', self::codes(self::quiet(['lives_mode' => 'team_pool', 'lives_count' => 10])), 'no maximum, no hint');
        $this->assertNotContains('pool_vs_players', self::codes(self::quiet(['lives_mode' => 'fixed_per_player', 'lives_count' => 1, 'players_max' => 20])));
    }

    public function testAFootrace(): void
    {
        foreach (['capture_flag', 'plant_deliver', 'payload_distance', 'collect_tokens'] as $type) {
            $g = self::quiet(['running_heavy' => 1]);
            $g['objectives'] = [['type' => $type]];
            $this->assertContains('footrace', self::codes($g), $type);
        }
        $g = self::quiet(['running_heavy' => true]);
        $g['objectives'] = [['type' => 'strike_target'], ['type' => 'capture_flag']];
        $this->assertContains('footrace', self::codes($g));
        $g = self::quiet(['running_heavy' => 0]);
        $g['objectives'] = [['type' => 'capture_flag']];
        $this->assertNotContains('footrace', self::codes($g));
        $g = self::quiet(['running_heavy' => 1]);
        $g['objectives'] = [['type' => 'strike_target']];
        $this->assertNotContains('footrace', self::codes($g));
        $this->assertSame('This is a footrace: the fastest runner may decide it.', self::texts(array_merge(self::quiet(['running_heavy' => 1]), ['objectives' => [['type' => 'capture_flag']]]))['footrace']);
    }

    public function testALongBriefing(): void
    {
        // 150 words a minute: 898 rule words and the 2 of 'Most points.' = 900 words = 6 minutes, over the default five.
        $long = implode(' ', array_fill(0, 898, 'word'));
        $t = self::texts(self::quiet(['rules_md' => $long]));
        $this->assertSame('Explaining this takes about 6 minutes.', $t['briefing_long']);
        $this->assertNotContains('briefing_long', self::codes(self::quiet(['rules_md' => $long, 'briefing_minutes' => 8])), 'the author allows eight');
        $this->assertContains('briefing_long', self::codes(self::quiet(['rules_md' => $long, 'briefing_minutes' => 3])));
        $this->assertContains('briefing_long', self::codes(self::quiet(['rules_md' => $long, 'briefing_minutes' => 0])), 'zero means unset: five');
        // 20 seconds per objective, restriction and zone: 16 of them is 320 s over a 5 minute budget with 602 words (241 s).
        $g = self::quiet(['rules_md' => implode(' ', array_fill(0, 600, 'w'))]);
        $g['zones'] = array_fill(0, 4, ['effect' => '']);
        $g['restrictions'] = array_fill(0, 12, ['note' => '']);
        $this->assertContains('briefing_long', self::codes($g));
        $g['zones'] = [['effect' => '']];
        $g['restrictions'] = [['note' => '']];
        $this->assertNotContains('briefing_long', self::codes($g), '241 s of words and 40 s of items is under 300');
    }

    public function testAReadersPayloadCountsTheRenderedHtml(): void
    {
        $long = '<p>' . implode(' ', array_fill(0, 900, 'word')) . '</p>';
        $g = ['core' => ['respawn_trigger' => 'instant'], 'html' => ['rules' => $long, 'win' => '<p>Win &amp; score</p>']];
        $this->assertContains('briefing_long', self::codes($g));
    }

    public function testACountLongerThanTheRespawn(): void
    {
        $g = self::quiet(['respawn_trigger' => 'count', 'respawn_seconds' => 60]);
        $g['zones'] = [['effect' => 'Anyone hit here takes a 100 count']];
        $this->assertSame("A zone says '100 count' but respawn is a 60 count.", self::texts($g)['count_mismatch']);
        $g = self::quiet(['respawn_trigger' => 'count', 'respawn_seconds' => 60]);
        $g['restrictions'] = [['note' => 'Healed players wait a 90-count']];
        $this->assertSame("A rule says '90 count' but respawn is a 60 count.", self::texts($g)['count_mismatch']);
        $g['restrictions'] = [['note' => 'a 30 count, then a 60 count']];
        $this->assertNotContains('count_mismatch', self::codes($g), 'not longer than the respawn');
        $g['zones'] = [['effect' => 'no count here']];
        $this->assertNotContains('count_mismatch', self::codes($g));
        $g = self::quiet();
        $g['zones'] = [['effect' => '100 count']];
        $this->assertNotContains('count_mismatch', self::codes($g), 'no respawn seconds to compare with');
    }

    public function testNeverMoreThanOneEntryPerCodeAndTheOrderIsFixed(): void
    {
        $g = self::quiet(['respawn_trigger' => 'count', 'respawn_seconds' => 30, 'lives_mode' => 'single', 'round_structure' => 'unset', 'running_heavy' => 1]);
        $g['objectives'] = [['type' => 'capture_flag'], ['type' => 'collect_tokens']];
        $g['zones'] = [['effect' => '60 count'], ['effect' => '90 count']];
        $g['restrictions'] = [['note' => '100 count']];
        $codes = self::codes($g);
        $this->assertSame(array_values(array_unique($codes)), $codes);
        $this->assertSame(['sitout_per_death', 'one_life_long_wait', 'footrace', 'count_mismatch'], $codes);
    }

    public function testBadInputNeverThrows(): void
    {
        $this->assertIsArray(BattleGameHints::for(['core' => ['respawn_seconds' => 'abc', 'players_max' => [], 'running_heavy' => 'x'], 'objectives' => 'no', 'zones' => [1, null, 'x'], 'restrictions' => [[]], 'html' => 'no']));
    }
}
