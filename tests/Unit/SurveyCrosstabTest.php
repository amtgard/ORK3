<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The crosstabs explorer's table (SurveyCrosstab), built from plain rows. */
final class SurveyCrosstabTest extends TestCase
{
    private static function answer(int $rid, ?int $oid = null, ?float $num = null, ?int $row = null, ?string $text = null): array
    {
        return ['response_id' => $rid, 'option_id' => $oid, 'row_option_id' => $row, 'value_text' => $text, 'value_num' => $num, 'day' => null];
    }

    private static function option(int $id, string $label, string $role = 'choice', ?float $value = null): array
    {
        return ['option_id' => $id, 'role' => $role, 'sort_order' => $id, 'label' => $label, 'value_num' => $value, 'is_other' => 0];
    }

    /** @param array<string,list<int>> $groups label => response ids */
    private static function split(array $groups): array
    {
        $out = [];
        foreach ($groups as $label => $ids) {
            $out[] = ['label' => (string) $label, 'response_ids' => array_fill_keys($ids, true)];
        }
        return ['prompt' => 'Split', 'groups' => $out, 'excluded' => 0];
    }

    private static function build(string $type, array $answers, array $options, array $partitions = []): array
    {
        return SurveyCrosstab::build(['question_id' => 1, 'type' => $type, 'prompt' => 'Q', 'settings' => []], $answers, $options, $partitions);
    }

    /** label => cell of one column */
    private static function column(array $table, int $i): array
    {
        $out = [];
        foreach ($table['rows'] as $k => $r) {
            $out[($r['section'] !== '' ? $r['section'] . '|' : '') . $r['label']] = $table['columns'][$i]['cells'][$k];
        }
        return $out;
    }

    /** 1 answer each for these many people per [first][second] cell; returns [answers, split A, split B] */
    private static function grid(array $counts): array
    {
        $answers = $a = $b = [];
        $rid = 0;
        foreach ($counts as $i => $line) {
            foreach ($line as $j => $n) {
                $a["A$i"] ??= [];
                $b["B$j"] ??= [];
                for ($k = 0; $k < $n; $k++) {
                    $answers[] = self::answer(++$rid, 10);
                    $a["A$i"][] = $rid;
                    $b["B$j"][] = $rid;
                }
            }
        }
        return [$answers, self::split($a), self::split($b)];
    }

    public function testRequestIsNormalized(): void
    {
        $s = SurveyCrosstab::normalize(json_encode([
            'question_id' => '9',
            'splits' => [
                ['by' => 'question', 'question_id' => 9],   // the question itself
                ['by' => 'award', 'award' => 'a22', 'cuts' => [3]],
                ['by' => 'award', 'award' => 'a22', 'cuts' => [3]],   // repeated
                'junk',
                ['by' => 'question', 'question_id' => 4],
                ['by' => 'tenure'],   // a third
            ],
            'filters' => ['kingdom_ids' => [3], 'player_split' => ['by' => 'tenure'], 'park_id' => 5],
        ]));
        $this->assertSame(9, $s['question_id']);
        $this->assertSame(['award', 'question'], array_column($s['splits'], 'by'));
        $this->assertSame([3], $s['filters']['kingdom_ids']);
        $this->assertNull($s['filters']['player_split']);
        $this->assertNull($s['filters']['park_id'], 'lens-only keys are ignored');
        $this->assertSame([], SurveyCrosstab::normalize('nope')['splits']);
    }

