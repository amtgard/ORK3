<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Phase 5, Task 2: the field document validator and geometry. The JS twin runs the same fixture files. */
final class BattleGameMapTest extends TestCase
{
    public static function fixtures(): array
    {
        $out = [];
        foreach (glob(ORK3_ROOT . '/tests/fixtures/battlegame-maps/*.json') as $f) {
            if (basename($f) === 'catalog-map.json') {
                continue;
            }
            $fx = json_decode((string) file_get_contents($f), true);
            if (($fx['kind'] ?? '') !== 'field') {
                continue; // layout fixtures run in testLayoutFixture
            }
            $out[basename($f, '.json')] = [$fx];
        }
        return $out;
    }

    public static function layoutFixtures(): array
    {
        $out = [];
        foreach (glob(ORK3_ROOT . '/tests/fixtures/battlegame-maps/layout-*.json') as $f) {
            $out[basename($f, '.json')] = [json_decode((string) file_get_contents($f), true)];
        }
        return $out;
    }

    private static function baseDoc(?string $name): ?array
    {
        if ($name === null) {
            return null;
        }
        $d = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/' . $name . '.json'), true)['doc'];
        return BattleGameMap::validateField($d)[0];
    }

    private static function raw(array $fx): string
    {
        if (($fx['raw'] ?? null) === '@oversize') {
            return '{"schema":1,"pad":"' . str_repeat('x', 262200) . '"}';
        }
        return $fx['raw'] ?? json_encode($fx['doc']);
    }

    private static function fmt(array $list): array
    {
        $s = array_map(static fn ($e) => trim($e['code'] . ' ' . $e['path']), $list);
        sort($s);
        return $s;
    }

    public function testThereAreEnoughFixtures(): void
    {
        $this->assertGreaterThanOrEqual(24, count(self::fixtures()));
    }

    #[DataProvider('fixtures')]
    public function testFixture(array $fx): void
    {
        $want = $fx['expect']['errors'];
        sort($want);
        $d = BattleGameMap::decode(self::raw($fx));
        if (!$d['ok']) {
            $this->assertSame($want, self::fmt($d['errors']), $fx['name']);
            return;
        }
        [$clean, $errors, $warnings, $summary] = BattleGameMap::validateField($d['doc']);
        $this->assertSame($want, self::fmt($errors), $fx['name']);
        $wantW = $fx['expect']['warnings'];
        sort($wantW);
        $this->assertSame($wantW, self::fmt($warnings), $fx['name']);
        if (!$errors) {
            foreach ($fx['expect']['summary'] ?? [] as $k => $v) {
                $this->assertSame($v, $summary[$k], "$k in {$fx['name']}");
            }
            $this->assertNotNull($clean);
            self::assertCleanKeeps($clean, $fx);
        } else {
            $this->assertNull($clean);
        }
    }

    /** expect.clean: [{layer, el, key, value | absent}] checked against the clean document. */
    private static function assertCleanKeeps(array $clean, array $fx): void
    {
        foreach ($fx['expect']['clean'] ?? [] as $c) {
            $el = $clean['layers'][$c['layer']]['elements'][$c['el']];
            if (!empty($c['absent'])) {
                self::assertArrayNotHasKey($c['key'], $el, $fx['name'] . ' ' . $c['key']);
            } else {
                self::assertSame($c['value'], $el[$c['key']] ?? null, $fx['name'] . ' ' . $c['key']);
            }
        }
    }

    public function testThereAreLayoutFixtures(): void
    {
        $this->assertGreaterThanOrEqual(30, count(self::layoutFixtures()));
    }

    #[DataProvider('layoutFixtures')]
    public function testLayoutFixture(array $fx): void
    {
        $want = $fx['expect']['errors'];
        sort($want);
        $d = BattleGameMap::decode(self::raw($fx));
        $this->assertTrue($d['ok'], $fx['name']);
        $base = self::baseDoc($fx['base'] ?? null);
        [$clean, $errors, , $summary] = BattleGameMap::validateLayout($d['doc'], $base, $fx['refs']);
        $this->assertSame($want, self::fmt($errors), $fx['name']);
        if ($errors) {
            $this->assertNull($clean);
            return;
        }
        $this->assertNotNull($clean);
        foreach ($fx['expect']['summary'] ?? [] as $k => $v) {
            $this->assertSame($v, $summary[$k], "$k in {$fx['name']}");
        }
        self::assertCleanKeeps($clean, $fx);
        // Idempotent: the clean document validates again to itself.
        [$again, $e2] = BattleGameMap::validateLayout(json_decode(json_encode($clean), true), $base, $fx['refs']);
        $this->assertSame([], $e2);
        $this->assertSame($clean, $again, $fx['name']);
        if (isset($fx['game'])) {
            $wantW = $fx['expect']['warnings'];
            sort($wantW);
            $roles = BattleGameMap::layoutRoles($clean, $base);
            $this->assertSame($wantW, self::fmt(BattleGameMap::layoutWarnings($clean, $roles, $fx['game'], $base)), $fx['name']);
        }
    }

