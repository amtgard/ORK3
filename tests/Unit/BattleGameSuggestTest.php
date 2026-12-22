<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** BattleGameSuggest, the pure ranking (spec 14.3): phase 2 tier and arithmetic, phase 8 recency, park boosts and the caster constants. */
final class BattleGameSuggestTest extends TestCase
{
    /** A game row with every input the ranking reads. */
    private static function g(array $over = []): array
    {
        return $over + [
            'title' => 'Game', 'total_min' => 6, 'total_max' => 20, 'players_min' => null, 'players_max' => null,
            'players_ideal_min' => null, 'players_ideal_max' => null, 'count_basis' => 'total', 'team_structure' => 'two_team',
            'team_count_min' => null, 'team_count_max' => null, 'team_size_fixed' => null, 'uneven_ok' => 0,
            'reeves_min' => null, 'duration_min' => null, 'setup_minutes' => null, 'roles' => [],
        ];
    }

    // ------------------------------------------------------------ margin

    public function testStretchMargin(): void
    {
        $this->assertSame(2, BattleGameSuggest::stretchMargin(10));
        $this->assertSame(3, BattleGameSuggest::stretchMargin(20));
        $this->assertSame(2, BattleGameSuggest::stretchMargin(1));
        $this->assertSame(15, BattleGameSuggest::stretchMargin(100));
    }

    public function testTierNoteAndArithmeticNoteAreBothShownJoinedBySemicolon(): void
    {
        $r = BattleGameSuggest::rank([self::g(['total_min' => 6, 'total_max' => 20])], 5);
        $this->assertSame('A stretch at 5: needs 6+; Odd number: one side will be short.', $r['stretch'][0]['note']);
        $r = BattleGameSuggest::rank([self::g(['total_min' => 6, 'total_max' => 20])], 23);
        $this->assertSame('A stretch at 23: plays best up to 20; Odd number: one side will be short.', $r['stretch'][0]['note']);
    }

    // ------------------------------------------------------------ tier

    public function testSixPlayersNeverGetsATwentyMinimumGame(): void
    {
        $this->assertSame('hidden', BattleGameSuggest::tier(self::g(['total_min' => 20, 'total_max' => 40]), 6));
        $r = BattleGameSuggest::rank([self::g(['total_min' => 20, 'total_max' => 40, 'title' => 'Big'])], 6);
        $this->assertSame([], $r['great'] + $r['fits'] + $r['stretch']);
    }

    public function testStretchAtTheLowEnd(): void
    {
        $this->assertSame('stretch', BattleGameSuggest::tier(self::g(['total_min' => 7, 'total_max' => 20]), 6));
        $this->assertSame('stretch', BattleGameSuggest::tier(self::g(['total_min' => 8, 'total_max' => 20]), 6));
        $this->assertSame('hidden', BattleGameSuggest::tier(self::g(['total_min' => 9, 'total_max' => 20]), 6));
        $r = BattleGameSuggest::rank([self::g(['total_min' => 7, 'total_max' => 20])], 6);
        $this->assertSame('A stretch at 6: needs 7+', $r['stretch'][0]['note']);
        $this->assertSame('stretch', $r['stretch'][0]['tier']);
    }

    public function testStretchAtTheHighEnd(): void
    {
        $g = self::g(['total_min' => 4, 'total_max' => 10]);
        $this->assertSame('fits', BattleGameSuggest::tier($g, 10));
        $this->assertSame('stretch', BattleGameSuggest::tier($g, 12));
        $this->assertSame('hidden', BattleGameSuggest::tier($g, 13));
        $r = BattleGameSuggest::rank([$g], 12);
        $this->assertSame('A stretch at 12: plays best up to 10', $r['stretch'][0]['note']);
    }

    public function testOpenBounds(): void
    {
        $this->assertSame('fits', BattleGameSuggest::tier(self::g(['total_min' => 6, 'total_max' => null]), 500));
        $this->assertSame('fits', BattleGameSuggest::tier(self::g(['total_min' => null, 'total_max' => 30]), 1));
        $this->assertSame('hidden', BattleGameSuggest::tier(self::g(['total_min' => null, 'total_max' => 30]), 60));
    }