    public function testChoiceByOneSplit(): void
    {
        $answers = [];
        foreach (range(1, 12) as $rid) {
            $answers[] = self::answer($rid, $rid <= 9 ? 10 : 11);
        }
        $t = self::build('single', $answers, [self::option(10, 'Yes'), self::option(11, 'No')], [
            self::split(['Old' => range(1, 6), 'New' => range(7, 12), 'Empty' => []]),
        ]);
        $this->assertSame(['Everyone', 'Old', 'New', 'Empty'], array_column($t['columns'], 'label'));
        $this->assertSame([12, 6, 6, 0], array_column($t['columns'], 'n'));
        $this->assertSame(['Yes' => ['c' => 9, 'p' => 75.0], 'No' => ['c' => 3, 'p' => 25.0]], self::column($t, 0));
        $this->assertSame(['Yes' => ['c' => 3, 'p' => 50.0], 'No' => ['c' => 3, 'p' => 50.0]], self::column($t, 2));
        $this->assertSame(['c' => 0, 'p' => null], self::column($t, 3)['Yes'], 'nobody is not 0%');
        $this->assertSame([], $t['groups']);
    }

    public function testTwoSplitsNestWithSubtotals(): void
    {
        [$answers, $a, $b] = self::grid([[6, 7], [8, 9]]);
        $t = self::build('single', $answers, [self::option(10, 'Yes')], [$a, $b]);
        $this->assertSame([['label' => 'A0', 'span' => 3], ['label' => 'A1', 'span' => 3]], $t['groups']);
        $this->assertSame(['Everyone', 'All', 'B0', 'B1', 'All', 'B0', 'B1'], array_column($t['columns'], 'label'));
        $this->assertSame([30, 13, 6, 7, 17, 8, 9], array_column($t['columns'], 'n'));
    }

    public function testHiddenColumnCannotBeWorkedOutFromItsTotals(): void
    {
        // 3 people in A0/B0: A0's total would give them away, and so would B0's.
        [$answers, $a, $b] = self::grid([[3, 20, 30], [40, 25, 50], [60, 70, 80]]);
        $t = self::build('single', $answers, [self::option(10, 'Yes')], [$a, $b]);
        $hidden = [];
        foreach ($t['columns'] as $c) {
            if ($c['hidden']) {
                $hidden[] = $t['groups'][$c['group']]['label'] . '/' . $c['label'];
                $this->assertNull($c['n']);
                $this->assertSame([], $c['cells']);
            }
        }
        // The smallest neighbour in the row (20) and in the column (40) go with it.
        $this->assertSame(['A0/B0', 'A0/B1', 'A1/B0'], $hidden);
    }

    public function testHiddenGroupHidesItsWholeBreakdown(): void
    {
        [$answers, $a, $b] = self::grid([[2, 1], [30, 40], [50, 60]]);
        $t = self::build('single', $answers, [self::option(10, 'Yes')], [$a, $b]);
        $byGroup = [];
        foreach ($t['columns'] as $c) {
            if ($c['group'] !== null) {
                $byGroup[$c['group']][] = $c['hidden'];
            }
        }
        $this->assertSame([true, true, true], $byGroup[0]);
        $this->assertSame([true, true, true], $byGroup[1], 'the smallest other group goes too');
        $this->assertSame([false, false, false], $byGroup[2]);
    }

    /** Every line's hidden part is empty or at least 5 people, whatever the counts. */
    public function testNoLineLeavesASmallRemainder(): void
    {
        mt_srand(7);
        for ($round = 0; $round < 60; $round++) {
            $counts = [];
            for ($i = 0; $i < 3; $i++) {
                for ($j = 0; $j < 4; $j++) {
                    $counts[$i][$j] = mt_rand(0, 14);
                }
            }
            [$answers, $a, $b] = self::grid($counts);
            $t = self::build('single', $answers, [self::option(10, 'Yes')], [$a, $b]);
            $rowLeft = $colLeft = $rowSeen = $colSeen = [];
            $j = 0;
            $shownTotal = [];
            foreach ($t['columns'] as $c) {
                if ($c['kind'] === 'subtotal') {
                    $j = 0;
                    $shownTotal[$c['group']] = !$c['hidden'];
                } elseif ($c['kind'] === 'group') {
                    $n = $counts[$c['group']][$j];
                    if ($c['hidden']) {
                        $rowLeft[$c['group']] = ($rowLeft[$c['group']] ?? 0) + $n;
                        $colLeft[$j] = ($colLeft[$j] ?? 0) + $n;
                    } elseif ($n > 0) {
                        $this->assertGreaterThanOrEqual(5, $n);
                        $rowSeen[$c['group']] = $colSeen[$j] = true;
                    }
                    $j++;
                }
            }
            foreach ($rowLeft as $i => $n) {
                $this->assertTrue($n >= 5 || empty($rowSeen[$i]) && !$shownTotal[$i], json_encode($counts));
            }
            foreach ($colLeft as $k => $n) {
                $this->assertTrue($n >= 5 || empty($colSeen[$k]), json_encode($counts));
            }
        }
    }

