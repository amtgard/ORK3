<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGame.php';

/**
 * The library page: one row (players, search, Go) with two quick switches, everything else behind "Filters", then results.
 * Every render filters by a title token so other rows in the shared database do not matter.
 */
final class BattleGameLibraryPageTest extends TestCase
{
    use BattleGameFieldFixture;

    private const Q = 'BGLTESTlib';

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

    private function library(array $get, int $uid = 0): string
    {
        $ctl = (new ReflectionClass(Controller_BattleGame::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BattleGameCsrf' => str_repeat('c', 64), 'BglEnabled' => true, 'BglUid' => $uid];
        $ctl->template = '';
        $saved = $_GET;
        $_GET = $get;
        try {
            $ctl->index('');
            extract($ctl->data);
            ob_start();
            include DIR_UI . 'template/default/' . $ctl->template;
            return (string) ob_get_clean();
        } finally {
            $_GET = $saved;
        }
    }

    /** A public, shareable game whose player range holds 14. */
    private function fitting(array $core = []): int
    {
        static $n = 0;
        return $this->completeGame($this->o['owner'], $core + ['title' => self::Q . ' ' . (++$n), 'visibility' => 'public', 'total_min' => 6, 'total_max' => 30]);
    }

    public function testTheRowComesFirstAndTheRestIsBehindFilters(): void
    {
        $this->fitting();
        $html = $this->library(['q' => self::Q]);
        $at = [];
        foreach (['id="bgl-players"', 'id="bgl-q"', 'id="bgl-go"', 'id="bgl-filters"', 'class="bgl-count"'] as $needle) {
            $pos = strpos($html, $needle);
            $this->assertNotFalse($pos, $needle);
            $at[] = $pos;
        }
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, 'row, then Filters, then results');
        $top = substr($html, 0, $at[3]);
        preg_match_all('~<input type="checkbox"[^>]*name="([^"]+)"~', $top, $m);
        $this->assertSame(['no_archery', 'youth'], $m[1]);
        foreach (['class_rule', 'credit', 'setup_effort', 'site_rule[]'] as $name) {
            $this->assertStringNotContainsString('name="' . $name . '"', $html, $name);
        }
        $this->assertStringNotContainsString('id="bgl-also"', $html);
    }

    public function testPlayersGroupsTheBestThree(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->fitting();
        }
        $html = $this->library(['q' => self::Q, 'players' => '14']);
        $this->assertSame(1, substr_count($html, 'Best for 14 players'));
        $this->assertSame(1, substr_count($html, 'More that fit'));
        [$best, $more] = explode('More that fit', $html);
        $this->assertSame(3, substr_count($best, 'class="bgl-card"'));
        $this->assertSame(2, substr_count($more, 'class="bgl-card"'));
        $this->assertStringContainsString('<h3 class="bgl-card-title">', $html);
    }

    public function testOnePlayerReadsAsSingular(): void
    {
        $this->fitting(['total_min' => 1]);
        $this->assertStringContainsString('Best for 1 player<', $this->library(['q' => self::Q, 'players' => '1']));
    }

    public function testFewerThanFourResultsHaveNoSecondHeading(): void
    {
        $this->fitting();
        $this->fitting();
        $html = $this->library(['q' => self::Q, 'players' => '14']);
        $this->assertStringContainsString('Best for 14 players', $html);
        $this->assertStringNotContainsString('More that fit', $html);
    }

    public function testAGameThatDoesNotSayIsNeverCalledBest(): void
    {
        $this->fitting();
        $this->fitting();
        $this->fitting(['total_min' => null, 'total_max' => null, 'players_min' => null]);
        $html = $this->library(['q' => self::Q, 'players' => '14', 'include_unset' => '1']);
        $this->assertStringContainsString('Best for 14 players', $html);
        $this->assertStringNotContainsString('More that fit', $html);
        [$best, $unsaid] = explode('<h2 class="bgl-group-h">Games that don&#039;t say</h2>', $html);
        $this->assertSame(2, substr_count($best, 'class="bgl-card"'));
        $this->assertSame(1, substr_count($unsaid, 'class="bgl-card"'));
    }

    public function testNoMatchKeepsTheClearLink(): void
    {
        $html = $this->library(['q' => self::Q . 'nothing', 'players' => '14']);
        $this->assertStringNotContainsString('Best for', $html);
        $this->assertStringNotContainsString('More that fit', $html);
        $this->assertStringContainsString('No battle games match these filters.', $html);
        $this->assertStringContainsString('Clear the filters', $html);
    }