    public function testBothBoundsNullIsUnknown(): void
    {
        $g = self::g(['total_min' => null, 'total_max' => null]);
        $this->assertSame('unknown', BattleGameSuggest::tier($g, 8));
        $r = BattleGameSuggest::rank([$g, $g], 8);
        $this->assertSame(2, $r['unknown_count']);
        $this->assertSame([], $r['great'] + $r['fits'] + $r['stretch']);
    }

    public function testIdealRangeIsGreat(): void
    {
        $g = self::g(['total_min' => 6, 'total_max' => 30, 'players_ideal_min' => 10, 'players_ideal_max' => 14]);
        $this->assertSame('great', BattleGameSuggest::tier($g, 12));
        $this->assertSame('great', BattleGameSuggest::tier($g, 10));
        $this->assertSame('fits', BattleGameSuggest::tier($g, 9));
        $this->assertSame('fits', BattleGameSuggest::tier($g, 15));
        $open = self::g(['total_min' => 6, 'total_max' => 30, 'players_ideal_min' => 10, 'players_ideal_max' => null]);
        $this->assertSame('great', BattleGameSuggest::tier($open, 25));
    }

    public function testMiddleHalfWithoutAnIdeal(): void
    {
        $g = self::g(['total_min' => 8, 'total_max' => 20]);
        $this->assertSame('great', BattleGameSuggest::tier($g, 14));
        $this->assertSame('great', BattleGameSuggest::tier($g, 11));
        $this->assertSame('great', BattleGameSuggest::tier($g, 17));
        $this->assertSame('fits', BattleGameSuggest::tier($g, 9));
        $this->assertSame('fits', BattleGameSuggest::tier($g, 19));
        // one open bound: no middle half, so never great without an ideal
        $this->assertSame('fits', BattleGameSuggest::tier(self::g(['total_min' => 8, 'total_max' => null]), 14));
    }

    public function testPerTeamIdealIsConvertedLikeTheTotals(): void
    {
        $g = self::g(['count_basis' => 'per_team', 'players_min' => 3, 'players_max' => 10, 'total_min' => 6, 'total_max' => 20,
            'players_ideal_min' => 4, 'players_ideal_max' => 5, 'team_count_min' => 2, 'team_count_max' => 2]);
        $this->assertSame('great', BattleGameSuggest::tier($g, 8));
        $this->assertSame('great', BattleGameSuggest::tier($g, 10));
        $this->assertNotSame('great', BattleGameSuggest::tier($g, 12));
    }

    public function testPerRoleIdealIsIgnored(): void
    {
        $g = self::g(['count_basis' => 'per_role', 'total_min' => 8, 'total_max' => 20, 'players_ideal_min' => 9, 'players_ideal_max' => 9]);
        // the ideal would make 9 great and 14 not; the middle half (11..17) wins instead
        $this->assertSame('great', BattleGameSuggest::tier($g, 14));
        $this->assertSame('fits', BattleGameSuggest::tier($g, 9));
    }

    // ------------------------------------------------------------ team arithmetic

    public function testEvenSplitHasNoPenalty(): void
    {
        $a = BattleGameSuggest::teamArithmetic(self::g(['players_min' => 4, 'total_min' => 4]), 8);
        $this->assertSame(['ok' => true, 'penalty' => 0, 'note' => null], $a);
    }

    public function testOddNumberCostsFiveAndSaysSo(): void
    {
        $g = self::g(['players_min' => 4, 'total_min' => 4]);
        $a = BattleGameSuggest::teamArithmetic($g, 7);
        $this->assertSame([true, -5, 'Odd number: one side will be short.'], [$a['ok'], $a['penalty'], $a['note']]);
        $r = BattleGameSuggest::rank([$g], 7);
        $row = $r['fits'][0] ?? $r['great'][0];
        $this->assertSame('Odd number: one side will be short.', $row['note']);
        $this->assertSame(55, $row['score'], 'fits is 60, minus 5');
    }

