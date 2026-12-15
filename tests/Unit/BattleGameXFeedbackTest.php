<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-07: the pure aggregation and the summary line. */
final class BattleGameXFeedbackTest extends TestCase
{
    private static function row(string $v, ?int $count, ?int $min = null, ?string $bal = null): array
    {
        return ['verdict' => $v, 'balanced' => $bal, 'minutes' => $min, 'player_count' => $count];
    }

    public function testPercentilesUseTheNearestRank(): void
    {
        $l = [10, 12, 14, 16, 18, 20, 22, 24];
        $this->assertSame(12, BattleGameFeedback::percentile($l, 25), 'rank ceil(0.25 * 8) = 2');
        $this->assertSame(20, BattleGameFeedback::percentile($l, 75), 'rank ceil(0.75 * 8) = 6');
        $this->assertSame(24, BattleGameFeedback::percentile($l, 100));
        $this->assertSame(10, BattleGameFeedback::percentile($l, 1));
        $this->assertNull(BattleGameFeedback::percentile([], 50));
    }

    public function testBestRangeIsTheMiddleHalfOfWorkedPlaysFromThreeUp(): void
    {
        $rows = [];
        foreach ([8, 12, 14, 16, 18, 30] as $n) {
            $rows[] = self::row('worked', $n);
        }
        $rows[] = self::row('fine', 100);          // not a "worked" play: ignored for the range
        $rows[] = self::row('worked', null);       // no count: ignored for the range
        $a = BattleGameFeedback::aggregate($rows);
        $this->assertSame(8, $a['plays']);
        $this->assertSame([7, 1], [$a['worked'], $a['fine']]);
        $this->assertSame(12, $a['best_min'], '25th percentile: rank ceil(1.5) = 2');
        $this->assertSame(18, $a['best_max'], '75th percentile: rank ceil(4.5) = 5');
        $this->assertSame(6, $a['best_from']);
    }

    public function testFewerThanThreeWorkedPlaysGiveNoRange(): void
    {
        $a = BattleGameFeedback::aggregate([self::row('worked', 10), self::row('worked', 12), self::row('fine', 14)]);
        $this->assertNull($a['best_min']);
        $this->assertNull($a['best_max']);
        $this->assertSame(0, $a['best_from']);
    }

    public function testTheMedianNeedsThreeValuesAndAveragesAnEvenCount(): void
    {
        $this->assertNull(BattleGameFeedback::aggregate([self::row('fine', 5, 20), self::row('fine', 5, 30)])['typical_minutes']);
        $this->assertSame(30, BattleGameFeedback::aggregate([self::row('fine', 5, 20), self::row('fine', 5, 30), self::row('fine', 5, 90)])['typical_minutes']);
        $this->assertSame(35, BattleGameFeedback::aggregate([self::row('fine', 5, 20), self::row('fine', 5, 30), self::row('fine', 5, 40), self::row('fine', 5, 90)])['typical_minutes'], '(30 + 40) / 2');
        $this->assertSame(25, BattleGameFeedback::aggregate([self::row('fine', 5, 25), self::row('fine', 5, null), self::row('fine', 5, 25), self::row('fine', 5, 25)])['typical_minutes'], 'unset minutes are not values');
    }

    public function testTalliesAndBalance(): void
    {
        $a = BattleGameFeedback::aggregate([self::row('worked', 1, null, 'yes'), self::row('worked', 1, null, 'one_sided'), self::row('not_again', 1, null, 'yes'), self::row('fine', 1)]);
        $this->assertSame([2, 1, 1, 2, 1], [$a['worked'], $a['fine'], $a['not_again'], $a['balanced_yes'], $a['one_sided']]);
    }

    public function testTheLineIsEmptyBelowThreePlaysAndReadsPlainly(): void
    {
        $this->assertSame('', BattleGameFeedback::line(BattleGameFeedback::aggregate([self::row('worked', 12), self::row('worked', 14)])));
        $rows = [];
        foreach ([12, 14, 16, 18] as $n) {
            $rows[] = self::row('worked', $n, 25, 'yes');
        }
        $rows[] = self::row('fine', 10, 25);
        $line = BattleGameFeedback::line(BattleGameFeedback::aggregate($rows));
        $this->assertSame('Feedback from 5 plays · worked well 4 · best with 12 to 16 players (from 4 plays) · usually balanced · usually 25 min', $line);
    }
}
