<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'controller/controller.BattleGameXAjax.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** CA-09: who edits and reads a kit, limits, the home-park check on a game, the page. */
final class BattleGameXKitTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        BattleGameFeatures::override(['kit' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
        $parks = array_filter(array_map('intval', array_intersect_key($this->o, array_flip(['A', 'A2', 'B', 'XP']))));
        if ($parks) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_park_kit WHERE park_id IN (' . implode(',', $parks) . ')');
        }
        $this->tearDownBattleGameFieldFixture();
    }

    private function saveKit(int $uid, int $park, array $rows): array
    {
        return (new Model_BattleGameX())->kit_save($uid, $park, $rows);
    }

    private function page(string $param, int $uid): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGameX::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->BattleGameX = new Model_BattleGameX();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BglEnabled' => true, 'BglUid' => $uid, 'BattleGameCsrf' => str_repeat('c', 64)];
        $ctl->template = '';
        $ctl->kit($param);
        extract($ctl->data);
        ob_start();
        if ($ctl->template !== '') {
            include DIR_UI . 'template/default/' . $ctl->template;
        }
        return [(string) ob_get_clean(), $ctl->data + ['template' => $ctl->template]];
    }

    public function testOnlyAnOfficerOfTheParkEditsAndEveryoneSignedInReads(): void
    {
        $x = new Model_BattleGameX();
        $rows = [['kind' => 'flag', 'label' => 'Red flag', 'quantity' => 2, 'note' => 'in the shed'], ['kind' => 'ball', 'label' => 'Foam balls']];
        $this->assertSame(3, $this->saveKit($this->o['aMate'], $this->o['A'], $rows)['Status'], 'a player of the park is not an officer');
        $this->assertSame(3, $this->saveKit($this->o['outsider'], $this->o['A'], $rows)['Status']);
        $this->assertSame(3, $this->saveKit(0, $this->o['A'], $rows)['Status']);
        $this->assertSame(3, $this->saveKit($this->o['parkOfficer'], $this->o['A2'], $rows)['Status'], 'an officer of another park');
        $this->assertSame(1, $this->saveKit($this->o['parkOfficer'], 99999999, $rows)['Status']);
        $this->assertSame(0, $this->saveKit($this->o['parkOfficer'], $this->o['A'], $rows)['Status']);
        foreach (['aMate', 'outsider', 'owner'] as $who) {
            $r = $x->kit_get($this->o[$who], $this->o['A']);
            $this->assertSame(0, $r['Status'], $who);
            $this->assertCount(2, $r['Items']);
            $this->assertFalse($r['CanEdit'], $who);
        }
        $this->assertTrue($x->kit_get($this->o['parkOfficer'], $this->o['A'])['CanEdit']);
        $this->assertTrue($x->kit_get($this->o['kingOfficer'], $this->o['A'])['CanEdit'], 'a kingdom officer may sign players in at its parks');
        $this->assertSame(3, $x->kit_get(0, $this->o['A'])['Status'], 'signed out reads nothing');
        $this->assertSame(1, $x->kit_get($this->o['aMate'], 0)['Status']);
        $this->assertSame([], $x->kit_get($this->o['aMate'], $this->o['A2'])['Items'], 'another park has its own kit');
    }

    public function testASaveReplacesTheListAndRefusedSavesChangeNothing(): void
    {
        $u = $this->o['parkOfficer'];
        $this->assertSame(0, $this->saveKit($u, $this->o['A'], [['kind' => 'flag', 'label' => 'One'], ['kind' => 'bell', 'label' => 'Two']])['Status']);
        $this->assertSame(1, $this->saveKit($u, $this->o['A'], [['kind' => 'nope', 'label' => 'Bad']])['Status']);
        $this->assertSame(1, $this->saveKit($u, $this->o['A'], [['kind' => 'flag', 'label' => 'fuck this']])['Status'], 'the profanity filter');
        $x = new Model_BattleGameX();
        $this->assertSame(['One', 'Two'], array_column($x->kit_get($u, $this->o['A'])['Items'], 'label') === ['Two', 'One'] ? ['One', 'Two'] : array_column($x->kit_get($u, $this->o['A'])['Items'], 'label'), 'unchanged by refused saves');
        $this->assertSame(0, $this->saveKit($u, $this->o['A'], [['kind' => 'ball', 'label' => 'Balls']])['Status']);
        $this->assertSame(['Balls'], array_column($x->kit_get($u, $this->o['A'])['Items'], 'label'));
        $this->assertSame(0, $this->saveKit($u, $this->o['A'], [])['Status']);
        $this->assertSame([], $x->kit_get($u, $this->o['A'])['Items']);
        $by = (int) $this->pdo->query('SELECT COALESCE(MAX(updated_by), 0) FROM ' . DB_PREFIX . 'battlegame_park_kit WHERE park_id = ' . $this->o['A'])->fetchColumn();
        $this->assertSame(0, $by);
    }

    public function testTheSixtyFirstRowIsRefused(): void
    {
        $u = $this->o['parkOfficer'];
        $rows = array_map(static fn($i) => ['kind' => 'other', 'label' => 'Item ' . $i], range(1, 60));
        $this->assertSame(0, $this->saveKit($u, $this->o['A'], $rows)['Status']);
        $this->assertSame(1, $this->saveKit($u, $this->o['A'], array_merge($rows, [['kind' => 'other', 'label' => 'One more']]))['Status']);
        $this->assertCount(60, (new Model_BattleGameX())->kit_get($u, $this->o['A'])['Items']);
        $by = (int) $this->pdo->query('SELECT updated_by FROM ' . DB_PREFIX . 'battlegame_park_kit WHERE park_id = ' . $this->o['A'] . ' LIMIT 1')->fetchColumn();
        $this->assertSame($u, $by, 'who saved is recorded');
    }

    public function testTheGamePageSaysWhatToBringFromTheViewersHomeParkKit(): void
    {
        $g = $this->completeGame($this->o['owner'], ['team_count_max' => 2, 'players_max' => 20], ['visibility' => 'public']);
        $this->child('props', $g, ['kind' => 'flag', 'label' => 'Team <b>flag</b>', 'quantity' => 1, 'quantity_per' => 'team', 'required' => 1]);
        $this->child('props', $g, ['kind' => 'bell', 'label' => 'Bell', 'quantity' => 1, 'quantity_per' => 'game', 'required' => 1, 'substitute' => 'A shield']);
        $this->child('props', $g, ['kind' => 'timer', 'label' => 'Stopwatch', 'quantity' => 1, 'quantity_per' => 'game', 'required' => 0]);
        $game = (new BattleGame())->get($g, $this->o['aMate'])['Game'];
        $ctx = ['game' => $game, 'uid' => $this->o['aMate']];
        $this->assertSame('', BattleGameFeatures::render('game_view_props', $ctx), 'no kit listed: nothing to say');
        $this->assertSame(0, $this->saveKit($this->o['parkOfficer'], $this->o['A'], [['kind' => 'flag', 'label' => 'Flags', 'quantity' => 1]])['Status']);
        $html = BattleGameFeatures::render('game_view_props', $ctx);
        $this->assertStringContainsString('Bring', $html);
        $this->assertStringContainsString('need 2, the kit has 1', $html);
        $this->assertStringContainsString('Instead: A shield', $html);
        $this->assertStringNotContainsString('<b>', $html, 'labels are escaped');
        $this->assertStringNotContainsString('Stopwatch', $html, 'an optional prop is never listed');
        $this->assertSame(0, $this->saveKit($this->o['parkOfficer'], $this->o['A'], [['kind' => 'flag', 'label' => 'Flags', 'quantity' => 2], ['kind' => 'bell', 'label' => 'Bell', 'quantity' => 1]])['Status']);
        $this->assertStringContainsString('Your park can run this', BattleGameFeatures::render('game_view_props', $ctx));
        $this->assertSame('', BattleGameFeatures::render('game_view_props', ['game' => $game, 'uid' => 0]), 'signed out');
        $this->assertSame('', BattleGameFeatures::render('game_view_props', ['game' => $game, 'uid' => $this->o['homeless']]), 'no home park');
        // Another park's player sees their own park's kit (none).
        $this->assertSame('', BattleGameFeatures::render('game_view_props', ['game' => $game, 'uid' => $this->o['outsider']]));
        BattleGameFeatures::allOff();
        $this->assertSame('', BattleGameFeatures::render('game_view_props', $ctx));
    }

    public function testThePageIsForSignedInPlayersAndOffMeansNotFound(): void
    {
        $this->saveKit($this->o['parkOfficer'], $this->o['A'], [['kind' => 'flag', 'label' => 'Flag </script><script>alert(1)</script>', 'quantity' => 1]]);
        [$html, $d] = $this->page((string) $this->o['A'], $this->o['aMate']);
        $this->assertSame('BattleGameX_kit.tpl', $d['template']);
        $this->assertFalse($d['KitConfig']['canEdit']);
        $this->assertStringNotContainsString('</script><script>alert', $html);
        $this->assertTrue($d['no_index']);
        $this->assertCount(15, $d['KitConfig']['kinds']);
        $this->assertTrue($this->page((string) $this->o['A'], $this->o['parkOfficer'])[1]['KitConfig']['canEdit']);
        $this->assertSame('BattleGameX_notfound.tpl', $this->page('99999999', $this->o['aMate'])[1]['template']);
        BattleGameFeatures::allOff();
        $this->assertSame('BattleGameX_notfound.tpl', $this->page((string) $this->o['A'], $this->o['aMate'])[1]['template']);
    }

    /** Review M3: every signed-in user reads every park's kit, so a note gets the same word check as a label. */
    public function testAKitNoteIsCheckedForProfanity(): void
    {
        $r = $this->saveKit($this->o['parkOfficer'], $this->o['A'], [['kind' => 'flag', 'label' => 'Red flag', 'note' => 'what the fuck']]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame(ProfanityFilter::ERROR_MESSAGE, $r['Error']);
        $this->assertSame(0, $this->saveKit($this->o['parkOfficer'], $this->o['A'], [['kind' => 'flag', 'label' => 'Red flag', 'note' => 'in the shed']])['Status']);
    }
}