    public function testUnsetUnevenOkIsNotSaidSoNoPenaltyAndNoNote(): void
    {
        foreach ([null, ''] as $unset) {
            $g = self::g(['players_min' => 4, 'total_min' => 4, 'uneven_ok' => $unset]);
            $this->assertSame(['ok' => true, 'penalty' => 0, 'note' => null], BattleGameSuggest::teamArithmetic($g, 7));
            $row = BattleGameSuggest::rank([$g], 7)['fits'][0] ?? BattleGameSuggest::rank([$g], 7)['great'][0];
            $this->assertSame(60, $row['score']);
            $this->assertNull($row['note']);
        }
        // An explicit 0 still penalises, and "too few for even teams" is unchanged.
        $a = BattleGameSuggest::teamArithmetic(self::g(['uneven_ok' => '0', 'players_min' => 4, 'total_min' => 4]), 7);
        $this->assertSame(-5, $a['penalty']);
        $per = self::g(['uneven_ok' => null, 'count_basis' => 'per_team', 'players_min' => 3, 'players_max' => 10, 'total_min' => 6, 'total_max' => 20]);
        $this->assertSame('Too few for even teams', BattleGameSuggest::teamArithmetic($per, 5)['note']);
    }

    public function testStapleIsExemptFromThePlayedRecentlyPenalty(): void
    {
        foreach ([['is_staple' => true], ['tags' => ['Staple']], ['tags' => ['ditch', ' staple ']]] as $mark) {
            foreach ([0, 5, 14, 30] as $days) {
                $row = BattleGameSuggest::rank([self::ffa($mark + ['last_played_days' => $days])], 12, [])['fits'][0];
                $this->assertSame(60, $row['score'], 'staple, ' . $days . ' days');
            }
        }
        $row = BattleGameSuggest::rank([self::ffa(['is_staple' => true, 'last_played_days' => 0])], 12, [])['fits'][0];
        $this->assertContains('Played here today', $row['why'], 'the chip stays');
        $row = BattleGameSuggest::rank([self::ffa(['tags' => ['other'], 'is_staple' => false, 'last_played_days' => 0])], 12, [])['fits'][0];
        $this->assertSame(20, $row['score'], 'not a staple');
        $this->assertTrue(BattleGameSuggest::isStaple(['tags' => ['staple']]));
        $this->assertFalse(BattleGameSuggest::isStaple(['tags' => ['staples']]));
    }

    public function testUnevenOkHasNoPenalty(): void
    {
        $a = BattleGameSuggest::teamArithmetic(self::g(['players_min' => 4, 'total_min' => 4, 'uneven_ok' => 1]), 7);
        $this->assertSame(['ok' => true, 'penalty' => 0, 'note' => null], $a);
    }

    public function testPerTeamTooFewForEvenTeams(): void
    {
        $g = self::g(['count_basis' => 'per_team', 'players_min' => 3, 'players_max' => 10, 'total_min' => 6, 'total_max' => 20]);
        $a = BattleGameSuggest::teamArithmetic($g, 5);
        $this->assertFalse($a['ok']);
        $this->assertSame('Too few for even teams', $a['note']);
        $r = BattleGameSuggest::rank([$g], 5);
        $this->assertSame('Too few for even teams', $r['stretch'][0]['note']);
        $this->assertTrue(BattleGameSuggest::teamArithmetic($g, 7)['ok']);
        $this->assertSame('Odd number: one side will be short.', BattleGameSuggest::teamArithmetic($g, 7)['note']);
    }

    public function testManyTeamsCountRange(): void
    {
        // 3 to 4 teams: 10 players split evenly into 5 is not allowed, but 4 teams leave 2 over and 3 teams leave 1 over
        $g = self::g(['team_structure' => 'multi_team', 'team_count_min' => 3, 'team_count_max' => 4, 'players_min' => 2, 'total_min' => 6]);
        $a = BattleGameSuggest::teamArithmetic($g, 10);
        $this->assertSame(-5, $a['penalty']);
        $this->assertSame(0, BattleGameSuggest::teamArithmetic($g, 12)['penalty'], '12 splits into 3 or 4');
        $this->assertSame(0, BattleGameSuggest::teamArithmetic($g, 9)['penalty'], '9 splits into 3');
    }

