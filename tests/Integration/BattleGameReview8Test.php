<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGame.php';

/** Phase 8 review fixes that need the database or the controller (M2 page config, M6 login return route, I2 Addons seam). */
final class BattleGameReview8Test extends TestCase
{
    use BattleGameFieldFixture;
    use BattleGameAttendanceFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->bgaRows = [];
        $this->o = $this->shareOrg();
    }

    protected function tearDown(): void
    {
        $this->bgaCleanup();
        $this->tearDownBattleGameFieldFixture();
    }

    public function testTheGamePageGivesTheServersTodayToTheLogPicker(): void
    {
        $g = $this->game($this->o['owner'], ['summary' => 'x', 'total_min' => 2], ['visibility' => 'public']);
        $ctl = (new ReflectionClass(Controller_BattleGame::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->session = (object) ['user_id' => $this->o['aMate']];
        $ctl->data = ['BattleGameCsrf' => str_repeat('c', 64), 'BglEnabled' => true];
        $ctl->template = '';
        $ctl->game((string) $g);
        $this->assertSame(date('Y-m-d'), $ctl->data['BglConfig']['today']);
        $js = (string) file_get_contents(DIR_UI . 'template/default/script/battlegame-view.js');
        $this->assertStringContainsString('cfg.today', $js);
        $this->assertStringContainsString('day.min', $js, 'the picker is bounded by the same 30 days the server allows');
    }

    public function testTheLoginReturnRouteKeepsTheFieldLayoutAndSlug(): void
    {
        $seen = null;
        $ctl = new class extends Controller_BattleGame {
            public ?string $back = null;

            public function __construct() {}

            public function require_login($return_route, $preview = null)
            {
                $this->back = (string) $return_route;
                return false;
            }
        };
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->session = (object) [];
        $ctl->data = ['BattleGameCsrf' => '', 'BglEnabled' => true];
        $saved = $_GET;
        $_GET = ['field' => '12', 'layout' => '7', 'slug' => 'abcdefghij012345', 'x' => 'ignored'];
        try {
            $ctl->fit('33');
        } finally {
            $_GET = $saved;
        }
        $this->assertSame('BattleGame/fit/33&slug=abcdefghij012345&layout=7&field=12', $ctl->back);
        $tpl = (string) file_get_contents(DIR_UI . 'template/default/BattleGame_game.tpl');
        $this->assertStringNotContainsString("'?slug='", $tpl, 'a ? inside the Route value would drop the slug');
    }

    public function testSuggestCarriesAnEmptyAddonsSeam(): void
    {
        $bg = new BattleGame();
        $r = $bg->suggest($bg->viewer(0), BattleGame::normalizeSuggest(['park_id' => $this->o['A'], 'date' => date('Y-m-d')]));
        $this->assertSame(0, $r['Status']);
        // The list is whatever the enabled additions publish (the frame tests pin it empty with every addition off).
        $this->assertArrayHasKey('Addons', $r);
        $this->assertIsArray($r['Addons']);
    }

    public function testASuspendedLoggerCannotUndoAPlay(): void
    {
        $g  = $this->game($this->o['owner'], ['total_min' => 2, 'total_max' => 20, 'summary' => 'x'], ['visibility' => 'public']);
        $pl = new BattleGamePlay();
        $id = $pl->log($this->o['parkOfficer'], $g, $this->o['A'], date('Y-m-d'), null, null, null)['PlayId'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET suspended = 1 WHERE mundane_id = ' . $this->o['parkOfficer']);
        $this->assertSame(3, (new BattleGamePlay())->undo($this->o["parkOfficer"], $id)["Status"]);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET suspended = 0 WHERE mundane_id = ' . $this->o['parkOfficer']);
        $this->assertSame(0, (new BattleGamePlay())->undo($this->o['parkOfficer'], $id)['Status']);
    }
}
