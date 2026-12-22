<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Phase 2, Task 5: library search, filters, "games that don't say", fit sort, tag suggestions. */
final class BattleGameSearchTest extends TestCase
{
    use BattleGameFixture;

    /** @var array<string, int> */
    private array $o;
    /** @var array<string, int> short name => game id */
    private array $g = [];
    private int $classId;

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $this->o = $this->shareOrg();
        $this->classId = $this->classRow('Bard');
        $this->buildGames();
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    /** Insert a public game plus its set rows and children. $x: modes, purposes, tags, objectives, credits, restrictions. */
    private function mk(string $key, string $title, array $core, array $x = [], array $sql = []): void
    {
        $id = $this->game($this->o['owner'], $core + ['summary' => 'Plain summary'], array_merge(['title' => 'BGLTEST ' . $title, 'visibility' => 'public'], $sql));
        foreach ($x['modes'] ?? [] as $m) {
            $this->bglInsert('battlegame_mode', ['battlegame_id' => $id, 'mode' => $m, 'fit' => 'designed', 'rule_note' => '']);
        }
        foreach ($x['purposes'] ?? [] as $pu) {
            $this->bglInsert('battlegame_purpose', ['battlegame_id' => $id, 'purpose' => $pu]);
        }
        foreach ($x['tags'] ?? [] as $t) {
            $this->bglInsert('battlegame_tag', ['battlegame_id' => $id, 'tag' => $t]);
        }
        foreach ($x['objectives'] ?? [] as $t) {
            $this->child('objectives', $id, ['type' => $t]);
        }
        foreach ($x['credits'] ?? [] as $c) {
            $this->child('credits', $id, $c);
        }
        foreach ($x['restrictions'] ?? [] as $r) {
            $this->child('restrictions', $id, $r);
        }
        $this->g[$key] = $id;
    }