    public function testFixedTeamSize(): void
    {
        $g = self::g(['team_structure' => 'many_small_teams', 'team_size_fixed' => 3, 'total_min' => 6]);
        $a = BattleGameSuggest::teamArithmetic($g, 10);
        $this->assertSame([true, -5, 'teams of 3: 1 players over'], [$a['ok'], $a['penalty'], $a['note']]);
        $this->assertSame('teams of 3: 2 players over', BattleGameSuggest::teamArithmetic($g, 11)['note']);
        $this->assertSame(['ok' => true, 'penalty' => 0, 'note' => null], BattleGameSuggest::teamArithmetic($g, 12));
    }

    public function testStructuresWithoutTeamArithmetic(): void
    {
        foreach (['free_for_all', 'asymmetric_attack_defense', 'predator_prey', 'dynamic_switching', 'pve_roles'] as $s) {
            $a = BattleGameSuggest::teamArithmetic(self::g(['team_structure' => $s, 'players_min' => 4, 'total_min' => 4]), 7);
            $this->assertSame(['ok' => true, 'penalty' => 0, 'note' => null], $a, $s);
        }
    }

    public function testFixedRolesAreSubtractedBeforeSplitting(): void
    {
        $shark = ['count_mode' => 'total', 'count_value' => 1, 'filled_by' => 'player'];
        $g = self::g(['team_structure' => 'two_team', 'players_min' => 3, 'total_min' => 3, 'roles' => [$shark]]);
        $this->assertSame(0, BattleGameSuggest::teamArithmetic($g, 9)['penalty'], '9 - 1 shark = 8, even');
        $this->assertSame(-5, BattleGameSuggest::teamArithmetic($g, 8)['penalty'], '8 - 1 = 7, odd');

        $captain = ['count_mode' => 'per_team', 'count_value' => 1, 'filled_by' => 'player'];
        $g2 = self::g(['team_structure' => 'two_team', 'players_min' => 3, 'total_min' => 3, 'roles' => [$captain]]);
        $this->assertSame(-5, BattleGameSuggest::teamArithmetic($g2, 9)['penalty'], '9 - 2 captains = 7, odd');
        $this->assertSame(0, BattleGameSuggest::teamArithmetic($g2, 10)['penalty'], '10 - 2 captains = 8, even');
    }

    public function testReeveFilledRolesAreNotCounted(): void
    {
        $npc = ['count_mode' => 'total', 'count_value' => 1, 'filled_by' => 'reeve'];
        $g = self::g(['team_structure' => 'two_team', 'players_min' => 3, 'total_min' => 3, 'roles' => [$npc]]);
        $this->assertSame(0, BattleGameSuggest::teamArithmetic($g, 8)['penalty']);
    }

    // ------------------------------------------------------------ reeves and time

    public function testReevesInTheCountShiftTheHeadcount(): void
    {
        $g = self::g(['total_min' => 6, 'total_max' => 10, 'reeves_min' => 3, 'title' => 'R', 'team_structure' => 'free_for_all']);
        $out = BattleGameSuggest::rank([$g], 8, ['reeves_in_count' => false]);
        $this->assertCount(1, $out['fits'] + $out['great']);
        $this->assertContains('plus 3 reeves', ($out['fits'] + $out['great'])[0]['why']);
        $out = BattleGameSuggest::rank([$g], 8, ['reeves_in_count' => true]);
        $this->assertCount(1, $out['stretch'], '8 - 3 = 5 is a stretch for a 6 minimum');
        $this->assertSame('A stretch at 5: needs 6+', $out['stretch'][0]['note']);
    }

    public function testTooShortMovesToStretch(): void
    {
        $g = self::g(['team_structure' => 'free_for_all', 'duration_min' => 15, 'setup_minutes' => 10]);
        $out = BattleGameSuggest::rank([$g], 10, ['minutes' => 20]);
        $this->assertCount(1, $out['stretch']);
        $this->assertSame('Takes about 25 min; you have 20', $out['stretch'][0]['note']);
        $out = BattleGameSuggest::rank([$g], 10, ['minutes' => 30]);
        $this->assertCount(0, $out['stretch']);
        $none = self::g(['team_structure' => 'free_for_all']);
        $this->assertCount(0, BattleGameSuggest::rank([$none], 10, ['minutes' => 5])['stretch'], 'no duration, no check');
        $this->assertCount(1, BattleGameSuggest::rank([self::g(['team_structure' => 'free_for_all', 'duration_min' => 25])], 10, ['minutes' => 20])['stretch']);
    }

