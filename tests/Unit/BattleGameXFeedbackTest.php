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
        $this->assertSame('Feedback from 5 people · worked well 4 · best with 12 to 16 players (from 4 people) · usually balanced · usually 25 min', $line);
    }

    public function testOnlyEachLoggersLatestEntryCountsAndTheyCountOnce(): void
    {
        $rows = [
            ['logged_by' => 5, 'play_id' => 1, 'updated_at' => '2026-12-01 10:00:00', 'verdict' => 'not_again', 'balanced' => 'one_sided', 'minutes' => null, 'player_count' => 10],
            ['logged_by' => 5, 'play_id' => 2, 'updated_at' => '2026-12-02 10:00:00', 'verdict' => 'worked', 'balanced' => 'yes', 'minutes' => null, 'player_count' => 12],
            ['logged_by' => 5, 'play_id' => 3, 'updated_at' => '2026-12-02 10:00:00', 'verdict' => 'fine', 'balanced' => 'yes', 'minutes' => null, 'player_count' => 14],
            ['logged_by' => 6, 'play_id' => 4, 'updated_at' => '2026-12-01 10:00:00', 'verdict' => 'worked', 'balanced' => null, 'minutes' => null, 'player_count' => 8],
            ['logged_by' => 0, 'play_id' => 9, 'updated_at' => '2026-12-01 10:00:00', 'verdict' => 'worked', 'balanced' => null, 'minutes' => null, 'player_count' => 8],
        ];
        $latest = BattleGameFeedback::latestPerLogger($rows);
        $this->assertCount(2, $latest, 'one entry per person, no anonymous rows');
        $byUser = [];
        foreach ($latest as $r) {
            $byUser[$r['logged_by']] = $r['play_id'];
        }
        $this->assertSame([5 => 3, 6 => 4], $byUser, 'the latest entry wins, a tie goes to the later play');
        $this->assertSame('', BattleGameFeedback::line(BattleGameFeedback::aggregate($latest)), 'two people are too few for a line');
    }
}
