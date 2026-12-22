<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGameAjax.php';
require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGame.php';

/** Phase 7, Task 3: adopting a layout onto the caller's own field (BattleGameLayout::adopt) and the copy options it needs. */
final class BattleGameAdoptTest extends TestCase
{
    use BattleGameFieldFixture;

    private const HELD = "This game is on hold. It can't be copied until the hold is released.";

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

    private function l(): BattleGameLayout
    {
        return new BattleGameLayout();
    }

    private function row(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'battlegame_layout WHERE layout_id = ?');
        $st->execute([$id]);
        return array_map(static fn ($v) => $v === null ? null : (string) $v, $st->fetch(PDO::FETCH_ASSOC) ?: []);
    }

    private function docOf(int $id): array
    {
        return json_decode($this->row($id)['doc'], true);
    }

    private function scalar(string $sql, array $args = []): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return (int) $st->fetchColumn();
    }

    /**
     * A public game by the owner with a team, its objective and one layout drawn on the owner's rect field (20 x 14, playable x 2..17, y 2..11).
     * Markers: m1 team_start (4,4) of the team, m2 capture_point (9,6) of the objective, m3 reeve (6,8). Footprint box 6 x 5 at (4,4).
     *
     * @return array{game: int, layout: int, team: int, objective: int, field: int}
     */
    private function source(array $core = ['visibility' => 'public']): array
    {
        $g = $this->completeGame($this->o['owner'], $core);
        $team = $this->child('teams', $g, ['sort' => 0]);
        $obj = (int) $this->pdo->query('SELECT objective_id FROM ' . DB_PREFIX . 'battlegame_objective WHERE battlegame_id = ' . $g)->fetchColumn();
        $f = $this->fieldRowInsert($this->o['owner']);
        $made = $this->l()->create($g, $this->o['owner'], 'BGLTEST source', 'site', $f, null, null);
        $this->assertSame(0, $made['Status'], json_encode($made));
        $doc = $this->docOf($made['Id']);
        $doc['layers'][2]['elements'] = [
            ['id' => 'm1', 'type' => 'team_start', 'team_id' => $team, 'shape' => ['kind' => 'point', 'x' => 4, 'y' => 4]],
            ['id' => 'm2', 'type' => 'capture_point', 'objective_id' => $obj, 'shape' => ['kind' => 'point', 'x' => 9, 'y' => 6]],
            ['id' => 'm3', 'type' => 'reeve', 'shape' => ['kind' => 'point', 'x' => 6, 'y' => 8]],
        ];
        $saved = $this->l()->saveDoc($made['Id'], $this->o['owner'], json_encode($doc), 1);
        $this->assertSame(0, $saved['Status'], json_encode($saved));
        return ['game' => $g, 'layout' => $made['Id'], 'team' => $team, 'objective' => $obj, 'field' => $f];
    }

    /** The adopter's field: the L shape (24 x 16): playable y 2..5 x 2..21 and y 6..13 x 2..9; no-go "Parking lot" at y 14..15, x 0..5. */
    private function lField(int $uid): int
    {
        return $this->fieldRowInsert($uid, ['grid_w' => 24, 'grid_h' => 16], 'field-valid-l-shape');
    }

    private function t(int $dx, int $dy, int $rot = 0, bool $mirror = false): array
    {
        return ['rot' => $rot, 'mirror' => $mirror, 'dx' => $dx, 'dy' => $dy];
    }

    private function adopt(array $s, int $uid, int $field, array $t, array $tray = [], array $acks = [], ?int $layout = null): array
    {
        return $this->l()->adopt($s['game'], $layout ?? $s['layout'], $uid, $field, $t, $tray, null, $acks);
    }

    private function trackCopy(array $r): void
    {
        if (($r['Status'] ?? 1) === 0 && !empty($r['Copied'])) {
            $this->trackGame((int) $r['GameId']);
        }
    }

    private function markerIds(array $doc): array
    {
        return array_map(static fn ($e) => $e['id'], $doc['layers'][2]['elements']);
    }

    /** Review gatekeeper-04: only a public field's name goes into the layout name; the game's wider audience never sees a park-only name. */
    public function testAdoptedLayoutNamesOnlyUsePublicFieldNames(): void
    {
        $s = $this->source();
        $park = $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST Dex backyard 14 Elm', 'visibility' => 'park', 'scope_park_id' => $this->o['A']], 'field-valid-l-shape');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_field SET grid_w = 24, grid_h = 16 WHERE field_id = $park");
        $r = $this->adopt($s, $this->o['owner'], $park, $this->t(4, 4));
        $this->trackCopy($r);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame($s['game'], $r['GameId'], 'the owner adds it to their own public game');
        $this->assertSame('At my field', $this->row($r['LayoutId'])['name']);
        $names = array_column($this->l()->listForGame($s['game'], (new BattleGame())->viewer($this->o['outsider']))['Layouts'], 'name');
        $this->assertNotContains('BGLTEST Dex backyard 14 Elm', $names);
        $this->assertStringNotContainsString('Dex backyard', json_encode((new BattleGame())->get($s['game'], $this->o['outsider'])['Game']['layouts_summary'] ?? []));
        // A public field keeps its own name.
        $pub = $this->lField($this->o['owner']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_field SET visibility = 'public', name = 'BGLTEST Public Meadow' WHERE field_id = $pub");
        $r2 = $this->adopt($s, $this->o['owner'], $pub, $this->t(4, 4));
        $this->assertSame(0, $r2['Status'], json_encode($r2));
        $this->assertSame('BGLTEST Public Meadow', $this->row($r2['LayoutId'])['name']);
    }

    public function testAdoptingAnotherPlayersGameMakesAPrivateCopyWithOnePlacedLayout(): void
    {
        $s = $this->source();
        $mine = $this->lField($this->o['aMate']);
        $r = $this->adopt($s, $this->o['aMate'], $mine, $this->t(4, 4));
        $this->trackCopy($r);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertTrue($r['Copied']);
        $this->assertNotSame($s['game'], $r['GameId']);
        $this->assertSame([], $r['Dropped']);
        $copy = $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $r['GameId'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('private', $copy['visibility']);
        $this->assertSame($this->o['aMate'], (int) $copy['owner_mundane_id']);
        $this->assertSame($s['game'], (int) $copy['parent_id']);
        $this->assertSame(1, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ?', [$r['GameId']]), 'exactly one layout');
        $this->assertSame(1, (int) $copy['layout_count']);
        $row = $this->row($r['LayoutId']);
        $this->assertSame((string) $mine, $row['base_field_id']);
        $this->assertSame('site', $row['kind']);
        $doc = json_decode($row['doc'], true);
        // Identity placement at the original offset: the markers are where they were.
        $by = [];
        foreach ($doc['layers'][2]['elements'] as $e) {
            $by[$e['id']] = $e;
        }
        $this->assertSame([4, 4], [$by['m1']['shape']['x'], $by['m1']['shape']['y']]);
        $this->assertSame([9, 6], [$by['m2']['shape']['x'], $by['m2']['shape']['y']]);
        // References point at the copy's own rows.
        $this->assertSame($r['Maps']['team'][$s['team']], $by['m1']['team_id']);
        $this->assertNotSame($s['team'], $by['m1']['team_id']);
        $this->assertSame($r['Maps']['objective'][$s['objective']], $by['m2']['objective_id']);
        $this->assertSame(['team' => $copy['battlegame_id'] ? 1 : 0], ['team' => $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_team WHERE battlegame_id = ? AND team_id = ?', [$r['GameId'], $by['m1']['team_id']])]);
        // The original keeps its own layout and is untouched.
        $this->assertSame(1, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ?', [$s['game']]));
        $this->assertSame((string) $s['team'], (string) $this->docOf($s['layout'])['layers'][2]['elements'][0]['team_id']);
    }

    public function testAPlacedLayoutMatchesTheTransformOutput(): void
    {
        $s = $this->source();
        $mine = $this->lField($this->o['aMate']);
        $t = $this->t(10, 7, 90, true);
        $r = $this->adopt($s, $this->o['aMate'], $mine, $t);
        $this->trackCopy($r);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $expect = BattleGameMap::place($this->docOf($s['layout']), $t, ['w' => 24, 'h' => 16], ['field_id' => $mine, 'version' => 1]);
        $got = $this->docOf($r['LayoutId']);
        $coords = static fn (array $d) => array_map(static fn ($e) => [$e['id'], $e['shape']['x'], $e['shape']['y']], $d['layers'][2]['elements']);
        $kept = array_diff($this->markerIds($expect['doc']), $r['Dropped']);
        $this->assertSame(array_values($kept), $this->markerIds($got));
        $this->assertEquals(
            array_values(array_filter($coords($expect['doc']), static fn ($c) => in_array($c[0], $kept, true))),
            $coords($got)
        );
    }

    public function testAdoptingMyOwnGameAddsALayoutAndCopiesNothing(): void
    {
        $s = $this->source();
        $other = $this->fieldRowInsert($this->o['owner'], [], 'field-valid-rect');
        $games = $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame WHERE owner_mundane_id = ?', [$this->o['owner']]);
        $r = $this->adopt($s, $this->o['owner'], $other, $this->t(4, 4));
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertFalse($r['Copied']);
        $this->assertSame($s['game'], $r['GameId']);
        $this->assertSame($games, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame WHERE owner_mundane_id = ?', [$this->o['owner']]));
        $this->assertSame(2, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ?', [$s['game']]));
        $this->assertSame(2, (int) $this->pdo->query('SELECT layout_count FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $s['game'])->fetchColumn());
        // Same game: the references stay as they are.
        $this->assertSame($s['team'], $this->docOf($r['LayoutId'])['layers'][2]['elements'][0]['team_id']);
        $this->assertSame([$s['team'] => $s['team']], $r['Maps']['team']);
    }

    /** Review phase 7 M6: the layout's own name is public with a shared game, so it must not carry a private field's name. */
    public function testTheAutomaticLayoutNameNeverLeaksAPrivateFieldsName(): void
    {
        $s = $this->source();
        $private = $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST 14 Oak Street backyard', 'visibility' => 'private'], 'field-valid-rect');
        $r = $this->adopt($s, $this->o['owner'], $private, $this->t(4, 4));
        $this->assertSame(0, $r['Status'], json_encode($r));
        $name = $this->row($r['LayoutId'])['name'];
        $this->assertStringNotContainsString('Oak Street', $name);
        $this->assertSame('At my field', $name);
        $public = $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST Mill Park meadow', 'visibility' => 'public'], 'field-valid-rect');
        $r2 = $this->adopt($s, $this->o['owner'], $public, $this->t(4, 4));
        $this->assertSame(0, $r2['Status'], json_encode($r2));
        $this->assertSame('BGLTEST Mill Park meadow', $this->row($r2['LayoutId'])['name'], 'a shared field keeps its name on the layout');
    }

    public function testNotFoundForWhatTheCallerCannotSee(): void
    {
        $private = $this->source(['visibility' => 'private']);
        $public = $this->source();
        $mine = $this->lField($this->o['aMate']);
        $theirs = $this->fieldRowInsert($this->o['owner']);   // private field of someone else
        foreach ([
            'a game I cannot view' => $this->adopt($private, $this->o['aMate'], $mine, $this->t(4, 4)),
            'a field I cannot view' => $this->adopt($public, $this->o['aMate'], $theirs, $this->t(4, 4)),
            'a layout of another game' => $this->adopt($public, $this->o['aMate'], $mine, $this->t(4, 4), [], [], $private['layout']),
            'no layout' => $this->adopt($public, $this->o['aMate'], $mine, $this->t(4, 4), [], [], 999999999),
        ] as $what => $r) {
            $this->assertSame([1, 'Not found.'], [$r['Status'], $r['Error']], $what);
        }
        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame WHERE owner_mundane_id = ?', [$this->o['aMate']]), 'nothing was copied');
        $anon = $this->adopt($public, 0, $mine, $this->t(4, 4));
        $this->assertSame(3, $anon['Status']);
    }

    public function testAForgedTransformThatLandsInNoGoStoresTheLayoutWithoutThoseMarkers(): void
    {
        $s = $this->source();
        $mine = $this->lField($this->o['aMate']);
        // Box (6 x 5) at (0, 11): m1 -> (0, 11) off the playable area, m2 -> (5, 13) fine, m3 -> (2, 15) inside the Parking lot.
        $r = $this->adopt($s, $this->o['aMate'], $mine, $this->t(0, 11));
        $this->trackCopy($r);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertEqualsCanonicalizing(['m1', 'm3'], $r['Dropped']);
        $doc = $this->docOf($r['LayoutId']);
        $this->assertSame(['m2'], $this->markerIds($doc));
        $this->assertSame('1', $this->row($r['LayoutId'])['needs_review'], 'dropping something flags the layout for review');
    }

    public function testAForgedOffsetOutsideTheGridIsRefusedAndNothingIsCopied(): void
    {
        $s = $this->source();
        $mine = $this->lField($this->o['aMate']);
        foreach ([$this->t(22, 4), $this->t(-1, 4), $this->t(4, 15)] as $t) {
            $r = $this->adopt($s, $this->o['aMate'], $mine, $t);
            $this->assertSame(1, $r['Status'], json_encode($t));
        }
        $bad = $this->adopt($s, $this->o['aMate'], $mine, ['rot' => 45, 'mirror' => false, 'dx' => 0, 'dy' => 0]);
        $this->assertSame(1, $bad['Status']);
        $str = $this->adopt($s, $this->o['aMate'], $mine, ['rot' => 0, 'mirror' => 'yes', 'dx' => 4, 'dy' => 4]);
        $this->assertSame(1, $str['Status']);
        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame WHERE owner_mundane_id = ?', [$this->o['aMate']]), 'the failed adoption left no copy');
    }

    public function testAGameWithSixLayoutsRefusesAnotherAndLeavesNoCopy(): void
    {
        $s = $this->source();
        $f2 = $this->fieldRowInsert($this->o['owner']);
        for ($i = 1; $i < 6; $i++) {
            $this->assertSame(0, $this->l()->create($s['game'], $this->o['owner'], 'BGLTEST extra ' . $i, 'site', $f2, null, null)['Status']);
        }
        $games = $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame');
        $r = $this->adopt($s, $this->o['owner'], $f2, $this->t(4, 4));
        $this->assertSame([1, 'A game can have up to 6 maps.'], [$r['Status'], $r['Error']]);
        $this->assertSame($games, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame'), 'no copy is made');
        $this->assertSame(6, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ?', [$s['game']]));
    }

    public function testCopyOptionsWithLayoutsFalseCopiesNoneAndAPlainCopyCopiesAll(): void
    {
        $s = $this->source();
        $bare = (new BattleGame())->copy($s['game'], $this->o['aMate'], null, ['with_layouts' => false]);
        $this->assertSame(0, $bare['Status'], json_encode($bare));
        $this->trackGame($bare['Id']);
        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ?', [$bare['Id']]));
        $this->assertArrayHasKey($s['team'], $bare['Maps']['team']);
        $plain = (new BattleGame())->copy($s['game'], $this->o['aMate']);
        $this->assertSame(0, $plain['Status']);
        $this->trackGame($plain['Id']);
        $this->assertSame(1, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ?', [$plain['Id']]));
    }

    public function testAHeldGameIsRefusedLikeACopy(): void
    {
        $s = $this->source();
        $this->pdo->exec("UPDATE " . DB_PREFIX . "battlegame SET visibility = 'private', hold_by = {$this->o['admin']}, hold_level = 'admin', hold_at = NOW(), hold_reason = 'BGLTEST' WHERE battlegame_id = " . $s['game']);
        $mine = $this->lField($this->o['admin']);
        $r = $this->adopt($s, $this->o['admin'], $mine, $this->t(4, 4));
        $this->assertSame([3, self::HELD], [$r['Status'], $r['Error']]);
        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame WHERE owner_mundane_id = ?', [$this->o['admin']]));
    }

    private function conflictSetup(): array
    {
        $s = $this->source(['visibility' => 'public', 'projectiles' => 'required']);
        $mine = $this->lField($this->o['aMate']);
        $rules = (new BattleGameField())->setRules($mine, $this->o['aMate'], [['rule' => 'no_projectiles']]);
        $this->assertSame(0, $rules['Status'], json_encode($rules));
        return [$s, $mine];
    }

    public function testAnotherAuthorsAcksAreNeverCarriedAndConflictsDoNotBlock(): void
    {
        [$s, $mine] = $this->conflictSetup();
        // The original author acknowledged a conflict of their own on their layout.
        $this->pdo->exec("UPDATE " . DB_PREFIX . "battlegame_layout SET acks = '[{\"rule\":\"no_projectiles\",\"sig\":\"|\",\"by\":{$this->o['owner']},\"at\":\"2026-01-01 00:00:00\"}]' WHERE layout_id = " . $s['layout']);
        $r = $this->adopt($s, $this->o['aMate'], $mine, $this->t(4, 4));
        $this->trackCopy($r);
        $this->assertSame(0, $r['Status'], 'a conflict never blocks adoption: ' . json_encode($r));
        $row = $this->row($r['LayoutId']);
        $this->assertSame('[]', $row['acks']);
        $this->assertSame('1', $row['needs_review']);
        $this->assertSame('no_projectiles', $r['Conflicts'][0]['rule']);
    }

    public function testTheCallersOwnAckForACurrentConflictIsStored(): void
    {
        [$s, $mine] = $this->conflictSetup();
        $r = $this->adopt($s, $this->o['aMate'], $mine, $this->t(4, 4), [], ['no_projectiles', 'not_a_rule']);
        $this->trackCopy($r);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $acks = json_decode($this->row($r['LayoutId'])['acks'], true);
        $this->assertSame(['no_projectiles'], array_column($acks, 'rule'));
        $this->assertSame($this->o['aMate'], (int) $acks[0]['by']);
        $this->assertSame('0', $this->row($r['LayoutId'])['needs_review'], 'everything acknowledged, nothing dropped');
    }

    public function testTheTrayLeavesTheChosenElementsOutWithTheirLabels(): void
    {
        $s = $this->source();
        $doc = $this->docOf($s['layout']);
        $doc['labels'][] = ['id' => 'l1', 'text' => 'Reeve here', 'attach' => 'm3', 'offset' => [1.0, 0.0], 'size' => 's', 'rot' => 0];
        $this->assertSame(0, $this->l()->saveDoc($s['layout'], $this->o['owner'], json_encode($doc), 2)['Status']);
        $mine = $this->lField($this->o['aMate']);
        $r = $this->adopt($s, $this->o['aMate'], $mine, $this->t(4, 4), ['m3', 'nope']);
        $this->trackCopy($r);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $got = $this->docOf($r['LayoutId']);
        $this->assertSame(['m1', 'm2'], $this->markerIds($got));
        $this->assertSame([], $got['labels']);
        $this->assertSame([], $r['Dropped'], 'the tray is the caller\'s choice, not a drop');
    }

    public function testTheAjaxBodyAnswersInSnakeCaseWithObjectMapsAndRejectsBadJson(): void
    {
        $s = $this->source();
        $mine = $this->lField($this->o['aMate']);
        $call = function (array $post, int $uid): array {
            $ctl = (new ReflectionClass(Controller_BattleGameAjax::class))->newInstanceWithoutConstructor();
            $ctl->BattleGame = new Model_BattleGame();
            $ctl->session = (object) ['user_id' => $uid];
            $m = new ReflectionMethod(Controller_BattleGameAjax::class, 'layoutAdoptBody');
            $m->setAccessible(true);
            $saved = $_POST;
            $_POST = $post;
            try {
                return $m->invoke($ctl, $uid);
            } finally {
                $_POST = $saved;
            }
        };
        $post = ['game_id' => (string) $s['game'], 'layout_id' => (string) $s['layout'], 'field_id' => (string) $mine,
            'transform' => json_encode($this->t(4, 4)), 'tray' => '[]', 'acks' => '[]'];
        $b = $call($post, $this->o['aMate']);
        $this->assertSame(0, $b['status'], json_encode($b));
        if ($b['copied']) {
            $this->trackGame($b['game_id']);
        }
        $this->assertTrue($b['copied']);
        $this->assertIsObject($b['maps']['team']);
        $this->assertSame([], $b['dropped']);
        $bad = $call(['transform' => '{nope'] + $post, $this->o['aMate']);
        $this->assertSame(1, $bad['status']);
        $dec = $call(['transform' => json_encode(['rot' => 0, 'mirror' => false, 'dx' => '4', 'dy' => 4])] + $post, $this->o['aMate']);
        $this->assertSame(1, $dec['status'], 'numbers must be numbers');
    }

    private function fitPage(int $gameId, int $uid, array $get = []): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGame::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BattleGameCsrf' => str_repeat('c', 64), 'BglEnabled' => true];
        $ctl->template = '';
        $saved = $_GET;
        $_GET = $get;
        try {
            $ctl->fit((string) $gameId);
        } finally {
            $_GET = $saved;
        }
        $data = $ctl->data;
        extract($data);
        ob_start();
        include DIR_UI . 'template/default/' . $ctl->template;
        return [(string) ob_get_clean(), $data];
    }

    public function testTheFitPageCarriesTheMapsTheGameAndNothingPrivate(): void
    {
        $s = $this->source();
        $this->pdo->exec("UPDATE " . DB_PREFIX . "battlegame SET title = 'BGLTEST <b>bold</b>' WHERE battlegame_id = " . $s['game']);
        $this->pdo->exec("UPDATE " . DB_PREFIX . "battlegame_layout SET acks = '[{\"rule\":\"no_siege\",\"sig\":\"|\",\"by\":1,\"at\":\"x\"}]' WHERE layout_id = " . $s['layout']);
        $this->assertSame(0, (new BattleGameField())->setRules($s['field'], $this->o['owner'], [['rule' => 'no_siege']])['Status']);
        $this->pdo->exec("UPDATE " . DB_PREFIX . "battlegame_field SET visibility = 'public' WHERE field_id = " . $s['field']);
        [$html, $data] = $this->fitPage($s['game'], $this->o['aMate'], ['field' => '12']);
        $this->assertStringContainsString('id="bgf-root"', $html);
        $this->assertStringContainsString('battlegame-fit.js', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html, 'the title is escaped inside the JSON');
        $c = $data['BglConfig'];
        $this->assertSame($s['game'], $c['game']['id']);
        $this->assertSame([$s['layout']], array_column($c['layouts'], 'id'));
        $this->assertSame([], $c['layouts'][0]['acks'], 'another author\'s acknowledgements are not sent');
        $this->assertSame('no_siege', $c['layouts'][0]['base_rules'][0]['rule']);
        $this->assertSame([$s['team']], array_column($c['game']['teams'], 'id'));
        $this->assertSame(12, $c['preselect']['field_id']);
        $this->assertTrue($data['no_index']);
        $this->assertArrayHasKey('props', $c['game']['fit']);
    }

    public function testTheFitPageHidesABaseTheViewerCannotSeeAndRefusesWhatItShould(): void
    {
        $s = $this->source();
        [, $data] = $this->fitPage($s['game'], $this->o['aMate']);
        $l = $data['BglConfig']['layouts'][0];
        $this->assertNull($l['base_rules']);
        $this->assertArrayNotHasKey('name', $l['base']);
        $private = $this->source(['visibility' => 'private']);
        $this->assertStringContainsString('Battle game not found.', $this->fitPage($private['game'], $this->o['aMate'])[0]);
        $none = $this->completeGame($this->o['owner'], ['visibility' => 'public']);
        $this->assertStringContainsString('This game has no maps, so there is nothing to check', $this->fitPage($none, $this->o['aMate'])[0]);
    }
}