    private static function ctfLayout(): array
    {
        $fx = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/layout-valid-ctf-on-base.json'), true);
        return [BattleGameMap::validateLayout($fx['doc'], self::baseDoc($fx['base']), $fx['refs'])[0], self::baseDoc($fx['base']), $fx['refs']];
    }

    public function testClearRefsRemovesOnlyGoneIds(): void
    {
        [$doc] = self::ctfLayout();
        [$out, $n] = BattleGameMap::clearRefs($doc, ['team' => [2], 'objective' => [], 'zone' => [5]]);
        // team 2 on m2 and m5, zone 5 on z1.
        $this->assertSame(3, $n);
        $json = json_encode($out);
        $this->assertStringNotContainsString('"zone_id"', $json);
        $this->assertSame(4, substr_count($json, '"team_id":1'));
        $this->assertStringNotContainsString('"team_id":2', $json);
        $this->assertSame(0, BattleGameMap::clearRefs($out, ['team' => [2]])[1]);
    }

    public function testRemapRefsRewritesAndDropsUnmapped(): void
    {
        [$doc] = self::ctfLayout();
        [$out, $dropped] = BattleGameMap::remapRefs($doc, ['team' => [1 => 11, 2 => 12], 'objective' => [10 => 30], 'zone' => []]);
        $this->assertSame(1, $dropped); // zone 5 has no mapping
        $json = json_encode($out);
        $this->assertStringContainsString('"team_id":11', $json);
        $this->assertStringContainsString('"team_id":12', $json);
        $this->assertStringContainsString('"objective_id":30', $json);
        $this->assertStringNotContainsString('"zone_id"', $json);
        [$clean, $errors] = BattleGameMap::validateLayout($out, self::baseDoc('field-valid-l-shape'), ['team' => [11, 12], 'objective' => [30], 'zone' => []]);
        $this->assertSame([], $errors);
        $this->assertNotNull($clean);
    }

    public function testTransformTwiceIsTheIdentityAndStaysValidOnASymmetricBase(): void
    {
        $fx = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/field-valid-rect.json'), true);
        $base = BattleGameMap::validateField($fx['doc'])[0];
        $doc = [
            'schema' => 1, 'kind' => 'layout', 'cell_ft' => 5, 'grid' => ['w' => 20, 'h' => 14], 'base' => ['field_id' => 1, 'version' => 1], 'playable' => null,
            'layers' => [
                ['id' => 'zones', 'elements' => [
                    ['id' => 'z1', 'type' => 'game_zone', 'shape' => ['kind' => 'rect', 'x' => 2, 'y' => 2, 'w' => 3, 'h' => 2]],
                    ['id' => 'z2', 'type' => 'woods', 'shape' => ['kind' => 'cells', 'runs' => [[5, 3, 6], [6, 3, 3]]]],
                ]],
                ['id' => 'structures', 'elements' => [['id' => 's1', 'type' => 'wall', 'shape' => ['kind' => 'line', 'points' => [[4, 4], [9, 4], [9, 8]]]]]],
                ['id' => 'markers', 'elements' => [['id' => 'm1', 'type' => 'reeve', 'shape' => ['kind' => 'point', 'x' => 3, 'y' => 3]]]],
            ],
            'labels' => [['id' => 'l1', 'text' => 'Hi', 'at' => [3.5, 2.5], 'size' => 'm', 'rot' => 30]],
            'annotations' => [['id' => 'a1', 'type' => 'range_ring', 'at' => [3, 3], 'radius_ft' => 20], ['id' => 'a2', 'type' => 'measure', 'from' => [2.5, 2.5], 'to' => [6.0, 9.5]]],
        ];
        $refs = ['team' => [], 'objective' => [], 'zone' => []];
        [$clean, $errors] = BattleGameMap::validateLayout($doc, $base, $refs);
        $this->assertSame([], $errors);
        $roles = BattleGameMap::layoutRoles($clean, $base);
        foreach (['mirror_x', 'mirror_y', 'rot180'] as $op) {
            $once = BattleGameMap::transform($clean, $op, $roles);
            $this->assertNotEquals($clean, $once, $op);
            [$v, $e] = BattleGameMap::validateLayout(json_decode(json_encode($once), true), $base, $refs);
            $this->assertSame([], $e, $op);
            $twice = BattleGameMap::transform($once, $op, $roles);
            $this->assertEquals($clean, $twice, $op);
        }
        $mx = BattleGameMap::transform($clean, 'mirror_x', $roles);
        $this->assertSame(['kind' => 'point', 'x' => 16, 'y' => 3], $mx['layers'][2]['elements'][0]['shape']);
        $this->assertSame(['kind' => 'rect', 'x' => 15, 'y' => 2, 'w' => 3, 'h' => 2], $mx['layers'][0]['elements'][0]['shape']);
        $this->assertSame(330, $mx['labels'][0]['rot']);
    }