    // ------------------------------------------------------------ rank

    public function testRankOrdersByTierThenScoreThenTitle(): void
    {
        $games = [
            self::g(['title' => 'Zeta', 'total_min' => 4, 'total_max' => 40, 'team_structure' => 'free_for_all']),
            self::g(['title' => 'alpha', 'total_min' => 4, 'total_max' => 40, 'team_structure' => 'free_for_all']),
            self::g(['title' => 'Ideal', 'total_min' => 4, 'total_max' => 40, 'team_structure' => 'free_for_all', 'players_ideal_min' => 8, 'players_ideal_max' => 12]),
            self::g(['title' => 'Edge', 'total_min' => 10, 'total_max' => 40, 'team_structure' => 'free_for_all']),
        ];
        $r = BattleGameSuggest::rank($games, 9);
        $this->assertSame(['Ideal'], array_column($r['great'], 'title'));
        $this->assertSame(['alpha', 'Zeta'], array_column($r['fits'], 'title'), 'equal scores sort by title, case-insensitively');
        $this->assertSame(['Edge'], array_column($r['stretch'], 'title'));
        $this->assertSame(0, $r['unknown_count']);
        $this->assertSame(100, $r['great'][0]['score']);
        $this->assertSame(60, $r['fits'][0]['score']);
        $this->assertSame(20, $r['stretch'][0]['score']);
    }

    public function testRankKeepsTheInputFields(): void
    {
        $g = self::g(['title' => 'Keep', 'id' => 9, 'summary' => 's', 'team_structure' => 'free_for_all']);
        $row = BattleGameSuggest::rank([$g], 7)['fits'][0];
        $this->assertSame(9, $row['id']);
        $this->assertSame('s', $row['summary']);
        $this->assertSame('fits', $row['tier']);
        $this->assertIsArray($row['why']);
    }

    public function testRankWithNothing(): void
    {
        $this->assertSame(['great' => [], 'fits' => [], 'stretch' => [], 'unknown_count' => 0], BattleGameSuggest::rank([], 8));
    }

    // ------------------------------------------------------------ phase 8: recency, park boosts

    private static function ffa(array $over = []): array
    {
        return self::g($over + ['team_structure' => 'free_for_all', 'total_min' => 4, 'total_max' => 40]);
    }

    public function testRecentlyPlayedHereCostsFortyAndSaysSoButNeverHides(): void
    {
        $fresh  = self::ffa(['title' => 'Fresh']);
        $played = self::ffa(['title' => 'Aaa Played', 'last_played_days' => 3]);
        $r = BattleGameSuggest::rank([$played, $fresh], 12, ['park_id' => 5, 'kingdom_id' => 1]);
        $this->assertSame(['Fresh', 'Aaa Played'], array_column($r['fits'], 'title'), 'the played game sorts below an equal one even though it sorts first by title');
        $row = $r['fits'][1];
        $this->assertSame(20, $row['score']);
        $this->assertContains('Played here this week', $row['why']);
        $this->assertSame(3, $row['last_played']);
        $this->assertNull($r['fits'][0]['last_played']);
    }