    private function buildGames(): void
    {
        $this->mk('bell', 'Ring the Bell', [
            'summary' => 'Strike the bell first', 'total_min' => 6, 'total_max' => 20, 'team_structure' => 'two_team', 'lives_mode' => 'single',
            'win_metric' => 'points', 'battle_category' => 'open_field', 'newcomer_ok' => 1, 'youth_ok' => 1, 'setup_effort' => 'minimal',
            'projectiles' => 'none', 'spell_balls' => 'none', 'siege' => 'none', 'magic' => 'none', 'anchored_props' => 0,
            'complexity' => 2, 'intensity' => 3, 'reeves_min' => 2, 'duration_min' => 20,
        ], ['modes' => ['ditch'], 'purposes' => ['casual'], 'tags' => ['flag', 'bell'], 'objectives' => ['strike_target'],
            'credits' => [['role' => 'original_author', 'person_name' => 'Dex Alden']]]);
        $this->mk('ctf', 'Capture the Flag', [
            'total_min' => 8, 'total_max' => 30, 'team_structure' => 'two_team', 'lives_mode' => 'unlimited', 'win_metric' => 'points',
            'battle_category' => 'open_field', 'newcomer_ok' => 1, 'youth_ok' => 1, 'setup_effort' => 'minimal', 'projectiles' => 'allowed',
            'spell_balls' => 'allowed', 'siege' => 'none', 'magic' => 'allowed', 'anchored_props' => 1, 'complexity' => 3, 'intensity' => 4,
            'duration_min' => 45,
        ], ['modes' => ['militia', 'full_class'], 'purposes' => ['competitive'], 'tags' => ['flag'], 'objectives' => ['capture_flag'],
            'credits' => [['role' => 'adapter', 'person_name' => 'Somebody', 'mundane_id' => $this->o['aMate']]]]);
        $this->mk('archery', 'Archery Duel', [
            'total_min' => 2, 'total_max' => 4, 'team_structure' => 'free_for_all', 'lives_mode' => 'single', 'win_metric' => 'kills',
            'battle_category' => 'sport_pitch', 'newcomer_ok' => 0, 'setup_effort' => 'none', 'projectiles' => 'required',
            'spell_balls' => 'none', 'siege' => 'none', 'magic' => 'none', 'anchored_props' => 0, 'complexity' => 1, 'intensity' => 2,
            'reeves_min' => 1, 'duration_min' => 10,
        ], ['modes' => ['tournament_duel'], 'purposes' => ['practice'], 'tags' => ['archery'], 'objectives' => ['elimination'],
            'restrictions' => [['kind' => 'class', 'class_id' => $this->classId, 'rule' => 'banned']]]);
        $this->mk('siege', 'Siege Night', [
            'total_min' => 20, 'total_max' => 60, 'team_structure' => 'multi_team', 'lives_mode' => 'team_pool', 'win_metric' => 'hold_time',
            'battle_category' => 'castle_structure', 'newcomer_ok' => 0, 'youth_ok' => 0, 'setup_effort' => 'heavy', 'projectiles' => 'allowed',
            'spell_balls' => 'required', 'siege' => 'required', 'magic' => 'required', 'anchored_props' => 1, 'complexity' => 5, 'intensity' => 5,
            'reeves_min' => 4, 'duration_min' => 90,
        ], ['modes' => ['full_class', 'scenario'], 'purposes' => ['war_event'], 'tags' => ['siege'], 'objectives' => ['defend_structure']]);
        $this->mk('mystery', 'Mystery Game', [], []);
        $this->mk('drill', 'Zeta Drill', [
            'total_min' => 4, 'total_max' => 12, 'players_ideal_min' => 7, 'players_ideal_max' => 9, 'team_structure' => 'two_team', 'lives_mode' => 'single',
            'newcomer_ok' => 1, 'projectiles' => 'none', 'magic' => 'none', 'complexity' => 1, 'intensity' => 1, 'duration_min' => 15,
        ], ['modes' => ['ditch'], 'purposes' => ['teaching_drill'], 'tags' => ['drill'], 'objectives' => ['skill_drill']]);
        $this->mk('rush', 'Flag Rush', [
            'total_min' => 4, 'total_max' => 10, 'players_ideal_min' => 4, 'players_ideal_max' => 5, 'team_structure' => 'free_for_all',
            'youth_ok' => 1, 'setup_effort' => 'minimal', 'projectiles' => 'none', 'spell_balls' => 'none', 'siege' => 'none',
            'magic' => 'none', 'anchored_props' => 0, 'complexity' => 2, 'intensity' => 4, 'duration_min' => 12,
        ], ['modes' => ['ditch'], 'purposes' => ['casual'], 'tags' => ['flag', 'fast'], 'objectives' => ['capture_flag']]);
        $this->mk('fort', 'Fortress', [
            'total_min' => 10, 'total_max' => 40, 'team_structure' => 'two_team', 'lives_mode' => 'single', 'win_metric' => 'hold_time',
            'battle_category' => 'castle_structure', 'newcomer_ok' => 1, 'siege' => 'allowed', 'magic' => 'allowed', 'anchored_props' => 1,
            'complexity' => 3, 'intensity' => 3, 'duration_min' => 60,
        ], ['modes' => ['scenario'], 'purposes' => ['quest'], 'tags' => ['fortress'], 'objectives' => ['defend_structure']]);
        // Not visible to a stranger:
        $this->mk('private', 'Private Notes', [], ['tags' => ['flagpriv']], ['visibility' => 'private']);
        $this->mk('deleted', 'Deleted One', [], [], ['status' => 'deleted']);
        $this->mk('park', 'Park Only', [], ['tags' => ['flagpark']], ['visibility' => 'park', 'scope_park_id' => $this->o['A'], 'scope_kingdom_id' => $this->o['K']]);
        $this->mk('king', 'Kingdom Only', [], [], ['visibility' => 'kingdom', 'scope_park_id' => 0, 'scope_kingdom_id' => $this->o['K']]);
    }

    private function names(array $result): array
    {
        $this->assertSame(0, $result['Status'], json_encode($result));
        return array_map(static fn ($r) => substr($r['title'], 8), $result['Rows']);
    }

    private function find(string $who, array $filters): array
    {
        $viewer = $who === 'nobody' ? BattleGame::emptyViewer() : $this->bg()->viewer($this->o[$who]);
        return $this->bg()->search($viewer, $filters + ['per_page' => 100]);
    }

    private function sorted(array $a): array
    {
        sort($a);
        return $a;
    }

    // ------------------------------------------------------------------ visibility

