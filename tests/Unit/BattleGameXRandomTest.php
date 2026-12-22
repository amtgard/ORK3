<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-03: the weighted pick is deterministic under a seeded source and never returns an excluded game. */
final class BattleGameXRandomTest extends TestCase
{
    /** A small seeded generator (mulberry32) giving 0 <= n < max. */
    private static function rng(int $seed): callable
    {
        $a = $seed;
        return static function (int $max) use (&$a): int {
            $a = ($a + 0x6D2B79F5) & 0xFFFFFFFF;
            $t = $a;
            $t = (($t ^ ($t >> 15)) * ($t | 1)) & 0xFFFFFFFF;
            $t ^= ($t + ((($t ^ ($t >> 7)) * ($t | 61)) & 0xFFFFFFFF)) & 0xFFFFFFFF;
            return (int) ((($t ^ ($t >> 14)) & 0xFFFFFFFF) / 4294967296 * $max);
        };
    }

    private static function rows(): array
    {
        return [['id' => 1, 'tier' => 'great'], ['id' => 2, 'tier' => 'fits'], ['id' => 3, 'tier' => 'stretch'], ['id' => 4]];
    }

    public function testASeededPickIsDeterministic(): void
    {
        $a = array_map(fn ($i) => BattleGameRandom::pick(self::rows(), [], self::rng(42))['id'], range(1, 3));
        $this->assertSame([$a[0], $a[0], $a[0]], $a);
        $seq1 = [];
        $seq2 = [];
        $r1 = self::rng(7);
        $r2 = self::rng(7);
        for ($i = 0; $i < 20; $i++) {
            $seq1[] = BattleGameRandom::pick(self::rows(), [], $r1)['id'];
            $seq2[] = BattleGameRandom::pick(self::rows(), [], $r2)['id'];
        }
        $this->assertSame($seq1, $seq2);
    }

    public function testExcludedGamesAreNeverReturnedAndAllExcludedIsNull(): void
    {
        $r = self::rng(1);
        for ($i = 0; $i < 300; $i++) {
            $this->assertNotContains(BattleGameRandom::pick(self::rows(), [1, 4], $r)['id'], [1, 4]);
        }
        $this->assertNull(BattleGameRandom::pick(self::rows(), [1, 2, 3, 4], $r));
        $this->assertNull(BattleGameRandom::pick([], [], $r));
        $this->assertNull(BattleGameRandom::pick([['id' => 0], ['title' => 'x']], [], $r), 'a row without an id is skipped');
    }

    public function testWeightsFollowTheTiersAndRecentPlaysCountAQuarter(): void
    {
        $this->assertSame(6, BattleGameRandom::weight(['tier' => 'great']));
        $this->assertSame(3, BattleGameRandom::weight(['tier' => 'fits']));
        $this->assertSame(1, BattleGameRandom::weight(['tier' => 'stretch']));
        $this->assertSame(3, BattleGameRandom::weight(['id' => 1]));
        $this->assertSame(1, BattleGameRandom::weight(['tier' => 'great', 'last_played' => 14]));
        $this->assertSame(1, BattleGameRandom::weight(['tier' => 'stretch', 'last_played' => 0]), 'never below one');
        $this->assertSame(6, BattleGameRandom::weight(['tier' => 'great', 'last_played' => 15]));
        $this->assertSame(6, BattleGameRandom::weight(['tier' => 'great', 'last_played' => null]));
        // game-wright-21: a staple (is_staple or the tag) keeps its weight when played recently.
        $this->assertSame(6, BattleGameRandom::weight(['tier' => 'great', 'last_played' => 0, 'is_staple' => true]));
        $this->assertSame(6, BattleGameRandom::weight(['tier' => 'great', 'last_played' => 3, 'tags' => ['Staple']]));
        $this->assertSame(1, BattleGameRandom::weight(['tier' => 'great', 'last_played' => 3, 'tags' => ['other']]));
    }

    public function testOverTenThousandPicksTheSharesAreWithinTenPercentOfExpected(): void
    {
        $rows = [['id' => 1, 'tier' => 'great'], ['id' => 2, 'tier' => 'great', 'last_played' => 3], ['id' => 3, 'tier' => 'fits'], ['id' => 4, 'tier' => 'stretch']];
        // weights 6, 1, 3, 1 (the recent great is 6 intdiv 4 = 1), total 11
        $expected = [1 => 6 / 11, 2 => 1 / 11, 3 => 3 / 11, 4 => 1 / 11];
        $count = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
        $r = self::rng(2026);
        for ($i = 0; $i < 10000; $i++) {
            $count[BattleGameRandom::pick($rows, [], $r)['id']]++;
        }
        foreach ($expected as $id => $p) {
            $this->assertEqualsWithDelta($p, $count[$id] / 10000, $p * 0.10, "game $id");
        }
    }

    public function testADuplicateIdIsOneEntryAndAWildRandIsClamped(): void
    {
        $rows = [['id' => 1, 'tier' => 'great'], ['id' => 1, 'tier' => 'stretch']];
        $this->assertSame('great', BattleGameRandom::pick($rows, [], static fn (int $m) => 0)['tier']);
        $this->assertSame(1, BattleGameRandom::pick($rows, [], static fn (int $m) => 999)['id']);
        $this->assertSame(1, BattleGameRandom::pick($rows, [], static fn (int $m) => -5)['id']);
    }

    public function testTheExcludeListIsCleanedAndCapped(): void
    {
        $this->assertSame([3, 9], BattleGameRandom::cleanExclude(['3', 9, '9', 'x', -1, 0, 1.5, null, ['a']]));
        $this->assertCount(50, BattleGameRandom::cleanExclude(range(1, 200)));
        $this->assertSame([], BattleGameRandom::cleanExclude('nope'));
    }
}