    public function testTransformRefusesToPushCellsOffTheGrid(): void
    {
        $fx = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/transform-off-grid.json'), true);
        [$clean, $errors] = BattleGameMap::validateLayout($fx['doc'], null, $fx['refs']);
        $this->assertSame([], $errors);
        $roles = BattleGameMap::layoutRoles($clean, null);
        foreach ($fx['cases'] as $c) {
            $out = BattleGameMap::transform($clean, $c['op'], $roles);
            if ($c['off_grid']) {
                $this->assertNull($out, $c['op']);
                continue;
            }
            $this->assertNotNull($out, $c['op']);
            $this->assertSame($c['zone_runs'], $out['layers'][0]['elements'][0]['shape']['runs'], $c['op']);
            $this->assertSame($c['marker'], $out['layers'][2]['elements'][0]['shape'], $c['op']);
        }
    }

    /** Phase 7 Task 1: the hand-computed placement cases (shared with the JS suite), the footprint box, and the round trips. */
    public function testPlaceMatchesTheHandComputedCases(): void
    {
        $fx = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/transforms.json'), true);
        $clean = $fx['layout']; // used as written: the fixture is the hand-computed shape, without cleaner defaults
        $this->assertSame($fx['box'], BattleGameMap::footprintBox($clean));
        foreach ($fx['cases'] as $c) {
            $r = BattleGameMap::place($clean, $c['t'], $fx['target_grid'], $fx['target_base']);
            if ($c['expect_doc'] === null) {
                $this->assertNull($r, $c['name']);
                continue;
            }
            $this->assertNotNull($r, $c['name']);
            $this->assertEquals($c['expect_doc'], $r['doc'], $c['name']);
            $this->assertSame($c['expect_dropped'], $r['dropped'], $c['name']);
            $this->assertSame($c['expect_box'], $r['box'], $c['name']);
        }
    }

    public function testPlaceFourQuarterTurnsAndTwoMirrorsAreTheIdentity(): void
    {
        $fx = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/transforms.json'), true);
        $doc = $fx['layout'];
        $doc['labels'] = [$doc['labels'][0], $doc['labels'][2]];
        $doc['annotations'] = array_slice($doc['annotations'], 0, 2);
        [$clean] = BattleGameMap::validateLayout($doc, null, ['team' => [], 'objective' => [], 'zone' => []]);
        $grid = $fx['target_grid'];
        $cur = $clean;
        for ($i = 0; $i < 4; $i++) {
            $box = BattleGameMap::footprintBox($cur);
            $r = BattleGameMap::place($cur, ['rot' => 90, 'mirror' => false, 'dx' => 3, 'dy' => 2], $grid, null);
            $this->assertNotNull($r);
            $cur = $r['doc'];
            $this->assertSame([], $r['dropped']);
            $nb = BattleGameMap::footprintBox($cur);
            $this->assertSame([$box['h'], $box['w']], [$nb['w'], $nb['h']], 'the box turns');
        }
        $this->assertEquals(BattleGameMap::place($clean, ['rot' => 0, 'mirror' => false, 'dx' => 3, 'dy' => 2], $grid, null)['doc'], $cur);
        $once = BattleGameMap::place($clean, ['rot' => 0, 'mirror' => true, 'dx' => 3, 'dy' => 2], $grid, null)['doc'];
        $box = BattleGameMap::footprintBox($once);
        $twice = BattleGameMap::place($once, ['rot' => 0, 'mirror' => true, 'dx' => 3, 'dy' => 2], $grid, null)['doc'];
        $this->assertEquals(BattleGameMap::place($clean, ['rot' => 0, 'mirror' => false, 'dx' => 3, 'dy' => 2], $grid, null)['doc'], $twice);
        $this->assertSame($box['w'], BattleGameMap::footprintBox($clean)['w']);
    }

