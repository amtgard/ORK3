<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-01: the pure card builder. Everything it returns is plain text taken from stored fields; nothing is invented. */
final class BattleGameXCardTest extends TestCase
{
    private function game(array $core = [], array $more = []): array
    {
        return $more + [
            'id' => 7,
            'core' => $core + ['title' => 'Ring the Bell', 'summary' => 'Ring your bell before they ring theirs.', 'team_structure' => 'two_team',
                'lives_mode' => 'single', 'lives_count' => null, 'lives_formula' => '', 'respawn_trigger' => 'count', 'respawn_seconds' => 30, 'respawn_seconds_max' => null,
                'respawn_location' => 'base', 'refresh_trigger' => null, 'refresh_value' => null, 'win_metric' => 'points', 'win_score_target' => 3, 'win_margin' => null, 'time_limit' => null],
            'teams' => [['id' => 1, 'name' => 'Reds', 'color' => 'red', 'note' => ''], ['id' => 2, 'name' => 'Blues', 'color' => 'blue', 'note' => 'Start by the gate']],
            'roles' => [], 'objectives' => [], 'props' => [], 'staff' => [], 'zones' => [], 'objects' => [],
            'modes' => [], 'html' => ['setup' => '', 'safety' => ''], 'totals' => ['min' => 6, 'max' => 40],
        ];
    }

    public function testTheFrontCarriesTheFactsTheGameStores(): void
    {
        $c = BattleGameCard::build($this->game())['front'];
        $this->assertSame('Ring the Bell', $c['title']);
        $this->assertSame('Ring your bell before they ring theirs.', $c['objective']);
        $this->assertSame('One life', $c['lives']);
        $this->assertSame('30 count, at base', $c['respawn']);
        $this->assertSame('', $c['refresh'], 'an unset refresh is left off, not invented');
        $this->assertSame('First to a score: 3', $c['win']);
        $this->assertSame('Red', $c['teams'][0]['color_label']);
        $this->assertSame('Start by the gate', $c['teams'][1]['note']);
    }

    public function testACountOnlyRoleUnderAnUnlimitedCoreKeepsItsCount(): void
    {
        $g = $this->game(['lives_mode' => 'unlimited'], ['roles' => [['name' => 'Captain', 'lives_count' => 3]]]);
        $l = BattleGameCard::build($g)['front']['lives'];
        $this->assertStringContainsString('Captain 3 lives', $l);
        $this->assertStringNotContainsString('Captain unlimited', $l);
    }

    public function testATeamPoolWithOnlyAFormulaIsStillSaid(): void
    {
        $g = $this->game(['lives_mode' => 'unlimited'], ['teams' => [['id' => 1, 'name' => 'Reds', 'lives_mode' => 'team_pool', 'lives_formula' => '2 x players'], ['id' => 2, 'name' => 'Blues']]]);
        $this->assertStringContainsString('Reds a pool of lives (2 x players)', BattleGameCard::build($g)['front']['lives']);
    }

    public function testAnUnsetFactIsLeftOffTheCard(): void
    {
        $c = BattleGameCard::build($this->game(['lives_mode' => 'unset', 'respawn_trigger' => 'unset', 'win_metric' => 'unset']))['front'];
        $this->assertSame(['', '', ''], [$c['lives'], $c['respawn'], $c['win']]);
    }

    public function testTheChosenModesRespawnCountReplacesTheBaseCount(): void
    {
        $g = $this->game([], ['modes' => [['mode' => 'ditch', 'fit' => 'designed', 'respawn_seconds' => 15], ['mode' => 'full_class', 'fit' => 'works', 'respawn_seconds' => 60]]]);
        $this->assertSame('15 count, at base (Ditch)', BattleGameCard::build($g, 'ditch')['front']['respawn']);
        $this->assertSame('60 count, at base (Full class)', BattleGameCard::build($g, 'full_class')['front']['respawn']);
        $any = BattleGameCard::build($g, '')['front']['respawn'];
        $this->assertStringContainsString('30 count, at base', $any);
        $this->assertStringContainsString('15 count when played as Ditch', $any);
        $this->assertStringContainsString('60 count when played as Full class', $any);
        $this->assertSame('', BattleGameCard::build($g, 'not_a_mode')['mode'], 'an unknown mode is ignored');
    }

