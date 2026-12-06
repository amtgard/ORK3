<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Pure placement and field-stat rules in TournamentReport: which standings rows reach
 * the podium, and who holds a place at all.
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

    private function row(int $id, ?int $rank, array $extra = []): array
    {
        return $extra + ['ParticipantId' => $id, 'Rank' => $rank, 'Status' => 'active', 'WithdrawMode' => ''];
    }

    public function testPodiumKeepsEveryTiedRankAndStopsAtTheLastPlace(): void
    {
        $rows = [$this->row(4, 3), $this->row(1, 1), $this->row(2, 2), $this->row(3, 3), $this->row(5, 5)];
        $this->assertSame([1, 2, 4, 3], array_column($this->call('podiumRows', [$rows, 3]), 'ParticipantId'));
    }

    public function testWithdrawalKeepsItsPlaceButDisqualifiedAndAnnulledHoldNone(): void
    {
        $this->assertTrue(TournamentReport::IsPlaced($this->row(1, 2, ['Status' => 'withdrawn', 'WithdrawMode' => 'forfeit'])));
        $this->assertFalse(TournamentReport::IsPlaced($this->row(1, 2, ['Status' => 'disqualified'])));
        $this->assertFalse(TournamentReport::IsPlaced($this->row(1, 2, ['Status' => 'withdrawn', 'WithdrawMode' => 'annul'])));
        $this->assertFalse(TournamentReport::IsPlaced($this->row(1, null)));
    }

    public function testStandingsPlacedFlagDecidesWhenPresent(): void
    {
        $this->assertFalse(TournamentReport::IsPlaced($this->row(1, 2, ['Placed' => false])));
        $this->assertTrue(TournamentReport::IsPlaced($this->row(1, 2, ['Placed' => true])));
    }

    public function testEmptyWarriorFieldHasSameKeysAsPopulated(): void
    {
        $empty = $this->call('warriorFieldStats', [[]]);
        $full  = $this->call('warriorFieldStats', [[3, 11]]);
        $this->assertEqualsCanonicalizing(array_keys($full), array_keys($empty));
        $this->assertSame(array_fill(1, 12, 0), $empty['Distribution']);
    }
}
