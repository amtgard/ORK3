<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** CA-04: the runner page: visibility, flag, escaping, no secrets in the page. */
final class BattleGameXRunnerTest extends TestCase
{
    use BattleGameFieldFixture;

    private const SLUG = 'abcdefghij012345';

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        BattleGameFeatures::override(['runner' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
        $this->tearDownBattleGameFieldFixture();
    }

    private function page(string $param, int $uid, array $get = []): array
    {
        $ctl = (new ReflectionClass(Controller_BattleGameX::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->BattleGameX = new Model_BattleGameX();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BglEnabled' => true, 'BglUid' => $uid, 'BattleGameCsrf' => str_repeat('c', 64)];
        $ctl->template = '';
        $saved = $_GET;
        $_GET = $get;
        try {
            $ctl->run($param);
        } finally {
            $_GET = $saved;
        }
        extract($ctl->data);
        ob_start();
        include DIR_UI . 'template/default/' . $ctl->template;
        return [(string) ob_get_clean(), $ctl->data + ['template' => $ctl->template]];
    }

    private function full(int $owner, array $core = [], array $sql = []): int
    {
        $g = $this->completeGame($owner, $core, $sql);
        $this->child('teams', $g, ['name' => 'Reds', 'color' => 'red']);
        $this->child('teams', $g, ['name' => 'Blues', 'color' => 'blue']);
        return $g;
    }

    public function testThePageIsHiddenFromAPlayerWhoCannotSeeTheGame(): void
    {
        $g = $this->full($this->o['owner']);
        [$html, $d] = $this->page((string) $g, $this->o['aMate']);
        $this->assertSame('BattleGameX_notfound.tpl', $d['template']);
        $this->assertStringNotContainsString('BGLTEST', $html);
        $this->assertSame('BattleGameX_run.tpl', $this->page((string) $g, $this->o['owner'])[1]['template']);
        $this->assertSame('BattleGameX_notfound.tpl', $this->page('99999999', $this->o['owner'])[1]['template']);
        $this->assertSame('BattleGameX_notfound.tpl', $this->page('s/BAD', 0)[1]['template']);
    }

    public function testALinkHolderRunsTheGameAndTheSlugOnlyGoesBackToTheSamePage(): void
    {
        $g = $this->full($this->o['owner'], [], ['share_slug' => self::SLUG]);
        [$html, $d] = $this->page('s/' . self::SLUG, 0);
        $this->assertSame('BattleGameX_run.tpl', $d['template']);
        $this->assertSame(self::SLUG, $d['RunConfig']['slug']);
        $this->assertSame('', $d['RunConfig']['csrf'], 'a signed-out viewer gets no token');
        $this->assertTrue($d['no_index']);
    }

    public function testThePageCarriesNoOwnerNoSlugOfAnotherAndEscapesTheTitle(): void
    {
        $g = $this->full($this->o['owner'], [], ['visibility' => 'public', 'title' => 'BGLTEST </script><script>alert(1)</script>', 'share_slug' => self::SLUG]);
        [$html, $d] = $this->page((string) $g, $this->o['aMate']);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('</script><script>', $html);
        $this->assertStringNotContainsString(self::SLUG, $html, 'a viewer who came by id is not handed the link');
        $this->assertSame(str_repeat('c', 64), $d['RunConfig']['csrf']);
        $this->assertSame(date('Y-m-d'), $d['RunConfig']['today']);
        preg_match('/window\.BglRun = (.*);<\/script>/', $html, $m);
        $cfg = json_decode($m[1], true);
        $this->assertSame('BGLTEST </script><script>alert(1)</script>', $cfg['game']['core']['title'], 'the JSON round-trips exactly through the HEX encoding');
    }

    public function testTheModeQueryIsValidatedAgainstTheGamesModes(): void
    {
        $g = $this->full($this->o['owner']);
        $this->assertSame('ditch', $this->page((string) $g, $this->o['owner'], ['mode' => 'ditch'])[1]['RunConfig']['mode']);
        $this->assertSame('', $this->page((string) $g, $this->o['owner'], ['mode' => 'full_class'])[1]['RunConfig']['mode'], 'a mode the game does not have');
        $this->assertSame('', $this->page((string) $g, $this->o['owner'], ['mode' => '"><x'])[1]['RunConfig']['mode']);
    }

    public function testTheRunnerIsNotFoundWhenOffAndTheLinkOnlyShowsWhenOn(): void
    {
        $g = $this->full($this->o['owner']);
        $link = BattleGameFeatures::render('game_view_primary', ['game' => ['id' => $g, 'via_slug' => true], 'slug' => self::SLUG]);
        $this->assertStringContainsString('BattleGameX/run/s/' . self::SLUG, $link);
        $this->assertStringContainsString('Run this game', BattleGameFeatures::render('game_view_primary', ['game' => ['id' => $g], 'slug' => null]));
        $this->assertStringContainsString('class="bgl-btn bgl-btn-primary" id="bgx-run-link"', $link);
        $this->assertSame('', BattleGameFeatures::render('game_view_actions', ['game' => ['id' => $g], 'slug' => null]), 'Run is not among the other actions');
        BattleGameFeatures::allOff();
        $this->assertSame('BattleGameX_notfound.tpl', $this->page((string) $g, $this->o['owner'])[1]['template']);
        $this->assertSame('', BattleGameFeatures::render('game_view_primary', ['game' => ['id' => $g], 'slug' => null]));
    }

    public function testRunIsOnEveryCardButNotOnAModifier(): void
    {
        $card = static fn (int $id, bool $mod) => BattleGameFeatures::render('library_card_actions', ['game' => ['id' => $id, 'is_modifier' => $mod], 'uid' => 0]);
        $html = $card(7, false);
        $this->assertSame(1, substr_count($html, 'BattleGameX/run/7"'));
        $this->assertSame(1, substr_count($html, '>Run<'));
        $this->assertStringContainsString('class="bgl-btn bgl-btn-primary bgl-card-run"', $html);
        $this->assertSame('', $card(7, true));
        $this->assertSame('', $card(0, false));
        $this->assertSame('', BattleGameFeatures::render('game_view_primary', ['game' => ['id' => 7, 'core' => ['is_modifier' => 1]], 'slug' => null]));
        BattleGameFeatures::allOff();
        $this->assertSame('', $card(7, false));
        $this->assertSame('', BattleGameFeatures::render('game_view_primary', ['game' => ['id' => 7], 'slug' => null]));
    }

    public function testTheRunnerWritesNothingToTheServer(): void
    {
        $dir = DIR_UI . 'template/default/script/';
        $ui   = (string) file_get_contents($dir . 'battlegame-x-runner.js');
        $core = (string) file_get_contents($dir . 'battlegame-x-runner-core.js');
        $this->assertDoesNotMatchRegularExpression('/fetch|XMLHttpRequest|localStorage|sendBeacon/', $core, 'the reducer is pure');
        preg_match_all("/post\('([a-z_]+)'/", $ui, $m);
        $this->assertEqualsCanonicalizing(['play_parks', 'play_log', 'play_undo'], array_values(array_unique($m[1])), "only the library's own play endpoints, and only from the finish screen");
        preg_match_all("/BattleGame[A-Za-z]*Ajax\/[^'\"]*/", $ui, $u);
        $this->assertSame(['BattleGameAjax/'], array_values(array_unique($u[0])), 'the library\'s own endpoint only');
        $this->assertDoesNotMatchRegularExpression('/\balert\(|\bconfirm\(|\bprompt\(/', (string) preg_replace('/orkConfirm|orkAlert/', '', $ui . $core));
    }
}