    public function testARangeOfCountsAndTheRefreshReadWell(): void
    {
        $c = BattleGameCard::build($this->game(['respawn_seconds' => 30, 'respawn_seconds_max' => 60, 'refresh_trigger' => 'interval_minutes', 'refresh_value' => 10]))['front'];
        $this->assertSame('30 to 60 count, at base', $c['respawn']);
        $this->assertSame('Every 10 minutes', $c['refresh']);
    }

    public function testSetupAndSafetyComeFromTheRenderedTextWithoutMarkup(): void
    {
        $g = $this->game([], ['html' => ['setup' => "<ul><li>Place the <em>bell</em> at each base</li><li>Mark the &amp; boundary</li></ul><script>alert(1)</script>", 'safety' => '<p>No head shots.</p>']]);
        $b = BattleGameCard::build($g)['back'];
        $this->assertSame(['Place the bell at each base', 'Mark the & boundary', 'alert(1)'], $b['setup']);
        $this->assertSame(['No head shots.'], $b['safety']);
        $this->assertSame([], BattleGameCard::plainLines(''));
        $this->assertCount(40, BattleGameCard::plainLines(str_repeat('<li>x</li>', 80)));
    }

    public function testTheScoreGridHasOneColumnPerTeamOrPlayerRowsForFreeForAll(): void
    {
        $g = BattleGameCard::scoreGrid($this->game());
        $this->assertSame(['Reds', 'Blues'], $g['columns']);
        $this->assertSame(10, $g['rows']);
        $this->assertFalse($g['time_column']);
        $ffa = BattleGameCard::scoreGrid($this->game(['team_structure' => 'free_for_all'], ['teams' => []]));
        $this->assertSame(['Player', 'Tally'], $ffa['columns']);
        $this->assertTrue(BattleGameCard::scoreGrid($this->game(['win_metric' => 'hold_time']))['time_column']);
        $this->assertSame(['Team A', 'Team B'], BattleGameCard::scoreGrid($this->game([], ['teams' => []]))['columns']);
    }

    public function testALongBriefingIsFlaggedWhenTheFrontHasMoreThanTwelveLines(): void
    {
        $this->assertFalse(BattleGameCard::build($this->game())['long_briefing']);
        $zones = [];
        for ($i = 1; $i <= 9; $i++) {
            $zones[] = ['kind' => 'base', 'name' => 'Zone ' . $i, 'effect' => ''];
        }
        $b = BattleGameCard::build($this->game([], ['zones' => $zones]));
        $this->assertGreaterThan(12, $b['front_lines']);
        $this->assertTrue($b['long_briefing']);
        $this->assertSame('Zone 1 (Base)', $b['front']['zones'][0]);
        $this->assertSame('base', BattleGameCard::build($this->game([], ['zones' => [['kind' => 'base', 'name' => 'base', 'effect' => '']]]))['front']['zones'][0], 'a name that repeats its kind is said once');
    }

    public function testChantsAreOnlyWhatIsAlreadyWrittenDown(): void
    {
        $this->assertSame([], BattleGameCard::build($this->game())['front']['chants']);
        $g = $this->game([], ['zones' => [['kind' => 'base', 'name' => 'Keep', 'effect' => 'Defenders chant "Hold the keep" to reset.']]]);
        $this->assertSame(['Defenders chant "Hold the keep" to reset.'], BattleGameCard::build($g)['front']['chants']);
    }

    public function testPropsAndStaffRead(): void
    {
        $g = $this->game([], ['props' => [['kind' => 'bell', 'label' => 'Bell', 'quantity' => 2, 'quantity_per' => 'team', 'required' => true, 'substitute' => 'a pot lid']],
            'staff' => [['role' => 'head_reeve', 'quantity' => 1, 'note' => 'stands mid-field']]]);
        $b = BattleGameCard::build($g)['back'];
        $this->assertSame('2 per team', $b['props'][0]['quantity']);
        $this->assertSame('a pot lid', $b['props'][0]['substitute']);
        $this->assertSame(['Head reeve x1: stands mid-field'], $b['staff']);
    }

    public function testAnEmptyPayloadDoesNotThrow(): void
    {
        $b = BattleGameCard::build([]);
        $this->assertSame('', $b['front']['title']);
        $this->assertFalse($b['long_briefing']);
    }