    public function testEveryViewerSeesExactlyTheirVisibleActiveGames(): void
    {
        $ids = array_values($this->g);
        $strays = (int) $this->scalar('SELECT COUNT(*) FROM ork_battlegame') - count($ids);
        foreach (['nobody', 'owner', 'aMate', 'kMate', 'pMember', 'outsider', 'parkOfficer', 'kingOfficer', 'admin', 'homeless'] as $who) {
            $viewer = $who === 'nobody' ? BattleGame::emptyViewer() : $this->bg()->viewer($this->o[$who]);
            $expect = [];
            foreach ($ids as $id) {
                $row = $this->gameRow($id);
                if ($row['status'] === 'active' && BattleGame::canView($row, $viewer)) {
                    $expect[] = $id;
                }
            }
            $r   = $this->bg()->search($viewer, ['per_page' => 100]);
            $got = array_values(array_intersect(array_column($r['Rows'], 'id'), $ids));
            $this->assertSame($this->sorted($expect), $this->sorted($got), $who);
            if ($strays === 0) {
                $this->assertSame(count($expect), $r['Total'], $who);
            }
        }
    }

    public function testScopeTabs(): void
    {
        $this->assertSame(['Park Only'], array_values(array_intersect($this->names($this->find('aMate', ['scope' => 'park'])), ['Park Only', 'Kingdom Only'])));
        $king = $this->names($this->find('aMate', ['scope' => 'kingdom']));
        $this->assertContains('Park Only', $king, 'a park share carries the kingdom snapshot');
        $this->assertContains('Kingdom Only', $king);
        $this->assertNotContains('Ring the Bell', $king, 'public games with no scope are not in the kingdom tab');
        $this->assertSame([], $this->names($this->find('aMate', ['scope' => 'park', 'scope_park_id' => $this->o['B']])));
        $this->assertSame([], $this->names($this->find('nobody', ['scope' => 'park'])), 'no home park, empty tab');
        $this->assertSame([], $this->names($this->find('nobody', ['scope' => 'mine'])));
        $mine = $this->names($this->find('owner', ['scope' => 'mine']));
        $this->assertContains('Private Notes', $mine);
        $this->assertNotContains('Deleted One', $mine);
        $pub = $this->names($this->find('owner', ['scope' => 'public']));
        $this->assertNotContains('Private Notes', $pub);
        $this->assertContains('Ring the Bell', $pub);
    }

    // ------------------------------------------------------------------ filters

