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

    /** @return list<array{ok:int, fail:int, errors:list<string>}> one result per worker */
    private function race(array $jobs): array
    {
        $barrier = microtime(true) + 1.5;
        $procs   = [];
        foreach ($jobs as $i => $job) {
            [$action, $uid, $ids, $repeat] = $job;
            $cmd = [PHP_BINARY, __DIR__ . '/../Support/bgl-concurrency-worker.php', $action, (string) $uid, sprintf('%.4f', $barrier), implode(',', $ids), (string) $repeat, (string) ($job[4] ?? 1)];
            $p   = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['ENVIRONMENT' => 'TEST', 'PATH' => (string) getenv('PATH')]);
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
}
