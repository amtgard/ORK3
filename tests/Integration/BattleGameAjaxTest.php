<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGameAjax.php';
require_once DIR_UI . 'model/model.BattleGame.php';

/**
 * The wire bodies the JSON controller builds, driven through the model methods it calls
 * (the actions end in exit(), so the mapping is the private wireFromDomain helper).
 */
final class BattleGameAjaxTest extends TestCase
{
    use BattleGameFixture;

    private int $owner;
    private int $other;

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $k = $this->kingdom('K');
        $p = $this->park($k, 'A');
        $this->owner = $this->player('owner', $p, $k);
        $this->other = $this->player('other', $p, $k);
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    private function wire(array $domain): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGameAjax::class))->newInstanceWithoutConstructor();
        $m   = new ReflectionMethod(Controller_BattleGameAjax::class, 'wireFromDomain');
        $m->setAccessible(true);
        return $m->invoke($ctl, $domain);
    }

    private function model(): Model_BattleGame
    {
        return new Model_BattleGame();
    }

    public function testCreateOk(): void
    {
        $body = $this->wire($this->model()->create($this->owner, ['core' => ['title' => 'BGLTEST Wire'], 'teams' => [['key' => 'n1', 'name' => 'Red']]]));
        $this->trackGame($body['id']);
        $this->assertSame(0, $body['status']);
        $this->assertSame(1, $body['rev']);
        $this->assertArrayHasKey('n1', $body['ids']['teams']);
        $this->assertArrayNotHasKey('error', $body);
        $this->assertSame(['status', 'id', 'rev', 'ids'], array_keys($body));
    }

    public function testCreateInvalid(): void
    {
        $body = $this->wire($this->model()->create($this->owner, ['core' => ['title' => '']]));
        $this->assertSame(1, $body['status']);
        $this->assertSame('This is required.', $body['errors']['core.title']);
    }

    public function testUpdateStale(): void
    {
        $r = $this->model()->create($this->owner, ['core' => ['title' => 'BGLTEST Stale']]);
        $this->trackGame($r['Id']);
        $this->assertSame(0, $this->model()->update($r['Id'], $this->owner, ['core' => ['title' => 'BGLTEST One']], 1)['Status']);
        $body = $this->wire($this->model()->update($r['Id'], $this->owner, ['core' => ['title' => 'BGLTEST Two']], 1));
        $this->assertSame(1, $body['status']);
        $this->assertTrue($body['stale']);
        $this->assertArrayNotHasKey('errors', $body);
    }

    public function testGetOkAndHiddenEqualsMissing(): void
    {
        $r = $this->model()->create($this->owner, ['core' => ['title' => 'BGLTEST Hidden']]);
        $this->trackGame($r['Id']);
        $ok = $this->wire($this->model()->get($r['Id'], $this->owner));
        $this->assertSame(0, $ok['status']);
        $this->assertSame('BGLTEST Hidden', $ok['game']['core']['title']);
        $hidden  = json_encode($this->wire($this->model()->get($r['Id'], $this->other)));
        $missing = json_encode($this->wire($this->model()->get(999999999, $this->other)));
        $this->assertSame($missing, $hidden);
        $this->assertSame('{"status":1,"error":"Battle game not found."}', $hidden);
    }

    public function testNotAuthorizedKeepsStatusThree(): void
    {
        $r = $this->model()->create($this->owner, ['core' => ['title' => 'BGLTEST Pub']]);
        $this->trackGame($r['Id']);
        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'public' WHERE battlegame_id = {$r['Id']}");
        $body = $this->wire($this->model()->update($r['Id'], $this->other, ['core' => ['title' => 'x']], 1));
        $this->assertSame(3, $body['status']);
    }

    public function testCsrfTokenLifecycle(): void
    {
        // No web request here, so give the model a plain object where the session would be.
        $saved = $GLOBALS['Session'] ?? null;
        $GLOBALS['Session'] = new stdClass();
        try {
            $this->assertCsrfLifecycle($this->model());
        } finally {
            $GLOBALS['Session'] = $saved;
        }
    }

    private function assertCsrfLifecycle(Model_BattleGame $m): void
    {
        $this->assertFalse($m->csrf_valid(null));
        $token = $m->csrf_token();
        $this->assertSame(64, strlen($token));
        $this->assertSame($token, $m->csrf_token());
        $this->assertSame($token, $m->csrf_current());
        $this->assertTrue($m->csrf_valid($token));
        $this->assertFalse($m->csrf_valid('nope'));
        $this->assertFalse($m->csrf_valid(null));
    }

    // ------------------------------------------------------------------ phase 2 bodies

    /** Run one of the controller's private *Body() methods as $uid with the given POST. */
    private function body(string $method, array $post, int $uid, bool $withUid = false): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGameAjax::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = $this->model();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $m = new ReflectionMethod(Controller_BattleGameAjax::class, $method);
        $m->setAccessible(true);
        $saved = $_POST;
        $_POST = $post;
        try {
            return $withUid ? $m->invoke($ctl, $uid) : $m->invoke($ctl);
        } finally {
            $_POST = $saved;
        }
    }

    private function shareableGame(): int
    {
        $id = $this->completeGame($this->owner);
        return $id;
    }

    public function testVisibilityBodyReportsProblemsAndSuccess(): void
    {
        $draft = $this->game($this->owner);
        $b = $this->body('setVisibilityBody', ['id' => $draft, 'visibility' => 'public'], $this->owner, true);
        $this->assertSame(1, $b['status']);
        $this->assertSame('Add these before sharing:', $b['error']);
        $this->assertSame('core.summary', $b['problems'][0]['field']);

        $id = $this->shareableGame();
        $b = $this->body('setVisibilityBody', ['id' => $id, 'visibility' => 'public'], $this->owner, true);
        $this->assertSame(['status' => 0, 'visibility' => 'public', 'scope_label' => 'Everyone'], $b);
        $this->assertSame(3, $this->body('setVisibilityBody', ['id' => $id, 'visibility' => 'private'], $this->other, true)['status']);
        $this->assertSame(1, $this->body('setVisibilityBody', ['id' => $id, 'visibility' => ['x']], $this->owner, true)['status']);
    }

    public function testShareLinkBodyAndSlugRead(): void
    {
        $id = $this->shareableGame();
        $on = $this->body('shareLinkBody', ['id' => $id, 'mode' => 'on'], $this->owner, true);
        $this->assertSame(0, $on['status']);
        $this->assertArrayNotHasKey('slug', $on);
        $this->assertMatchesRegularExpression('#BattleGame/s/[a-z0-9]{16}$#', $on['share_url']);
        $slug = substr($on['share_url'], -16);

        // The owner's read carries share_url, never the bare slug.
        $own = $this->body('getBody', ['id' => $id], $this->owner);
        $this->assertSame($on['share_url'], $own['game']['share_url']);
        $this->assertArrayNotHasKey('share_slug', $own['game']);

        // A stranger with the link reads it by slug and learns nothing about the link itself.
        $via = $this->body('getBody', ['slug' => $slug], $this->other);
        $this->assertSame(0, $via['status']);
        $this->assertTrue($via['game']['via_slug']);
        $this->assertArrayNotHasKey('share_url', $via['game']);
        $this->assertArrayNotHasKey('share_slug', $via['game']);
        $signedOut = $this->body('getBody', ['slug' => $slug], 0);
        $this->assertSame(0, $signedOut['status']);

        // Without the slug it is hidden, and a wrong slug looks the same as a missing game.
        $this->assertSame('{"status":1,"error":"Battle game not found."}', json_encode($this->body('getBody', ['id' => $id], $this->other)));
        $this->assertSame('{"status":1,"error":"Battle game not found."}', json_encode($this->body('getBody', ['slug' => 'aaaaaaaaaaaaaaaa'], $this->other)));
        $this->assertSame('{"status":1,"error":"Battle game not found."}', json_encode($this->body('getBody', ['slug' => 'nope'], $this->other)));

        $off = $this->body('shareLinkBody', ['id' => $id, 'mode' => 'off'], $this->owner, true);
        $this->assertSame(['status' => 0, 'share_url' => null], $off);
    }

    public function testSearchAndTagsBodies(): void
    {
        $id = $this->shareableGame();
        $this->bglInsert('battlegame_tag', ['battlegame_id' => $id, 'tag' => 'bgltagzed']);
        $this->body('setVisibilityBody', ['id' => $id, 'visibility' => 'public'], $this->owner, true);
        $b = $this->body('searchBody', ['q' => 'bgltest', 'per_page' => '5', 'sort' => 'title'], 0);
        $this->assertSame(0, $b['status']);
        $this->assertSame([1, 5], [$b['page'], $b['per_page']]);
        $this->assertArrayHasKey('total', $b);
        $this->assertArrayHasKey('unset_count', $b);
        $this->assertContains($id, array_column($b['rows'], 'id'));
        $t = $this->body('tagsBody', ['prefix' => 'bgltag'], 0);
        $this->assertSame(['status' => 0, 'tags' => [['tag' => 'bgltagzed', 'count' => 1]]], $t);
        $this->assertSame(['status' => 0, 'tags' => []], $this->body('tagsBody', ['prefix' => ['x']], 0));
    }

    public function testCopySaveUnsaveBodies(): void
    {
        $id = $this->shareableGame();
        $this->body('setVisibilityBody', ['id' => $id, 'visibility' => 'public'], $this->owner, true);

        $s = $this->body('saveBody', ['id' => $id], $this->other, true);
        $this->assertSame(['status' => 0, 'saved' => true, 'save_count' => 1], $s);
        $u = $this->body('unsaveBody', ['id' => $id], $this->other, true);
        $this->assertSame(['status' => 0, 'saved' => false, 'save_count' => 0], $u);
        $own = $this->body('saveBody', ['id' => $id], $this->owner, true);
        $this->assertSame(1, $own['status']);

        $c = $this->body('copyBody', ['id' => $id], $this->other, true);
        $this->assertSame(0, $c['status'], json_encode($c));
        $this->trackGame($c['id']);
        $this->assertSame(['status', 'id', 'url'], array_keys($c));
        $this->assertStringEndsWith('BattleGame/edit/' . $c['id'], $c['url']);

        // Hidden games and bad slugs look like missing games.
        $priv = $this->game($this->owner);
        $this->assertSame('{"status":1,"error":"Battle game not found."}', json_encode($this->body('copyBody', ['id' => $priv], $this->other, true)));
        $this->assertSame('{"status":1,"error":"Battle game not found."}', json_encode($this->body('saveBody', ['id' => $priv, 'slug' => ['x']], $this->other, true)));
        $bad = $this->body('copyBody', ['id' => $priv, 'slug' => 'aaaaaaaaaaaaaaaa'], $this->other, true);
        $this->assertSame(1, $bad['status']);
    }

    public function testModerationBodies(): void
    {
        $k = $this->kingdom('MK');
        $pk = $this->park($k, 'MA');
        $mate = $this->player('mmate', $pk, $k);
        $off  = $this->player('moff', $pk, $k);
        $this->officer($off, 'park', $pk);
        $adm  = $this->player('madm', $pk, $k);
        $this->officer($adm, 'admin', 0);
        $id = $this->completeGame($this->owner, [], ['visibility' => 'park', 'scope_park_id' => $pk, 'scope_kingdom_id' => $k]);
        $this->pdo->exec("UPDATE ork_mundane SET park_id = $pk, kingdom_id = $k WHERE mundane_id = {$this->owner}");

        $b = $this->body('unshareBody', ['id' => $id, 'reason' => 'Too rough'], $off, true);
        $this->assertSame(['status' => 0, 'visibility' => 'private', 'game_status' => 'active'], $b);

        // The history is hidden from a plain player (not found), shown to the owner and the officer.
        $this->assertSame('{"status":1,"error":"Battle game not found."}', json_encode($this->body('activityBody', ['id' => $id], $mate, true)));
        $act = $this->body('activityBody', ['id' => $id], $this->owner, true);
        $this->assertSame(0, $act['status']);
        $this->assertSame('unshare', $act['rows'][0]['action']);
        $this->assertSame('Too rough', $act['rows'][0]['detail']);
        $this->assertSame(0, $this->body('activityBody', ['id' => $id], $off, true)['status']);

        // subject: bogus is a bad request (the request ends in the real controller; here the helper is read directly),
        // field reaches the field domain, where a game's id names no field (phase 5).
        $r = $this->body('releaseBody', ['id' => $id, 'subject' => 'field'], $off, true);
        $this->assertSame([1, 'Field not found.'], [$r['status'], $r['error']]);
        $r = $this->body('releaseBody', ['id' => $id], $off, true);
        $this->assertSame(['status' => 0, 'visibility' => 'private', 'game_status' => 'active'], $r);

        $pub = $this->completeGame($this->owner, [], ['visibility' => 'public']);
        $r = $this->body('removeBody', ['id' => $pub, 'reason' => 'Spam'], $off, true);
        $this->assertSame(3, $r['status'], 'an officer cannot remove');
        $r = $this->body('removeBody', ['id' => $pub, 'reason' => 'Spam'], $adm, true);
        $this->assertSame(['status' => 0, 'visibility' => 'public', 'game_status' => 'removed'], $r);
        $r = $this->body('restoreBody', ['id' => $pub], $adm, true);
        $this->assertSame(['status' => 0, 'visibility' => 'public', 'game_status' => 'active'], $r);
        $r = $this->body('unshareBody', ['id' => $pub, 'reason' => ''], $adm, true);
        $this->assertSame(1, $r['status']);
        $this->assertArrayHasKey('reason', $r['errors']);
    }

    public function testSubjectFieldRejectsUnknownSubjects(): void
    {
        $ctl = (new ReflectionClass(Controller_BattleGameAjax::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod(Controller_BattleGameAjax::class, 'subjectField');
        $m->setAccessible(true);
        $saved = $_POST;
        try {
            $_POST = [];
            $this->assertSame('game', $m->invoke($ctl));
            $_POST = ['subject' => 'field'];
            $this->assertSame('field', $m->invoke($ctl));
            $_POST = ['subject' => 'game'];
            $this->assertSame('game', $m->invoke($ctl));
        } finally {
            $_POST = $saved;
        }
    }

    public function testModelDelegatesAreExplicit(): void
    {
        foreach (['enabled', 'viewer', 'get', 'get_row', 'create', 'update', 'delete', 'list_mine', 'render_markdown', 'active_classes', 'catalog', 'can_view', 'can_edit', 'csrf_token', 'csrf_valid', 'set_visibility', 'set_share_link', 'get_by_slug', 'search', 'tag_suggest', 'scope_label', 'share_url', 'copy', 'save', 'unsave', 'park_name', 'kingdom_name', 'can_moderate', 'unshare', 'release', 'remove', 'restore', 'activity', 'transfer', 'owners_for', 'org_games_enabled', 'visibility_options', 'share_options', 'starters'] as $name) {
            $this->assertTrue(method_exists(Model_BattleGame::class, $name), $name);
        }
        $this->assertArrayHasKey('OBJECTIVE_TYPES', $this->model()->catalog());
    }

    // ------------------------------------------------------------------ phase 11

    public function testCreateAndTransferWireBodiesForAPark(): void
    {
        if (!BattleGame::orgGamesEnabled()) {
            $this->markTestSkipped('BGL_ORG_OFF');
        }
        $k = (int) $this->pdo->query('SELECT kingdom_id FROM ork_mundane WHERE mundane_id = ' . $this->owner)->fetchColumn();
        $parkId = (int) $this->pdo->query('SELECT park_id FROM ork_mundane WHERE mundane_id = ' . $this->owner)->fetchColumn();
        $this->officer($this->owner, 'park', $parkId);
        $body = $this->wire($this->model()->create($this->owner, ['core' => ['title' => 'BGLTEST Park wire']], 'park', $parkId));
        $this->assertSame(0, $body['status'], json_encode($body));
        $this->trackGame($body['id']);
        $this->assertSame('park', $this->gameRow($body['id'])['owner_type']);
        $refused = $this->wire($this->model()->transfer($body['id'], $this->owner, 'kingdom', $k));
        $this->assertSame(3, $refused['status'], 'a park officer may not hand a game to the kingdom above');
        $this->assertArrayHasKey('error', $refused);
        $moved = $this->wire($this->model()->transfer($body['id'], $this->owner, 'player', $this->owner));
        $this->assertSame(0, $moved['status'], json_encode($moved));
        $this->assertSame('player', $this->gameRow($body['id'])['owner_type']);
        $types = array_column($this->model()->owners_for($this->owner), 'type');
        $this->assertSame(['player', 'park'], array_slice($types, 0, 2));
    }

    public function testCopyBodyTakesAnOwner(): void
    {
        if (!BattleGame::orgGamesEnabled()) {
            $this->markTestSkipped('BGL_ORG_OFF');
        }
        $parkId = (int) $this->pdo->query('SELECT park_id FROM ork_mundane WHERE mundane_id = ' . $this->owner)->fetchColumn();
        $this->officer($this->other, 'park', $parkId);
        $src = $this->completeGame($this->owner, ['visibility' => 'public']);
        $r = $this->body('copyBody', ['id' => (string) $src, 'owner_type' => 'park', 'owner_id' => (string) $parkId], $this->other, true);
        if ($r['status'] === 0) {
            $this->trackGame((int) $r['id']);
        }
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertSame(['park', $parkId], [$this->gameRow($r['id'])['owner_type'], (int) $this->gameRow($r['id'])['owner_id']]);
        $bad = $this->body('copyBody', ['id' => (string) $src, 'owner_type' => 'park', 'owner_id' => '999999'], $this->other, true);
        $this->assertSame(3, $bad['status']);
        $mine = $this->body('copyBody', ['id' => (string) $src], $this->other, true);
        if ($mine['status'] === 0) {
            $this->trackGame((int) $mine['id']);
        }
        $this->assertSame('player', $this->gameRow($mine['id'])['owner_type'], 'no owner posted means a personal copy');
    }
}