    public function testTheQrIsAPngDataUriAndLeavesNoTempFile(): void
    {
        $before = glob(sys_get_temp_dir() . '/bglqr*') ?: [];
        $uri = BattleGameCard::qrDataUri('https://example.test/index.php?Route=BattleGame/s/abcdefghij012345');
        if ($uri === null) {
            $this->markTestSkipped('GD is not available.');
        }
        $this->assertStringStartsWith('data:image/png;base64,', $uri);
        $png = base64_decode(substr($uri, 22), true);
        $this->assertSame("\x89PNG", substr((string) $png, 0, 4));
        $this->assertSame($before, glob(sys_get_temp_dir() . '/bglqr*') ?: []);
    }

    private function rg(array $core = [], array $more = []): array
    {
        return $more + [
            'id' => 7,
            'core' => $core + ['title' => 'Siege', 'summary' => 'Take the keep.', 'team_structure' => 'two_team', 'lives_mode' => 'unlimited', 'respawn_trigger' => 'count', 'respawn_seconds' => 30,
                'win_metric' => 'unset', 'refresh_trigger' => null],
            'teams' => [['id' => 1, 'name' => 'Attackers', 'color' => 'red', 'note' => ''], ['id' => 2, 'name' => 'Defenders', 'color' => 'blue', 'note' => '']],
            'roles' => [], 'objectives' => [], 'props' => [], 'staff' => [], 'zones' => [], 'objects' => [], 'restrictions' => [], 'modes' => [], 'html' => ['setup' => '', 'safety' => '', 'rules' => ''],
            'totals' => ['min' => 6, 'max' => 40],
        ];
    }

    private function rfront(array $core = [], array $more = []): array
    {
        return BattleGameCard::build($this->rg($core, $more))['front'];
    }

    public function testLivesNameTheTeamsAndRolesThatDiffer(): void
    {
        $g = $this->rg(['lives_mode' => 'unlimited'], ['roles' => [['name' => 'Captain', 'lives_mode' => 'fixed_per_player', 'lives_count' => 3]], 'teams' => [['id' => 1, 'name' => 'Humans'], ['id' => 2, 'name' => 'Zombies', 'lives_mode' => 'single']]]);
        $this->assertSame('Unlimited lives; Zombies one life; Captain 3 lives', BattleGameCard::build($g)['front']['lives']);
        $g = $this->rg(['lives_mode' => 'role_specific'], ['roles' => [['name' => 'Knight', 'lives_count' => 3], ['name' => 'Squire', 'lives_mode' => 'single']]]);
        $this->assertSame('Lives depend on role: Knight 3 lives; Squire one life', BattleGameCard::build($g)['front']['lives']);
        $g = $this->rg(['lives_mode' => 'role_specific'], ['teams' => [['id' => 1, 'name' => 'Attackers', 'lives_mode' => 'team_pool', 'lives_count' => 10], ['id' => 2, 'name' => 'Defenders', 'lives_mode' => 'unlimited']]]);
        $this->assertSame('Lives depend on team: Attackers a pool of 10 lives; Defenders unlimited lives', BattleGameCard::build($g)['front']['lives'], 'game-wright-01: teams, not roles');
        $g['roles'] = [['name' => 'Captain', 'lives_count' => 3]];
        $this->assertSame('Lives depend on team and role: Attackers a pool of 10 lives; Defenders unlimited lives; Captain 3 lives', BattleGameCard::build($g)['front']['lives']);
        $same = $this->rg(['lives_mode' => 'single'], ['teams' => [['id' => 1, 'name' => 'A', 'lives_mode' => 'single']]]);
        $this->assertSame('One life', BattleGameCard::build($same)['front']['lives'], 'a repeat of the core is not an override');
    }

    public function testRestrictionsAreOneLinePerRule(): void
    {
        $f = $this->rfront([], ['restrictions' => [
            ['kind' => 'class', 'rule' => 'banned', 'subject' => 'Archer'],
            ['kind' => 'equipment', 'rule' => 'limited', 'subject' => 'Shield', 'limit_count' => 2, 'limit_per' => 'team', 'team_id' => 2],
            ['kind' => 'ability', 'rule' => 'required', 'subject' => 'Heal', 'note' => 'one a life'],
            ['kind' => 'class', 'rule' => 'nonsense', 'subject' => 'x'],
        ]]);
        $this->assertSame(['Banned: Archer (class)', 'Limited: Shield (equipment), 2 per team, Defenders only', 'Required: Heal (ability) (one a life)'], $f['restrictions']);
        $this->assertSame([], $this->rfront()['restrictions']);
    }