    public function testEveryTypeTabulates(): void
    {
        $two = [self::option(1, 'Red'), self::option(2, 'Blue')];
        $people = range(1, 6);
        $all = static fn (callable $f): array => array_merge(...array_map($f, $people));

        $t = self::build('multi', $all(fn ($r) => [self::answer($r, 1), ...($r > 3 ? [self::answer($r, 2)] : [])]), $two);
        $this->assertSame(['c' => 3, 'p' => 50.0], self::column($t, 0)['Blue']);
        $this->assertSame(['v' => 1.5], self::column($t, 0)['Average number selected']);

        $t = self::build('rating', $all(fn ($r) => [self::answer($r, null, $r > 3 ? 5.0 : 4.0)]), []);
        $this->assertSame('5', $t['rows'][0]['label'], 'best first');
        $this->assertSame(['c' => 3, 'p' => 50.0], self::column($t, 0)['5']);
        $this->assertSame(['v' => 4.5], self::column($t, 0)['Average']);

        $t = self::build('nps', $all(fn ($r) => [self::answer($r, null, [10.0, 9.0, 9.0, 8.0, 3.0, 2.0][$r - 1])]), []);
        $this->assertSame(['c' => 3, 'p' => 50.0], self::column($t, 0)['Promoters (9–10)']);
        $this->assertSame(['v' => 16.7], self::column($t, 0)['NPS']);

        $grid = [self::option(1, 'Food', 'row'), self::option(2, 'Site', 'row'), self::option(3, 'Bad', 'column', 1.0), self::option(4, 'Good', 'column', 2.0)];
        $t = self::build('matrix', $all(fn ($r) => [self::answer($r, 4, null, 1), self::answer($r, $r > 3 ? 3 : 4, null, 2)]), $grid);
        $this->assertSame(['c' => 6, 'p' => 100.0], self::column($t, 0)['Food|Good']);
        $this->assertSame(['v' => 1.5], self::column($t, 0)['Site|Average']);

        $t = self::build('ranking', $all(fn ($r) => [self::answer($r, 1, $r > 1 ? 1.0 : 2.0), self::answer($r, 2, $r > 1 ? 2.0 : 1.0)]), $two);
        $this->assertSame(['c' => 5, 'p' => 83.3], self::column($t, 0)['Ranked first|Red']);
        $this->assertSame(['v' => 1.17], self::column($t, 0)['Average rank (1 is best)|Red']);

        $t = self::build('pairwise', $all(fn ($r) => [self::answer($r, 1, $r > 3 ? 1.0 : 0.5, 2)]), $two);
        $this->assertSame('%', $t['rows'][0]['unit']);
        $this->assertSame(['v' => 75.0], self::column($t, 0)['Share of matchups won (a tie counts half)|Red']);

        $t = self::build('date', $all(fn ($r) => [self::answer($r, null, null, null, $r > 2 ? '2026-03-05' : '2026-01-09')]), []);
        $this->assertSame(['Jan 2026' => ['c' => 2, 'p' => 33.3], 'Mar 2026' => ['c' => 4, 'p' => 66.7]], self::column($t, 0));
    }