    public function testRecencyWindows(): void
    {
        $score = static function (?int $days): array {
            $g = self::ffa(['last_played_days' => $days]);
            $row = BattleGameSuggest::rank([$g], 12, [])['fits'][0];
            return [$row['score'], array_values(array_filter($row['why'], static fn ($w) => str_starts_with($w, 'Played here')))];
        };
        $this->assertSame([60, []], $score(null));
        $this->assertSame([20, ['Played here today']], $score(0));
        $this->assertSame([20, ['Played here yesterday']], $score(1));
        $this->assertSame([20, ['Played here this week']], $score(2));
        $this->assertSame([20, ['Played here this week']], $score(7));
        $this->assertSame([20, ['Played here in the last two weeks']], $score(8));
        $this->assertSame([20, ['Played here in the last two weeks']], $score(14));
        $this->assertSame([50, ['Played here recently']], $score(15));
        $this->assertSame([50, ['Played here recently']], $score(42));
        $this->assertSame([60, []], $score(43));
        $this->assertSame(14, BattleGameCatalog::LIMITS['suggest_recent_days']);
        $this->assertSame(42, BattleGameCatalog::LIMITS['suggest_recent_mild_days']);
        $this->assertSame(500, BattleGameCatalog::LIMITS['suggest_candidates']);
    }

    public function testRecencyDoesNotChangeTheTier(): void
    {
        $g = self::ffa(['players_ideal_min' => 8, 'players_ideal_max' => 14, 'last_played_days' => 1]);
        $r = BattleGameSuggest::rank([$g], 10, []);
        $this->assertCount(1, $r['great']);
        $this->assertSame(60, $r['great'][0]['score']);
    }

    public function testThisParksOwnGamesRankUpAndSayWhy(): void
    {
        $pub   = self::ffa(['title' => 'A public', 'visibility' => 'public']);
        $park  = self::ffa(['title' => 'Z park', 'visibility' => 'park', 'scope_park_id' => 5, 'scope_kingdom_id' => 1]);
        $king  = self::ffa(['title' => 'Y kingdom', 'visibility' => 'kingdom', 'scope_park_id' => 0, 'scope_kingdom_id' => 1]);
        $field = self::ffa(['title' => 'X field', 'visibility' => 'public', 'on_park_field' => true]);
        $other = self::ffa(['title' => 'W other park', 'visibility' => 'park', 'scope_park_id' => 6, 'scope_kingdom_id' => 1]);
        $otherK = self::ffa(['title' => 'V other kingdom', 'visibility' => 'kingdom', 'scope_kingdom_id' => 2]);
        $r = BattleGameSuggest::rank([$pub, $field, $king, $park, $other, $otherK], 12, ['park_id' => 5, 'kingdom_id' => 1]);
        $titles = array_column($r['fits'], 'title');
        $this->assertSame(['Z park', 'Y kingdom', 'X field'], array_slice($titles, 0, 3));
        $by = array_column($r['fits'], null, 'title');
        $this->assertSame(75, $by['Z park']['score']);
        $this->assertContains('Shared with this park', $by['Z park']['why']);
        $this->assertSame(68, $by['Y kingdom']['score']);
        $this->assertContains('Shared in this kingdom', $by['Y kingdom']['why']);
        $this->assertSame(65, $by['X field']['score']);
        $this->assertContains("Has a map for this park's field", $by['X field']['why']);
        $this->assertSame(60, $by['A public']['score']);
        $this->assertSame(60, $by['W other park']['score'], 'shared with another park: no boost');
        $this->assertSame(60, $by['V other kingdom']['score']);
    }

    public function testNoParkContextMeansNoBoosts(): void
    {
        $park = self::ffa(['visibility' => 'park', 'scope_park_id' => 5, 'scope_kingdom_id' => 1, 'on_park_field' => true]);
        $this->assertSame(60, BattleGameSuggest::rank([$park], 12, [])['fits'][0]['score'], 'a library search passes no park');
    }

    public function testTeamArithmeticNotesAndOddNumbersStillApplyToTotalBasisGames(): void
    {
        // Carried from phase 2 (review N7): the odd-number penalty also applies to count_basis = total two-team games.
        $r = BattleGameSuggest::rank([self::g(['title' => 'Two', 'total_min' => 4, 'total_max' => 40])], 11, []);
        $this->assertSame('Odd number: one side will be short.', $r['fits'][0]['note']);
        $this->assertSame(55, $r['fits'][0]['score']);
    }

    public function testCasterClassNamesAreInTheCatalogue(): void
    {
        $this->assertSame(['Bard', 'Druid', 'Healer', 'Wizard'], BattleGameCatalog::CASTER_CLASS_NAMES);
    }
}