    public function testEndsSaysTheRoundsAndTheTimeLimitWithoutAWinMetric(): void
    {
        $this->assertSame('', $this->rfront()['ends']);
        $this->assertSame('Halves, 2 rounds; time limit 15 minutes', $this->rfront(['round_structure' => 'halves', 'rounds_count' => 2, 'time_limit' => 15])['ends']);
        $this->assertSame('Best of 3', $this->rfront(['round_structure' => 'best_of_n', 'rounds_count' => 3])['ends']);
        $this->assertSame('time limit 10 to 20 minutes', $this->rfront(['time_limit' => 10, 'time_limit_max' => 20])['ends']);
        $f = $this->rfront(['win_metric' => 'points_time_limit', 'time_limit' => 15]);
        $this->assertStringContainsString('time limit 15 minutes', $f['win']);
        $this->assertSame('', $f['ends'], 'the winning line already says it');
    }

    public function testSafetyMovesToTheFrontAndTheRulesAreCapped(): void
    {
        $g = $this->rg([], ['html' => ['setup' => '', 'safety' => '<ul><li>No head shots</li><li>Hold at the whistle</li></ul>', 'rules' => '<ul>' . str_repeat('<li>A rule</li>', 12) . '</ul>']]);
        $c = BattleGameCard::build($g);
        $this->assertSame(['No head shots', 'Hold at the whistle'], $c['front']['safety']);
        $this->assertCount(BattleGameCard::RULES_LINES, $c['front']['rules']);
        $this->assertSame(['No head shots', 'Hold at the whistle'], $c['back']['safety'], 'the old key still reads');
    }

    public function testTheNewLinesCountTowardALongBriefing(): void
    {
        $quiet = BattleGameCard::build($this->rg());
        $this->assertFalse($quiet['long_briefing']);
        $restrictions = array_map(static fn ($i) => ['kind' => 'class', 'rule' => 'banned', 'subject' => 'Class ' . $i], range(1, 8));
        $busy = BattleGameCard::build($this->rg([], ['restrictions' => $restrictions, 'html' => ['safety' => '<p>One</p><p>Two</p>', 'rules' => '<p>R1</p><p>R2</p>', 'setup' => '']]));
        $this->assertGreaterThan(BattleGameCard::LONG_BRIEFING_LINES, $busy['front_lines']);
        $this->assertTrue($busy['long_briefing']);
    }

    public function testTheModifierBadge(): void
    {
        $this->assertFalse($this->rfront()['modifier']);
        $this->assertTrue($this->rfront(['is_modifier' => 1])['modifier']);
        $this->assertTrue($this->rfront(['is_modifier' => '1'])['modifier']);
        $this->assertFalse($this->rfront(['is_modifier' => 0])['modifier']);
        $this->assertFalse($this->rfront(['is_modifier' => '0'])['modifier']);
    }

    public function testTimedWaveAndHitSeverityRespawnsCarryTheirNumber(): void
    {
        $this->assertSame('A wave every 60 seconds, at base', $this->rfront(['respawn_trigger' => 'timed_wave', 'respawn_seconds' => 60, 'respawn_location' => 'base'])['respawn']);
        $this->assertSame('30 to 60 count by hit', $this->rfront(['respawn_trigger' => 'count_by_hit_severity', 'respawn_seconds' => 30, 'respawn_seconds_max' => 60])['respawn']);
        $this->assertSame('30 count by hit', $this->rfront(['respawn_trigger' => 'count_by_hit_severity', 'respawn_seconds' => 30])['respawn']);
        $this->assertSame('In timed waves', $this->rfront(['respawn_trigger' => 'timed_wave', 'respawn_seconds' => null])['respawn'], 'no number, the plain label');
        $this->assertSame('Count depends on the hit', $this->rfront(['respawn_trigger' => 'count_by_hit_severity', 'respawn_seconds' => null])['respawn']);
    }

