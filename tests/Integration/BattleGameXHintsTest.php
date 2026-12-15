<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'controller/controller.BattleGameXAjax.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** CA-08: the slots on the real game payload, escaping, and the gate on the hints action. */
final class BattleGameXHintsTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        BattleGameFeatures::override(['hints' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
        $this->tearDownBattleGameFieldFixture();
    }

    private function payload(int $id, int $uid): array
    {
        $r = (new BattleGame())->get($id, $uid);
        $this->assertSame(0, $r['Status']);
        return $r['Game'];
    }

    public function testTheDesignNotesShowForAReaderFromTheFieldsTheyCanSee(): void
    {
        $g = $this->completeGame($this->o['owner'], ['respawn_trigger' => 'count', 'respawn_seconds' => 60], ['visibility' => 'public']);
        $this->child('zones', $g, ['kind' => 'safe', 'name' => 'Hut', 'effect' => '<b>100 count</b> penalty']);
        $game = $this->payload($g, $this->o['aMate']);
        $html = BattleGameFeatures::render('game_view_notes', ['game' => $game, 'uid' => $this->o['aMate']]);
        $this->assertStringContainsString('Design notes', $html);
        $this->assertStringContainsString('Each death sits a player out about 60 seconds plus the walk back.', $html);
        $this->assertStringContainsString('data-code="count_mismatch"', $html);
        $this->assertStringNotContainsString('<b>', $html, 'the zone text is never echoed raw');
        $this->assertSame(1, substr_count($html, 'data-code="sitout_per_death"'));
    }

    public function testNothingIsPrintedWhenThereIsNothingToFlagOrTheAdditionIsOff(): void
    {
        $g = $this->completeGame($this->o['owner'], ['lives_mode' => 'unlimited'], ['visibility' => 'public']);
        $game = $this->payload($g, $this->o['aMate']);
        $this->assertSame('', BattleGameFeatures::render('game_view_notes', ['game' => $game, 'uid' => 0]));
        $this->assertSame('', BattleGameFeatures::render('game_view_notes', ['game' => ['id' => 0], 'uid' => 0]));
        $g2 = $this->completeGame($this->o['owner'], ['respawn_trigger' => 'count', 'respawn_seconds' => 30], ['visibility' => 'public']);
        BattleGameFeatures::allOff();
        $this->assertSame('', BattleGameFeatures::render('game_view_notes', ['game' => $this->payload($g2, $this->o['owner']), 'uid' => 0]));
        $this->assertSame('', BattleGameFeatures::render('game_edit_side', ['game' => null, 'uid' => $this->o['owner']]));
    }

    public function testTheLivePanelContainerIsForSignedInAuthorsOnly(): void
    {
        $this->assertStringContainsString('id="bgx-hints-list"', BattleGameFeatures::render('game_edit_side', ['game' => null, 'uid' => $this->o['owner']]));
        $this->assertSame('', BattleGameFeatures::render('game_edit_side', ['game' => null, 'uid' => 0]));
        $this->assertSame([], array_filter(BattleGameFeatures::clientAddons('game_view'), static fn($a) => $a['name'] === 'hints'), 'the read page needs no script');
        $this->assertNotSame([], array_filter(BattleGameFeatures::clientAddons('game_edit'), static fn($a) => $a['name'] === 'hints'));
    }

    public function testTheHintsActionNeedsALoginAndNeverWrites(): void
    {
        $gate = new ReflectionMethod(Controller_BattleGameXAjax::class, 'gate');
        $ctl = (new ReflectionClass(Controller_BattleGameXAjax::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->BattleGameX = new Model_BattleGameX();
        $this->assertNull($gate->invoke($ctl, 'hints', $this->o['owner'], null, 'tok'), 'read-only: no token needed');
        $this->assertContains('hints', Controller_BattleGameXAjax::CSRF_EXEMPT);
        $src = (string) file_get_contents(DIR_UI . 'controller/controller.BattleGameXAjax.php');
        $this->assertMatchesRegularExpression('/function hints\(\$p = null\)\s*\{\s*\$this->requireLogin\(\);/', $src);
        $m = new Model_BattleGameX();
        $this->assertSame('footrace', $m->hints(['core' => ['running_heavy' => 1], 'objectives' => [['type' => 'capture_flag']]])[0]['code']);
    }
}
