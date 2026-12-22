<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGame.php';

/**
 * The order of the game page: actions (Run, Save, Copy, Share, then More), the rules, then stats, facts and the rest, with the
 * side column (share, move, about) after the main column.
 */
final class BattleGameGamePageTest extends TestCase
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
        $this->tearDownBattleGameFieldFixture();
    }

    private function page(int $gameId, int $uid): string
    {
        $ctl = (new ReflectionClass(Controller_BattleGame::class))->newInstanceWithoutConstructor();
        $ctl->BattleGame = new Model_BattleGame();
        $ctl->session = (object) ($uid > 0 ? ['user_id' => $uid] : []);
        $ctl->data = ['BattleGameCsrf' => str_repeat('c', 64), 'BglEnabled' => true, 'BglUid' => $uid];
        $ctl->template = '';
        $ctl->game((string) $gameId);
        extract($ctl->data);
        ob_start();
        include DIR_UI . 'template/default/' . $ctl->template;
        return (string) ob_get_clean();
    }

    private function publicGame(array $core = [], array $sqlSet = []): int
    {
        return $this->completeGame($this->o['owner'], $core + ['visibility' => 'public'], $sqlSet);
    }

    private function at(string $html, string $needle): int
    {
        $pos = strpos($html, $needle);
        $this->assertNotFalse($pos, $needle);
        return $pos;
    }

    private function assertInOrder(string $html, array $needles): void
    {
        $at = array_map(fn ($n) => $this->at($html, $n), $needles);
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, implode(' then ', $needles));
    }

    public function testRulesComeBeforeStatsAndFacts(): void
    {
        $g = $this->publicGame([
            'setup_md' => 'BGLTEST setup', 'win_md' => 'BGLTEST win', 'safety_md' => 'BGLTEST safety',
            'description_md' => 'BGLTEST overview', 'flavor_md' => 'BGLTEST flavor',
        ]);
        $this->child('teams', $g, ['name' => 'BGLTEST side']);
        $html = $this->page($g, 0);
        $this->assertInOrder($html, ['>Setup</h2>', '>Rules</h2>', '>Winning</h2>', '>Safety</h2>', '>Overview</h2>', '>Flavor</h2>', 'rp-stats-row', '<dl class="bgl-facts">', '>Teams</h2>', '>Objectives</h2>', 'id="bgl-layouts"']);
    }

    public function testTheShareColumnFollowsTheMainColumn(): void
    {
        $html = $this->page($this->publicGame(), $this->o['owner']);
        $body = substr($html, $this->at($html, 'class="rp-body"'));
        $this->assertInOrder($body, ['class="rp-table-area', 'class="rp-sidebar', 'id="bgl-share"']);
        $this->assertStringContainsString('id="bgl-share-h" tabindex="-1"', $body);
        $this->assertStringContainsString('A link needs only a title, a summary and the rules text.', $body);
    }

    public function testAKeeperHasShareAndDeleteUnderMore(): void
    {
        $html = $this->page($this->publicGame(), $this->o['owner']);
        $this->assertInOrder($html, ['id="bgl-share-jump"', 'id="bgl-more-actions"', 'id="bgl-print"', 'id="bgl-delete"', 'id="bgl-play"']);
        $this->assertSame(1, substr_count($html, 'id="bgl-print"'), 'Print moved out of the header');
    }

    public function testAReaderHasNoShareAndNoDelete(): void
    {
        $html = $this->page($this->publicGame(), $this->o['aMate']);
        $this->assertStringNotContainsString('id="bgl-share-jump"', $html);
        $this->assertStringNotContainsString('id="bgl-delete"', $html);
        $this->assertInOrder($html, ['id="bgl-save"', 'id="bgl-copy"', 'id="bgl-more-actions"']);
        $this->assertStringContainsString('<span class="bgl-save-label">Save</span>', $html);
    }

    public function testModerationButtonsFollowTheViewersRole(): void
    {
        $ids  = ['bgl-unshare', 'bgl-link-off-mod', 'bgl-remove', 'bgl-restore'];
        $g    = $this->publicGame([], ['share_slug' => 'bgltest' . bin2hex(random_bytes(4))]);
        $gone = $this->publicGame([], ['status' => 'removed']);
        $park = $this->completeGame($this->o['owner'], [], ['visibility' => 'park', 'scope_park_id' => $this->o['A'], 'scope_kingdom_id' => $this->o['K']]);
        $cases = [
            'keeper'       => [$g, 'owner', []],
            'reader'       => [$g, 'aMate', []],
            // Unshare reaches a park's own sharing; a public game is an admin's to unshare.
            'park officer' => [$g, 'parkOfficer', ['bgl-link-off-mod']],
            'officer, park shared' => [$park, 'parkOfficer', ['bgl-unshare']],
            'admin'        => [$g, 'admin', ['bgl-unshare', 'bgl-link-off-mod', 'bgl-remove']],
            'admin, gone'  => [$gone, 'admin', ['bgl-restore']],
        ];
        foreach ($cases as $who => [$game, $viewer, $shown]) {
            $html = $this->page($game, $this->o[$viewer]);
            foreach ($ids as $id) {
                $this->assertSame(in_array($id, $shown, true) ? 1 : 0, substr_count($html, 'id="' . $id . '"'), "$who: $id");
            }
            if ($shown !== []) {
                $this->assertInOrder($html, array_merge(['id="bgl-more-actions"'], array_map(static fn ($id) => 'id="' . $id . '"', $shown), ['</details>']));
            }
        }
    }

    public function testAVisitorSeesNoEmptyActionCard(): void
    {
        // A modifier has no primary button, so a signed-out visitor has nothing for the top row.
        $html = $this->page($this->publicGame(['is_modifier' => 1]), 0);
        $this->assertDoesNotMatchRegularExpression('~<div class="bgl-actions">\s*</div>~', $html);
        $this->assertSame(1, substr_count($html, '<div class="bgl-actions">'), 'only the one inside More');
        $this->assertInOrder($html, ['id="bgl-more-actions"', '<div class="bgl-actions">', 'id="bgl-print"', '</details>']);
    }

    public function testUseAtMyFieldNeedsAMap(): void
    {
        $g = $this->publicGame();
        $this->assertStringNotContainsString('id="bgl-fit"', $this->page($g, $this->o['owner']));
        $now = date('Y-m-d H:i:s');
        $this->bglInsert('battlegame_layout', ['battlegame_id' => $g, 'sort' => 0, 'name' => 'BGLTEST map', 'kind' => 'generic', 'grid_w' => 40, 'grid_h' => 30,
            'doc' => json_encode(['v' => 1, 'grid' => ['w' => 40, 'h' => 30], 'layers' => []]), 'doc_schema' => 1, 'element_count' => 0, 'needs_review' => 0,
            'site_rules' => '', 'acks' => '[]', 'rev' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $html = $this->page($g, $this->o['owner']);
        $this->assertInOrder($html, ['id="bgl-more-actions"', 'id="bgl-fit"']);
    }

    public function testHeldGameKeepsItsRelease(): void
    {
        $g = $this->completeGame($this->o['owner'], [], [
            'visibility' => 'private', 'scope_park_id' => $this->o['A'], 'scope_kingdom_id' => $this->o['K'],
            'hold_by' => $this->o['kingOfficer'], 'hold_level' => 'park', 'hold_reason' => 'BGLTEST', 'hold_at' => date('Y-m-d H:i:s'),
        ]);
        $html = $this->page($g, $this->o['parkOfficer']);
        $this->assertInOrder($html, ['id="bgl-release"', 'id="bgl-more-actions"']);
        $this->assertSame(1, substr_count($html, 'id="bgl-release"'));
    }
}
