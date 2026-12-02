<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** A cache that lives only for one test, so a figure remembered for a day cannot leak between runs. */
final class RecentPlayersInMemoryGhettocache extends Ghettocache
{
    /** @var array<string, mixed> */
    public array $store = [];

    public function get($call, $key, $lifetime)
    {
        return $this->store[$call . '.' . $key] ?? false;
    }

    public function cache($call, $key, $content)
    {
        $this->store[$call . '.' . $key] = $content;
        return $content;
    }
}

/**
 * The park finder's "about N players in the last 3 months": different players
 * signed in at the park inside the window, shown rounded, and not at all for a
 * handful.
 */
final class ParkRecentPlayerCountsTest extends TestCase
{
    private ?ReportsFixture $fixture = null;

    private $originalCache;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->originalCache = Ork3::$Lib->ghettocache;
        Ork3::$Lib->ghettocache = new RecentPlayersInMemoryGhettocache();
        $this->fixture = ReportsFixture::create();
    }

    protected function tearDown(): void
    {
        if ($this->fixture !== null) {
            $this->fixture->cleanup();
            $this->fixture = null;
            Ork3::$Lib->ghettocache = $this->originalCache;
        }
    }

    public function testAHandfulShowsNothingAndLargerCountsAreRounded(): void
    {
        $this->assertNull(Park::FinderPlayersFigure(0));
        $this->assertNull(Park::FinderPlayersFigure(Park::FINDER_MIN_PLAYERS - 1));
        $this->assertSame(5, Park::FinderPlayersFigure(5));
        $this->assertSame(19, Park::FinderPlayersFigure(19));
        $this->assertSame(20, Park::FinderPlayersFigure(22));
        $this->assertSame(25, Park::FinderPlayersFigure(23));
        $this->assertSame(65, Park::FinderPlayersFigure(63));
    }

    public function testEachPlayerCountsOnceAndOnlyInsideTheWindow(): void
    {
        $park    = new Park();
        $parkId  = $this->fixture->firstParkId();
        $pdo     = $this->fixture->pdo();
        $kingdom = (int) $pdo->query('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $parkId)->fetchColumn();
        $ago     = fn (int $days): string => date('Y-m-d', strtotime("-$days days"));

        $before = $park->RecentPlayerCounts([$parkId])[$parkId];
        Ork3::$Lib->ghettocache->store = [];

        $a = (int) $this->fixture->createPlayer($parkId, 'rpc-a')['mundane_id'];
        $b = (int) $this->fixture->createPlayer($parkId, 'rpc-b')['mundane_id'];
        $c = (int) $this->fixture->createPlayer($parkId, 'rpc-c')['mundane_id'];
        $this->fixture->insertAttendance($a, $parkId, $kingdom, $ago(3));
        $this->fixture->insertAttendance($a, $parkId, $kingdom, $ago(10));   // the same player twice is one player
        $this->fixture->insertAttendance($b, $parkId, $kingdom, $ago(60));
        $this->fixture->insertAttendance($c, $parkId, $kingdom, $ago(Park::FINDER_PLAYER_WEEKS * 7 + 20));   // too long ago

        $counts = $park->RecentPlayerCounts([$parkId, $parkId, 0, 'x']);
        $this->assertSame([$parkId => $before + 2], $counts);
    }

    public function testAParkWithNobodyIsZeroAndTheFigureIsRememberedForNextTime(): void
    {
        $park = new Park();
        $pdo  = $this->fixture->pdo();
        // An id no park uses, so nobody can have signed in there.
        $empty = (int) $pdo->query('SELECT MAX(park_id) FROM ' . DB_PREFIX . 'park')->fetchColumn() + 1000;

        $this->assertSame([$empty => 0], $park->RecentPlayerCounts([$empty]));
        $this->assertCount(1, Ork3::$Lib->ghettocache->store, 'a zero is remembered too');

        // Remembered: a sign-in added now does not change the answer until the cache turns over.
        $mundane = (int) $this->fixture->createPlayer($this->fixture->firstParkId(), 'rpc-z')['mundane_id'];
        $this->fixture->insertAttendance($mundane, $empty, 0, date('Y-m-d', strtotime('-1 day')));
        $this->assertSame([$empty => 0], $park->RecentPlayerCounts([$empty]));
        Ork3::$Lib->ghettocache->store = [];
        $this->assertSame([$empty => 1], $park->RecentPlayerCounts([$empty]));

        $this->assertSame([], $park->RecentPlayerCounts([]));
    }
}
