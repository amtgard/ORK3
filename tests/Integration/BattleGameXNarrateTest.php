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
}