    public static function filterProvider(): array
    {
        return [
            'purpose'            => [['purpose' => 'casual'], ['Ring the Bell', 'Flag Rush']],
            'purpose two'        => [['purpose' => 'casual,quest'], ['Ring the Bell', 'Flag Rush', 'Fortress']],
            'tag'                => [['tag' => 'flag'], ['Ring the Bell', 'Capture the Flag', 'Flag Rush']],
            'tag all of'         => [['tag' => 'flag,bell'], ['Ring the Bell']],
            'players'            => [['players' => '8'], ['Ring the Bell', 'Capture the Flag', 'Zeta Drill', 'Flag Rush']],
            'players unset too'  => [['players' => '8', 'include_unset' => '1'], ['Ring the Bell', 'Capture the Flag', 'Zeta Drill', 'Flag Rush', 'Mystery Game']],
            'team structure'     => [['team_structure' => 'two_team'], ['Ring the Bell', 'Capture the Flag', 'Zeta Drill', 'Fortress']],
            'lives'              => [['lives_mode' => 'single'], ['Ring the Bell', 'Archery Duel', 'Zeta Drill', 'Fortress']],
            'win metric'         => [['win_metric' => 'points'], ['Ring the Bell', 'Capture the Flag']],
            'battle category'    => [['battle_category' => 'castle_structure'], ['Siege Night', 'Fortress']],
            // game-wright-09: "Best for" is two flags; "not for youth" (Siege Night) stays out even with games that don't say.
            'youth unset too'    => [['youth' => '1', 'include_unset' => '1'], ['Ring the Bell', 'Capture the Flag', 'Archery Duel', 'Mystery Game', 'Zeta Drill', 'Flag Rush', 'Fortress']],
            'newcomer unset too' => [['newcomer' => '1', 'include_unset' => '1'], ['Ring the Bell', 'Capture the Flag', 'Mystery Game', 'Zeta Drill', 'Flag Rush', 'Fortress']],
            'newcomer and youth' => [['newcomer' => '1', 'youth' => '1'], ['Ring the Bell', 'Capture the Flag']],
            'setup effort'       => [['setup_effort' => 'minimal'], ['Ring the Bell', 'Capture the Flag', 'Flag Rush']],
            'mode'               => [['mode' => 'ditch'], ['Ring the Bell', 'Zeta Drill', 'Flag Rush']],
            'two modes'          => [['mode' => 'ditch,militia'], ['Ring the Bell', 'Capture the Flag', 'Zeta Drill', 'Flag Rush']],
            'mode group classless' => [['mode_group' => 'classless'], ['Ring the Bell', 'Capture the Flag', 'Zeta Drill', 'Flag Rush']],
            'mode group magic'   => [['mode_group' => 'full_magic'], ['Capture the Flag', 'Siege Night', 'Fortress']],
            'no archery'         => [['no_archery' => '1'], ['Ring the Bell', 'Capture the Flag', 'Siege Night', 'Zeta Drill', 'Flag Rush']],
            'nothing thrown'     => [['nothing_thrown' => '1'], ['Ring the Bell', 'Capture the Flag', 'Flag Rush']],
            'no siege'           => [['no_siege' => '1'], ['Ring the Bell', 'Capture the Flag', 'Archery Duel', 'Flag Rush', 'Fortress']],
            'no casters'         => [['no_casters' => '1'], ['Ring the Bell', 'Capture the Flag', 'Archery Duel', 'Zeta Drill', 'Flag Rush', 'Fortress']],
            'wants archery'      => [['wants_archery' => '1'], ['Capture the Flag', 'Archery Duel', 'Siege Night']],
            'nothing staked'     => [['nothing_staked' => '1'], ['Ring the Bell', 'Archery Duel', 'Flag Rush']],
            'youth'              => [['youth' => '1'], ['Ring the Bell', 'Capture the Flag', 'Flag Rush']],
            'newcomer'           => [['newcomer' => '1'], ['Ring the Bell', 'Capture the Flag', 'Zeta Drill', 'Fortress']],
            'complexity'         => [['complexity_max' => '2'], ['Ring the Bell', 'Archery Duel', 'Zeta Drill', 'Flag Rush']],
            'intensity'          => [['intensity_max' => '3'], ['Ring the Bell', 'Archery Duel', 'Zeta Drill', 'Fortress']],
            'reeves'             => [['reeves' => '1'], ['Capture the Flag', 'Archery Duel', 'Mystery Game', 'Zeta Drill', 'Flag Rush', 'Fortress']],
            'max minutes'        => [['max_minutes' => '20'], ['Ring the Bell', 'Archery Duel', 'Zeta Drill', 'Flag Rush']],
            'credit name'        => [['credit' => 'dex'], ['Ring the Bell']],
            'objective'          => [['objective' => 'capture_flag'], ['Capture the Flag', 'Flag Rush']],
            'two objectives'     => [['objective' => 'capture_flag,defend_structure'], ['Capture the Flag', 'Flag Rush', 'Siege Night', 'Fortress']],
            'class any rule'     => [['class_id' => '{class}'], ['Archery Duel']],
            'class banned'       => [['class_id' => '{class}', 'class_rule' => 'banned'], ['Archery Duel']],
            'class required'     => [['class_id' => '{class}', 'class_rule' => 'required'], []],
            'credit id'          => [['credit_id' => '{amate}'], ['Capture the Flag']],
            'combined'           => [['mode' => 'ditch', 'tag' => 'flag', 'no_archery' => '1'], ['Ring the Bell', 'Flag Rush']],
        ];
    }

    #[DataProvider('filterProvider')]
    public function testFilter(array $filters, array $expected): void
    {
        foreach ($filters as $k => $v) {
            if ($v === '{class}') {
                $filters[$k] = (string) $this->classId;
            } elseif ($v === '{amate}') {
                $filters[$k] = (string) $this->o['aMate'];
            }
        }
        $this->assertSame($this->sorted($expected), $this->sorted($this->names($this->find('outsider', $filters))));
    }

    // ------------------------------------------------------------------ "games that don't say"

    public function testIncludeUnsetAddsTheUnsureGamesAndCountsThem(): void
    {
        $base = $this->find('outsider', ['no_archery' => '1']);
        $this->assertSame(5, $base['Total']);
        $this->assertSame(2, $base['UnsetCount'], 'Mystery Game and Fortress do not say');
        $with = $this->find('outsider', ['no_archery' => '1', 'include_unset' => '1']);
        $this->assertSame($this->sorted(array_merge($this->names($base), ['Mystery Game', 'Fortress'])), $this->sorted($this->names($with)));
        $this->assertNull($with['UnsetCount']);
        $this->assertNull($this->find('outsider', [])['UnsetCount'], 'no switch on, no count');
    }