    public function testFootprintBoxOfCornersAndRuns(): void
    {
        $doc = ['grid' => ['w' => 10, 'h' => 8], 'layers' => [
            ['id' => 'zones', 'elements' => [['id' => 'z1', 'type' => 'woods', 'shape' => ['kind' => 'cells', 'runs' => [[5, 3, 6], [6, 4, 4]]]]]],
            ['id' => 'structures', 'elements' => [['id' => 's1', 'type' => 'wall', 'shape' => ['kind' => 'line', 'points' => [[8, 1], [8, 3]]]]]],
            ['id' => 'markers', 'elements' => []],
        ], 'labels' => [], 'annotations' => []];
        // The vertical wall on grid line x = 8 counts the cells either side (7 and 8); the zone gives x 3..6, y 5..6.
        $this->assertSame(['x' => 3, 'y' => 1, 'w' => 6, 'h' => 6], BattleGameMap::footprintBox($doc));
        $this->assertNull(BattleGameMap::footprintBox(['grid' => ['w' => 4, 'h' => 4], 'layers' => [['id' => 'zones', 'elements' => []]], 'labels' => [], 'annotations' => []]));
    }

    public function testCleanDropsUnknownKeys(): void
    {
        $fx = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/field-clean-drops-unknown.json'), true);
        [$clean] = BattleGameMap::validateField($fx['doc']);
        $this->assertNotNull($clean);
        $found = [];
        array_walk_recursive($clean, static function ($v, $k) use (&$found) {
            if (is_string($k) && str_starts_with($k, 'zzz_')) {
                $found[] = $k;
            }
        });
        $this->assertSame([], $found);
        $json = json_encode($clean);
        $this->assertStringNotContainsString('zzz_', $json);
        // The clean document validates again to itself (idempotent).
        [$again, $errors] = BattleGameMap::validateField(json_decode($json, true));
        $this->assertSame([], $errors);
        $this->assertSame($clean, $again);
    }

    public function testCleanTextIsStrippedAndTrimmed(): void
    {
        $doc = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/field-valid-rect.json'), true)['doc'];
        $doc['labels'] = [['id' => 'l1', 'text' => " \u{0007} Hello\u{0000} world \u{00A0}", 'at' => [1.0, 1.0]]];
        [$clean, $errors] = BattleGameMap::validateField($doc);
        $this->assertSame([], $errors);
        $this->assertSame('Hello world', $clean['labels'][0]['text']);
    }

    public function testIntegralFloatsAreIntegers(): void
    {
        $doc = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/field-valid-rect.json'), true)['doc'];
        $raw = str_replace('"schema":1', '"schema":1.0', json_encode($doc));
        $d = BattleGameMap::decode($raw);
        [$clean, $errors] = BattleGameMap::validateField($d['doc']);
        $this->assertSame([], $errors);
        $this->assertSame(1, $clean['schema']);
    }

    public function testRasterizeLShapePolygon(): void
    {
        $set = BattleGameMap::rasterizeArea(['kind' => 'polygon', 'points' => [[0, 0], [4, 0], [4, 2], [2, 2], [2, 4], [0, 4]]], 6, 6);
        $this->assertSame(12, BattleGameMap::setCount($set));
        $this->assertSame([[0, 0, 3], [1, 0, 3], [2, 0, 1], [3, 0, 1]], BattleGameMap::toRuns($set, 6, 6));
    }

