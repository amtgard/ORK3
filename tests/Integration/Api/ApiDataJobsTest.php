<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/Support/W25WriteFixture.php';

/**
 * W-25.2: the two side-effect jobs behind bin/notify-unrecorded-courts.php and bin/clear-expired-suspensions.php. The jobs
 * are CLI-only (no route calls them), so these tests call ApiDataJobs directly. Counts are scoped to fixture ids.
 */
final class ApiDataJobsTest extends ApiTestCase
{
    private W25WriteFixture $w;
    private int $kingdom;
    private int $otherKingdom;
    private int $court;
    private int $otherCourt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W25WriteFixture($this->pdo);
        $tag = bin2hex(random_bytes(2));
        $this->kingdom = $this->w->fx->insert('kingdom', ['name' => "W25K$tag", 'abbreviation' => 'WK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->otherKingdom = $this->w->fx->insert('kingdom', ['name' => "W25O$tag", 'abbreviation' => 'WO', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        // A published court with no date and nothing recorded: needs a reminder to its recorder.
        $this->court = $this->w->fx->insert('court', ['kingdom_id' => $this->kingdom, 'park_id' => 0, 'name' => 'W25 court', 'status' => 'published', 'recorder_mundane_id' => $this->w->me]);
        $this->otherCourt = $this->w->fx->insert('court', ['kingdom_id' => $this->otherKingdom, 'park_id' => 0, 'name' => 'W25 other court', 'status' => 'published', 'recorder_mundane_id' => $this->w->other]);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'notification WHERE mundane_id IN (?, ?)')->execute([$this->w->me, $this->w->other]);
        if (!defined('UIR')) {
            define('UIR', 'http://localhost/orkui/index.php?Route=');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function courtNotices(int $player): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE mundane_id = ? AND type = 'court_awaiting_record'");
        $st->execute([$player]);
        return (int) $st->fetchColumn();
    }

    public function testScopesIncludeOpenCourtsOnly(): void
    {
        $scopes = (new ApiDataJobs())->court_reminder_scopes();
        $this->assertContains(['kingdom_id' => $this->kingdom, 'park_id' => 0], $scopes);
        $this->assertContains(['kingdom_id' => $this->otherKingdom, 'park_id' => 0], $scopes);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "court SET status = 'complete' WHERE court_id = ?")->execute([$this->otherCourt]);
        $this->assertNotContains(['kingdom_id' => $this->otherKingdom, 'park_id' => 0], (new ApiDataJobs())->court_reminder_scopes());
    }

    public function testAScopeNotifiesOnlyItsOwnRecorderAndOnlyOncePerDay(): void
    {
        $jobs = new ApiDataJobs();
        $this->assertSame(1, $jobs->notify_court_scope($this->kingdom, 0));
        $this->assertSame(1, $this->courtNotices($this->w->me));
        $this->assertSame(0, $this->courtNotices($this->w->other), 'the other kingdom\'s recorder is not told');
        $this->assertSame(0, $jobs->notify_court_scope($this->kingdom, 0), 'a second run the same day sends nothing');
        $this->assertSame(1, $this->courtNotices($this->w->me));
    }

    public function testTheFullRunIsIdempotent(): void
    {
        $jobs = new ApiDataJobs();
        $only = [$this->kingdom, $this->otherKingdom];
        $first = $jobs->run_court_reminders($only);
        $this->assertIsArray($first);
        $this->assertSame(2, $first['scopes']);
        $this->assertSame(2, $first['sent']);
        $this->assertSame([1, 1], [$this->courtNotices($this->w->me), $this->courtNotices($this->w->other)]);
        $second = $jobs->run_court_reminders($only);
        $this->assertSame(0, $second['sent'], 'nothing is sent twice');
        $this->assertSame([1, 1], [$this->courtNotices($this->w->me), $this->courtNotices($this->w->other)]);
    }

    public function testExpiredSuspensionsAreClearedAndOthersKept(): void
    {
        $past = $this->dbDate(-3);
        $future = $this->dbDate(30);
        $this->w->fx->updatePlayer($this->w->me, ['suspended' => 1, 'suspended_until' => $past, 'suspension' => 'lapsed']);
        $this->w->fx->updatePlayer($this->w->other, ['suspended' => 1, 'suspended_until' => $future, 'suspension' => 'still']);

        $r = (new ApiDataJobs())->run_clear_expired_suspensions([$this->w->me, $this->w->other]);
        $this->assertIsArray($r);
        $this->assertSame(1, $r['cleared']);
        $st = $this->pdo->prepare('SELECT suspended, suspended_until, suspension FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $st->execute([$this->w->me]);
        $me = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(0, (int) $me['suspended']);
        $this->assertNull($me['suspended_until']);
        $st->execute([$this->w->other]);
        $other = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([1, $future, 'still'], [(int) $other['suspended'], $other['suspended_until'], $other['suspension']]);

        $again = (new ApiDataJobs())->run_clear_expired_suspensions([$this->w->me, $this->w->other]);
        $this->assertSame(0, $again['cleared'] ?? -1, 'a second run clears nothing more');
    }

    public function testNoRouteReachesAJob(): void
    {
        $routes = file_get_contents(dirname(__DIR__, 3) . '/orkservice/Api/generated/routes.v2.php');
        $this->assertStringNotContainsString('ApiDataJobs', (string) $routes);
        foreach (['bin/notify-unrecorded-courts.php', 'bin/clear-expired-suspensions.php'] as $script) {
            $this->assertStringContainsString("PHP_SAPI !== 'cli'", (string) file_get_contents(dirname(__DIR__, 3) . '/' . $script));
        }
    }
}
