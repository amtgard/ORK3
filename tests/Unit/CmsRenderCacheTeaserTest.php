<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * kingdoms_teaser cache keys and the daily order: the day is part of the key,
 * the flush loop names today's keys, and the order is stable within a day and
 * different across days.
 */
final class CmsRenderCacheTeaserTest extends TestCase
{
    public function testKeysForAlphabeticalOrderAreUnchanged(): void
    {
        $this->assertSame('l12', CmsRenderCache::TeaserKey(12));
        $this->assertSame('l12.s1', CmsRenderCache::TeaserKey(12, true));
    }

    public function testTheDailyOrderIsKeyedByDay(): void
    {
        $this->assertSame('l12.d20261128', CmsRenderCache::TeaserKey(12, false, '20261128'));
        $this->assertSame('l24.s1.d20261129', CmsRenderCache::TeaserKey(24, true, '20261129'));
        // Only digits ever reach the key.
        $this->assertSame('l5.d20261128', CmsRenderCache::TeaserKey(5, false, "2026-11-28'; x"));
    }

    public function testTheFlushLoopNamesTodaysDailyKeys(): void
    {
        $keys = array_column(CmsRenderCache::GlobalKeys(), 'key');
        $today = CmsRenderCache::TeaserDay();
        $this->assertContains('l12', $keys);
        $this->assertContains('l12.s1', $keys);
        $this->assertContains('l12.d' . $today, $keys);
        $this->assertContains('l24.s1.d' . $today, $keys);
        $this->assertSame(count($keys), count(array_unique($keys)));
    }

    public function testTheDailyOrderIsStableWithinADayAndChangesAcrossDays(): void
    {
        $rows = [];
        for ($i = 1; $i <= 24; $i++) {
            $rows[] = ['KingdomId' => $i, 'KingdomName' => 'K' . $i];
        }
        $ids = static fn (array $r): array => array_column($r, 'KingdomId');

        $monday = $ids(CmsRenderCache::TeaserDailyOrder($rows, '20261130'));
        $this->assertSame($monday, $ids(CmsRenderCache::TeaserDailyOrder(array_reverse($rows), '20261130')), 'same day, same order');
        $this->assertNotSame($ids($rows), $monday, 'not the order it arrived in');
        $this->assertNotSame($monday, $ids(CmsRenderCache::TeaserDailyOrder($rows, '20261201')), 'another day, another order');

        $sorted = $monday;
        sort($sorted);
        $this->assertSame(range(1, 24), $sorted, 'every kingdom still present, once');
    }

    public function testEveryKingdomGetsATurnInTheFirstTwelveOverAMonth(): void
    {
        $rows = [];
        for ($i = 1; $i <= 24; $i++) {
            $rows[] = ['KingdomId' => $i];
        }
        $seen = [];
        for ($d = 1; $d <= 30; $d++) {
            $day = sprintf('202612%02d', $d);
            foreach (array_slice(CmsRenderCache::TeaserDailyOrder($rows, $day), 0, 12) as $r) {
                $seen[$r['KingdomId']] = true;
            }
        }
        $this->assertCount(24, $seen);
    }
}