    public function testRasterizeRectAndDiagonalPolygon(): void
    {
        $this->assertSame(6, BattleGameMap::setCount(BattleGameMap::rasterizeArea(['kind' => 'rect', 'x' => 1, 'y' => 1, 'w' => 3, 'h' => 2], 6, 6)));
        // A right triangle with its hypotenuse through cell centres: those cells count as inside (boundary included).
        $tri = BattleGameMap::rasterizeArea(['kind' => 'polygon', 'points' => [[0, 0], [4, 0], [0, 4]]], 6, 6);
        $this->assertSame([[0, 0, 3], [1, 0, 2], [2, 0, 1], [3, 0, 0]], BattleGameMap::toRuns($tri, 6, 6));
    }

    public function testEdgeSamplesAxisAndDiagonal(): void
    {
        $this->assertSame([[[1, 0], [1, 1]], [[2, 0], [2, 1]]], BattleGameMap::edgeSamples([[1, 1], [3, 1]], false, 10, 10));
        $this->assertSame([[[0, 0]], [[1, 1]]], BattleGameMap::edgeSamples([[0, 0], [2, 2]], false, 10, 10));
        // Vertical step: the pair either side of the line.
        $this->assertSame([[[0, 2], [1, 2]]], BattleGameMap::edgeSamples([[1, 2], [1, 3]], false, 10, 10));
        // Cells outside the grid are dropped from a pair.
        $this->assertSame([[[0, 0]]], BattleGameMap::edgeSamples([[0, 0], [1, 0]], false, 10, 10));
        // A closed outline walks back to the start.
        $this->assertCount(8, BattleGameMap::edgeSamples([[1, 1], [3, 1], [3, 3], [1, 3]], true, 10, 10));
        // A shallow slope: 5 steps right, 2 down.
        $s = BattleGameMap::edgeSamples([[0, 0], [5, 2]], false, 10, 10);
        $this->assertCount(5, $s);
    }

    public function testSimplePolygon(): void
    {
        $this->assertTrue(BattleGameMap::isSimplePolygon([[0, 0], [4, 0], [4, 4], [0, 4]]));
        $this->assertTrue(BattleGameMap::isSimplePolygon([[0, 0], [4, 0], [4, 2], [2, 2], [2, 4], [0, 4]]));
        $this->assertFalse(BattleGameMap::isSimplePolygon([[0, 0], [4, 4], [4, 0], [0, 4]]), 'bow-tie');
        $this->assertFalse(BattleGameMap::isSimplePolygon([[0, 0], [4, 0], [4, 0], [0, 4]]), 'repeated point');
        $this->assertFalse(BattleGameMap::isSimplePolygon([[0, 0], [4, 0], [4, 4], [2, 0], [0, 4]]), 'touches itself at a point on an edge');
        $this->assertFalse(BattleGameMap::isSimplePolygon([[0, 0], [2, 0], [1, 0]]), 'collinear spike');
        $this->assertFalse(BattleGameMap::isSimplePolygon([[0, 0], [4, 0]]), 'two points');
        $this->assertTrue(BattleGameMap::isSimplePolygon([[0, 0], [8, 0], [8, 8], [6, 8], [6, 2], [2, 2], [2, 8], [0, 8]]), 'a U');
    }

    public function testToRunsRoundTrip(): void
    {
        mt_srand(7);
        for ($round = 0; $round < 10; $round++) {
            $set = '';
            for ($i = 0; $i < 400; $i++) {
                $set .= mt_rand(0, 2) > 0 ? "\1" : "\0";
            }
            $runs = BattleGameMap::toRuns($set, 20, 20);
            $this->assertSame($set, BattleGameMap::runsToSet($runs, 20, 20));
        }
    }

    public function testComponents(): void
    {
        $this->assertSame(0, BattleGameMap::countComponents(str_repeat("\0", 25), 5, 5));
        $two = BattleGameMap::runsToSet([[0, 0, 1], [0, 3, 4]], 5, 5);
        $this->assertSame(2, BattleGameMap::countComponents($two, 5, 5));
        // Diagonal neighbours are not connected (4-connectivity).
        $diag = BattleGameMap::runsToSet([[0, 0, 0], [1, 1, 1]], 5, 5);
        $this->assertSame(2, BattleGameMap::countComponents($diag, 5, 5));
        $this->assertSame(1, BattleGameMap::countComponents(BattleGameMap::runsToSet([[0, 0, 4], [1, 0, 0]], 5, 5), 5, 5));
    }

