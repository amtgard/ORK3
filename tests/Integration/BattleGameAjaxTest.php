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

    public function testModelDelegatesAreExplicit(): void
    {
        foreach (['enabled', 'viewer', 'get', 'get_row', 'create', 'update', 'delete', 'list_mine', 'render_markdown', 'active_classes', 'catalog', 'can_view', 'can_edit', 'csrf_token', 'csrf_valid'] as $name) {
            $this->assertTrue(method_exists(Model_BattleGame::class, $name), $name);
        }
        $this->assertArrayHasKey('OBJECTIVE_TYPES', $this->model()->catalog());
    }
}
