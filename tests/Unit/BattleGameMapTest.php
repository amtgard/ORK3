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
                continue; // phase 6 adds layout fixtures
            }
            $out[basename($f, '.json')] = [$fx];
        }
        return $out;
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
        $s = array_map(static fn($e) => trim($e['code'] . ' ' . $e['path']), $list);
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
        } else {
            $this->assertNull($clean);
        }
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
}
