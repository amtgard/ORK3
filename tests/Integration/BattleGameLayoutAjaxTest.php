<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGameAjax.php';
require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGame.php';

/** Phase 6, Task 6: the layout actions' wire bodies and the layout editor page. */
final class BattleGameLayoutAjaxTest extends TestCase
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

    private function body(string $method, array $post, int $uid, bool $withUid = true): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGameAjax::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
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

    private function makeLayout(int $game, ?int $field = null): int
    {
        $post = ['game_id' => (string) $game, 'name' => 'BGLTEST wire', 'kind' => 'site'];
        $post += $field === null ? ['grid' => json_encode(['w' => 10, 'h' => 8])] : ['base_field_id' => (string) $field];
        $b = $this->body('layoutCreateBody', $post, $this->o['owner']);
        $this->assertSame(0, $b['status'], json_encode($b));
        return $b['id'];
    }

    public function testCreateListAndSaveBodies(): void
    {
        $g = $this->completeGame($this->o['owner']);
        $f = $this->fieldRowInsert($this->o['owner']);
        $id = $this->makeLayout($g, $f);
        $list = $this->body('layoutListBody', ['game_id' => (string) $g], $this->o['owner'], false);
        $this->assertSame(0, $list['status']);
        $this->assertSame($id, $list['layouts'][0]['id']);
        $this->assertSame(1, $list['layouts'][0]['rev']);
        $doc = $list['layouts'][0]['doc'];
        $doc['layers'][2]['elements'][] = ['id' => 'm1', 'type' => 'reeve', 'shape' => ['kind' => 'point', 'x' => 3, 'y' => 3]];
        $r = $this->body('layoutSaveBody', ['id' => (string) $id, 'rev' => '1', 'doc' => json_encode($doc)], $this->o['owner']);
        $this->assertSame([0, 2], [$r['status'], $r['rev']], json_encode($r));
        $stale = $this->body('layoutSaveBody', ['id' => (string) $id, 'rev' => '1', 'doc' => json_encode($doc)], $this->o['owner']);
        $this->assertSame([1, true], [$stale['status'], $stale['stale']]);
        $bad = $doc;
        $bad['layers'][2]['elements'][0]['shape']['x'] = 99;
        $r = $this->body('layoutSaveBody', ['id' => (string) $id, 'rev' => '2', 'doc' => json_encode($bad)], $this->o['owner']);
        $this->assertSame(1, $r['status']);
        $this->assertNotEmpty($r['errors']);
        $big = $this->body('layoutSaveBody', ['id' => (string) $id, 'rev' => '2', 'doc' => str_repeat('x', 262200)], $this->o['owner']);
        $this->assertSame(1, $big['status']);
    }

    public function testRebasePreviewRenameReorderAckDeleteBodies(): void
    {
        $g = $this->completeGame($this->o['owner']);
        $a = $this->makeLayout($g);
        $b = $this->makeLayout($g);
        $this->assertSame(0, $this->body('layoutRenameBody', ['id' => (string) $a, 'name' => 'BGLTEST renamed'], $this->o['owner'])['status']);
        $this->assertSame(0, $this->body('layoutReorderBody', ['game_id' => (string) $g, 'ids' => json_encode([$b, $a])], $this->o['owner'])['status']);
        $this->assertSame(1, $this->body('layoutReorderBody', ['game_id' => (string) $g, 'ids' => 'nope'], $this->o['owner'])['status']);
        $this->assertSame(1, $this->body('layoutRebasePreviewBody', ['id' => (string) $a, 'version' => '2'], $this->o['owner'])['status'], 'a free grid has no base');
        $this->assertSame(1, $this->body('layoutAckBody', ['id' => (string) $a, 'rule' => 'no_siege', 'ack' => '1'], $this->o['owner'])['status']);
        $this->assertSame(1, $this->body('layoutDismissRebaseBody', ['id' => (string) $a], $this->o['owner'])['status'], 'no base, so nothing to dismiss');
        $this->assertSame(0, $this->body('layoutDeleteBody', ['id' => (string) $a], $this->o['owner'])['status']);
    }

    public function testHiddenAndMissingGamesAnswerAlike(): void
    {
        $g = $this->completeGame($this->o['owner']);
        $missing = $this->body('layoutListBody', ['game_id' => '99999999'], $this->o['aMate'], false);
        $hidden = $this->body('layoutListBody', ['game_id' => (string) $g], $this->o['aMate'], false);
        $this->assertSame(['status' => 1, 'error' => 'Game not found.'], $missing);
        $this->assertSame(json_encode($missing), json_encode($hidden));
        $this->assertSame(json_encode($missing), json_encode($this->body('layoutListBody', ['game_id' => (string) $g], 0, false)));
        $this->assertSame(json_encode($missing), json_encode($this->body('layoutListBody', ['slug' => 'zzzzzzzzzzzzzzzz'], 0, false)));
    }

    public function testASlugOpensTheListSignedOut(): void
    {
        $slug = 'abcdefghij012345';
        $g = $this->completeGame($this->o['owner'], [], ['share_slug' => $slug]);
        $this->makeLayout($g);
        $r = $this->body('layoutListBody', ['slug' => $slug], 0, false);
        $this->assertSame(0, $r['status'], json_encode($r));
        $this->assertCount(1, $r['layouts']);
    }

    public function testAnotherPlayerCannotSaveMyLayout(): void
    {
        $g = $this->completeGame($this->o['owner'], ['visibility' => 'public']);
        $id = $this->makeLayout($g);
        $doc = $this->body('layoutListBody', ['game_id' => (string) $g], $this->o['owner'], false)['layouts'][0]['doc'];
        $r = $this->body('layoutSaveBody', ['id' => (string) $id, 'rev' => '1', 'doc' => json_encode($doc)], $this->o['outsider']);
        $this->assertSame(3, $r['status'], 'they can see the game, so the answer is "not allowed"');
        $hiddenGame = $this->completeGame($this->o['owner']);
        $hid = $this->makeLayout($hiddenGame);
        $r = $this->body('layoutSaveBody', ['id' => (string) $hid, 'rev' => '1', 'doc' => json_encode($doc)], $this->o['outsider']);
        $this->assertSame(['status' => 1, 'error' => 'Layout not found.'], $r);
        $r = $this->body('layoutSaveBody', ['id' => '99999999', 'rev' => '1', 'doc' => json_encode($doc)], $this->o['outsider']);
        $this->assertSame(['status' => 1, 'error' => 'Layout not found.'], $r);
    }

    public function testFieldRulesBodyReportsRealLayoutCounts(): void
    {
        $g = $this->completeGame($this->o['owner'], ['siege' => 'required']);
        $f = $this->fieldRowInsert($this->o['owner']);
        $this->makeLayout($g, $f);
        $r = $this->body('fieldRulesBody', ['id' => (string) $f, 'rules' => json_encode([['rule' => 'no_siege']])], $this->o['owner']);
        $this->assertSame([0, 1, 1], [$r['status'], $r['layouts_affected'], $r['new_conflicts']], json_encode($r));
    }

    // ------------------------------------------------------------------ page

    private function page(string $param, int $uid): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGame::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BattleGameCsrf' => str_repeat('c', 64), 'BglEnabled' => true];
        $ctl->template = '';
        $ctl->layout($param);
        $data = $ctl->data;
        extract($data);
        ob_start();
        include DIR_UI . 'template/default/' . $ctl->template;
        return [(string) ob_get_clean(), $data];
    }

    public function testLayoutPageIsForTheOwnerAndCarriesTheGameContext(): void
    {
        $g = $this->completeGame($this->o['owner'], ['visibility' => 'public']);
        $team = $this->child('teams', $g, ['name' => 'BGLTEST <red>']);
        $f = $this->fieldRowInsert($this->o['owner']);
        $this->assertSame(0, (new BattleGameField())->setRules($f, $this->o['owner'], [['rule' => 'no_siege']])['Status']);
        $id = $this->makeLayout($g, $f);
        [$html, $data] = $this->page((string) $id, $this->o['owner']);
        $this->assertStringContainsString('data-mode="layout"', $html);
        $c = $data['BglConfig'];
        $this->assertSame('layout', $c['mode']);
        $this->assertSame($id, $c['layout']['id']);
        $this->assertSame([$team], array_column($c['game']['teams'], 'id'));
        $this->assertSame('no_siege', $c['site']['rules'][0]['rule']);
        $this->assertArrayHasKey('suitability', $c['game']);
        $this->assertStringNotContainsString('<red>', substr($html, (int) strpos($html, 'window.BglConfig'), 200000));
        // Anyone else, even a viewer of the public game, is told the same thing as for a missing layout.
        $this->assertStringContainsString('Layout not found.', $this->page((string) $id, $this->o['outsider'])[0]);
        $this->assertStringContainsString('Layout not found.', $this->page('99999999', $this->o['owner'])[0]);
    }
}
