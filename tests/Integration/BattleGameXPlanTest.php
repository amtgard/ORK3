<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'controller/controller.BattleGameXAjax.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** CA-05: plans and their items, who may read and write them, limits, hidden games, delete. */
final class BattleGameXPlanTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;
    /** @var list<int> */
    private array $plans = [];

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        BattleGameFeatures::override(['plan' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
        $uids = array_filter(array_map('intval', array_intersect_key($this->o, array_flip(['owner', 'aMate', 'kMate', 'outsider', 'parkOfficer']))));
        if ($uids) {
            $in = implode(',', $uids);
            $this->pdo->exec('DELETE i FROM ' . DB_PREFIX . 'battlegame_plan_item i JOIN ' . DB_PREFIX . 'battlegame_plan p ON p.plan_id = i.plan_id WHERE p.owner_mundane_id IN (' . $in . ')');
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_plan WHERE owner_mundane_id IN (' . $in . ')');
        }
        $this->tearDownBattleGameFieldFixture();
    }

    private function pub(int $owner = 0, array $sql = []): int
    {
        return $this->completeGame($owner ?: $this->o['owner'], [], ['visibility' => 'public'] + $sql);
    }

    private function mkPlan(int $uid, array $o = []): int
    {
        $r = (new Model_BattleGameX())->plan_create($uid, $o['title'] ?? 'Saturday', $o['park'] ?? 0, $o['date'] ?? '2027-03-06', $o['shared'] ?? false);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return $r['PlanId'];
    }

    public function testAnotherPlayerCannotReadAPrivatePlan(): void
    {
        $x = new Model_BattleGameX();
        $plan = $this->mkPlan($this->o['aMate'], ['park' => $this->o['A']]);
        $this->assertSame(0, $x->plan_get($this->o['aMate'], $plan)['Status']);
        $this->assertSame(1, $x->plan_get($this->o['kMate'], $plan)['Status']);
        $this->assertSame(1, $x->plan_get($this->o['parkOfficer'], $plan)['Status'], 'not shared: not even an officer');
        $this->assertSame([], $x->plan_list($this->o['kMate'])['Plans']);
        $this->assertSame(1, $x->plan_get(0, $plan)['Status']);
        $this->assertSame(3, $x->plan_list(0)['Status']);
    }

    public function testAnOfficerOfTheParkReadsASharedPlanButCannotEditIt(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        $plan = $this->mkPlan($this->o['aMate'], ['park' => $this->o['A'], 'shared' => true]);
        $this->assertSame(0, $x->plan_items_save($this->o['aMate'], $plan, [['game_id' => $g, 'minutes' => 20, 'note' => 'start here']])['Status']);
        $r = $x->plan_get($this->o['parkOfficer'], $plan);
        $this->assertSame(0, $r['Status']);
        $this->assertFalse($r['Plan']['can_edit']);
        $this->assertFalse($r['Plan']['mine']);
        $this->assertSame('start here', $r['Items'][0]['note']);
        $this->assertSame(1, count($x->plan_list($this->o['parkOfficer'])['Plans']));
        $this->assertNotSame(0, $x->plan_items_save($this->o['parkOfficer'], $plan, [])['Status']);
        $this->assertNotSame(0, $x->plan_update($this->o['parkOfficer'], $plan, 'Mine', 0, null, false)['Status']);
        $this->assertNotSame(0, $x->plan_delete($this->o['parkOfficer'], $plan)['Status']);
        $this->assertSame(1, $x->plan_get($this->o['outsider'], $plan)['Status'], 'someone with no authority at the park');
    }

    public function testAGameTheViewerCannotSeeReadsAsHiddenButKeepsItsMinutes(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub($this->o['owner']);
        $plan = $this->mkPlan($this->o['aMate']);
        $this->assertSame(0, $x->plan_items_save($this->o['aMate'], $plan, [['game_id' => $g, 'minutes' => 30]])['Status']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET visibility = 'private' WHERE battlegame_id = " . (int) $g);
        $r = $x->plan_get($this->o['aMate'], $plan);
        $this->assertTrue($r['Items'][0]['hidden']);
        $this->assertSame('A game you cannot see', $r['Items'][0]['title']);
        $this->assertNull($r['Items'][0]['game_id']);
        $this->assertSame(30, $r['Items'][0]['minutes']);
        $this->assertSame(30, $r['Analysis']['total_minutes']);
        $this->assertStringNotContainsString('BGLTEST', json_encode($r['Items']));
    }

    public function testALimitOfTwentyItemsAndFiftyPlans(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        $plan = $this->mkPlan($this->o['aMate']);
        $rows = array_fill(0, 20, ['game_id' => $g]);
        $this->assertSame(0, $x->plan_items_save($this->o['aMate'], $plan, $rows)['Status']);
        $this->assertSame(1, $x->plan_items_save($this->o['aMate'], $plan, array_merge($rows, [['game_id' => $g]]))['Status'], 'the 21st is refused');
        $this->assertCount(20, $x->plan_get($this->o['aMate'], $plan)['Items'], 'the refused save changed nothing');
        for ($i = 1; $i < 50; $i++) {
            $this->mkPlan($this->o['aMate'], ['title' => 'P' . $i]);
        }
        $this->assertSame(1, $x->plan_create($this->o['aMate'], 'One too many', 0, null, false)['Status']);
    }

    public function testBadDatesParksMinutesAndGamesAreRefused(): void
    {
        $x = new Model_BattleGameX();
        $this->assertSame(1, $x->plan_create($this->o['aMate'], 'Bad', 0, '2027-02-31', false)['Status']);
        $this->assertSame(1, $x->plan_create($this->o['aMate'], 'Bad', 99999999, null, false)['Status'], 'unknown park');
        $this->assertSame(1, $x->plan_create($this->o['aMate'], '   ', 0, null, false)['Status'], 'a plan needs a name');
        $this->assertSame(1, $x->plan_create($this->o['aMate'], str_repeat('x', 121), 0, null, false)['Status']);
        $this->assertSame(3, $x->plan_create(0, 'Anon', 0, null, false)['Status']);
        $plan = $this->mkPlan($this->o['aMate']);
        $g = $this->pub();
        $this->assertSame(1, $x->plan_items_save($this->o['aMate'], $plan, [['game_id' => $g, 'minutes' => 0]])['Status']);
        $this->assertSame(1, $x->plan_items_save($this->o['aMate'], $plan, [['game_id' => $g, 'minutes' => 601]])['Status']);
        $this->assertSame(1, $x->plan_items_save($this->o['aMate'], $plan, [['game_id' => $g, 'note' => str_repeat('n', 201)]])['Status']);
        $mine = $this->completeGame($this->o['owner'], [], ['visibility' => 'private']);
        $this->assertSame(1, $x->plan_items_save($this->o['aMate'], $plan, [['game_id' => $mine]])['Status'], 'a game aMate may not view');
        $this->assertSame(1, $x->plan_items_save($this->o['aMate'], $plan, [['game_id' => 99999999]])['Status']);
    }

    public function testDeleteRemovesTheItemsAndOnlyTheOwnerMayDelete(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        $plan = $this->mkPlan($this->o['aMate']);
        $x->plan_items_save($this->o['aMate'], $plan, [['game_id' => $g]]);
        $this->assertNotSame(0, $x->plan_delete($this->o['kMate'], $plan)['Status']);
        $this->assertSame(0, $x->plan_delete($this->o['aMate'], $plan)['Status']);
        $n = $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_plan_item WHERE plan_id = ' . (int) $plan)->fetchColumn();
        $this->assertSame(0, (int) $n);
        $this->assertSame(1, $x->plan_get($this->o['aMate'], $plan)['Status']);
    }

    public function testTheOrderIsKeptAndFillProposesOnlyGamesTheCallerMaySee(): void
    {
        $x = new Model_BattleGameX();
        $a = $this->pub();
        $b = $this->pub();
        $hidden = $this->completeGame($this->o['owner'], [], ['visibility' => 'private']);
        $plan = $this->mkPlan($this->o['aMate']);
        $x->plan_items_save($this->o['aMate'], $plan, [['game_id' => $b], ['game_id' => $a]]);
        $this->assertSame([$b, $a], array_column($x->plan_get($this->o['aMate'], $plan)['Items'], 'game_id'));
        $f = $x->plan_fill($this->o['aMate'], 10, 0, null, $plan);
        $this->assertSame(0, $f['Status']);
        $ids = array_map(static fn ($p) => $p['game']['id'], $f['Proposals']);
        $this->assertNotContains($hidden, $ids);
        $this->assertNotContains($a, $ids, 'already in the plan');
        $this->assertSame(1, $x->plan_fill($this->o['aMate'], 0, 0, null, 0)['Status']);
    }

    public function testTheAdditionIsGatedByItsFlag(): void
    {
        BattleGameFeatures::override(array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
        $this->assertFalse(BattleGameFeatures::on('plan'));
        $this->assertSame('plan', Controller_BattleGameXAjax::ACTIONS['plan_items_save']);
        $this->assertSame('', BattleGameFeatures::render('game_view_actions', ['game' => ['id' => 5], 'uid' => 3, 'slug' => null]));
        BattleGameFeatures::override(['plan' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
        $html = BattleGameFeatures::render('game_view_actions', ['game' => ['id' => 5], 'uid' => 3, 'slug' => null]);
        $this->assertStringContainsString('id="bgx-plan-add" data-game="5"', $html);
        $this->assertSame('', BattleGameFeatures::render('game_view_actions', ['game' => ['id' => 5], 'uid' => 0, 'slug' => null]), 'signed out: no button');
    }

    /** Review I2: a plan is shared only with a park its owner plays at (home park, or one they may log plays at). */
    public function testAPlanIsSharedOnlyWithAParkTheOwnerPlaysAt(): void
    {
        $x = new Model_BattleGameX();
        $msg = 'You can only share a plan with a park you play at.';
        $r = $x->plan_create($this->o['outsider'], 'Spam', $this->o['A'], null, true);
        $this->assertSame(1, $r['Status']);
        $this->assertSame($msg, $r['Error']);
        $this->assertSame(0, $x->plan_create($this->o['outsider'], 'Mine', $this->o['A'], null, false)['Status'], 'an unshared plan may name any park');
        $this->assertSame(0, $x->plan_create($this->o['aMate'], 'Home', $this->o['A'], null, true)['Status'], 'the home park');
        $this->assertSame(0, $x->plan_create($this->o['parkOfficer'], 'Officer', $this->o['A'], null, true)['Status'], 'a park the player may log plays at');
        $mine = $this->mkPlan($this->o['outsider'], ['park' => $this->o['A']]);
        $up = $x->plan_update($this->o['outsider'], $mine, 'Mine', $this->o['A'], null, true);
        $this->assertSame($msg, $up['Error'], 'raising sharing is refused the same way');
    }

    /** Review I2: shared plan text is profanity-checked: title, notes, and when sharing is raised. */
    public function testSharedPlanTextIsCheckedForProfanityButAPrivatePlanIsNot(): void
    {
        $x = new Model_BattleGameX();
        $bad = ProfanityFilter::ERROR_MESSAGE;
        $this->assertSame($bad, $x->plan_create($this->o['aMate'], 'BGLTEST spam fuck', $this->o['A'], null, true)['Error']);
        $this->assertSame(0, $x->plan_create($this->o['aMate'], 'BGLTEST spam fuck', $this->o['A'], null, false)['Status'], 'private text is the owner\'s own');
        $g = $this->pub();
        $plan = $this->mkPlan($this->o['aMate'], ['park' => $this->o['A'], 'shared' => true]);
        $this->assertSame($bad, $x->plan_items_save($this->o['aMate'], $plan, [['game_id' => $g, 'note' => 'what the fuck']])['Error']);
        $private = $this->mkPlan($this->o['aMate'], ['park' => $this->o['A']]);
        $this->assertSame(0, $x->plan_items_save($this->o['aMate'], $private, [['game_id' => $g, 'note' => 'what the fuck']])['Status']);
        $this->assertSame($bad, $x->plan_update($this->o['aMate'], $private, 'Fine', $this->o['A'], null, true)['Error'], 'raising sharing checks the stored notes');
        $this->assertSame($bad, $x->plan_update($this->o['aMate'], $plan, 'BGLTEST fuck', $this->o['A'], null, true)['Error'], 'and the new title');
    }

    // ---- the pages' config (the real controllers, one child process per request) ----

    /** window.BglPlan of BattleGameX/$route as $uid sees it. */
    private function pageConfig(string $route, int $uid): array
    {
        $token = md5('bgltestplan' . $uid . microtime(true));
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "session (mundane_id, token, created, last_seen, expires, user_agent, ip) VALUES ($uid, '$token', NOW(), NOW(), NOW() + INTERVAL 1 HOUR, 'BGLTEST', '127.0.0.1')");
        try {
            $in = ['route' => $route, 'uid' => $uid, 'view' => true, 'session' => ['token' => $token, 'user_name' => 'BGLTEST persona']];
            $env = array_merge(getenv(), ['ENVIRONMENT' => 'TEST', 'BGL_CA_OFF' => '0', 'BGL_LIB_OFF' => '0']);
            $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', ORK3_ROOT . '/tests/Support/bgl_controller_driver.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ORK3_ROOT, $env);
            $this->assertIsResource($proc);
            fwrite($pipes[0], (string) json_encode($in));
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            proc_close($proc);
        } finally {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "session WHERE token = '$token'");
        }
        $parts = explode('@@BGLSMOKE@@', $out);
        $res = json_decode(trim((string) end($parts)), true);
        $this->assertIsArray($res, substr($out, 0, 600));
        $this->assertSame(1, preg_match('/window\.BglPlan = (\{.*?\});<\/script>/s', (string) $res['body'], $m), 'no plan config in ' . substr((string) $res['body'], 0, 600));
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    public function testThePagesCarryTheHomeParkWhenTheViewerMayLogThereAndTheRunnerFlag(): void
    {
        $home = $this->player('homeoff', $this->o['A'], $this->o['K']);
        $this->officer($home, 'park', $this->o['A']);
        $plans = $this->pageConfig('BattleGameX/plans', $home);
        $this->assertSame($this->o['A'], $plans['homePark']);
        $this->assertTrue($plans['runner']);
        // An officer of another park: their home park is not one they may log at.
        $this->assertSame(0, $this->pageConfig('BattleGameX/plans', $this->o['parkOfficer'])['homePark']);
        $plan = $this->mkPlan($home);
        $one = $this->pageConfig('BattleGameX/plan/' . $plan, $home);
        $this->assertSame($this->o['A'], $one['homePark']);
        $this->assertTrue($one['runner']);
        (new Model_BattleGameX())->plan_delete($home, $plan);
    }

    // ---- Review gatekeeper-15: the caps hold when two requests race (two real PHP processes, one shared start instant) ----

    /**
     * Run each PHP expression in its own process, all starting at the same wall-clock instant, and return what each evaluated to.
     *
     * @param list<string> $calls PHP expressions over the bootstrapped domain classes
     * @return list<array>
     */
    private function raceCalls(array $calls): array
    {
        $env = ['ENVIRONMENT' => 'TEST', 'PATH' => (string) getenv('PATH')];
        foreach (['ORK3_TEST_DB_HOST', 'ORK3_TEST_DB_PORT'] as $k) {
            if (getenv($k) !== false) {
                $env[$k] = (string) getenv($k);
            }
        }
        $barrier = sprintf('%.4f', microtime(true) + 1.5);
        $procs   = [];
        foreach ($calls as $i => $call) {
            $code = 'require ' . var_export(dirname(__DIR__) . '/bootstrap.php', true) . '; while (microtime(true) < ' . $barrier . ') { usleep(200); } echo json_encode(' . $call . '), "\n";';
            $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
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

    public function testTwoPlanCreatesAtTheCapMinusOneCannotBothSucceed(): void
    {
        $uid = $this->o['aMate'];
        $now = date('Y-m-d H:i:s');
        for ($i = 1; $i < BattleGamePlan::MAX_PLANS; $i++) {
            $this->bglInsert('battlegame_plan', ['owner_mundane_id' => $uid, 'park_id' => 0, 'title' => 'BGLTEST p' . $i, 'shared_with_park' => 0, 'created_at' => $now, 'updated_at' => $now]);
        }
        $res = $this->raceCalls([
            '(new BattleGamePlan())->create(' . $uid . ', "BGLTEST race 1", 0, null, false)',
            '(new BattleGamePlan())->create(' . $uid . ', "BGLTEST race 2", 0, null, false)',
        ]);
        $this->assertSame(1, count(array_filter($res, static fn ($r) => $r['Status'] === 0)), json_encode($res));
        $this->assertSame(BattleGamePlan::MAX_PLANS, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_plan WHERE owner_mundane_id = $uid"));
    }
}
