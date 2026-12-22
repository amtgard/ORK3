<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'controller/controller.BattleGameXAjax.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** CA-06: collections, who sees what (agreeing with BattleGame::canView), hidden members, limits, moderation. */
final class BattleGameXCollectionsTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        BattleGameFeatures::override(['collections' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
        $uids = array_filter(array_map('intval', array_intersect_key($this->o, array_flip(['owner', 'aMate', 'kMate', 'outsider', 'parkOfficer', 'admin', 'homeless', 'pMember', 'kingOfficer']))));
        if ($uids) {
            $in = implode(',', $uids);
            $this->pdo->exec('DELETE i FROM ' . DB_PREFIX . 'battlegame_collection_item i JOIN ' . DB_PREFIX . 'battlegame_collection c ON c.collection_id = i.collection_id WHERE c.owner_mundane_id IN (' . $in . ')');
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_collection WHERE owner_mundane_id IN (' . $in . ')');
        }
        $this->tearDownBattleGameFieldFixture();
    }

    private function pub(int $owner = 0, array $sql = []): int
    {
        return $this->completeGame($owner ?: $this->o['owner'], [], ['visibility' => 'public'] + $sql);
    }

    private function mk(int $uid, string $title = 'BGLTEST set', string $desc = ''): int
    {
        $r = (new Model_BattleGameX())->collection_create($uid, $title, $desc);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return $r['CollectionId'];
    }

    public function testVisibilityMatrixAgreesWithTheGameRules(): void
    {
        $x = new Model_BattleGameX();
        $bg = new BattleGame();
        $cases = [];
        foreach (['private', 'park', 'kingdom', 'public'] as $vis) {
            $c = $this->mk($this->o['aMate'], 'BGLTEST ' . $vis);
            if ($vis !== 'private') {
                $this->assertSame(0, $x->collection_visibility($this->o['aMate'], $c, $vis)['Status'], $vis);
            }
            $row = $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'battlegame_collection WHERE collection_id = ' . $c)->fetch(PDO::FETCH_ASSOC);
            $cases[$vis] = [$c, $row];
        }
        foreach (['aMate', 'owner', 'kMate', 'pMember', 'outsider', 'parkOfficer', 'kingOfficer', 'admin', 'homeless'] as $who) {
            foreach ($cases as $vis => [$c, $row]) {
                $expect = BattleGame::canView($row, $bg->viewer($this->o[$who]));
                $got = $x->collection_get($this->o[$who], $c, null)['Status'] === 0;
                $this->assertSame($expect, $got, "$who sees a $vis collection");
            }
        }
        // Signed out: only the public one.
        foreach ($cases as $vis => [$c]) {
            $this->assertSame($vis === 'public', $x->collection_get(0, $c, null)['Status'] === 0, "signed out, $vis");
        }
    }

    public function testASlugOpensAPrivateCollectionButNotItsPrivateGames(): void
    {
        $x = new Model_BattleGameX();
        $mine = $this->pub($this->o['aMate']);
        $priv = $this->completeGame($this->o['aMate'], [], ['title' => 'BGLTEST secret']);
        $c = $this->mk($this->o['aMate']);
        $this->assertSame(0, $x->collection_items_save($this->o['aMate'], $c, [['game_id' => $mine], ['game_id' => $priv]])['Status']);
        $slug = $x->collection_share_link($this->o['aMate'], $c, 'on')['Slug'];
        $this->assertMatchesRegularExpression('/^[a-z0-9]{16}$/', $slug);
        $r = $x->collection_get(0, 0, $slug);
        $this->assertSame(0, $r['Status']);
        $this->assertCount(1, $r['Items'], 'the private member is neither shown nor counted');
        $this->assertSame($mine, $r['Items'][0]['id']);
        $this->assertArrayNotHasKey('ShareSlug', $r['Collection'], 'a viewer never learns the slug from the payload');
        $this->assertStringNotContainsString('secret', json_encode($r));
        $this->assertSame(1, $x->collection_get(0, $c, null)['Status'], 'by id, signed out: not found');
        $this->assertSame(0, $x->collection_share_link($this->o['aMate'], $c, 'off')['Status']);
        $this->assertSame(1, $x->collection_get(0, 0, $slug)['Status'], 'link off: gone');
    }

    public function testAPublicCollectionWithAPrivateGameShowsTheOthersAndCountsOnlyThose(): void
    {
        $x = new Model_BattleGameX();
        $a = $this->pub($this->o['aMate']);
        $b = $this->pub($this->o['aMate']);
        $hidden = $this->completeGame($this->o['aMate'], [], ['title' => 'BGLTEST hidden']);
        $c = $this->mk($this->o['aMate'], 'BGLTEST Public set');
        $this->assertSame(0, $x->collection_items_save($this->o['aMate'], $c, [['game_id' => $a], ['game_id' => $hidden], ['game_id' => $b]])['Status']);
        $this->assertSame(0, $x->collection_visibility($this->o['aMate'], $c, 'public')['Status']);
        $r = $x->collection_get($this->o['outsider'], $c, null);
        $this->assertSame([$a, $b], array_column($r['Items'], 'id'));
        $list = $x->collection_list($this->o['outsider'], 'public', 0)['Collections'];
        $row = array_values(array_filter($list, static fn ($l) => $l['id'] === $c))[0];
        $this->assertSame(2, $row['item_count']);
        $this->assertSame(3, count($x->collection_get($this->o['aMate'], $c, null)['Items']), 'the owner sees all three');
        // The owner who saves the visible list keeps the member they cannot reorder (other owners' hidden games stay).
        $other = $this->completeGame($this->o['owner'], [], ['visibility' => 'public']);
        $this->assertSame(0, $x->collection_items_save($this->o['aMate'], $c, [['game_id' => $other]])['Status']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET visibility = 'private' WHERE battlegame_id = " . $other);
        $this->assertSame(0, $x->collection_items_save($this->o['aMate'], $c, [['game_id' => $a]])['Status']);
        $n = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_collection_item WHERE collection_id = ' . $c . ' AND battlegame_id = ' . $other)->fetchColumn();
        $this->assertSame(1, $n, 'a member the editor cannot see is kept, never dropped by a save');
    }

    public function testOnlyGamesTheOwnerCanViewAreAdded(): void
    {
        $x = new Model_BattleGameX();
        $theirs = $this->completeGame($this->o['owner'], [], ['title' => 'BGLTEST theirs']);
        $c = $this->mk($this->o['aMate']);
        $this->assertSame(1, $x->collection_items_save($this->o['aMate'], $c, [['game_id' => $theirs]])['Status']);
        $this->assertSame(1, $x->collection_add($this->o['aMate'], $c, $theirs)['Status']);
        $this->assertSame(1, $x->collection_add($this->o['aMate'], $c, 999999999)['Status']);
        $ok = $this->pub($this->o['owner']);
        $this->assertSame(0, $x->collection_add($this->o['aMate'], $c, $ok)['Status']);
        $this->assertTrue($x->collection_add($this->o['aMate'], $c, $ok)['Existing'], 'adding twice is a no-op');
    }

    public function testOnlyTheOwnerWritesAndAnOutsiderGetsNotFoundOrRefused(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        $c = $this->mk($this->o['aMate']);
        $this->assertSame(0, $x->collection_visibility($this->o['aMate'], $c, 'public')['Status']);
        foreach (['owner', 'outsider', 'admin'] as $who) {
            $uid = $this->o[$who];
            $this->assertSame(3, $x->collection_update($uid, $c, 'Stolen', '')['Status'], $who);
            $this->assertSame(3, $x->collection_items_save($uid, $c, [['game_id' => $g]])['Status'], $who);
            $this->assertSame(3, $x->collection_add($uid, $c, $g)['Status'], $who);
            $this->assertSame(3, $x->collection_delete($uid, $c)['Status'], $who);
            $this->assertSame(3, $x->collection_visibility($uid, $c, 'private')['Status'], $who);
            $this->assertSame(3, $x->collection_share_link($uid, $c, 'on')['Status'], $who);
        }
        $priv = $this->mk($this->o['aMate'], 'BGLTEST mine');
        $this->assertSame(1, $x->collection_update($this->o['outsider'], $priv, 'x', '')['Status'], 'a private one is not found');
        $this->assertSame(3, $x->collection_create(0, 'x', '')['Status']);
        $this->assertSame(3, $x->collection_list(0, 'mine', 0)['Status']);
    }

    public function testProfanityBlocksSharing(): void
    {
        $x = new Model_BattleGameX();
        $c = $this->mk($this->o['aMate'], 'BGLTEST fuck this');
        $this->assertSame(1, $x->collection_visibility($this->o['aMate'], $c, 'public')['Status']);
        $this->assertSame(1, $x->collection_share_link($this->o['aMate'], $c, 'on')['Status']);
        $d = $this->mk($this->o['aMate'], 'BGLTEST clean', 'a shit description');
        $this->assertSame(1, $x->collection_visibility($this->o['aMate'], $d, 'park')['Status']);
        $this->assertSame(0, $x->collection_update($this->o['aMate'], $d, 'BGLTEST clean', 'fine now')['Status']);
        $this->assertSame(0, $x->collection_visibility($this->o['aMate'], $d, 'park')['Status']);
        $this->assertSame(1, $x->collection_update($this->o['aMate'], $d, 'BGLTEST clean', 'a shit again')['Status'], 'a shared collection is checked on every edit');
        $this->assertSame('fine now', $this->pdo->query('SELECT description FROM ' . DB_PREFIX . 'battlegame_collection WHERE collection_id = ' . $d)->fetchColumn());
    }

    public function testVisibilitySnapshotsTheScopeAndNeedsAHome(): void
    {
        $x = new Model_BattleGameX();
        $c = $this->mk($this->o['aMate']);
        $this->assertSame(0, $x->collection_visibility($this->o['aMate'], $c, 'kingdom')['Status']);
        $row = $this->pdo->query('SELECT scope_park_id, scope_kingdom_id FROM ' . DB_PREFIX . 'battlegame_collection WHERE collection_id = ' . $c)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([$this->o['A'], $this->o['K']], [(int) $row['scope_park_id'], (int) $row['scope_kingdom_id']]);
        $this->assertSame(0, $x->collection_get($this->o['kMate'], $c, null)['Status'], 'kingdom-mate');
        $this->assertSame(1, $x->collection_get($this->o['outsider'], $c, null)['Status']);
        $h = $this->mk($this->o['homeless']);
        $this->assertSame(1, $x->collection_visibility($this->o['homeless'], $h, 'park')['Status']);
        $this->assertSame(1, $x->collection_visibility($this->o['aMate'], $c, 'bogus')['Status']);
    }

    public function testListTabs(): void
    {
        $x = new Model_BattleGameX();
        $p = $this->mk($this->o['aMate'], 'BGLTEST park one');
        $k = $this->mk($this->o['aMate'], 'BGLTEST kingdom one');
        $u = $this->mk($this->o['aMate'], 'BGLTEST public one');
        $this->mk($this->o['aMate'], 'BGLTEST private one');
        $x->collection_visibility($this->o['aMate'], $p, 'park');
        $x->collection_visibility($this->o['aMate'], $k, 'kingdom');
        $x->collection_visibility($this->o['aMate'], $u, 'public');
        $ids = static fn (array $r) => array_column($r['Collections'], 'id');
        $this->assertEqualsCanonicalizing([$p, $k, $u, $p + 3], $ids($x->collection_list($this->o['aMate'], 'mine', 0)));
        $this->assertEqualsCanonicalizing([$p, $k], array_intersect($ids($x->collection_list($this->o['owner'], 'park', 0)), [$p, $k, $u]), 'a park-mate');
        $this->assertSame([$k], array_values(array_intersect($ids($x->collection_list($this->o['kMate'], 'kingdom', 0)), [$p, $k, $u])), 'a kingdom-mate: the kingdom one, not the park one');
        $this->assertSame([$u], array_values(array_intersect($ids($x->collection_list(0, 'public', 0)), [$p, $k, $u])));
        $this->assertSame([], array_values(array_intersect($ids($x->collection_list($this->o['outsider'], 'park', 0)), [$p, $k, $u])));
    }

    public function testLimitsOfAHundredItemsAndFiftyCollections(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        $c = $this->mk($this->o['aMate']);
        $ids = [];
        for ($i = 0; $i < 100; $i++) {
            $ids[] = $this->pub();
        }
        $rows = array_map(static fn ($id) => ['game_id' => $id], $ids);
        $this->assertSame(0, $x->collection_items_save($this->o['aMate'], $c, $rows)['Status']);
        $this->assertSame(1, $x->collection_items_save($this->o['aMate'], $c, array_merge($rows, [['game_id' => $g]]))['Status'], 'the 101st');
        $this->assertSame(1, $x->collection_add($this->o['aMate'], $c, $g)['Status'], 'adding past the cap');
        for ($i = 1; $i < 50; $i++) {
            $this->mk($this->o['aMate'], 'BGLTEST c' . $i);
        }
        $this->assertSame(1, $x->collection_create($this->o['aMate'], 'BGLTEST one more', '')['Status']);
    }

    public function testDeleteAndAdminRemove(): void
    {
        $x = new Model_BattleGameX();
        $c = $this->mk($this->o['aMate']);
        $x->collection_visibility($this->o['aMate'], $c, 'public');
        $this->assertSame(3, $x->collection_remove($this->o['aMate'], $c)['Status'], 'the owner is not an admin');
        $this->assertSame(3, $x->collection_remove($this->o['outsider'], $c)['Status']);
        $this->assertSame(0, $x->collection_remove($this->o['admin'], $c)['Status']);
        $this->assertSame(1, $x->collection_get($this->o['outsider'], $c, null)['Status']);
        $this->assertSame(1, $x->collection_get($this->o['aMate'], $c, null)['Status'], 'not even the owner');
        $d = $this->mk($this->o['aMate']);
        $this->assertSame(0, $x->collection_delete($this->o['aMate'], $d)['Status']);
        $this->assertSame(1, $x->collection_get($this->o['aMate'], $d, null)['Status']);
        $this->assertSame([], array_values(array_intersect(array_column($x->collection_list($this->o['aMate'], 'mine', 0)['Collections'], 'id'), [$c, $d])));
    }

    public function testTheFeatureOffMakesEverythingInvisible(): void
    {
        BattleGameFeatures::allOff();
        $this->assertSame('', BattleGameFeatures::render('library_nav', ['uid' => 1]));
        $this->assertSame('', BattleGameFeatures::render('game_view_actions', ['game' => ['id' => 1], 'uid' => 1]));
    }

    private function page(string $route, string $param, int $uid, array $get = []): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGameX::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->BattleGameX = new Model_BattleGameX();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BglEnabled' => true, 'BglUid' => $uid, 'BattleGameCsrf' => str_repeat('c', 64)];
        $ctl->template = '';
        $saved = $_GET;
        $_GET = $get;
        try {
            $ctl->$route($param);
        } finally {
            $_GET = $saved;
        }
        extract($ctl->data);
        ob_start();
        include DIR_UI . 'template/default/' . $ctl->template;
        return [(string) ob_get_clean(), $ctl->data + ['template' => $ctl->template]];
    }

    public function testThePagesRenderEscapeAndHideWhatTheViewerCannotSee(): void
    {
        $x = new Model_BattleGameX();
        $c = $this->mk($this->o['aMate'], 'BGLTEST </script><script>alert(1)</script>', 'Mine');
        [$html, $d] = $this->page('collection', (string) $c, $this->o['aMate']);
        $this->assertSame('BattleGameX_collection.tpl', $d['template']);
        $this->assertStringNotContainsString('</script><script>alert', $html);
        $this->assertTrue($d['no_index'], 'a private collection is not indexed');
        $this->assertTrue($d['ColConfig']['initial']['collection']['can_edit']);
        $this->assertSame('BattleGameX_notfound.tpl', $this->page('collection', (string) $c, $this->o['outsider'])[1]['template']);
        $this->assertSame('BattleGameX_notfound.tpl', $this->page('collection', (string) $c, 0)[1]['template']);
        $this->assertSame('BattleGameX_notfound.tpl', $this->page('c', 'BAD', 0)[1]['template']);
        $this->assertSame(0, $x->collection_visibility($this->o['aMate'], $c, 'public')['Status']);
        $pub = $this->page('collection', (string) $c, 0);
        $this->assertSame('BattleGameX_collection.tpl', $pub[1]['template']);
        $this->assertArrayNotHasKey('no_index', $pub[1], 'a public collection by id may be indexed');
        $this->assertArrayNotHasKey('share_slug', $pub[1]['ColConfig']['initial']['collection']);
        $this->assertSame('', $pub[1]['ColConfig']['csrf'], 'signed out: no token');
        $slug = $x->collection_share_link($this->o['aMate'], $c, 'on')['Slug'];
        $bySlug = $this->page('c', $slug, 0);
        $this->assertSame('BattleGameX_collection.tpl', $bySlug[1]['template']);
        $this->assertTrue($bySlug[1]['no_index'], 'by link: never indexed');
        $this->assertSame('BattleGameX_collections.tpl', $this->page('collections', '', 0)[1]['template']);
        $this->assertSame('public', $this->page('collections', '', 0, ['tab' => 'mine'])[1]['ColConfig']['tab'], 'signed out falls back to the public tab');
        $this->assertSame('mine', $this->page('collections', '', $this->o['aMate'])[1]['ColConfig']['tab']);
    }

    public function testThePagesAreNotFoundWhenTheAdditionIsOff(): void
    {
        $c = $this->mk($this->o['aMate']);
        BattleGameFeatures::allOff();
        $this->assertSame('BattleGameX_notfound.tpl', $this->page('collections', '', $this->o['aMate'])[1]['template']);
        $this->assertSame('BattleGameX_notfound.tpl', $this->page('collection', (string) $c, $this->o['aMate'])[1]['template']);
    }

    public function testTheGameLinkAndTabLinkShowOnlyWhenOnAndSignedIn(): void
    {
        $g = $this->pub();
        $this->assertStringContainsString('BattleGameX/collections', BattleGameFeatures::render('library_nav', ['uid' => 0]));
        $this->assertStringContainsString('Add to collection', BattleGameFeatures::render('game_view_actions', ['game' => ['id' => $g], 'uid' => $this->o['aMate']]));
        $this->assertSame('', BattleGameFeatures::render('game_view_actions', ['game' => ['id' => $g], 'uid' => 0]));
    }

    /** Review M2: item notes are text others read on a shared collection: checked on save, and when sharing is raised or a link is made. */
    public function testItemNotesAreCheckedForProfanityOnASharedCollection(): void
    {
        $x = new Model_BattleGameX();
        $bad = ProfanityFilter::ERROR_MESSAGE;
        $g = $this->pub();
        $shared = $this->mk($this->o['aMate'], 'BGLTEST fine');
        $this->assertSame(0, $x->collection_visibility($this->o['aMate'], $shared, 'public')['Status']);
        $this->assertSame($bad, $x->collection_items_save($this->o['aMate'], $shared, [['game_id' => $g, 'note' => 'what the fuck']])['Error']);
        $private = $this->mk($this->o['aMate'], 'BGLTEST mine');
        $this->assertSame(0, $x->collection_items_save($this->o['aMate'], $private, [['game_id' => $g, 'note' => 'what the fuck']])['Status'], 'private notes are the owner\'s own');
        $this->assertSame($bad, $x->collection_visibility($this->o['aMate'], $private, 'public')['Error'], 'raising checks the stored notes');
        $this->assertSame($bad, $x->collection_share_link($this->o['aMate'], $private, 'on')['Error'], 'so does a share link');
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

    public function testTwoCollectionCreatesAtTheCapMinusOneCannotBothSucceed(): void
    {
        $uid = $this->o['aMate'];
        $now = date('Y-m-d H:i:s');
        for ($i = 1; $i < BattleGameCollection::MAX_COLLECTIONS; $i++) {
            $this->bglInsert('battlegame_collection', ['owner_mundane_id' => $uid, 'title' => 'BGLTEST c' . $i, 'description' => '', 'visibility' => 'private', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        }
        $res = $this->raceCalls([
            '(new BattleGameCollection())->create(' . $uid . ', "BGLTEST race 1", "")',
            '(new BattleGameCollection())->create(' . $uid . ', "BGLTEST race 2", "")',
        ]);
        $this->assertSame(1, count(array_filter($res, static fn ($r) => $r['Status'] === 0)), json_encode($res));
        $this->assertSame(BattleGameCollection::MAX_COLLECTIONS, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_collection WHERE owner_mundane_id = $uid AND status = 'active'"));
    }

    /** Two one-game adds racing at 99 items: the collection row lock makes the second count the first. */
    public function testTwoAddsToACollectionAtTheItemCapMinusOneCannotBothSucceed(): void
    {
        $uid = $this->o['aMate'];
        $c   = $this->mk($uid);
        $now = date('Y-m-d H:i:s');
        for ($i = 1; $i < BattleGameCollection::MAX_ITEMS; $i++) {
            // Not BGLTEST titles: a parallel suite's stray sweep must not thin the collection mid-race. Teardown removes them by id.
            $this->bglInsert('battlegame_collection_item', ['collection_id' => $c, 'battlegame_id' => $this->game($uid, [], ['title' => 'BGLRACE ' . $i]), 'sort' => $i, 'note' => '']);
        }
        $g1  = $this->game($uid, [], ['title' => 'BGLRACE a']);
        $g2  = $this->game($uid, [], ['title' => 'BGLRACE b']);
        $res = $this->raceCalls([
            '(new BattleGameCollection())->add(' . $uid . ', ' . $c . ', ' . $g1 . ')',
            '(new BattleGameCollection())->add(' . $uid . ', ' . $c . ', ' . $g2 . ')',
        ]);
        $this->assertSame(1, count(array_filter($res, static fn ($r) => $r['Status'] === 0)), json_encode($res));
        $this->assertSame(BattleGameCollection::MAX_ITEMS, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_collection_item WHERE collection_id = $c"));
    }
}
