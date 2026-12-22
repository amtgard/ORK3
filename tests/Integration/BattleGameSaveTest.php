<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 3, Task 2: saves, the Saved tab, sort by copies and saves. */
final class BattleGameSaveTest extends TestCase
{
    use BattleGameFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $this->o = $this->shareOrg();
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    private function pub(string $title = 'Saveable'): int
    {
        return $this->game($this->o['owner'], ['summary' => 'x'], ['title' => 'BGLTEST ' . $title, 'visibility' => 'public']);
    }

    private function savedTitles(string $who): array
    {
        $viewer = $this->bg()->viewer($this->o[$who]);
        $r = $this->bg()->search($viewer, ['scope' => 'saved', 'per_page' => 100]);
        $this->assertSame(0, $r['Status']);
        return array_map(static fn($c) => substr($c['title'], 8), $r['Rows']);
    }

    public function testSavingTwiceIsOneRowAndCountsTrackPlayers(): void
    {
        $id = $this->pub();
        $r = $this->bg()->save($id, $this->o['aMate']);
        $this->assertSame([0, true, 1], [$r['Status'], $r['Saved'], $r['SaveCount']]);
        $r = $this->bg()->save($id, $this->o['aMate']);
        $this->assertSame([0, true, 1], [$r['Status'], $r['Saved'], $r['SaveCount']]);
        $this->assertSame('1', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_save WHERE battlegame_id = $id"));
        $r = $this->bg()->save($id, $this->o['kMate']);
        $this->assertSame(2, $r['SaveCount']);
        $this->assertSame('2', (string) $this->gameRow($id)['save_count']);
        $r = $this->bg()->unsave($id, $this->o['aMate']);
        $this->assertSame([0, false, 1], [$r['Status'], $r['Saved'], $r['SaveCount']]);
        $this->assertSame('1', (string) $this->gameRow($id)['save_count']);
        $r = $this->bg()->unsave($id, $this->o['aMate']);
        $this->assertSame([0, false, 1], [$r['Status'], $r['Saved'], $r['SaveCount']], 'unsave without a row is still ok');
        $this->assertSame('1', (string) $this->gameRow($id)['save_count']);
    }

    public function testOwnGameCannotBeSavedAndHiddenGamesAreNotFound(): void
    {
        $id = $this->pub();
        $r = $this->bg()->save($id, $this->o['owner']);
        $this->assertSame([1, "This is your own game; it's already in Mine."], [$r['Status'], $r['Error']]);
        $priv = $this->game($this->o['owner']);
        $r = $this->bg()->save($priv, $this->o['aMate']);
        $this->assertSame([1, 'Battle game not found.'], [$r['Status'], $r['Error']]);
        $r = $this->bg()->save(99999999, $this->o['aMate']);
        $this->assertSame(1, $r['Status']);
        $gone = $this->game($this->o['owner'], [], ['visibility' => 'public', 'status' => 'deleted']);
        $this->assertSame(1, $this->bg()->save($gone, $this->o['aMate'])['Status']);
        $this->assertSame(3, $this->bg()->save($id, 0)['Status'], 'signed out is refused (the controller answers 5)');
    }

    public function testSlugSavesOnlyWithTheRowsOwnSlug(): void
    {
        $id = $this->game($this->o['owner'], [], ['share_slug' => 'abcdefghij012345']);
        $this->assertSame(1, $this->bg()->save($id, $this->o['outsider'])['Status']);
        $this->assertSame(1, $this->bg()->save($id, $this->o['outsider'], 'zzzzzzzzzzzzzzzz')['Status']);
        // The right slug opens the page but is not enough to save (review M4); see BattleGameReviewFixes34Test.
        $this->assertSame(1, $this->bg()->save($id, $this->o['outsider'], 'abcdefghij012345')['Status']);
    }

    public function testSuspendedCannotSaveButCanUnsave(): void
    {
        $id  = $this->pub();
        $sus = $this->player('susp', $this->o['A'], $this->o['K']);
        $this->assertSame(0, $this->bg()->save($id, $sus)['Status']);
        $this->pdo->exec("UPDATE ork_mundane SET suspended = 1 WHERE mundane_id = $sus");
        $r = $this->bg()->save($id, $sus);
        $this->assertSame([3, "Your account can't save battle games right now."], [$r['Status'], $r['Error']]);
        $r = $this->bg()->unsave($id, $sus);
        $this->assertSame([0, false], [$r['Status'], $r['Saved']]);
        $this->assertSame('0', (string) $this->gameRow($id)['save_count']);
    }

    public function testSavedTabListsExactlyTheSavedVisibleGames(): void
    {
        $a = $this->pub('Alpha');
        $b = $this->pub('Bravo');
        $this->pub('Charlie');
        $this->bg()->save($a, $this->o['aMate']);
        $this->bg()->save($b, $this->o['aMate']);
        $this->assertSame(['Alpha', 'Bravo'], $this->sorted($this->savedTitles('aMate')));
        $this->assertSame([], $this->savedTitles('kMate'));

        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'private' WHERE battlegame_id = $a");
        $this->assertSame(['Bravo'], $this->savedTitles('aMate'), 'a game that became private drops out of the tab');
        $this->assertSame('1', (string) $this->gameRow($a)['save_count'], 'its save_count is unchanged');
        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'public' WHERE battlegame_id = $a");
        $this->assertSame(['Alpha', 'Bravo'], $this->sorted($this->savedTitles('aMate')), 'it comes back when re-shared');

        $this->pdo->exec("UPDATE ork_battlegame SET status = 'removed' WHERE battlegame_id = $b");
        $this->assertSame(['Alpha'], $this->savedTitles('aMate'));
        $viewer = BattleGame::emptyViewer();
        $this->assertSame([], $this->bg()->search($viewer, ['scope' => 'saved'])['Rows'], 'signed out has no saved tab');
    }

    public function testUnsaveOfAHiddenGameStillWorksAndLeaksNothing(): void
    {
        $a = $this->pub('Hide');
        $this->bg()->save($a, $this->o['aMate']);
        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'private' WHERE battlegame_id = $a");
        $r = $this->bg()->unsave($a, $this->o['aMate']);
        $this->assertSame([0, false, 0], [$r['Status'], $r['Saved'], $r['SaveCount']]);
        $this->assertSame('0', (string) $this->gameRow($a)['save_count']);
    }

    public function testSortByCopiesAndSaves(): void
    {
        $x = $this->pub('SortX');
        $y = $this->pub('SortY');
        $z = $this->pub('SortZ');
        $this->pdo->exec("UPDATE ork_battlegame SET copy_count = 5, save_count = 1 WHERE battlegame_id = $x");
        $this->pdo->exec("UPDATE ork_battlegame SET copy_count = 2, save_count = 9 WHERE battlegame_id = $y");
        $this->pdo->exec("UPDATE ork_battlegame SET copy_count = 0, save_count = 3 WHERE battlegame_id = $z");
        $viewer = $this->bg()->viewer($this->o['outsider']);
        $order = function (string $sort) use ($viewer): array {
            $r = $this->bg()->search($viewer, ['sort' => $sort, 'q' => 'Sort', 'per_page' => 100]);
            return array_map(static fn($c) => substr($c['title'], 8), $r['Rows']);
        };
        $this->assertSame(['SortX', 'SortY', 'SortZ'], $order('copies'));
        $this->assertSame(['SortY', 'SortZ', 'SortX'], $order('saves'));
    }

    public function testCardsCarrySavedAndGetCarriesSaved(): void
    {
        $id = $this->pub('Card');
        $this->bg()->save($id, $this->o['aMate']);
        $r = $this->bg()->search($this->bg()->viewer($this->o['aMate']), ['q' => 'Card']);
        $this->assertTrue($r['Rows'][0]['saved']);
        $r = $this->bg()->search($this->bg()->viewer($this->o['kMate']), ['q' => 'Card']);
        $this->assertFalse($r['Rows'][0]['saved']);
        $this->assertTrue($this->bg()->get($id, $this->o['aMate'])['Game']['saved']);
        $this->assertFalse($this->bg()->get($id, $this->o['kMate'])['Game']['saved']);
    }

    private function sorted(array $a): array
    {
        sort($a);
        return $a;
    }
}
