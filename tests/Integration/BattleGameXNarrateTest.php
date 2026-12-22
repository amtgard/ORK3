<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'controller/controller.BattleGameXAjax.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** CA-02: the pitch table, who may read and write it, the slots. */
final class BattleGameXNarrateTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        BattleGameFeatures::override(['narrate' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
        if (!empty($this->fx['game'])) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_pitch WHERE battlegame_id IN (' . implode(',', array_map('intval', $this->fx['game'])) . ')');
        }
        $this->tearDownBattleGameFieldFixture();
    }

    private function full(int $owner, array $sql = []): int
    {
        $g = $this->completeGame($owner, ['lives_mode' => 'single'], $sql);
        $this->child('teams', $g, ['name' => 'Reds', 'color' => 'red']);
        $this->child('teams', $g, ['name' => 'Blues', 'color' => 'blue']);
        return $g;
    }

    public function testTheAutomaticSummaryComesBackWhenNothingIsWritten(): void
    {
        $g = $this->full($this->o['owner'], ['visibility' => 'public']);
        $r = (new Model_BattleGameX())->pitch_get($this->o['aMate'], $g, null);
        $this->assertSame(0, $r['Status']);
        $this->assertStringStartsWith('Two teams: ', $r['AutoSummary']);
        $this->assertSame('', $r['PitchMd']);
        $this->assertFalse($r['CanEdit']);
    }

    public function testOnlyTheOwnerSavesAndAReaderSeesTheText(): void
    {
        $g = $this->full($this->o['owner'], ['visibility' => 'public']);
        $x = new Model_BattleGameX();
        $this->assertSame(3, $x->pitch_save($this->o['aMate'], $g, 'Mine now', '', false)['Status']);
        $this->assertSame(3, $x->pitch_save(0, $g, 'Mine now', '', false)['Status']);
        $this->assertSame(0, $x->pitch_save($this->o['owner'], $g, "Ring it **first**.\n", 'Show the bell.', false)['Status']);
        $r = $x->pitch_get($this->o['aMate'], $g, null);
        $this->assertSame('Ring it **first**.', $r['PitchMd']);
        $this->assertStringContainsString('<strong>first</strong>', $r['Html']['pitch']);
        $this->assertTrue($x->pitch_get($this->o['owner'], $g, null)['CanEdit']);
    }

    public function testAResetFallsBackToTheAutomaticText(): void
    {
        $g = $this->full($this->o['owner']);
        $x = new Model_BattleGameX();
        $x->pitch_save($this->o['owner'], $g, 'Custom', 'Tips', false);
        $this->assertSame('Custom', $x->pitch_get($this->o['owner'], $g, null)['PitchMd']);
        $this->assertSame(0, $x->pitch_save($this->o['owner'], $g, 'ignored', 'ignored', true)['Status']);
        $this->assertSame('', $x->pitch_get($this->o['owner'], $g, null)['PitchMd']);
        $this->assertFalse((new BattleGamePitch())->exists($g));
        $x->pitch_save($this->o['owner'], $g, '', '', false);
        $this->assertFalse((new BattleGamePitch())->exists($g), 'saving nothing stores nothing');
    }

    public function testTooLongAndHiddenGamesAreRefused(): void
    {
        $g = $this->full($this->o['owner']);
        $x = new Model_BattleGameX();
        $this->assertSame(1, $x->pitch_save($this->o['owner'], $g, str_repeat('a', 5001), '', false)['Status']);
        $this->assertSame(1, $x->pitch_save($this->o['owner'], 99999999, 'a', '', false)['Status']);
        $this->assertSame(1, $x->pitch_get($this->o['aMate'], $g, null)['Status'], 'a private game is answered as missing');
        $this->assertSame(1, $x->pitch_save($this->o['aMate'], $g, 'a', '', false)['Status']);
    }

    public function testTheSlotsEscapeAndOnlyAppearWhenOn(): void
    {
        $g = $this->full($this->o['owner'], ['title' => 'BGLTEST <b>x</b>']);
        $game = (new BattleGame())->get($g, $this->o['owner'])['Game'];
        $html = BattleGameFeatures::render('game_view_top', ['game' => $game, 'uid' => $this->o['owner'], 'slug' => null]);
        $this->assertStringContainsString('id="bgx-pitch"', $html);
        $this->assertStringContainsString('data-has="0"', $html);
        $this->assertStringContainsString('Written automatically', $html);
        $game['teams'][0]['name'] = '<script>alert(1)</script>';
        $html = BattleGameFeatures::render('game_view_top', ['game' => $game, 'uid' => 0, 'slug' => '"><x']);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('data-slug=""', $html);
        $this->assertStringContainsString('id="bgx-pitch-edit"', BattleGameFeatures::render('game_edit_extra', ['game' => ['id' => $g], 'uid' => 1]));
        $this->assertSame('', BattleGameFeatures::render('game_edit_extra', ['game' => null, 'uid' => 1]), 'a new game has nothing to attach to yet');
        BattleGameFeatures::allOff();
        $this->assertSame('', BattleGameFeatures::render('game_view_top', ['game' => $game, 'uid' => 0, 'slug' => null]));
        $this->assertSame([], BattleGameFeatures::clientAddons('game_view'));
    }

    public function testTheClientAddonIsListedForTheGamePagesWhenOn(): void
    {
        foreach (['game_view', 'game_edit'] as $page) {
            $a = BattleGameFeatures::clientAddons($page);
            $this->assertCount(1, $a, $page);
            $this->assertSame('narrate', $a[0]['name']);
            $this->assertStringContainsString('battlegame-x-narrate.js', $a[0]['src']);
            $this->assertStringContainsString('battlegame-x-narrate.css', $a[0]['css']);
        }
    }

    public function testTheEndpointsAreGatedAndTheReadIsExempt(): void
    {
        $this->assertSame('narrate', Controller_BattleGameXAjax::ACTIONS['pitch_save']);
        $this->assertContains('pitch_get', Controller_BattleGameXAjax::CSRF_EXEMPT);
        $this->assertNotContains('pitch_save', Controller_BattleGameXAjax::CSRF_EXEMPT);
    }

    /** Review M1: pitch and teach text sits at the top of a shared game page, so it gets the same word check as the summary. */
    public function testSharedPitchTextIsCheckedForProfanityButAPrivateGamesIsNot(): void
    {
        $x = new Model_BattleGameX();
        $bad = ProfanityFilter::ERROR_MESSAGE;
        $shared = $this->full($this->o['owner'], ['visibility' => 'public']);
        $this->assertSame($bad, $x->pitch_save($this->o['owner'], $shared, 'Run, you fuck', '', false)['Error']);
        $this->assertSame($bad, $x->pitch_save($this->o['owner'], $shared, 'Fine', 'teach: what the fuck', false)['Error']);
        $this->assertSame(0, $x->pitch_save($this->o['owner'], $shared, 'Run and have fun', 'Teach it slowly', false)['Status']);
        $linked = $this->full($this->o['owner'], ['visibility' => 'private']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET share_slug = 'bgltestlink00001' WHERE battlegame_id = " . (int) $linked);
        $this->assertSame($bad, $x->pitch_save($this->o['owner'], $linked, 'you fuck', '', false)['Error'], 'a game with a share link is shared');
        $private = $this->full($this->o['owner'], ['visibility' => 'private']);
        $this->assertSame(0, $x->pitch_save($this->o['owner'], $private, 'you fuck', '', false)['Status'], 'a private draft is the owner\'s own');
    }

    public function testTextsRefusalIsNullWhenCleanOrAbsentAndKeysTheBadField(): void
    {
        $g = $this->full($this->o['owner'], ['visibility' => 'private']);
        $this->assertNull(BattleGamePitch::textsRefusal($g), 'no row');
        $p = new BattleGamePitch();
        $p->save($this->o['owner'], $g, 'Fine', 'Also fine', false);
        $this->assertNull(BattleGamePitch::textsRefusal($g));
        $p->save($this->o['owner'], $g, 'Fine', 'what the fuck', false);
        $r = BattleGamePitch::textsRefusal($g);
        $this->assertSame(1, $r['Status']);
        $this->assertSame(ProfanityFilter::ERROR_MESSAGE, $r['Error']);
        $this->assertSame(['pitch.teach_md' => ProfanityFilter::ERROR_MESSAGE], $r['Errors']);
    }

    /** Review game-wright-25: a copied game keeps the author's pitch and teaching tips. */
    public function testCopyToCarriesThePitchAndSaysTrueWhenThereIsNothing(): void
    {
        $from = $this->full($this->o['owner'], ['visibility' => 'public']);
        $to   = $this->full($this->o['owner'], ['visibility' => 'private']);
        $this->assertTrue(BattleGamePitch::copyTo($from, $to), 'nothing to copy');
        $this->assertFalse((new BattlegamePitch())->exists($to));
        (new BattleGamePitch())->save($this->o['owner'], $from, 'Say it fast', 'Teach slowly', false);
        $this->assertTrue(BattleGamePitch::copyTo($from, $to));
        $r = (new BattleGamePitch())->get($to, $this->o['owner']);
        $this->assertSame('Say it fast', $r['PitchMd']);
        $this->assertSame('Teach slowly', $r['TeachMd']);
        $this->assertTrue(BattleGamePitch::copyTo($from, $to), 'twice is not an error');
        $this->assertTrue(BattleGamePitch::copyTo(0, $to));
    }

    /** Review gatekeeper-13: two people editing the same pitch; the second save is refused instead of silently winning. */
    public function testASaveWithAStaleTokenIsRefusedAndTheFirstTextStays(): void
    {
        $g = $this->full($this->o['owner'], ['visibility' => 'public']);
        $p = new BattleGamePitch();
        $t0 = $p->get($g, $this->o['owner'])['Token'];
        $this->assertSame('none', $t0, 'no pitch yet');
        $a = $p->save($this->o['owner'], $g, 'First officer', '', false, $t0);
        $this->assertSame(0, $a['Status']);
        $this->assertNotSame('none', $a['Token']);
        $b = $p->save($this->o['owner'], $g, 'Second officer', '', false, $t0);
        $this->assertSame(1, $b['Status']);
        $this->assertTrue($b['Stale']);
        $this->assertSame('First officer', $p->get($g, $this->o['owner'])['PitchMd']);
        $c = $p->save($this->o['owner'], $g, 'Second officer, reloaded', '', false, $a['Token']);
        $this->assertSame(0, $c['Status']);
        $this->assertSame($c['Token'], $p->get($g, $this->o['owner'])['Token']);
        $this->assertSame(0, $p->save($this->o['owner'], $g, 'No token: as before', '', false)['Status'], 'a save with no token is unchecked');
        // A reset is checked too, and leaves "none".
        $t = $p->get($g, $this->o['owner'])['Token'];
        $this->assertTrue($p->save($this->o['owner'], $g, '', '', true, 'stale-token')['Stale']);
        $this->assertSame('none', $p->save($this->o['owner'], $g, '', '', true, $t)['Token']);
    }

    /** Review gatekeeper-13: the page's token reaches BattleGamePitch::save through the ajax controller and the model, and Stale comes back on the wire. */
    public function testThePitchTokenIsForwardedThroughTheControllerAndModel(): void
    {
        $g = $this->full($this->o['owner'], ['visibility' => 'public']);
        $x = new Model_BattleGameX();
        $t0 = $x->pitch_get($this->o['owner'], $g, null)['Token'];
        $first = $x->pitch_save($this->o['owner'], $g, 'First tab', '', false, $t0);
        $this->assertSame(0, $first['Status']);
        $stale = $x->pitch_save($this->o['owner'], $g, 'Second tab', '', false, $t0);
        $this->assertSame(1, $stale['Status']);
        $this->assertTrue($stale['Stale']);
        $this->assertSame('First tab', $x->pitch_get($this->o['owner'], $g, null)['PitchMd']);

        $ctl = (new ReflectionClass(Controller_BattleGameXAjax::class))->newInstanceWithoutConstructor();
        $wire = new ReflectionMethod(Controller_BattleGameXAjax::class, 'wireFromDomain');
        $wire->setAccessible(true);
        $body = $wire->invoke($ctl, $stale);
        $this->assertSame(1, $body['status']);
        $this->assertTrue($body['stale']);
        $this->assertSame($first['Token'], $wire->invoke($ctl, $first)['token']);
        $src = (string) file_get_contents(DIR_UI . 'controller/controller.BattleGameXAjax.php');
        $this->assertMatchesRegularExpression('/pitch_save\([^;]*\$this->tokenField\(\)\s*\)/s', $src, 'pitch_save forwards the posted token');
    }
}