    public function testIncludeUnsetPerSwitch(): void
    {
        $staked = $this->names($this->find('outsider', ['nothing_staked' => '1', 'include_unset' => '1']));
        $this->assertContains('Mystery Game', $staked, 'unknown props count when asked');
        $this->assertContains('Zeta Drill', $staked);
        $this->assertNotContains('Capture the Flag', $staked);
        $thrown = $this->names($this->find('outsider', ['nothing_thrown' => '1', 'include_unset' => '1']));
        $this->assertContains('Zeta Drill', $thrown, 'spell balls unset is fine when asked');
        $this->assertNotContains('Siege Night', $thrown);
        $youth = $this->names($this->find('outsider', ['youth' => '1', 'include_unset' => '1']));
        $this->assertContains('Mystery Game', $youth);
    }

    public function testLimitsKeepGamesThatDoNotSayOnlyWhenAsked(): void
    {
        // Complexity: Ring 2, Archery 1, Zeta 1, Rush 2; Mystery does not say.
        $base = $this->find('outsider', ['complexity_max' => '2']);
        $this->assertSame($this->sorted(['Ring the Bell', 'Archery Duel', 'Zeta Drill', 'Flag Rush']), $this->sorted($this->names($base)));
        $this->assertSame(1, $base['UnsetCount'], 'the link offers the game that does not say');
        $with = $this->find('outsider', ['complexity_max' => '2', 'include_unset' => '1']);
        $this->assertSame($this->sorted(['Ring the Bell', 'Archery Duel', 'Zeta Drill', 'Flag Rush', 'Mystery Game']), $this->sorted($this->names($with)));
        $this->assertNull($with['UnsetCount']);
        $this->assertContains('Mystery Game', $this->names($this->find('outsider', ['intensity_max' => '2', 'include_unset' => '1'])));
        $this->assertNotContains('Mystery Game', $this->names($this->find('outsider', ['intensity_max' => '2'])));
        $this->assertSame(1, $this->find('outsider', ['intensity_max' => '2'])['UnsetCount']);
    }

    public function testMaxMinutesCountsSetupAndKeepsGamesThatDoNotSayWhenAsked(): void
    {
        // Ring 20, Archery 10, Zeta 15, Rush 12 minutes; Mystery does not say. Long Setup is 20 + 15 setup.
        $this->mk('longsetup', 'Long Setup', ['total_min' => 4, 'total_max' => 10, 'duration_min' => 20, 'setup_minutes' => 15], ['modes' => ['ditch']]);
        $base = $this->find('outsider', ['max_minutes' => '30']);
        $names = $this->names($base);
        $this->assertSame($this->sorted(['Ring the Bell', 'Archery Duel', 'Zeta Drill', 'Flag Rush']), $this->sorted($names));
        $this->assertNotContains('Long Setup', $names, '20 + 15 setup is over 30');
        $this->assertSame(1, $base['UnsetCount']);
        $this->assertContains('Long Setup', $this->names($this->find('outsider', ['max_minutes' => '35'])));
        $with = $this->names($this->find('outsider', ['max_minutes' => '30', 'include_unset' => '1']));
        $this->assertContains('Mystery Game', $with);
        $this->assertNotContains('Long Setup', $with);
    }

    public function testHideModifiersLeavesBaseGames(): void
    {
        $this->mk('zombie', 'Zombie Rule', ['is_modifier' => 1, 'total_min' => 6, 'total_max' => 30], ['modes' => ['militia']]);
        $this->assertContains('Zombie Rule', $this->names($this->find('outsider', [])));
        $hidden = $this->names($this->find('outsider', ['hide_modifiers' => '1']));
        $this->assertNotContains('Zombie Rule', $hidden);
        $this->assertContains('Ring the Bell', $hidden);
    }

    public function testModifiersAreNotSuggestedButStaplesAreMarked(): void
    {
        $this->mk('zombie', 'Zombie Rule', ['is_modifier' => 1, 'total_min' => 6, 'total_max' => 30], ['modes' => ['militia']]);
        $this->mk('staple', 'House Staple', ['total_min' => 6, 'total_max' => 30], ['modes' => ['ditch'], 'tags' => ['staple']]);
        $viewer = $this->bg()->viewer($this->o['outsider']);
        $f = BattleGame::normalizeFilters([]);
        $f['props'] = [];
        $r = $this->bg()->suggestCandidates($viewer, 10, $f, false);
        $byId = [];
        foreach ($r['rows'] as $row) {
            $byId[(int) $row['battlegame_id']] = $row;
        }
        $this->assertArrayNotHasKey($this->g['zombie'], $byId, 'a modifier is not a game on its own');
        $this->assertTrue($byId[$this->g['staple']]['is_staple']);
        $this->assertFalse($byId[$this->g['bell']]['is_staple']);
        $this->assertGreaterThanOrEqual(1, $r['unknown'], 'Mystery Game states no player count');
        $this->assertNull($r['unset'], 'no rule switch is on');
    }

