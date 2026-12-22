<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Review M2 (phases 3 and 4): saves, unsaves and copies within one lineage used to deadlock, because
 * each transaction inserted a row and then ran a locking recount that waited on the other's insert.
 * Every such transaction now locks the lineage root (or the game) row first, then its own row, so
 * concurrent callers queue up instead. Two real PHP processes run the actions at the same instant.
 */
final class BattleGameConcurrencyTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFieldFixture();
    }

    /** The worker's environment: the test environment, plus a database host or port override when the suite was started with one (review n-2). */
    private function workerEnv(): array
    {
        $env = ['ENVIRONMENT' => 'TEST', 'PATH' => (string) getenv('PATH')];
        foreach (['ORK3_TEST_DB_HOST', 'ORK3_TEST_DB_PORT'] as $k) {
            if (getenv($k) !== false) {
                $env[$k] = (string) getenv($k);
            }
        }
        return $env;
    }

    /** @return list<array{ok:int, fail:int, errors:list<string>}> one result per worker */
    private function race(array $jobs): array
    {
        $barrier = microtime(true) + 1.5;
        $procs   = [];
        foreach ($jobs as $i => $job) {
            [$action, $uid, $ids, $repeat] = $job;
            $cmd = [PHP_BINARY, __DIR__ . '/../Support/bgl-concurrency-worker.php', $action, (string) $uid, sprintf('%.4f', $barrier), implode(',', $ids), (string) $repeat, (string) ($job[4] ?? 1)];
            $p   = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $this->workerEnv());
            $this->assertIsResource($p);
            $procs[$i] = [$p, $pipes];
        }
        $out = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            proc_close($p);
            $d = json_decode(trim((string) $stdout), true);
            $this->assertIsArray($d, 'worker output: ' . $stdout . ' ' . $stderr);
            $out[$i] = $d;
        }
        return $out;
    }

    public function testConcurrentSavesOfTheSameGamesAllSucceed(): void
    {
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            $ids[] = $this->completeGame($this->o['owner'], [], ['visibility' => 'public']);
        }
        $u1 = $this->player('sv1', $this->o['XP'], $this->o['X']);
        $u2 = $this->player('sv2', $this->o['XP'], $this->o['X']);
        [$a, $b] = $this->race([['save', $u1, $ids, 1], ['save', $u2, $ids, 1]]);
        $this->assertSame([25, 0, []], [$a['ok'], $a['fail'], $a['errors']], 'worker 1');
        $this->assertSame([25, 0, []], [$b['ok'], $b['fail'], $b['errors']], 'worker 2');
        foreach ($ids as $id) {
            $this->assertSame('2', (string) $this->gameRow($id)['save_count']);
        }
    }

    /**
     * Review 11, m-2: a save racing a transfer to the saver used to leave the new keeper a bookmark of their own game
     * (save() checked isPersonalOwner on its unlocked read only). It now decides again on the locked row.
     */
    public function testASaveRacingAMoveToTheSaverLeavesNoBookmarkOfTheirOwnGame(): void
    {
        if (!BattleGame::orgGamesEnabled()) {
            $this->markTestSkipped('BGL_ORG_OFF: no transfers.');
        }
        $uid = $this->o['kingOfficer'];
        $ids = [];
        for ($i = 0; $i < 120; $i++) {
            $ids[] = $this->orgGame('park', $this->o['A'], $this->o['owner']);
        }
        [$saver, $mover] = $this->race([['save', $uid, $ids, 1], ['transfer_self', $uid, $ids, 1]]);
        $this->assertSame(120, $mover['ok'], 'every move to the officer works: ' . json_encode($mover));
        foreach ($ids as $id) {
            $row = $this->gameRow($id);
            $this->assertSame(['player', $uid], [$row['owner_type'], (int) $row['owner_id']]);
            $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_save WHERE battlegame_id = $id AND mundane_id = $uid"), "game $id: no bookmark of your own game");
            $this->assertSame('0', (string) $row['save_count'], "game $id: save_count matches the save rows");
        }
    }

    /** The same race, made deterministic: the save has passed its unlocked checks and waits on the row lock while the game changes hands. */
    public function testASaveWaitingOnTheRowLockSeesTheMoveToTheSaver(): void
    {
        $uid = $this->o['kingOfficer'];
        $id  = $this->orgGame('park', $this->o['A'], $this->o['owner']);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->query("SELECT battlegame_id FROM ork_battlegame WHERE battlegame_id = $id FOR UPDATE")->fetchAll();
            $cmd = [PHP_BINARY, __DIR__ . '/../Support/bgl-concurrency-worker.php', 'save', (string) $uid, sprintf('%.4f', microtime(true)), (string) $id, '1'];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $this->workerEnv());
            $this->assertIsResource($p);
            usleep(2500000);
            $this->assertTrue(proc_get_status($p)['running'], 'the save waits for the game row');
            // What a committed transfer to the saver leaves behind.
            $this->pdo->exec("UPDATE ork_battlegame SET owner_type = 'player', owner_id = $uid WHERE battlegame_id = $id");
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
        $res = json_decode(trim((string) $out), true);
        $this->assertSame([0, 1], [$res['ok'] ?? null, $res['fail'] ?? null], $out);
        $this->assertSame(["This is your own game; it's already in Mine."], $res['errors']);
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_save WHERE battlegame_id = $id AND mundane_id = $uid"));
        $this->assertSame('0', (string) $this->gameRow($id)['save_count']);
    }

    public function testConcurrentUnsaveAndSaveAllSucceed(): void
    {
        $ids = [];
        for ($i = 0; $i < 15; $i++) {
            $ids[] = $this->completeGame($this->o['owner'], [], ['visibility' => 'public']);
        }
        $u1 = $this->player('us1', $this->o['XP'], $this->o['X']);
        $u2 = $this->player('us2', $this->o['XP'], $this->o['X']);
        foreach ($ids as $id) {
            $this->pdo->exec("INSERT INTO ork_battlegame_save (mundane_id, battlegame_id, saved_at) VALUES ($u1, $id, NOW()), ($u2, $id, NOW())");
        }
        [$a, $b] = $this->race([['unsave_save', $u1, $ids, 2], ['unsave_save', $u2, $ids, 2]]);
        $this->assertSame([0, []], [$a['fail'], $a['errors']], 'worker 1');
        $this->assertSame([0, []], [$b['fail'], $b['errors']], 'worker 2');
        foreach ($ids as $id) {
            $this->assertSame('2', (string) $this->gameRow($id)['save_count']);
        }
    }

    public function testConcurrentCopiesWithinOneLineageAllSucceed(): void
    {
        $root = $this->completeGame($this->o['owner'], [], ['visibility' => 'public']);
        $c1   = $this->completeGame($this->o['owner'], [], ['visibility' => 'public', 'parent_id' => $root, 'root_id' => $root]);
        $c2   = $this->completeGame($this->o['owner'], [], ['visibility' => 'public', 'parent_id' => $root, 'root_id' => $root]);
        $u1 = $this->player('cp1', $this->o['XP'], $this->o['X']);
        $u2 = $this->player('cp2', $this->o['XP'], $this->o['X']);
        [$a, $b] = $this->race([['copy', $u1, array_fill(0, 12, $c1), 1], ['copy', $u2, array_fill(0, 12, $c2), 1]]);
        foreach ($this->pdo->query("SELECT battlegame_id FROM ork_battlegame WHERE root_id = $root")->fetchAll(PDO::FETCH_COLUMN) as $gid) {
            $this->trackGame((int) $gid);
        }
        $this->assertSame([12, 0, []], [$a['ok'], $a['fail'], $a['errors']], 'worker 1');
        $this->assertSame([12, 0, []], [$b['ok'], $b['fail'], $b['errors']], 'worker 2');
        // 2 pre-built children + 24 copies, all rooted at $root.
        $this->assertSame('26', (string) $this->gameRow($root)['copy_count']);
    }

    /** Review (limits): two copies racing at the daily cap minus one used to both pass the count and both insert. */
    public function testTwoCopiesAtTheDailyCapMinusOneCannotBothSucceed(): void
    {
        $src = $this->completeGame($this->o['owner'], [], ['visibility' => 'public', 'title' => 'BGLRACE source']);   // not BGLTEST: a parallel suite's stray sweep must not remove it mid-race
        $uid = $this->player('capped', $this->o['XP'], $this->o['X']);
        $cap = (int) BattleGameCatalog::LIMITS['creates_per_day'];
        for ($i = 0; $i < $cap - 1; $i++) {
            $this->game($uid, [], ['title' => 'BGLRACE seed ' . $i]);
        }
        [$a, $b] = $this->race([['copy', $uid, [$src], 1], ['copy', $uid, [$src], 1]]);
        foreach ($this->pdo->query('SELECT battlegame_id FROM ork_battlegame WHERE owner_mundane_id = ' . (int) $uid)->fetchAll(PDO::FETCH_COLUMN) as $gid) {
            $this->trackGame((int) $gid);
        }
        $this->assertSame(1, $a['ok'] + $b['ok'], 'exactly one copy fits under the cap: ' . json_encode([$a, $b]));
        $this->assertSame(1, $a['fail'] + $b['fail']);
        $mine = (int) $this->pdo->query('SELECT COUNT(*) FROM ork_battlegame WHERE owner_mundane_id = ' . (int) $uid)->fetchColumn();
        $this->assertSame($cap, $mine, 'the author ends at the cap, not over it');
    }

    /** Review I1: N managers who all loaded revision 1 race to save; exactly one wins. */
    public function testOnlyOneOfSeveralManagersPostingTheSameRevisionSaves(): void
    {
        $r = (new BattleGameField())->create($this->o['parkOfficer'], 'park', $this->o['A'], $this->fieldMeta(), $this->mapRaw());
        $this->assertSame(0, $r['Status'], json_encode($r));
        $id = $r['Id'];
        $this->trackField($id);
        $jobs = [];
        for ($i = 0; $i < 4; $i++) {
            $jobs[] = ['field_save', $this->o['parkOfficer'], [$id], 3, 1];
        }
        $res = $this->race($jobs);
        $ok = array_sum(array_column($res, 'ok'));
        $fail = array_sum(array_column($res, 'fail'));
        $this->assertSame([1, 11], [$ok, $fail], 'one save of the shared revision wins, every other is stale: ' . json_encode($res));
        $this->assertSame('2', (string) $this->scalar("SELECT rev FROM ork_battlegame_field WHERE field_id = $id"));
    }

    /** Phase 6: the same race on a layout (game row locked first, then the layout row, rev checked under the lock). */
    public function testOnlyOneOfSeveralSavesOfTheSameLayoutRevisionWins(): void
    {
        $game = $this->completeGame($this->o['parkOfficer']);
        $made = (new BattleGameLayout())->create($game, $this->o['parkOfficer'], 'BGLTEST race', 'site', null, ['w' => 10, 'h' => 8], null);
        $this->assertSame(0, $made['Status'], json_encode($made));
        $jobs = [];
        for ($i = 0; $i < 4; $i++) {
            $jobs[] = ['layout_save', $this->o['parkOfficer'], [$made['Id']], 3, 1];
        }
        $res = $this->race($jobs);
        $this->assertSame([1, 11], [array_sum(array_column($res, 'ok')), array_sum(array_column($res, 'fail'))], json_encode($res));
        $this->assertSame('2', (string) $this->scalar('SELECT rev FROM ork_battlegame_layout WHERE layout_id = ' . (int) $made['Id']));
    }

    /**
     * Phase 6 review M1: a layout that is being pinned to a field version (version row share-locked, pin row not yet
     * committed) holds back a field save, which then sees the pin and makes a new version instead of overwriting.
     */
    public function testAFieldSaveWaitsForAPinInProgressAndThenKeepsThePinnedVersion(): void
    {
        $f = $this->fieldRowInsert($this->o['owner']);
        $game = $this->completeGame($this->o['owner']);
        $before = (string) $this->scalar("SELECT doc FROM ork_battlegame_field_version WHERE field_id = $f AND version = 1");
        $this->pdo->beginTransaction();
        try {
            $this->pdo->query("SELECT version FROM ork_battlegame_field_version WHERE field_id = $f AND version = 1 LOCK IN SHARE MODE")->fetchAll();
            $now = date('Y-m-d H:i:s');
            $this->bglInsert('battlegame_layout', ['battlegame_id' => $game, 'sort' => 0, 'name' => 'BGLTEST pin', 'kind' => 'site', 'base_field_id' => $f, 'base_version' => 1,
                'grid_w' => 20, 'grid_h' => 14, 'doc' => '{}', 'doc_schema' => 1, 'element_count' => 0, 'needs_review' => 0, 'site_rules' => '', 'acks' => '[]', 'rev' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $cmd = [PHP_BINARY, __DIR__ . '/../Support/bgl-concurrency-worker.php', 'field_save', (string) $this->o['owner'], sprintf('%.4f', microtime(true)), (string) $f, '1', '1'];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $this->workerEnv());
            $this->assertIsResource($p);
            usleep(2500000);
            $this->assertTrue(proc_get_status($p)['running'], 'the field save waits for the pin to commit');
            $this->assertSame($before, (string) $this->scalar("SELECT doc FROM ork_battlegame_field_version WHERE field_id = $f AND version = 1"), 'v1 untouched while waiting');
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
        $this->assertSame(1, json_decode(trim((string) $out), true)["ok"] ?? null, $out);
        $this->assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_field_version WHERE field_id = $f"), 'a new version was made');
        $this->assertSame($before, (string) $this->scalar("SELECT doc FROM ork_battlegame_field_version WHERE field_id = $f AND version = 1"), 'the pinned version keeps its drawing');
    }

    // ---- Review gatekeeper-15 / domain-engineer-13: every capped create counts again under the author lock, then the org lock ----

    /** One author making a park field and a kingdom field at the daily cap minus one: the org rows differ, the author row does not. */
    public function testTwoFieldCreatesForTwoOrgsAtTheDailyCapMinusOneCannotBothSucceed(): void
    {
        $uid    = $this->o['kingOfficer'];
        $perDay = (int) BattleGameCatalog::LIMITS['fields_per_day'];
        for ($i = 0; $i < $perDay - 1; $i++) {
            $this->fieldRowInsert($uid, ['name' => 'BGLRACE seed ' . $i]);   // not BGLTEST: a parallel suite's stray sweep must not thin the seed
        }
        [$a, $b] = $this->race([['field_create_park', $uid, [$this->o['A']], 1], ['field_create_kingdom', $uid, [$this->o['K']], 1]]);
        $this->assertSame(1, $a['ok'] + $b['ok'], 'exactly one field fits under the daily cap: ' . json_encode([$a, $b]));
        $this->assertSame(1, $a['fail'] + $b['fail']);
        $this->assertSame($perDay, (int) $this->scalar('SELECT COUNT(*) FROM ork_battlegame_field WHERE created_by = ' . (int) $uid), 'the author ends at the cap, not over it');
    }

    /** Two officers making a field for the same park at the park's cap minus one. */
    public function testTwoFieldCreatesForOneParkAtTheOrgCapMinusOneCannotBothSucceed(): void
    {
        $cap  = (int) BattleGameCatalog::LIMITS['fields_per_org'];
        $seed = $this->player('fseed', $this->o['XP'], $this->o['X']);
        for ($i = 0; $i < $cap - 1; $i++) {
            $this->fieldRowInsert($seed, ['owner_type' => 'park', 'owner_id' => $this->o['A'], 'name' => 'BGLRACE seed ' . $i]);
        }
        [$a, $b] = $this->race([['field_create_park', $this->o['parkOfficer'], [$this->o['A']], 1], ['field_create_park', $this->o['kingOfficer'], [$this->o['A']], 1]]);
        $this->assertSame(1, $a['ok'] + $b['ok'], 'exactly one field fits under the park cap: ' . json_encode([$a, $b]));
        $this->assertSame($cap, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_field WHERE owner_type = 'park' AND owner_id = " . (int) $this->o['A'] . " AND status = 'active'"));
    }
}
