<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The starter games data file (review game-wright-20): every game passes the library's own validation, is complete enough
 * to be public, names no player and is an Amtgard standard game. Imported by tools/battlegame/import-starter-games.php.
 */
final class BattleGameStarterGamesTest extends TestCase
{
    private const FILE = __DIR__ . '/../../tools/battlegame/starter-games.json';

    private static function games(): array
    {
        $data = json_decode((string) file_get_contents(self::FILE), true, 512, JSON_THROW_ON_ERROR);
        return $data['games'];
    }

    public static function gameProvider(): array
    {
        $out = [];
        foreach (self::games() as $g) {
            $out[$g['name']] = [$g];
        }
        return $out;
    }

    public function testAboutTenUniqueTitlesIncludingTheStaples(): void
    {
        $titles = array_map(static fn ($g) => $g['doc']['core']['title'], self::games());
        $this->assertGreaterThanOrEqual(8, count($titles));
        $this->assertLessThanOrEqual(15, count($titles));
        $this->assertSame($titles, array_values(array_unique($titles)), 'titles are the import key, so they must be unique');
        foreach (['Capture the Flag', 'Castle Defense', 'Regicide', 'Zombies', 'Bridge Battle', "Reeve's Choice"] as $staple) {
            $this->assertContains($staple, $titles);
        }
    }

    #[DataProvider('gameProvider')]
    public function testEveryGameValidatesAndCanBePublic(array $g): void
    {
        $doc = $g['doc'];
        $this->assertSame($g['name'], $doc['core']['title']);
        $this->assertSame('amtgard_standard', $doc['core']['origin_kind']);
        $v = BattleGameCatalog::validateDocument($doc, []);
        $this->assertSame([], $v['errors'], json_encode($v['errors']));
        $this->assertSame([], BattleGame::shareProblems($v['doc']), 'a public game needs the share fields');
        $this->assertSame([], BattleGame::profanityErrors($v['doc']));
        $this->assertSame('amtgard_standard', $v['doc']['core']['origin_kind']);
        $this->assertNotSame('', trim((string) $v['doc']['core']['rules_md']), 'the rules text is the point of a starter game');
        $this->assertNotSame('', trim((string) $v['doc']['core']['win_md']));
        foreach ($v['doc']['credits'] as $c) {
            $this->assertNull($c['mundane_id'] ?? null, 'a starter game names no player');
        }
    }

    public function testEveryGameSaysWhatTheFiltersAsk(): void
    {
        foreach (self::games() as $g) {
            $c = $g['doc']['core'];
            $n = $g['name'];
            foreach (['projectiles', 'spell_balls', 'magic', 'siege'] as $k) {
                $this->assertContains($c[$k] ?? null, ['none', 'allowed', 'required'], "$n $k");
            }
            $this->assertIsBool($c['youth_ok'] ?? null, "$n youth_ok");
            $this->assertIsBool($c['newcomer_ok'] ?? null, "$n newcomer_ok");
            $this->assertIsInt($c['duration_min'] ?? null, "$n duration_min");
            $this->assertGreaterThanOrEqual($c['duration_min'], $c['duration_max'] ?? 0, "$n duration");
            $this->assertIsInt($c['setup_minutes'] ?? null, "$n setup_minutes");
            $this->assertGreaterThanOrEqual(0, $c['setup_minutes'], $n);
            $this->assertIsInt($c['players_ideal_min'] ?? null, "$n players_ideal_min");
            $this->assertGreaterThanOrEqual($c['players_min'], $c['players_ideal_min'], "$n ideal min");
            $this->assertGreaterThanOrEqual($c['players_ideal_min'], $c['players_ideal_max'] ?? 0, "$n ideal max");
            if (isset($c['players_max'])) {
                $this->assertGreaterThanOrEqual($c['players_ideal_max'], $c['players_max'], "$n max");
            }
            $this->assertSame($n === 'Castle Defense' ? 'allowed' : 'none', $c['siege'], "$n siege");
            if ($n === 'Zombies') {
                $this->assertSame('none', $c['projectiles']);
            }
        }
    }