    public function testCellRoles(): void
    {
        $fx = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/field-valid-l-shape.json'), true);
        [$clean] = BattleGameMap::validateField($fx['doc']);
        $r = BattleGameMap::cellRoles($clean);
        $this->assertSame([24, 16, 144, 12], [$r['w'], $r['h'], BattleGameMap::setCount($r['playable']), BattleGameMap::setCount($r['nogo'])]);
    }

    public function testStripText(): void
    {
        $this->assertSame('a b', BattleGameMap::stripText("  a\x01 b\x7F \u{2003}"));
    }

    public function testTerrainShowLabelIsKeptOnTerrainDroppedElsewhereAndMustBeBoolean(): void
    {
        $doc = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/field-valid-l-shape.json'), true)['doc'];
        $lot = ['id' => 'e9', 'type' => 'parking_lot', 'shape' => ['kind' => 'rect', 'x' => 4, 'y' => 4, 'w' => 6, 'h' => 6], 'name' => '', 'note' => '', 'show_label' => true];
        $doc['layers'][0]['elements'][] = $lot;
        $doc['layers'][1]['elements'][0]['show_label'] = true; // a feature: ignored
        [$clean, $errors] = BattleGameMap::validateField($doc);
        $this->assertSame([], $errors);
        $this->assertTrue($clean['layers'][0]['elements'][0]['show_label']);
        $this->assertArrayNotHasKey('show_label', $clean['layers'][1]['elements'][0]);

        $doc['layers'][0]['elements'][0]['show_label'] = 'yes';
        [, $errors] = BattleGameMap::validateField($doc);
        $this->assertContains('bad_value', array_column($errors, 'code'));
    }

    public function testWallAndConeColoursAndConeAnchor(): void
    {
        $doc = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/field-valid-l-shape.json'), true)['doc'];
        $this->assertCount(11, BattleGameCatalog::MAP_COLORS);
        $doc['layers'][1]['elements'][] = ['id' => 'e8', 'type' => 'cone', 'shape' => ['kind' => 'point', 'x' => 5, 'y' => 5], 'name' => '', 'note' => '', 'color' => 'pink', 'anchor' => 'sw'];
        $doc['layers'][1]['elements'][] = ['id' => 'e9', 'type' => 'cone', 'shape' => ['kind' => 'point', 'x' => 6, 'y' => 5], 'name' => '', 'note' => '', 'anchor' => 'c'];
        $doc['layers'][1]['elements'][1]['color'] = 'black'; // the fence: ignored
        $doc['layers'][1]['elements'][0]['color'] = 'red';   // the tree: ignored
        [$clean, $errors] = BattleGameMap::validateField($doc);
        $this->assertSame([], $errors);
        $els = $clean['layers'][1]['elements'];
        $this->assertArrayNotHasKey('color', $els[0]);
        $this->assertSame('pink', $els[2]['color']);
        $this->assertSame('sw', $els[2]['anchor']);
        $this->assertArrayNotHasKey('anchor', $els[3]);

        $doc['layers'][1]['elements'][2]['color'] = 'chartreuse';
        [, $errors] = BattleGameMap::validateField($doc);
        $this->assertContains('bad_value', array_column($errors, 'code'));
    }

    public function testOtherSpaceLabelDefaultOnOtherObjectIconAndColours(): void
    {
        $doc = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/field-valid-l-shape.json'), true)['doc'];
        $area = ['id' => 'e7', 'type' => 'context_area', 'shape' => ['kind' => 'rect', 'x' => 4, 'y' => 4, 'w' => 4, 'h' => 4], 'name' => '', 'note' => '', 'color' => 'gray'];
        $obj  = ['id' => 'e8', 'type' => 'other', 'shape' => ['kind' => 'point', 'x' => 9, 'y' => 9], 'name' => '', 'note' => '', 'color' => 'blue', 'icon' => 'basketball'];
        $doc['layers'][1]['elements'][] = $area + ['show_label' => false];
        $doc['layers'][1]['elements'][] = $obj;
        [$clean, $errors] = BattleGameMap::validateField($doc);
        $this->assertSame([], $errors);
        $els = $clean['layers'][1]['elements'];
        $this->assertSame('gray', $els[2]['color']);
        $this->assertFalse($els[2]['show_label']);
        $this->assertSame(['blue', 'basketball'], [$els[3]['color'], $els[3]['icon']]);
        // Labels are on by default for an Other Space, so true is not stored.
        $doc['layers'][1]['elements'][2]['show_label'] = true;
        [$clean] = BattleGameMap::validateField($doc);
        $this->assertArrayNotHasKey('show_label', $clean['layers'][1]['elements'][2]);
        $doc['layers'][1]['elements'][3]['icon'] = 'not-an-icon';
        [, $errors] = BattleGameMap::validateField($doc);
        $this->assertContains('bad_value', array_column($errors, 'code'));
        $this->assertSame('Other Space', BattleGameCatalog::FIELD_ELEMENT_TYPES['features']['context_area'][0]);
        $this->assertSame('Other Object', BattleGameCatalog::FIELD_ELEMENT_TYPES['features']['other'][0]);
        $this->assertCount(29, BattleGameCatalog::MAP_ICONS);
    }

