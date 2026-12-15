<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'controller/controller.BattleGameXAjax.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** CA-03: only games the caller may see come back, in both modes; the toolbar button carries escaped filters. */
final class BattleGameXRandomTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        BattleGameFeatures::override(['random' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
        $this->tearDownBattleGameFieldFixture();
    }

    private function mk(int $owner, string $title, string $vis): int
    {
        return $this->completeGame($owner, ['players_min' => 2, 'total_min' => 2, 'total_max' => 40], ['title' => $title, 'visibility' => $vis]);
    }

    private function drawAll(array $viewer, string $mode, array $input): array
    {
        $x = new Model_BattleGameX();
        $seen = [];
        for ($i = 0; $i < 12; $i++) {
            $r = $x->random($viewer, $mode, $input, $seen);
            $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
            if ($r['Game'] === null) {
                break;
            }
            $seen[] = $r['Game']['id'];
        }
        return $seen;
    }

    public function testASignedOutCallerOnlyEverGetsPublicGames(): void
    {
        $pub = $this->mk($this->o['owner'], 'BGLTEST RND public', 'public');
        $pri = $this->mk($this->o['owner'], 'BGLTEST RND private', 'private');
        $viewer = (new BattleGame())->viewer(0);
        $seen = $this->drawAll($viewer, 'library', ['q' => 'BGLTEST RND']);
        $this->assertSame([$pub], $seen);
        $owner = $this->drawAll((new BattleGame())->viewer($this->o['owner']), 'library', ['q' => 'BGLTEST RND']);
        $this->assertEqualsCanonicalizing([$pub, $pri], $owner, 'the owner sees both, and each is returned once');
    }

    public function testNothingLeftAnswersNullAndSeenIsReported(): void
    {
        $pub = $this->mk($this->o['owner'], 'BGLTEST RND one', 'public');
        $x = new Model_BattleGameX();
        $r = $x->random((new BattleGame())->viewer(0), 'library', ['q' => 'BGLTEST RND one'], [$pub]);
        $this->assertNull($r['Game']);
        $this->assertTrue($r['Seen']);
        $r = $x->random((new BattleGame())->viewer(0), 'library', ['q' => 'BGLTEST RND zzz-none'], []);
        $this->assertNull($r['Game']);
        $this->assertFalse($r['Seen']);
        $r = $x->random((new BattleGame())->viewer(0), 'library', ['q' => 'BGLTEST RND one'], []);
        $this->assertSame($pub, $r['Game']['id']);
        $this->assertSame(0, $r['Remaining']);
        $this->assertSame(['id', 'title', 'summary_line', 'total_min', 'total_max', 'tier', 'why'], array_keys($r['Game']), 'a card, never a row of the table');
    }

    public function testSuggestionModeNeedsAParkAndOnlyReturnsVisibleGames(): void
    {
        $pub = $this->mk($this->o['owner'], 'BGLTEST RND s-public', 'public');
        $pri = $this->mk($this->o['owner'], 'BGLTEST RND s-private', 'private');
        $viewer = (new BattleGame())->viewer(0);
        $x = new Model_BattleGameX();
        $this->assertSame(1, $x->random($viewer, 'suggest', ['park_id' => 99999999, 'date' => date('Y-m-d'), 'n' => 10], [])['Status']);
        $this->assertSame(1, $x->random($viewer, 'suggest', ['park_id' => $this->o['A'], 'date' => '2026-02-31', 'n' => 10], [])['Status'], 'a bad date is refused');
        $seen = $this->drawAll($viewer, 'suggest', ['park_id' => $this->o['A'], 'date' => date('Y-m-d'), 'n' => 10]);
        $this->assertContains($pub, $seen);
        $this->assertNotContains($pri, $seen);
        $this->assertSame(1, $x->random($viewer, 'bogus', [], [])['Status']);
    }

    public function testTheToolbarButtonEscapesTheFiltersAndOnlyAppearsWhenOn(): void
    {
        $html = BattleGameFeatures::render('library_toolbar', ['filters' => ['q' => '"><script>alert(1)</script>', 'page' => 3, 'per_page' => 25], 'scope' => 'all', 'uid' => 0]);
        $this->assertStringContainsString('id="bgx-random"', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('per_page', $html);
        preg_match('/data-filters="([^"]*)"/', $html, $m);
        $this->assertSame('"><script>alert(1)</script>', json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true)['q'], 'the attribute round-trips exactly');
        BattleGameFeatures::allOff();
        $this->assertSame('', BattleGameFeatures::render('library_toolbar', ['filters' => []]));
    }

    public function testTheActionIsGatedAndReadOnly(): void
    {
        $this->assertSame('random', Controller_BattleGameXAjax::ACTIONS['random']);
        $this->assertContains('random', Controller_BattleGameXAjax::CSRF_EXEMPT);
        foreach (['library', 'suggest'] as $page) {
            $names = array_column(BattleGameFeatures::clientAddons($page), 'name');
            $this->assertSame(['random'], $names, $page);
        }
    }

    /** Review M8: a library larger than the pool is drawn from a random window of the whole result, not always the first rows. */
    public function testALibraryLargerThanThePoolIsDrawnFromAWindowAcrossAllRows(): void
    {
        $bg = new class () extends BattleGame {
            /** 250 matching games, ids 1..250 in search order; remembers the offsets asked for. */
            public array $asked = [];
            public function search(array $viewer, array $filters, int $offset = 0, int $limit = 25): array
            {
                $this->asked[] = [$offset, $limit];
                $rows = [];
                for ($i = $offset + 1; $i <= min(250, $offset + $limit); $i++) {
                    $rows[] = ['id' => $i, 'title' => 'G' . $i];
                }
                return ['Status' => 0, 'Rows' => $rows, 'Total' => 250];
            }
        };
        $calls = [];
        $rand = function (int $max) use (&$calls): int {
            $calls[] = $max;
            return $max - 1;   // the last window (150), then the last pick inside it
        };
        $r = BattleGameRandom::draw(['uid' => 1], 'library', [], [], $rand, $bg);
        $this->assertSame(0, $r['Status']);
        $this->assertGreaterThan(100, $r['Game']['id'], 'a game beyond the first hundred can come up');
        $this->assertSame([150, 100], end($bg->asked), 'the last read is the drawn window');
        $this->assertSame(151, $calls[0], 'the window start is drawn from 0..150');
        // A small library is read once, from the start.
        $small = new class () extends BattleGame {
            public int $n = 0;
            public function search(array $viewer, array $filters, int $offset = 0, int $limit = 25): array
            {
                $this->n++;
                return ['Status' => 0, 'Rows' => [['id' => 7, 'title' => 'Only']], 'Total' => 1];
            }
        };
        $r = BattleGameRandom::draw(['uid' => 1], 'library', [], [], static fn(int $m): int => 0, $small);
        $this->assertSame(7, $r['Game']['id']);
        $this->assertSame(1, $small->n);
    }
}