    public function testFiveGamesCarryAValidMap(): void
    {
        $with = [];
        foreach (self::games() as $g) {
            if (!isset($g['map'])) {
                continue;
            }
            $with[] = $g['name'];
            // Placeholder ids for the game's own children, as the importer would give them.
            $ids = [];
            foreach (['team_id' => ['teams', 1], 'objective_id' => ['objectives', 10], 'zone_id' => ['zones', 21]] as $ref => [$list, $first]) {
                foreach (array_values($g['doc'][$list]) as $i => $row) {
                    $ids[$ref][$row['key']] = $first + $i;
                }
            }
            $layers = $g['map']['layers'];
            foreach ($layers as &$layer) {
                foreach ($layer['elements'] as &$el) {
                    foreach ($ids as $ref => $byKey) {
                        if (isset($el[$ref])) {
                            $this->assertArrayHasKey($el[$ref], $byKey, $g['name'] . " $ref");
                            $el[$ref] = $byKey[$el[$ref]];
                        }
                    }
                }
                unset($el);
            }
            unset($layer);
            $refs = ['team' => array_values($ids['team_id'] ?? []), 'objective' => array_values($ids['objective_id'] ?? []), 'zone' => array_values($ids['zone_id'] ?? [])];
            $doc = ['schema' => 1, 'kind' => 'layout', 'cell_ft' => BattleGameCatalog::CELL_FT, 'grid' => $g['map']['grid'], 'base' => null,
                'playable' => null, 'layers' => $layers, 'labels' => [], 'annotations' => []];
            [$clean, $errors] = BattleGameMap::validateLayout($doc, null, $refs);
            $this->assertSame([], $errors, $g['name'] . ': ' . json_encode($errors));
            $types = [];
            $teams = [];
            foreach (array_values($g['doc']['teams']) as $i => $t) {
                $teams[] = ['id' => 1 + $i, 'name' => (string) $t['name'], 'side' => $t['side'] ?? null];
            }
            foreach (array_values($g['doc']['objectives']) as $i => $o) {
                $types[10 + $i] = $o['type'];
            }
            $game = ['teams' => $teams, 'objective_ids' => $refs['objective'], 'objective_types' => $types,
                'team_structure' => $g['doc']['core']['team_structure'], 'players_max' => null];
            $this->assertSame([], BattleGameMap::layoutWarnings($clean, BattleGameMap::layoutRoles($clean, null), $game), $g['name']);
            $this->assertNotSame('', $g['map']['name']);
        }
        sort($with);
        $this->assertSame(['Bridge Battle', 'Capture the Flag', 'Castle Defense', 'King of the Hill', 'Ring the Bell'], $with);
    }

    #[DataProvider('gameProvider')]
    public function testNothingIsDroppedByTheValidator(array $g): void
    {
        // A key the catalogue does not know would be silently dropped: every posted core key must survive.
        $v = BattleGameCatalog::validateDocument($g['doc'], []);
        foreach ($g['doc']['core'] as $k => $val) {
            $this->assertArrayHasKey($k, BattleGameCatalog::CORE_FIELDS, "unknown core key $k");
            $this->assertEquals($val, $v['doc']['core'][$k], "core.$k changed by validation");
        }
        foreach (['teams', 'roles', 'objectives', 'props', 'zones'] as $list) {
            $this->assertCount(count($g['doc'][$list]), $v['doc'][$list], $list);
            foreach ($g['doc'][$list] as $i => $row) {
                foreach (array_keys($row) as $k) {
                    if ($k === 'key') {
                        continue;
                    }
                    $this->assertArrayHasKey($k, BattleGameCatalog::CHILD_LISTS[$list]['fields'], "unknown $list.$i.$k");
                }
            }
        }
    }
}