    public function testARowFewPeopleFilledInIsHidden(): void
    {
        $grid = [self::option(1, 'Food', 'row'), self::option(2, 'Site', 'row'), self::option(3, 'Bad', 'column', 1.0), self::option(4, 'Good', 'column', 2.0)];
        $answers = [self::answer(1, 3, null, 2)];
        foreach (range(1, 6) as $r) {
            $answers[] = self::answer($r, 4, null, 1);
        }
        $t = self::build('matrix', $answers, $grid);
        $cells = self::column($t, 0);
        $this->assertSame(['c' => 6, 'p' => 100.0], $cells['Food|Good']);
        foreach (['Site|Bad', 'Site|Good', 'Site|Average'] as $k) {
            $this->assertSame(['hidden' => true], $cells[$k]);
        }
        $this->assertTrue(SurveyCrosstab::anyHidden($t['columns']));

        $two = [self::option(1, 'Red'), self::option(2, 'Blue')];
        $ranked = array_map(static fn ($r) => self::answer($r, 1, 1.0), range(1, 6));
        $t = self::build('ranking', [...$ranked, self::answer(1, 2, 2.0)], $two);
        $this->assertSame(['hidden' => true], self::column($t, 0)['Average rank (1 is best)|Blue']);
        $this->assertSame(['v' => 1.0], self::column($t, 0)['Average rank (1 is best)|Red']);
    }

    /** A group's numbers fall in everyone's bins, not in bins of its own. */
    public function testNumberGroupsShareEveryonesBins(): void
    {
        foreach ([1.0, 0.25] as $scale) {
            $answers = [];
            foreach (range(1, 60) as $r) {
                $answers[] = self::answer($r, null, $r * $scale);
            }
            $t = self::build('number', $answers, [], [self::split(['Low' => range(1, 10), 'High' => range(11, 60)])]);
            foreach ($t['rows'] as $k => $row) {
                if ($row['kind'] === 'share') {
                    $c = array_map(static fn ($col) => $col['cells'][$k]['c'], $t['columns']);
                    $this->assertSame($c[0], $c[1] + $c[2], $row['label']);
                }
            }
            $this->assertSame(60, array_sum(array_map(static fn ($c) => $c['c'] ?? 0, $t['columns'][0]['cells'])));
            $this->assertSame(['v' => round(5.5 * $scale, 3)], self::column($t, 1)['Average']);
        }
    }

    public function testCsvNamesBothSplitsAndHidesWhatTheTableHides(): void
    {
        [$answers, $a, $b] = self::grid([[3, 20], [40, 25]]);
        $t = self::build('single', $answers, [self::option(10, 'Yes')], [$a, $b]) + [
            'question' => ['prompt' => 'Happy?'], 'splits' => ['One', 'Two'], 'filters' => ['Kingdom: X'], 'notes' => ['Note text'],
        ];
        $rows = SurveyCrosstab::csvRows($t, 'My survey');
        $this->assertSame(['Section', 'Answer', 'Everyone (count)', 'Everyone (% or score)', 'A0 / All (count)'], array_slice($rows[0], 0, 5));
        $this->assertSame('88', $rows[1][2]);
        $this->assertSame('Hidden', $rows[1][6]);
        $this->assertSame('', $rows[2][6]);
        $this->assertContains(['Survey', 'My survey'], $rows);
        $this->assertContains(['Split by', 'Two'], $rows);
        $this->assertContains(['Filter', 'Kingdom: X'], $rows);
        $this->assertSame(['Note', 'Note text'], end($rows));
    }

    public function testSetsKeepOnlyPlayerSplits(): void
    {
        $this->assertSame(
            [['by' => 'knighthood', 'knights' => 'each']],
            SurveyCrosstab::setSplits([['by' => 'question', 'question_id' => 3], ['by' => 'knighthood', 'knights' => 'each'], 'x'])
        );
        $this->assertSame([], SurveyCrosstab::setSplits(null));
    }
}