    public function testSuggestionUnsetCountIsTheGamesASwitchDroppedOnlyForNotSaying(): void
    {
        $viewer = $this->bg()->viewer($this->o['outsider']);
        $strict = BattleGame::normalizeFilters(['no_archery' => '1']);
        $strict['props'] = [];
        $loose = BattleGame::normalizeFilters(['no_archery' => '1', 'include_unset' => '1']);
        $loose['props'] = [];
        $a = $this->bg()->suggestCandidates($viewer, 8, $strict, false);
        $b = $this->bg()->suggestCandidates($viewer, 8, $loose, false);
        $this->assertNull($b['unset']);
        $this->assertGreaterThanOrEqual(1, $a['unset'], 'Fortress does not say about archery');
        $this->assertSame(count($b['rows']) - count($a['rows']), $a['unset']);
    }

    public function testModeGroupsReadTheMagicSwitchOfScenariosAndQuests(): void
    {
        // A scenario with no magic belongs with "Classes, no casters"; one that allows magic with "Full magic".
        $this->mk('quest_none', 'Quiet Quest', ['magic' => 'none', 'classes_mode' => 'all'], ['modes' => ['team_quest']]);
        $this->mk('quest_none_classless', 'Classless Quest', ['magic' => 'none', 'classes_mode' => 'none'], ['modes' => ['adventure_quest']]);
        $this->mk('quest_magic', 'Magic Quest', ['magic' => 'allowed', 'classes_mode' => 'all'], ['modes' => ['adventure_quest']]);
        $this->mk('nomagic', 'Plain Classes', ['magic' => 'none'], ['modes' => ['full_class_no_magic']]);
        $noCasters = $this->names($this->find('outsider', ['mode_group' => 'classes_no_casters']));
        $this->assertContains('Quiet Quest', $noCasters);
        $this->assertContains('Plain Classes', $noCasters);
        $this->assertNotContains('Classless Quest', $noCasters, 'classes_mode none is not a classes game');
        $this->assertNotContains('Magic Quest', $noCasters);
        $this->assertNotContains('Fortress', $noCasters, 'a scenario that allows magic');
        $magic = $this->names($this->find('outsider', ['mode_group' => 'full_magic']));
        $this->assertContains('Magic Quest', $magic);
        $this->assertContains('Fortress', $magic);
        $this->assertContains('Capture the Flag', $magic, 'full class is always full magic');
        $this->assertNotContains('Quiet Quest', $magic);
        $this->assertNotContains('Classless Quest', $magic);
        $this->assertNotContains('Plain Classes', $magic);
        // Two groups together are a union.
        $both = $this->names($this->find('outsider', ['mode_group' => 'classes_no_casters,classless']));
        $this->assertContains('Quiet Quest', $both);
        $this->assertContains('Ring the Bell', $both);
    }

    // ------------------------------------------------------------------ text search

    public function testQueryFindsByWord(): void
    {
        $this->assertSame(['Ring the Bell'], $this->names($this->find('outsider', ['q' => 'bell'])));
        $this->assertSame(['Ring the Bell'], $this->names($this->find('outsider', ['q' => 'Ring the Bell'])));
        $this->assertSame(['Ring the Bell'], $this->names($this->find('outsider', ['q' => 'strike'])), 'the summary is searched');
    }

    public function testShortQueryFallsBackToTitlePrefix(): void
    {
        $all = $this->names($this->find('outsider', ['q' => 'bg']));
        $this->assertContains('Ring the Bell', $all);
        $this->assertCount(8, $all, 'every visible title starts with BGLTEST');
        $this->assertSame([], $this->names($this->find('outsider', ['q' => 'zz'])));
    }

    public function testLikeWildcardsAreLiteral(): void
    {
        $this->assertSame([], $this->names($this->find('outsider', ['q' => '%'])));
        $this->assertSame([], $this->names($this->find('outsider', ['q' => '_'])));
        $this->assertSame([], $this->names($this->find('outsider', ['q' => "x' OR '1'='1"])));
        $this->assertSame([], $this->names($this->find('outsider', ['credit' => '%'])));
    }

    // ------------------------------------------------------------------ order and paging