    public function testAnExplicitSortIsNotGroupedAndSurvivesPaging(): void
    {
        $this->fitting();
        $this->fitting();
        $html = $this->library(['q' => self::Q, 'players' => '14', 'sort' => 'recent', 'per_page' => '1']);
        $this->assertStringNotContainsString('Best for', $html);
        $this->assertMatchesRegularExpression('~href="[^"]*sort=recent[^"]*page=2[^"]*">Next<~', $html);
        $this->assertStringContainsString('<option value="recent" selected>', $html);

        $auto = $this->library(['q' => self::Q, 'players' => '14', 'sort' => '', 'per_page' => '1']);
        $this->assertStringContainsString('<option value="" selected>Automatic</option>', $auto);
        preg_match('~href="([^"]*)">Next<~', $auto, $m);
        $this->assertStringNotContainsString('sort=', $m[1]);
    }

    public function testRemovedFiltersStillApplyAndAreNamed(): void
    {
        $other = $this->fitting(['setup_effort' => 'heavy']);
        $html = $this->library(['q' => self::Q, 'setup_effort' => 'none', 'credit' => 'Dex', 'site_rule' => 'no_projectiles']);
        foreach (['name="setup_effort" value="none"', 'name="credit" value="Dex"', 'name="site_rule[]" value="no_projectiles"'] as $hidden) {
            $this->assertStringContainsString('<input type="hidden" ' . $hidden . '>', $html);
        }
        $this->assertStringContainsString('Also filtered by: credited person &quot;Dex&quot;, setup effort None, map for a no-archery site.', $html);
        $this->assertSame(1, preg_match('~<p class="bgl-hint" id="bgl-also">.*?<a href="([^"]*)">Clear these</a>~s', $html, $m));
        foreach (['setup_effort', 'credit', 'site_rule'] as $gone) {
            $this->assertStringNotContainsString($gone, $m[1]);
        }
        $this->assertStringContainsString('q=' . self::Q, $m[1]);

        // setup_effort on its own, so no other filter can be what leaves the heavy game out.
        $none  = $this->fitting(['setup_effort' => 'none']);
        $alone = $this->library(['q' => self::Q, 'setup_effort' => 'none']);
        $this->assertStringContainsString('BattleGame/game/' . $none . '"', $alone);
        $this->assertStringNotContainsString('BattleGame/game/' . $other . '"', $alone);
    }

    public function testCreditIdAloneAndClassRuleAreNamed(): void
    {
        $html = $this->library(['q' => self::Q, 'credit_id' => (string) $this->o['owner'], 'class_rule' => 'banned']);
        $this->assertStringContainsString('name="credit_id" value="' . $this->o['owner'] . '"', $html);
        $this->assertStringContainsString('name="class_rule" value="banned"', $html);
        $this->assertMatchesRegularExpression('~Also filtered by: class rule [^,<]+, credited person\.~', $html);
    }

    public function testMyGamesHasItsTabs(): void
    {
        $html = $this->library(['scope' => 'saved'], $this->o['parkOfficer']);
        $this->assertSame(1, preg_match('~<div class="rp-filter-pills bgl-scopes" role="group" aria-label="My games">(.*?)</div>~s', $html, $m));
        preg_match_all('~<a class="rp-filter-pill[^"]*"( aria-current="page")? href="[^"]*scope=([a-z]+)[^"]*">~', $m[1], $tabs);
        $this->assertSame(['mine', 'ours', 'saved'], $tabs[2]);
        $this->assertSame(['', '', ' aria-current="page"'], $tabs[1]);
        $this->assertStringContainsString('</i> Search</h2>', $html);

        $find = $this->library([], $this->o['parkOfficer']);
        $this->assertSame(1, preg_match('~aria-label="Whose games">(.*?)</div>~s', $find, $p));
        foreach (['scope=mine', 'scope=ours', 'scope=saved'] as $gone) {
            $this->assertStringNotContainsString($gone, $p[1]);
        }
        $this->assertStringContainsString('</i> Game now</h2>', $find);
    }

    /** The Run link beside it belongs to an addition and is covered in BattleGameFeaturesPagesTest. */
    public function testEveryCardHasRead(): void
    {
        $ids = [$this->fitting(), $this->fitting(['is_modifier' => 1])];
        $html = $this->library(['q' => self::Q]);
        $this->assertSame(2, substr_count($html, 'class="bgl-btn bgl-card-read"'));
        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression('~<a class="bgl-btn bgl-card-read" href="[^"]*BattleGame/game/' . $id . '">Read</a>~', $html);
        }
    }

    public function testTheDrawerCountsItsOwnFiltersAndMoreOpensForItsOwn(): void
    {
        $plain = $this->library(['q' => self::Q, 'no_archery' => '1', 'youth' => '1', 'sort' => 'title']);
        $this->assertStringContainsString('<summary>Filters</summary>', $plain);
        $this->assertStringContainsString('<details id="bgl-more">', $plain);

        $set = $this->library(['q' => self::Q, 'no_siege' => '1', 'max_minutes' => '30', 'hide_modifiers' => '1']);
        $this->assertStringContainsString('<summary>Filters <span class="bgl-nav-count">3</span></summary>', $set);
        $this->assertStringContainsString('<details id="bgl-more" open>', $set);
        $this->assertStringContainsString('<details class="bgl-filters-more" id="bgl-filters">', $set);
    }
}
