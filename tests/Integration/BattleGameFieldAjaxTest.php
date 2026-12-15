<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGameAjax.php';
require_once DIR_UI . 'model/model.BattleGame.php';

/** Phase 5, Task 5: the field actions' wire bodies, driven through the controller's private *Body() methods. */
final class BattleGameFieldAjaxTest extends TestCase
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

    private function body(string $method, array $post, int $uid, bool $withUid = false): array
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

    private function create(int $uid, string $doc = 'field-valid-rect'): int
    {
        $b = $this->body('fieldCreateBody', ['owner_type' => 'player', 'owner_id' => (string) $uid, 'meta' => json_encode($this->fieldMeta()), 'doc' => $this->mapRaw($doc)], $uid, true);
        $this->assertSame(0, $b['status'], json_encode($b));
        $this->trackField($b['id']);
        return $b['id'];
    }

    public function testCreateAndGetBodies(): void
    {
        $id = $this->create($this->o['owner']);
        $b = $this->body('fieldGetBody', ['id' => (string) $id], $this->o['owner']);
        $this->assertSame(0, $b['status']);
        $this->assertSame($id, $b['field']['id']);
        $this->assertTrue($b['field']['can_manage']);
        $this->assertArrayHasKey('share_url', $b['field'], 'managers get share_url, never the bare slug');
        $this->assertNull($b['field']['share_url']);
        $this->assertArrayNotHasKey('share_slug', $b['field']);
        $this->assertSame(20, $b['field']['doc']['grid']['w']);
    }

    public function testHiddenAndMissingBodiesAreIdentical(): void
    {
        $id = $this->create($this->o['owner']);
        $missing = $this->body('fieldGetBody', ['id' => '99999999'], $this->o['aMate']);
        $hidden = $this->body('fieldGetBody', ['id' => (string) $id], $this->o['aMate']);
        $this->assertSame(['status' => 1, 'error' => 'Field not found.'], $missing);
        $this->assertSame(json_encode($missing), json_encode($hidden));
        $this->assertSame(json_encode($missing), json_encode($this->body('fieldGetBody', ['id' => (string) $id], 0)));
        $this->assertSame(json_encode($missing), json_encode($this->body('fieldGetBody', ['slug' => 'zzzzzzzzzzzzzzzz'], 0)), 'a guessed slug');
        $this->assertSame(json_encode($missing), json_encode($this->body('fieldGetBody', ['slug' => 'not a slug'], 0)));
    }

    public function testShareLinkBodyAndGetBySlug(): void
    {
        $id = $this->create($this->o['owner']);
        $on = $this->body('fieldShareLinkBody', ['id' => (string) $id, 'mode' => 'on'], $this->o['owner'], true);
        $this->assertSame(0, $on['status'], json_encode($on));
        $this->assertStringContainsString('BattleGame/f/', $on['share_url']);
        $this->assertArrayNotHasKey('slug', $on);
        $slug = $this->fieldRow($id)['share_slug'];
        $b = $this->body('fieldGetBody', ['slug' => $slug], 0);
        $this->assertSame(0, $b['status'], 'a link holder, signed out');
        $this->assertFalse($b['field']['can_manage']);
        $this->assertArrayNotHasKey('share_url', $b['field']);
        $off = $this->body('fieldShareLinkBody', ['id' => (string) $id, 'mode' => 'off'], $this->o['owner'], true);
        $this->assertNull($off['share_url']);
        $this->assertSame('Field not found.', $this->body('fieldGetBody', ['slug' => $slug], 0)['error']);
    }

    public function testSaveBodyRefusesAnOversizeDrawingBeforeDecodingAndKeepsTheField(): void
    {
        $id = $this->create($this->o['owner']);
        $before = $this->fieldRow($id);
        $over = '{"schema":1,"pad":"' . str_repeat('x', 262200) . '"}';
        $b = $this->body('fieldSaveBody', ['id' => (string) $id, 'rev' => '1', 'doc' => $over, 'note' => ''], $this->o['owner'], true);
        $this->assertSame([1, 'That drawing is too large to save.'], [$b['status'], $b['error']]);
        $this->assertSame($before, $this->fieldRow($id), 'the domain was not reached');
        // Within the cap, a refusal lists the problems; a stale save says so.
        $bad = $this->body('fieldSaveBody', ['id' => (string) $id, 'rev' => '1', 'doc' => $this->mapRaw('field-err-bad-grid'), 'note' => ''], $this->o['owner'], true);
        $this->assertSame([1, ['bad_grid grid']], [$bad['status'], $bad['errors']]);
        $ok = $this->body('fieldSaveBody', ['id' => (string) $id, 'rev' => '1', 'doc' => $this->mapRaw('field-valid-l-shape'), 'note' => 'L'], $this->o['owner'], true);
        $this->assertSame([0, 1, 2, false, []], [$ok['status'], $ok['version'], $ok['rev'], $ok['created'], $ok['warnings']], json_encode($ok));
        $again = $this->body('fieldSaveBody', ['id' => (string) $id, 'rev' => '1', 'doc' => $this->mapRaw(), 'note' => ''], $this->o['owner'], true);
        $this->assertSame([1, true], [$again['status'], $again['stale']], 'posting the revision that was already used is stale');
        $stale = $this->body('fieldSaveBody', ['id' => (string) $id, 'rev' => '7', 'doc' => $this->mapRaw(), 'note' => ''], $this->o['owner'], true);
        $this->assertSame([1, true], [$stale['status'], $stale['stale']]);
    }

    public function testCreateBodyChecksMetaAndTheDocCap(): void
    {
        $o = $this->o['owner'];
        $b = $this->body('fieldCreateBody', ['owner_type' => 'player', 'owner_id' => (string) $o, 'meta' => '{"name":""}', 'doc' => $this->mapRaw()], $o, true);
        $this->assertSame(['status' => 1, 'error' => 'Please fix the highlighted fields.', 'errors' => ['name' => 'Give the field a name.']], $b);
        $b = $this->body('fieldCreateBody', ['owner_type' => 'player', 'owner_id' => (string) $o, 'meta' => str_repeat('x', 20000), 'doc' => $this->mapRaw()], $o, true);
        $this->assertSame(1, $b['status']);
        $b = $this->body('fieldCreateBody', ['owner_type' => 'player', 'owner_id' => (string) $o, 'meta' => 'not json', 'doc' => $this->mapRaw()], $o, true);
        $this->assertSame('Bad request.', $b['error']);
        $b = $this->body('fieldCreateBody', ['owner_type' => 'park', 'owner_id' => (string) $this->o['A'], 'meta' => json_encode($this->fieldMeta()), 'doc' => $this->mapRaw()], $o, true);
        $this->assertSame(3, $b['status'], 'a player who is not an officer cannot make a park field');
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_field WHERE created_by = $o"));
    }

    public function testListBodyShapeAndPaging(): void
    {
        $this->fieldRowInsert($this->o['owner'], ['visibility' => 'public', 'name' => 'BGLTEST list one']);
        $b = $this->body('fieldListBody', ['scope' => 'public', 'q' => 'BGLTEST list', 'page' => '1'], 0);
        $this->assertSame(0, $b['status']);
        $this->assertSame(1, $b['total']);
        $this->assertSame(['id', 'name', 'owner_label', 'owner_type', 'grid', 'playable_sqft', 'visibility', 'version', 'updated_at', 'is_mine', 'url'], array_keys($b['rows'][0]));
        $this->assertSame(['w' => 20, 'h' => 14], $b['rows'][0]['grid']);
        $this->assertSame(4000, $b['rows'][0]['playable_sqft']);
        $this->assertSame(0, $this->body('fieldListBody', ['scope' => 'mine'], 0)['total'], 'signed out has no mine');
        $this->assertSame(0, $this->body('fieldListBody', ['page' => 'abc', 'scope' => 'bogus'], $this->o['aMate'])['status']);
    }

    public function testMetaAndRulesBodies(): void
    {
        $id = $this->create($this->o['owner']);
        $m = $this->body('fieldMetaBody', ['id' => (string) $id, 'meta' => json_encode(array_merge($this->fieldMeta('BGLTEST renamed'), ['address' => '1 Main']))], $this->o['owner'], true);
        $this->assertSame(['status' => 0], $m);
        $r = $this->body('fieldRulesBody', ['id' => (string) $id, 'rules' => json_encode([['rule' => 'max_players', 'value_int' => 40, 'note' => 'Fire code']])], $this->o['owner'], true);
        $this->assertSame([0, 0, 0], [$r['status'], $r['layouts_affected'], $r['new_conflicts']]);
        $this->assertSame('max_players', $r['rules'][0]['rule']);
        $bad = $this->body('fieldRulesBody', ['id' => (string) $id, 'rules' => '[{"rule":"nope"}]'], $this->o['owner'], true);
        $this->assertSame('Pick a rule from the list.', $bad['errors']['rules.0.rule']);
        $this->assertSame('Bad request.', $this->body('fieldRulesBody', ['id' => (string) $id, 'rules' => '{'], $this->o['owner'], true)['error']);
    }

    public function testActivityBodyTakesASubject(): void
    {
        $id = $this->create($this->o['owner']);
        $b = $this->body('activityBody', ['id' => (string) $id, 'subject' => 'field'], $this->o['owner'], true);
        $this->assertSame(0, $b['status']);
        $this->assertSame('create', $b['rows'][0]['action']);
        $this->assertSame('Battle game not found.', $this->body('activityBody', ['id' => (string) $id], $this->o['owner'], true)['error'], 'the same id as a game finds no game');
    }
}