    public function testSortByTitleAndPaging(): void
    {
        $all = $this->names($this->find('outsider', ['sort' => 'title']));
        $expected = $all;
        usort($expected, 'strcasecmp');
        $this->assertSame($expected, $all, 'titles ascending');
        $p1 = $this->bg()->search($this->bg()->viewer($this->o['outsider']), ['sort' => 'title', 'per_page' => 2, 'page' => 1]);
        $p2 = $this->bg()->search($this->bg()->viewer($this->o['outsider']), ['sort' => 'title', 'per_page' => 2, 'page' => 2]);
        $this->assertSame(array_slice($all, 0, 2), $this->names($p1));
        $this->assertSame(array_slice($all, 2, 2), $this->names($p2));
        $this->assertSame([2, 2], [$p2['Page'], $p2['PerPage']]);
        $this->assertSame(8, $p2['Total']);
    }

    public function testOffsetAndLimitWhenNoPageIsGiven(): void
    {
        $viewer = $this->bg()->viewer($this->o['outsider']);
        $all = $this->names($this->bg()->search($viewer, ['sort' => 'title'], 0, 100));
        $r = $this->bg()->search($viewer, ['sort' => 'title'], 3, 2);
        $this->assertSame(array_slice($all, 3, 2), $this->names($r));
        $this->assertSame(2, $r['Page']);
        $this->assertSame(2, $r['PerPage']);
    }

    public function testRecentOrderUsesUpdatedAt(): void
    {
        $this->pdo->exec("UPDATE ork_battlegame SET updated_at = '2020-01-01 00:00:00' WHERE battlegame_id = " . $this->g['bell']);
        $this->pdo->exec("UPDATE ork_battlegame SET updated_at = '2030-01-01 00:00:00' WHERE battlegame_id = " . $this->g['fort']);
        $names = $this->names($this->find('outsider', []));
        $this->assertSame('Fortress', $names[0]);
        $this->assertSame('Ring the Bell', end($names));
    }

    public function testFitSortPutsTheIdealRangeFirstAndHidesWhatDoesNotFit(): void
    {
        $r = $this->find('outsider', ['sort' => 'fit', 'players' => '8']);
        $names = $this->names($r);
        $this->assertSame('Zeta Drill', $names[0], 'the ideal-range game leads');
        $this->assertSame(['Zeta Drill', 'Capture the Flag', 'Flag Rush', 'Ring the Bell'], $names);
        $this->assertSame('great', $r['Rows'][0]['tier']);
        $this->assertSame('fits', $r['Rows'][1]['tier']);
        $this->assertArrayHasKey('why', $r['Rows'][0]);
        $this->assertNotContains('Archery Duel', $names, 'never a game outside the range');
        $this->assertNotContains('Siege Night', $names);
    }

    public function testFitSortListsUnsaidGamesAfterTheFittingOnesWhenAsked(): void
    {
        $fitting = ['Zeta Drill', 'Capture the Flag', 'Flag Rush', 'Ring the Bell'];
        foreach ([['sort' => 'fit'], []] as $sort) {
            $r = $this->find('outsider', $sort + ['players' => '8', 'include_unset' => '1']);
            $this->assertSame([...$fitting, 'Mystery Game'], $this->names($r));
            $this->assertSame(5, $r['Total']);
            $this->assertArrayNotHasKey('tier', $r['Rows'][4], 'a game that does not say is not called a fit');
            $this->assertSame($fitting, $this->names($this->find('outsider', $sort + ['players' => '8'])));
        }
        $r = $this->bg()->search($this->bg()->viewer($this->o['outsider']), ['players' => '8', 'include_unset' => '1', 'per_page' => 2, 'page' => 3]);
        $this->assertSame(['Mystery Game'], $this->names($r));
    }

    public function testFitSortPages(): void
    {
        $r = $this->bg()->search($this->bg()->viewer($this->o['outsider']), ['sort' => 'fit', 'players' => '8', 'per_page' => 2, 'page' => 2]);
        $this->assertSame(['Flag Rush', 'Ring the Bell'], $this->names($r));
    }

    public function testKingdomScopeRouteIncludesPrincipalities(): void
    {
        $this->mk('pgame', 'Principality Game', [], [], ['visibility' => 'kingdom', 'scope_park_id' => 0, 'scope_kingdom_id' => $this->o['P']]);
        $viewer = $this->bg()->viewer($this->o['aMate']);
        $r = $this->bg()->search($viewer, ['scope' => 'kingdom', 'scope_kingdom_id' => $this->o['K'], 'per_page' => 100]);
        $this->assertContains('Principality Game', $this->names($r), 'the kingdom route lists its principalities\' games');
        $this->assertContains('Kingdom Only', $this->names($r));
        $r = $this->bg()->search($viewer, ['scope' => 'kingdom', 'scope_kingdom_id' => $this->o['X'], 'per_page' => 100]);
        $this->assertSame([], $r['Rows'], 'a stranger to that kingdom sees none of its non-public games');
    }