    public function testObjectivesAreListedPerTeamOrStageOnlyWhenTheyDiffer(): void
    {
        $this->assertSame([], $this->rfront([], ['objectives' => [['type' => 'strike_target', 'role' => 'win', 'label' => 'Strike the bell']]])['objectives']);
        $f = $this->rfront([], ['objectives' => [
            ['type' => 'strike_target', 'role' => 'win', 'label' => 'Strike the gate', 'team_id' => 1],
            ['type' => 'defend_structure', 'role' => 'win', 'label' => 'Hold the keep', 'team_id' => 2],
        ]]);
        $this->assertSame(['Attackers: Strike the gate', 'Defenders: Hold the keep'], $f['objectives']);
        $f = $this->rfront([], ['objectives' => [
            ['type' => 'defend_structure', 'role' => 'win', 'label' => 'Hold the keep', 'stage' => 2],
            ['type' => 'strike_target', 'role' => 'win', 'label' => 'Break the gate', 'stage' => 1],
            ['type' => 'collect_tokens', 'role' => 'secondary', 'label' => 'Gather coin', 'stage' => 2],
            ['type' => 'collect_tokens', 'role' => 'secondary', 'label' => 'Not staged'],
        ]]);
        $this->assertSame(['First: Break the gate', 'Then: Hold the keep', 'At the same time: Gather coin (bonus)'], $f['objectives']);
    }

    public function testTheWalkListNamesHazardsNoGoBoundariesAndSpawns(): void
    {
        $base = ['nogo' => [['name' => 'Parking lot', 'note' => 'Bob parks here'], ['name' => '']], 'layers' => [
            ['id' => 'features', 'elements' => [['type' => 'hazard', 'name' => 'Creek', 'note' => 'secret note'], ['type' => 'hazard', 'name' => ''], ['type' => 'tree', 'name' => 'Oak']]],
        ]];
        $layout = ['layers' => [
            ['id' => 'structures', 'elements' => [['type' => 'boundary', 'name' => 'North line'], ['type' => 'cone'], ['type' => 'cone'], ['type' => 'wall']]],
            ['id' => 'markers', 'elements' => [['type' => 'spawn', 'team_id' => 1], ['type' => 'spawn', 'team_id' => 1], ['type' => 'team_start', 'team_id' => 2], ['type' => 'flag', 'team_id' => 1], ['type' => 'spawn', 'team_id' => null]]],
        ]];
        $w = BattleGameCard::walkList($layout, $base, [1 => 'Red', 2 => 'Blue']);
        $this->assertSame([
            '[ ] No-go: Parking lot', '[ ] Hazard: Creek', '[ ] Boundary: North line', '[ ] Wall set', '[ ] Cones set (2)', '[ ] Red spawn placed', '[ ] Blue start placed',
        ], $w);
        foreach ($w as $line) {
            $this->assertStringNotContainsString('note', $line);
            $this->assertStringNotContainsString('Bob', $line);
        }
        $this->assertSame([], BattleGameCard::walkList(null, null));
        $this->assertSame(['[ ] Team 9 spawn placed'], BattleGameCard::walkList(['layers' => [['elements' => [['type' => 'spawn', 'team_id' => 9]]]]], null));
        $many = ['nogo' => array_map(static fn ($i) => ['name' => 'Zone ' . $i], range(1, 60))];
        $this->assertCount(BattleGameCard::WALK_LINES, BattleGameCard::walkList(null, $many));
        $this->assertSame(['[ ] Hazard: a b'], BattleGameCard::walkList(null, ['layers' => [['elements' => [['type' => 'hazard', 'name' => "a\x00b"]]]]]), 'control characters are stripped');
    }

    /** Review game-wright-01 (repaired items, re-checked): Castle Defense reads sensibly on the Card (the Narrator half is in BattleGameXNarrateTest). */
    public function testCastleDefenseReadsSensiblyOnTheCard(): void
    {
        foreach (json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/battlegames/research-examples.json'), true) as $ex) {
            if ($ex['name'] !== 'Castle Defense') {
                continue;
            }
            $d = $ex['doc'];
            $g = ['core' => $d['core'], 'teams' => $d['teams'], 'roles' => $d['roles'] ?? [], 'objectives' => $d['objectives'], 'restrictions' => $d['restrictions'], 'zones' => $d['zones']];
            $front = BattleGameCard::build($g)['front'];
            $this->assertSame('Lives depend on team: Attackers a pool of lives (2 × players); Defenders unlimited lives', $front['lives']);
            $this->assertSame('Longest defense', $front['win']);
            return;
        }
        self::fail('no Castle Defense example');
    }
}
