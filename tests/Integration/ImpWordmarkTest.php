<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpAccess::wordmark — the studio's group lockup lines (rank line + name line)
 * from the ORK's kingdom names, principality parents and park titles.
 */
final class ImpWordmarkTest extends TestCase
{
    use ImpOrgFixture;

    private ImpAccess $access;

    /** @var list<int> */
    private array $titles = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->access = new ImpAccess();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->titles) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'parktitle WHERE parktitle_id IN (' . implode(',', array_map('intval', $this->titles)) . ')');
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    private function rename(string $table, int $id, string $name): void
    {
        $st = $this->pdo->prepare('UPDATE ' . DB_PREFIX . $table . ' SET name = ? WHERE ' . $table . '_id = ?');
        $st->execute([$name, $id]);
    }

    private function titledPark(int $kingdomId, string $name, string $title): int
    {
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "parktitle (kingdom_id, title, class, minimumattendance, minimumcutoff, period, period_length) VALUES (?, ?, 30, 5, 1, 'month', 6)");
        $st->execute([$kingdomId, $title]);
        $tid = $this->titles[] = (int) $this->pdo->lastInsertId();
        $park = $this->park($kingdomId, 'wm');
        $this->rename('park', $park, $name);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET parktitle_id = ? WHERE park_id = ?')->execute([$tid, $park]);
        return $park;
    }

    public function test_amtgard_is_the_name_alone(): void
    {
        $r = $this->access->wordmark(0, 0);
        $this->assertSame(0, $r['Status']);
        $this->assertSame('', $r['Rank']);
        $this->assertSame('AMTGARD', $r['Name']);
    }

    public function test_kingdom_splits_its_stored_rank_phrase(): void
    {
        $k = $this->kingdom('wmK');
        $this->rename('kingdom', $k, 'The Kingdom of Crystal Groves');
        $r = $this->access->wordmark($k, 0);
        $this->assertSame(['Kingdom of', 'Crystal Groves'], [$r['Rank'], $r['Name']]);

        $this->rename('kingdom', $k, 'The Kingdom of the Wetlands');
        $r = $this->access->wordmark($k, 0);
        $this->assertSame(['Kingdom of the', 'Wetlands'], [$r['Rank'], $r['Name']]);

        $this->rename('kingdom', $k, 'The Freeholds of Amtgard');
        $r = $this->access->wordmark($k, 0);
        $this->assertSame(['Freeholds of', 'Amtgard'], [$r['Rank'], $r['Name']]);

        // A name that already names its rank stays whole.
        $this->rename('kingdom', $k, 'The Celestial Kingdom');
        $r = $this->access->wordmark($k, 0);
        $this->assertSame(['', 'The Celestial Kingdom'], [$r['Rank'], $r['Name']]);
    }

    public function test_principality_takes_principality_of_when_its_name_has_no_rank(): void
    {
        $k = $this->kingdom('wmK');
        $pr = $this->kingdom('wmP', $k);
        $this->rename('kingdom', $pr, 'The Golden City');
        $r = $this->access->wordmark($pr, 0);
        $this->assertSame(['Principality of the', 'Golden City'], [$r['Rank'], $r['Name']]);

        $this->rename('kingdom', $pr, 'The Principality of The Painted Skies');
        $r = $this->access->wordmark($pr, 0);
        $this->assertSame(['Principality of the', 'Painted Skies'], [$r['Rank'], $r['Name']]);

        // A plain kingdom without a rank phrase is a Kingdom.
        $this->rename('kingdom', $k, 'Uncharted Wastelands');
        $r = $this->access->wordmark($k, 0);
        $this->assertSame(['Kingdom of', 'Uncharted Wastelands'], [$r['Rank'], $r['Name']]);
    }

    public function test_park_uses_its_park_title(): void
    {
        $k = $this->kingdom('wmK');
        $barony = $this->titledPark($k, 'Ambient Forest', 'Barony');
        $r = $this->access->wordmark($k, $barony);
        $this->assertSame(['Barony of', 'Ambient Forest'], [$r['Rank'], $r['Name']]);

        $gd = $this->titledPark($k, 'The Bladed Coast', 'Grand Duchy');
        $r = $this->access->wordmark($k, $gd);
        $this->assertSame(['Grand Duchy of the', 'Bladed Coast'], [$r['Rank'], $r['Name']]);

        // The title is already in the name: not "Shire of Daemon Shire".
        $shire = $this->titledPark($k, 'Daemon Shire', 'Shire');
        $r = $this->access->wordmark($k, $shire);
        $this->assertSame(['', 'Daemon Shire'], [$r['Rank'], $r['Name']]);

        // ... or ends with it: not "Shire of Haranshire".
        $haran = $this->titledPark($k, 'Haranshire', 'Shire');
        $r = $this->access->wordmark($k, $haran);
        $this->assertSame(['', 'Haranshire'], [$r['Rank'], $r['Name']]);

        $west = $this->titledPark($k, 'Shire of the West', 'Shire');
        $r = $this->access->wordmark($k, $west);
        $this->assertSame(['Shire of the', 'West'], [$r['Rank'], $r['Name']]);

        // "Inactive" leaked into parktitle.title on some parks: no rank line.
        $inactive = $this->titledPark($k, 'Quiet Hollow', 'Inactive ');
        $r = $this->access->wordmark($k, $inactive);
        $this->assertSame(['', 'Quiet Hollow'], [$r['Rank'], $r['Name']]);
    }

    public function test_unknown_scope_fails(): void
    {
        $this->assertSame(1, $this->access->wordmark(0, 999999999)['Status']);
        $this->assertSame(1, $this->access->wordmark(999999999, 0)['Status']);
    }
}