    public function testFitSortTotalIsTheListedCountAndEveryPageHasRows(): void
    {
        // Passes the SQL players filter but is "too few for even teams" at 8: ranked as a stretch and never listed.
        $this->mk('perteam', 'Per Team Skirmish', [
            'total_min' => 4, 'total_max' => 40, 'players_min' => 6, 'count_basis' => 'per_team', 'team_structure' => 'two_team',
        ], ['modes' => ['ditch']]);
        $viewer = $this->bg()->viewer($this->o['outsider']);
        foreach ([[], ['include_unset' => '1']] as $extra) {
            $base = ['sort' => 'fit', 'players' => '8', 'per_page' => 1] + $extra;
            $all  = $this->bg()->search($viewer, ['per_page' => 100] + $base);
            $this->assertSame(0, $all['Status']);
            $this->assertSame(count($all['Rows']), $all['Total'], 'Total is the number of listed games');
            $this->assertFalse($all['Capped']);
            for ($p = 1; $p <= $all['Total']; $p++) {
                $r = $this->bg()->search($viewer, ['page' => $p] + $base);
                $this->assertCount(1, $r['Rows'], 'page ' . $p . ' is not empty');
            }
            $past = $this->bg()->search($viewer, ['page' => $all['Total'] + 1] + $base);
            $this->assertCount(0, $past['Rows']);
        }
    }

    public function testNonFitSortsAreNeverCapped(): void
    {
        $r = $this->find('outsider', ['players' => '8']);
        $this->assertFalse($r['Capped']);
    }

    public function testFitSortWithoutPlayersIsRecent(): void
    {
        $r = $this->find('outsider', ['sort' => 'fit']);
        $this->assertCount(8, $r['Rows']);
        $this->assertArrayNotHasKey('tier', $r['Rows'][0]);
    }

    // ------------------------------------------------------------------ cards

    public function testCardsHaveTheReadmeShape(): void
    {
        $r = $this->find('owner', ['q' => 'bell']);
        $c = $r['Rows'][0];
        foreach (['id', 'title', 'summary', 'summary_line', 'total_min', 'total_max', 'team_structure', 'modes', 'purposes', 'tags',
            'duration_min', 'complexity', 'intensity', 'visibility', 'owner', 'updated_at', 'copy_count', 'save_count', 'layout_count', 'is_mine', 'url'] as $k) {
            $this->assertArrayHasKey($k, $c, $k);
        }
        $this->assertTrue($c['is_mine']);
        $this->assertSame(['ditch'], $c['modes']);
        $this->assertSame(['bell', 'flag'], $c['tags']);
    }

    public function testDecorateCardsAddsEmptySiteRulesToACardWithoutLayouts(): void
    {
        $this->assertSame([['id' => 1, 'site_rules' => []]], $this->bg()->decorateCards([['id' => 1]]));
        $this->assertSame([], $this->bg()->decorateCards([]));
    }

    // ------------------------------------------------------------------ tag suggestions

    public function testTagSuggestionsAreVisibleOnesWithCounts(): void
    {
        $r = $this->bg()->tagSuggest($this->bg()->viewer($this->o['outsider']), 'fl');
        $this->assertSame(0, $r['Status']);
        $this->assertSame([['tag' => 'flag', 'count' => 3]], $r['Tags'], 'private and park-only tags are not offered to a stranger');
        $mate = $this->bg()->tagSuggest($this->bg()->viewer($this->o['aMate']), 'FL');
        $this->assertSame(['flag', 'flagpark'], array_column($mate['Tags'], 'tag'));
        $owner = $this->bg()->tagSuggest($this->bg()->viewer($this->o['owner']), 'flag');
        $this->assertContains('flagpriv', array_column($owner['Tags'], 'tag'));
        $this->assertSame([], $this->bg()->tagSuggest($this->bg()->viewer($this->o['owner']), '')['Tags']);
        $this->assertSame([], $this->bg()->tagSuggest($this->bg()->viewer($this->o['owner']), '%')['Tags']);
        $this->assertSame([], $this->bg()->tagSuggest(BattleGame::emptyViewer(), "x' OR '1'='1")['Tags']);
    }
}
