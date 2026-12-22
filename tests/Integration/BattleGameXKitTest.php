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
        $rows = array_map(static fn ($i) => ['kind' => 'other', 'label' => 'Item ' . $i], range(1, 60));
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

    /** Review gatekeeper-11: notes are for the park's own players and its officers; everyone else gets the items without them. */
    public function testNotesAreOnlyForThePlayersAndOfficersOfThePark(): void
    {
        $rows = [['kind' => 'flag', 'label' => 'Red flag', 'quantity' => 2, 'note' => 'in the shed behind the pavilion']];
        $this->assertSame(0, $this->saveKit($this->o['parkOfficer'], $this->o['A'], $rows)['Status']);
        $x = new Model_BattleGameX();
        foreach (['aMate' => true, 'parkOfficer' => true, 'kingOfficer' => true, 'outsider' => false] as $who => $sees) {
            $r = $x->kit_get($this->o[$who], $this->o['A']);
            $this->assertSame(0, $r['Status'], $who);
            $this->assertCount(1, $r['Items'], $who . ' still sees the items');
            $this->assertSame('Red flag', $r['Items'][0]['label']);
            $this->assertSame(2, $r['Items'][0]['quantity']);
            $this->assertSame($sees ? 'in the shed behind the pavilion' : '', $r['Items'][0]['note'], $who);
            $this->assertSame($sees, $r['NotesVisible'], $who);
        }
    }

    /** Review gatekeeper-13: the second of two officers saving from the same starting list is told, and the first list stays. */
    public function testASaveFromAStaleListIsRefused(): void
    {
        $u = $this->o['parkOfficer'];
        $kit = new BattleGameKit();
        $t0 = $kit->get($u, $this->o['A'])['Token'];
        $this->assertSame('none', $t0);
        $a = $kit->save($u, $this->o['A'], [['kind' => 'flag', 'label' => 'First']], $t0);
        $this->assertSame(0, $a['Status']);
        $this->assertNotSame('none', $a['Token']);
        $b = $kit->save($u, $this->o['A'], [['kind' => 'flag', 'label' => 'Second']], $t0);
        $this->assertSame(1, $b['Status']);
        $this->assertTrue($b['Stale']);
        $this->assertSame(['First'], array_column($kit->get($u, $this->o['A'])['Items'], 'label'));
        $this->assertSame($a['Token'], $kit->get($u, $this->o['A'])['Token'], 'a refused save changes nothing');
        $c = $kit->save($u, $this->o['A'], [['kind' => 'flag', 'label' => 'Second']], $a['Token']);
        $this->assertSame(0, $c['Status']);
        $this->assertNotSame($a['Token'], $c['Token']);
        $this->assertSame(0, $kit->save($u, $this->o['A'], [['kind' => 'flag', 'label' => 'Third']])['Status'], 'no token: unchecked, as before');
        $this->assertSame(0, $kit->save($u, $this->o['A'], [], $kit->get($u, $this->o['A'])['Token'])['Status']);
        $this->assertSame('none', $kit->get($u, $this->o['A'])['Token'], 'an emptied kit is back to none');
    }

    /** Review head-reeve-11: the check counts per-player props against the game's derived totals, and says how many players the kit covers. */
    public function testTheCheckUsesTheDerivedTotalsAndSaysHowManyThePropsCover(): void
    {
        $this->assertSame(0, $this->saveKit($this->o['parkOfficer'], $this->o['A'], [['kind' => 'team_marker', 'label' => 'Sashes', 'quantity' => 24]])['Status']);
        $g = $this->completeGame($this->o['owner'], ['team_count_min' => 2, 'team_count_max' => 2, 'players_min' => 10, 'players_max' => 20, 'count_basis' => 'per_team'], ['visibility' => 'public', 'total_min' => 20, 'total_max' => 40]);
        $this->child('props', $g, ['kind' => 'team_marker', 'label' => 'Sash', 'quantity' => 1, 'quantity_per' => 'player', 'required' => 1]);
        $game = (new BattleGame())->get($g, $this->o['aMate'])['Game'];
        $this->assertSame(20, $game['totals']['min'], 'ten a side, two sides');
        $this->assertSame(40, $game['totals']['max']);
        $r = (new BattleGameKit())->check($this->o['aMate'], $game);
        $this->assertTrue($r['ok'], '20 players need 20 sashes, the kit has 24: ok at the smallest size');
        $this->assertSame(24, $r['enough_for']);
        $this->assertNull($r['headcount']);
        $today = (new BattleGameKit())->check($this->o['aMate'], $game, 30);
        $this->assertFalse($today['ok'], '30 sashes needed today, 24 in the kit');
        $this->assertSame(30, $today['headcount']);
        $this->assertSame(30, $today['missing'][0]['need']);
        $this->assertTrue((new BattleGameKit())->check($this->o['aMate'], $game, 12)['ok']);
    }

    /** Review head-reeve-11 (display half): the game page says how many players the kit covers, and never promises a game it cannot fill. */
    public function testTheGamePageSaysEnoughForUpToNAndNoLongerPromisesTheFullGame(): void
    {
        $this->assertSame(0, $this->saveKit($this->o['parkOfficer'], $this->o['A'], [['kind' => 'team_marker', 'label' => 'Sashes', 'quantity' => 24]])['Status']);
        $g = $this->completeGame($this->o['owner'], ['team_count_min' => 2, 'team_count_max' => 2, 'players_min' => 10, 'players_max' => 20, 'count_basis' => 'per_team'], ['visibility' => 'public', 'total_min' => 20, 'total_max' => 40]);
        $this->child('props', $g, ['kind' => 'team_marker', 'label' => 'Sash', 'quantity' => 1, 'quantity_per' => 'player', 'required' => 1]);
        $ctx = ['game' => (new BattleGame())->get($g, $this->o['aMate'])['Game'], 'uid' => $this->o['aMate']];
        $html = BattleGameFeatures::render('game_view_props', $ctx);
        $this->assertStringContainsString('Enough for up to 24 players', $html);
        $this->assertStringContainsString('This game takes up to 40.', $html);
        $this->assertStringNotContainsString('Your park can run this', $html, '24 sashes do not run a 40-player game');
        $this->assertStringNotContainsString('Bring', $html, 'the smallest game is covered');

        // Enough for the biggest game: the promise is back, with the number under it.
        $this->assertSame(0, $this->saveKit($this->o['parkOfficer'], $this->o['A'], [['kind' => 'team_marker', 'label' => 'Sashes', 'quantity' => 50]])['Status']);
        $html = BattleGameFeatures::render('game_view_props', $ctx);
        $this->assertStringContainsString('Your park can run this', $html);
        $this->assertStringContainsString('Enough for up to 50 players.', $html);
        $this->assertStringNotContainsString('This game takes up to', $html);

        // Short even for the smallest game: a bring list, and the kit's limit as a note.
        $this->assertSame(0, $this->saveKit($this->o['parkOfficer'], $this->o['A'], [['kind' => 'team_marker', 'label' => 'Sashes', 'quantity' => 12]])['Status']);
        $html = BattleGameFeatures::render('game_view_props', $ctx);
        $this->assertStringContainsString('<strong>Bring</strong>', $html);
        $this->assertStringContainsString('The kit has enough for up to 12 players. This game takes up to 40.', $html);
        $this->assertStringNotContainsString('Your park can run this', $html);
    }

    /** Review head-reeve-11: a kit that nothing in the game depends on the headcount for keeps the plain promise and no number. */
    public function testAKitWithNoHeadcountLimitSaysNoNumber(): void
    {
        $this->assertSame(0, $this->saveKit($this->o['parkOfficer'], $this->o['A'], [['kind' => 'bell', 'label' => 'Bell', 'quantity' => 1]])['Status']);
        $g = $this->completeGame($this->o['owner'], ['team_count_max' => 2, 'players_max' => 20], ['visibility' => 'public']);
        $this->child('props', $g, ['kind' => 'bell', 'label' => 'Bell', 'quantity' => 1, 'quantity_per' => 'game', 'required' => 1]);
        $ctx = ['game' => (new BattleGame())->get($g, $this->o['aMate'])['Game'], 'uid' => $this->o['aMate']];
        $this->assertNull((new BattleGameKit())->check($this->o['aMate'], $ctx['game'])['enough_for']);
        $html = BattleGameFeatures::render('game_view_props', $ctx);
        $this->assertStringContainsString('Your park can run this', $html);
        $this->assertStringNotContainsString('Enough for up to', $html);
    }

    /** Review gatekeeper-13: the page's token reaches BattleGameKit::save through the ajax controller and the model, and Stale comes back on the wire. */
    public function testTheKitTokenIsForwardedThroughTheControllerAndModel(): void
    {
        $u = $this->o['parkOfficer'];
        $x = new Model_BattleGameX();
        $t0 = $x->kit_get($u, $this->o['A'])['Token'];
        $first = $x->kit_save($u, $this->o['A'], [['kind' => 'flag', 'label' => 'First']], $t0);
        $this->assertSame(0, $first['Status']);
        $stale = $x->kit_save($u, $this->o['A'], [['kind' => 'flag', 'label' => 'Second']], $t0);
        $this->assertSame(1, $stale['Status']);
        $this->assertTrue($stale['Stale']);
        $this->assertSame(['First'], array_column($x->kit_get($u, $this->o['A'])['Items'], 'label'));

        $ctl = (new ReflectionClass(Controller_BattleGameXAjax::class))->newInstanceWithoutConstructor();
        $wire = new ReflectionMethod(Controller_BattleGameXAjax::class, 'wireFromDomain');
        $wire->setAccessible(true);
        $body = $wire->invoke($ctl, $stale);
        $this->assertSame(1, $body['status']);
        $this->assertTrue($body['stale']);
        $this->assertSame($first['Token'], $wire->invoke($ctl, $first)['token'], 'the new token goes back to the page');

        $field = new ReflectionMethod(Controller_BattleGameXAjax::class, 'tokenField');
        $field->setAccessible(true);
        $saved = $_POST;
        try {
            $_POST = ['token' => $t0];
            $this->assertSame($t0, $field->invoke($ctl));
            $_POST = ['token' => ''];
            $this->assertNull($field->invoke($ctl), 'an empty token is no token: unchecked');
            $_POST = ['token' => ['x']];
            $this->assertNull($field->invoke($ctl), 'a non-string token is ignored');
            $_POST = [];
            $this->assertNull($field->invoke($ctl));
        } finally {
            $_POST = $saved;
        }
        $src = (string) file_get_contents(DIR_UI . 'controller/controller.BattleGameXAjax.php');
        $this->assertMatchesRegularExpression('/kit_save\(\$uid, [^;]*\$this->tokenField\(\)\)/', $src, 'kit_save forwards the posted token');
    }
}