    private static function warningsOf(string $name): array
    {
        $fx = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/' . $name . '.json'), true);
        $base = self::baseDoc($fx['base'] ?? null);
        [$clean, $errors] = BattleGameMap::validateLayout($fx['doc'], $base, $fx['refs']);
        self::assertSame([], $errors);
        return BattleGameMap::layoutWarnings($clean, BattleGameMap::layoutRoles($clean, $base), $fx['game'], $base);
    }

    public function testSpawnAndRoomWarningsCarryTheNumbers(): void
    {
        $w = array_values(array_filter(self::warningsOf('layout-warn-spawns-close'), static fn ($e) => $e['code'] === 'spawns_close'))[0];
        $this->assertIsInt($w['ft']);
        $this->assertLessThan(50, $w['ft']);
        $this->assertSame(50, $w['min_ft']);
        $e = array_values(array_filter(self::warningsOf('layout-warn-spawn-near-enemy-start'), static fn ($x) => $x['code'] === 'spawn_near_enemy_start'))[0];
        $this->assertLessThan(20, $e['ft']);
        $this->assertSame(20, $e['min_ft']);
        $d = array_values(array_filter(self::warningsOf('layout-warn-density'), static fn ($x) => $x['code'] === 'density_low'))[0];
        $this->assertIsInt($d['sqft']);
        $this->assertLessThan(100, $d['sqft']);
        $this->assertGreaterThan(0, $d['players']);
    }

    public function testGroundAndNearNogoWarningsNameTheGroundAndDistance(): void
    {
        $g = array_map(static fn ($e) => $e['ground'], array_filter(self::warningsOf('layout-warn-marker-on-water'), static fn ($e) => $e['code'] === 'marker_on_ground'));
        sort($g);
        $this->assertSame(['hazard', 'mud', 'structure', 'structure', 'water'], $g);
        $n = array_map(static fn ($e) => [$e['ft'], $e['near']], array_filter(self::warningsOf('layout-warn-spawn-near-nogo'), static fn ($e) => $e['code'] === 'spawn_near_nogo'));
        sort($n);
        $this->assertSame([[5, 'hazard'], [10, 'nogo']], array_values($n));
    }

    public function testNoGroundChecksWithoutABase(): void
    {
        $fx = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/layout-warn-marker-on-water.json'), true);
        $base = self::baseDoc($fx['base']);
        [$clean] = BattleGameMap::validateLayout($fx['doc'], $base, $fx['refs']);
        $codes = array_column(BattleGameMap::layoutWarnings($clean, BattleGameMap::layoutRoles($clean, $base), $fx['game']), 'code');
        $this->assertNotContains('marker_on_ground', $codes);
    }

    public function testOwnedImbalanceIsReportedOncePerObjective(): void
    {
        $w = array_values(array_filter(self::warningsOf('layout-warn-owned-imbalance'), static fn ($e) => $e['code'] === 'owned_imbalance'));
        $this->assertCount(1, $w);
        $this->assertSame(10, $w[0]['objective']);
        $this->assertLessThan($w[0]['ft_max'], $w[0]['ft_min']);
    }

