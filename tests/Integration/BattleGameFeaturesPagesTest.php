<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'controller/controller.BattleGameXAjax.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/**
 * Phase 9 Task 0: with every flag off the core pages are byte-for-byte the pages without the slot calls, every creative route is
 * "Not found." and every creative endpoint answers "Not available.". Run both ways: BGL_CA_OFF=1 runs the suite with the config flags off.
 */
final class BattleGameFeaturesPagesTest extends TestCase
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
        BattleGameFeatures::override(null);
        $this->tearDownBattleGameFieldFixture();
    }

    /** Render one core page; $strip renders the template with its bgl_slot / bgl_addons lines removed (the page "without the frame"). */
    private function core(string $method, string $param, int $uid, bool $strip = false, array $get = []): string
    {
        $ctl = (new ReflectionClass(Controller_BattleGame::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BattleGameCsrf' => str_repeat('c', 64), 'BglEnabled' => true, 'BglUid' => $uid];
        $ctl->template = '';
        $saved = $_GET;
        $_GET = $get;
        try {
            $ctl->$method($param);
            $data = $ctl->data;
            extract($data);
            $file = DIR_UI . 'template/default/' . $ctl->template;
            ob_start();
            if ($strip) {
                $src = (string) file_get_contents($file);
                $src = (string) preg_replace('/^<\?php bgl_(slot|addons)\([^\n]*\) \?>\n/m', '', $src);
                $src = str_replace('__DIR__', var_export(dirname($file), true), $src);
                eval('?>' . $src);
            } else {
                include $file;
            }
            return (string) ob_get_clean();
        } finally {
            $_GET = $saved;
        }
    }

    public function testWithEveryFlagOffTheCorePagesAreThePagesWithoutTheSlots(): void
    {
        BattleGameFeatures::allOff();
        $g = $this->completeGame($this->o['owner'], ['visibility' => 'public']);
        foreach ([['game', (string) $g, $this->o['owner']], ['edit', (string) $g, $this->o['owner']], ['index', '', $this->o['aMate']], ['game', (string) $g, 0]] as [$m, $p, $uid]) {
            $with = $this->core($m, $p, $uid);
            $this->assertNotSame('', $with, "$m renders");
            $this->assertSame($this->core($m, $p, $uid, true), $with, "$m is byte-for-byte the page without the slot calls");
            $this->assertStringNotContainsString('BglAddons', $with, $m);
            $this->assertStringNotContainsString('battlegame-x-', $with, $m);
        }
    }

    public function testTheCorePagesCarryEverySlotSiteOnce(): void
    {
        $sites = ['game' => ['game_view_top', 'game_view_primary', 'game_view_actions', 'game_view_notes', 'game_view_stats', 'game_view_props', 'game_view_credit'],
            'edit' => ['game_edit_extra', 'game_edit_side'], 'index' => ['library_toolbar', 'library_tabs', 'library_scope_top', 'library_card_actions']];
        foreach ($sites as $page => $slots) {
            $src = (string) file_get_contents(DIR_UI . 'template/default/BattleGame_' . $page . '.tpl');
            foreach ($slots as $slot) {
                $this->assertSame(1, substr_count($src, "bgl_slot('$slot', "), "$page has the $slot slot once");
            }
            $this->assertSame(1, substr_count($src, "bgl_addons('" . ($page === 'index' ? 'library' : 'game_' . ($page === 'game' ? 'view' : 'edit')) . "')"));
        }
        $this->assertSame([], array_diff(array_merge(...array_values($sites)), BattleGameFeatures::SLOTS));
    }

    public function testEveryLibraryCardButAModifiersHasRun(): void
    {
        BattleGameFeatures::override(array_fill_keys(array_keys(BattleGameFeatures::FLAGS), true));
        $game = $this->completeGame($this->o['owner'], ['visibility' => 'public', 'title' => 'BGLTESTrun one']);
        $mod  = $this->completeGame($this->o['owner'], ['visibility' => 'public', 'title' => 'BGLTESTrun two', 'is_modifier' => 1]);
        $html = $this->core('index', '', 0, false, ['q' => 'BGLTESTrun']);
        $this->assertSame(1, substr_count($html, 'bgl-card-run'));
        $this->assertStringContainsString('BattleGameX/run/' . $game . '"', $html);
        $this->assertStringNotContainsString('BattleGameX/run/' . $mod . '"', $html);
    }

    public function testEveryCreativeRouteIsNotFoundWhenItsAdditionIsOff(): void
    {
        BattleGameFeatures::allOff();
        $this->assertIsArray(Controller_BattleGameX::ROUTES);
        foreach (Controller_BattleGameX::ROUTES as $route => $feature) {
            foreach (['1', '1/x', 's/abcdefghij012345'] as $param) {
                $ctl = (new ReflectionClass(Controller_BattleGameX::class))->newInstanceWithoutConstructor();
                $ctl->BattleGame = new Model_BattleGame();
                $ctl->BattleGameX = new Model_BattleGameX();
                $ctl->session = (object) ['user_id' => $this->o['owner']];
                $ctl->data = ['BglEnabled' => true];
                $ctl->template = '';
                $ctl->$route($param);
                $this->assertSame('BattleGameX_notfound.tpl', $ctl->template, "$route/$param");
                $this->assertSame('Not found.', $ctl->data['Error']);
                $this->assertTrue($ctl->data['no_index']);
                extract($ctl->data);
                ob_start();
                include DIR_UI . 'template/default/' . $ctl->template;
                $html = (string) ob_get_clean();
                $this->assertStringContainsString('Not found.', $html);
            }
        }
    }

    public function testEveryCreativeActionAnswersNotAvailableWhenOffAndAnUnknownOneAlways(): void
    {
        $gate = new ReflectionMethod(Controller_BattleGameXAjax::class, 'gate');
        $gate->setAccessible(true);
        $make = function (): Controller_BattleGameXAjax {
            $ctl = (new ReflectionClass(Controller_BattleGameXAjax::class))->newInstanceWithoutConstructor();
            $ctl->BattleGame = new Model_BattleGame();
            $ctl->BattleGameX = new Model_BattleGameX();
            return $ctl;
        };
        $off = ['status' => 1, 'error' => 'Not available.'];
        BattleGameFeatures::allOff();
        foreach (array_keys(Controller_BattleGameXAjax::ACTIONS) as $action) {
            $this->assertSame($off, $gate->invoke($make(), $action, $this->o['owner'], null, ''), $action);
            $this->assertSame($off, $gate->invoke($make(), $action, 0, null, ''), "$action signed out");
        }
        BattleGameFeatures::override(array_fill_keys(array_keys(BattleGameFeatures::FLAGS), true));
        $this->assertSame($off, $gate->invoke($make(), 'no_such_action', $this->o['owner'], null, 'tok'));
        foreach (Controller_BattleGameXAjax::ACTIONS as $action => $feature) {
            if (in_array($action, Controller_BattleGameXAjax::CSRF_EXEMPT, true)) {
                $this->assertNull($gate->invoke($make(), $action, $this->o['owner'], null, 'tok'), "$action is read-only");
                continue;
            }
            $bad = $gate->invoke($make(), $action, $this->o['owner'], 'wrong', 'tok');
            $this->assertSame(3, $bad['status'], "$action needs the token");
            $this->assertNull($gate->invoke($make(), $action, $this->o['owner'], 'tok', 'tok'));
            $this->assertNull($gate->invoke($make(), $action, 0, null, 'tok'), "$action signed out reaches requireLogin");
        }
    }

    public function testTheSuggestAnswerCarriesNoAddonsWhenEverythingIsOff(): void
    {
        BattleGameFeatures::allOff();
        $bg = new BattleGame();
        $r = $bg->suggest($bg->viewer(0), BattleGame::normalizeSuggest(['park_id' => $this->o['A'], 'date' => date('Y-m-d')]));
        $this->assertSame([], $r['Addons']);
    }

    public function testTheLibraryOffSwitchBeatsAnAdditionBeingOn(): void
    {
        $this->assertTrue(BattleGame::enabled(), 'the test config leaves the library on');
        $src = (string) file_get_contents(DIR_UI . 'controller/controller.BattleGameX.php');
        $this->assertStringContainsString('$this->BattleGame->enabled() && $this->BattleGameX->on($feature)', $src);
    }
}
