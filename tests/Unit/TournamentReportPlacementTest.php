<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Pure placement and field-stat resolvers in TournamentReport. A deciding match with no
 * clear winner ('tie', 'score') must not hand either side a placing.
 */
final class TournamentReportPlacementTest extends TestCase
{
    private function call(string $method, array $args): mixed
    {
        $report = (new ReflectionClass(TournamentReport::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod(TournamentReport::class, $method);
        $m->setAccessible(true);
        return $m->invokeArgs($report, $args);
    }

    private function row(int $id, int $p1, int $p2, string $result, int $round, string $side): array
    {
        return [
            'match_id' => $id, 'participant_1_id' => $p1, 'participant_2_id' => $p2,
            'result' => $result, 'round' => $round, 'bracket_side' => $side,
        ];
    }

    public function testTiedLosersFinalAwardsNoThird(): void
    {
        $rows = [
            $this->row(9, 1, 2, '1-wins', 3, 'grand-final'),
            $this->row(8, 3, 4, 'tie', 4, 'losers'),
        ];
        $this->assertSame([1, 2], $this->call('eliminationOrderFromRows', [$rows, 'double']));
    }

    public function testDecidedLosersFinalAwardsThirdToItsLoser(): void
    {
        $rows = [
            $this->row(9, 1, 2, '1-wins', 3, 'grand-final'),
            $this->row(8, 3, 4, '2-wins', 4, 'losers'),
        ];
        $this->assertSame([1, 2, 3], $this->call('eliminationOrderFromRows', [$rows, 'double']));
    }

    public function testTiedSemifinalIsSkipped(): void
    {
        $rows = [
            $this->row(3, 1, 3, '1-wins', 2, 'winners'),
            $this->row(1, 4, 3, 'score', 1, 'winners'),
            $this->row(2, 1, 2, '1-wins', 1, 'winners'),
        ];
        // The unresolved first semi contributes nobody; the second semi's loser (2) places.
        $this->assertSame([1, 3, 2], $this->call('eliminationOrderFromRows', [$rows, 'single']));
    }

    public function testEmptyWarriorFieldHasSameKeysAsPopulated(): void
    {
        $empty = $this->call('warriorFieldStats', [[]]);
        $full  = $this->call('warriorFieldStats', [[3, 11]]);
        $this->assertEqualsCanonicalizing(array_keys($full), array_keys($empty));
        $this->assertSame(array_fill(1, 12, 0), $empty['Distribution']);
    }
}