    public function testAReeveMayStandOnContextButNeverInNogo(): void
    {
        $base  = self::baseDoc('field-valid-l-shape');
        $roles = BattleGameMap::cellRoles($base);
        $w     = (int) $base['grid']['w'];
        $h     = (int) $base['grid']['h'];
        $off   = ['kind' => 'point', 'x' => 15, 'y' => 10];
        $this->assertSame('outside_playable', BattleGameMap::containmentProblem($off, 'markers', $w, $h, $roles['playable'], $roles['nogo']));
        $this->assertNull(BattleGameMap::containmentProblem($off, 'markers', $w, $h, $roles['playable'], $roles['nogo'], 'reeve'));
        $this->assertNull(BattleGameMap::containmentProblem($off, 'markers', $w, $h, $roles['playable'], $roles['nogo'], 'monster_start'));
        $this->assertSame('outside_playable', BattleGameMap::containmentProblem($off, 'markers', $w, $h, $roles['playable'], $roles['nogo'], 'flag'));
        $this->assertSame('in_nogo', BattleGameMap::containmentProblem(['kind' => 'point', 'x' => 1, 'y' => 14], 'markers', $w, $h, $roles['playable'], $roles['nogo'], 'reeve'));
    }

    public function testShowLabelIsKeptOnHazardsAndDroppedOnATree(): void
    {
        $doc = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/field-valid-element-styles.json'), true)['doc'];
        [$clean] = BattleGameMap::validateField($doc);
        $this->assertTrue($clean['layers'][1]['elements'][5]['show_label']);
        $this->assertArrayNotHasKey('show_label', $clean['layers'][1]['elements'][6]);
    }

    public function testNonSpatialObjectivesAreRealCatalogueTypes(): void
    {
        foreach (BattleGameMap::NON_SPATIAL_OBJECTIVES as $type) {
            $this->assertArrayHasKey($type, BattleGameCatalog::OBJECTIVE_TYPES, $type);
        }
        foreach (BattleGameMap::ASYMMETRIC_STRUCTURES as $type) {
            $this->assertArrayHasKey($type, BattleGameCatalog::TEAM_STRUCTURES, $type);
        }
        foreach (array_merge(BattleGameMap::START_MARKERS, BattleGameMap::CONTEXT_MARKERS) as $type) {
            $this->assertArrayHasKey($type, BattleGameCatalog::LAYOUT_ELEMENT_TYPES['markers'], $type);
        }
    }

    /** Review game-wright-22: a marker linked to a staged objective defaults its seq to the stage; a seq of its own wins (bgm-core.js twin). */
    public function testAMarkerOnAStagedObjectiveTakesTheStageAsItsSeq(): void
    {
        $doc = [
            'schema' => 1, 'kind' => 'layout', 'cell_ft' => 5, 'grid' => ['w' => 20, 'h' => 14], 'base' => null, 'playable' => null,
            'layers' => [
                ['id' => 'zones', 'elements' => []],
                ['id' => 'structures', 'elements' => []],
                ['id' => 'markers', 'elements' => [
                    ['id' => 'm1', 'type' => 'objective', 'objective_id' => 30, 'shape' => ['kind' => 'point', 'x' => 3, 'y' => 3]],
                    ['id' => 'm2', 'type' => 'flag', 'objective_id' => 31, 'seq' => 5, 'shape' => ['kind' => 'point', 'x' => 5, 'y' => 3]],
                    ['id' => 'm3', 'type' => 'item', 'objective_id' => 32, 'shape' => ['kind' => 'point', 'x' => 7, 'y' => 3]],
                    ['id' => 'm4', 'type' => 'reeve', 'shape' => ['kind' => 'point', 'x' => 9, 'y' => 3]],
                ]],
            ],
            'labels' => [], 'annotations' => [],
        ];
        $refs = ['team' => [], 'objective' => [30, 31, 32], 'zone' => [], 'objective_stage' => [30 => 2, 31 => 1]];
        [$clean, $errors] = BattleGameMap::validateLayout($doc, null, $refs);
        $this->assertSame([], $errors);
        $m = array_column($clean['layers'][2]['elements'], null, 'id');
        $this->assertSame(2, $m['m1']['seq'], 'stage 2 objective: seq 2');
        $this->assertSame(5, $m['m2']['seq'], 'its own seq is kept');
        $this->assertArrayNotHasKey('seq', $m['m3'], 'an unstaged objective sets no seq');
        $this->assertArrayNotHasKey('seq', $m['m4']);
        [$plain] = BattleGameMap::validateLayout($doc, null, ['team' => [], 'objective' => [30, 31, 32], 'zone' => []]);
        $this->assertArrayNotHasKey('seq', array_column($plain['layers'][2]['elements'], null, 'id')['m1'], 'no stages known: nothing defaulted');
        [$again] = BattleGameMap::validateLayout(json_decode((string) json_encode($clean), true), null, $refs);
        $this->assertEquals($clean, $again, 'clean is stable');
    }
}
