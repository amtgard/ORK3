<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 8: the play log ("We played this"). */
final class BattleGamePlayTest extends TestCase
{
    use BattleGameFieldFixture;
    use BattleGameAttendanceFixture;

    /** @var array<string, int> */
    private array $o;
    private string $today;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        $this->today = date('Y-m-d');
    }

    protected function tearDown(): void
    {
        $this->bgaCleanup();
        $this->tearDownBattleGameFieldFixture();
    }

    private function pl(): BattleGamePlay
    {
        return new BattleGamePlay();
    }

    private function pubGame(): int
    {
        return $this->game($this->o['owner'], ['total_min' => 2, 'total_max' => 20, 'summary' => 'x'], ['visibility' => 'public']);
    }

    private function layoutFor(int $gameId): int
    {
        $now = date('Y-m-d H:i:s');
        return $this->bglInsert('battlegame_layout', ['battlegame_id' => $gameId, 'name' => 'BGLTEST layout', 'kind' => 'generic', 'grid_w' => 10, 'grid_h' => 10,
            'doc' => '{}', 'created_at' => $now, 'updated_at' => $now]);
    }

    public function testAnOfficerCanLogAndAnOrdinaryPlayerCannot(): void
    {
        $g = $this->pubGame();
        $this->assertSame(3, $this->pl()->log($this->o['aMate'], $g, $this->o['A'], $this->today, 6, null, null)['Status']);
        $this->assertSame(3, $this->pl()->log($this->o['outsider'], $g, $this->o['A'], $this->today, 6, null, null)['Status']);
        $this->assertSame(3, $this->pl()->log(0, $g, $this->o['A'], $this->today, 6, null, null)['Status']);
        $r = $this->pl()->log($this->o['parkOfficer'], $g, $this->o['A'], $this->today, 6, null, null);
        $this->assertSame(0, $r['Status']);
        $this->assertFalse($r['Existing']);
        $this->assertSame(3, $this->pl()->log($this->o['parkOfficer'], $g, $this->o['A2'], $this->today, 6, null, null)['Status']);
    }

    /** A double tap (the same log again within REPEAT_SECONDS) is the same play, not a second one. */
    public function testADoubleTapIsTheSamePlay(): void
    {
        $g = $this->pubGame();
        $a = $this->pl()->log($this->o['parkOfficer'], $g, $this->o['A'], $this->today, 6, null, null);
        $b = $this->pl()->log($this->o['parkOfficer'], $g, $this->o['A'], $this->today, 7, null, null);
        $this->assertFalse($a['Existing']);
        $this->assertSame($a['PlayId'], $b['PlayId']);
        $this->assertTrue($b['Existing']);
        $this->assertSame(1, $this->pl()->countForGame($g));
    }

    /** Review head-reeve-10: the same game can be played (and logged) several times in one day, and Undo takes back one play. */
    public function testTheSameGameCanBeLoggedSeveralTimesADayAndUndoTakesBackOne(): void
    {
        $g = $this->pubGame();
        $o = $this->o['parkOfficer'];
        $back = date('Y-m-d H:i:s', time() - BattleGamePlay::REPEAT_SECONDS - 60);
        $first = $this->pl()->log($o, $g, $this->o['A'], $this->today, 6, null, null);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_play SET created_at = '$back' WHERE play_id = " . (int) $first['PlayId']);
        $second = $this->pl()->log($o, $g, $this->o['A'], $this->today, 8, null, null);
        $this->assertSame(0, $second['Status']);
        $this->assertFalse($second['Existing'], 'a later log the same day is another play');
        $this->assertNotSame($first['PlayId'], $second['PlayId']);
        $this->assertSame(2, $this->pl()->countForGame($g));
        // Another officer logging the same game the same day is a play of its own too.
        $third = $this->pl()->log($this->o['kingOfficer'], $g, $this->o['A'], $this->today, null, null, null);
        $this->assertSame(0, $third['Status']);
        $this->assertFalse($third['Existing']);
        $this->assertSame(3, $this->pl()->countForGame($g));

        $this->assertSame(0, $this->pl()->undo($o, $second['PlayId'])['Status']);
        $left = array_map(static fn ($r) => $r['play_id'], $this->pl()->listForPark($o, $this->o['A'], $this->today, $this->today)['Plays']);
        $this->assertContains($first['PlayId'], $left, 'Undo took back only the play it named');
        $this->assertNotContains($second['PlayId'], $left);
        $this->assertContains($third['PlayId'], $left);
        $this->assertSame(0, $this->pl()->lastPlayedDays($this->o['A'], [$g], $this->today)[$g], 'played today still');
    }

    public function testThePlayLogHasNoOnePlayADayKey(): void
    {
        $keys = $this->pdo->query('SHOW INDEX FROM ' . DB_PREFIX . 'battlegame_play WHERE Non_unique = 0')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(['PRIMARY'], array_values(array_unique(array_column($keys, 'Key_name'))), 'run db-migrations/2026-12-22-battle-game-plays-per-day.sql');
    }

    public function testALayoutMustBelongToTheGame(): void
    {
        $g = $this->pubGame();
        $other = $this->pubGame();
        $mine = $this->layoutFor($g);
        $theirs = $this->layoutFor($other);
        $this->assertSame(1, $this->pl()->log($this->o['parkOfficer'], $g, $this->o['A'], $this->today, null, $theirs, null)['Status']);
        $this->assertSame(0, $this->pl()->log($this->o['parkOfficer'], $g, $this->o['A'], $this->today, null, $mine, null)['Status']);
    }

    public function testDatesAndCountsAreChecked(): void
    {
        $g = $this->pubGame();
        $o = $this->o['parkOfficer'];
        $this->assertSame(1, $this->pl()->log($o, $g, $this->o['A'], date('Y-m-d', strtotime('+1 day')), null, null, null)['Status']);
        $this->assertSame(1, $this->pl()->log($o, $g, $this->o['A'], date('Y-m-d', strtotime('-90 days')), null, null, null)['Status']);
        $this->assertSame(1, $this->pl()->log($o, $g, $this->o['A'], 'junk', null, null, null)['Status']);
        $this->assertSame(1, $this->pl()->log($o, $g, $this->o['A'], $this->today, 0, null, null)['Status']);
        $this->assertSame(1, $this->pl()->log($o, $g, 0, $this->today, null, null, null)['Status']);
        $this->assertSame(0, $this->pl()->log($o, $g, $this->o['A'], date('Y-m-d', strtotime('-5 days')), null, null, null)['Status']);
    }

    public function testAGameTheOfficerCannotSeeCannotBeLogged(): void
    {
        $private = $this->game($this->o['owner'], ['summary' => 'x']);
        $this->assertSame(1, $this->pl()->log($this->o['parkOfficer'], $private, $this->o['A'], $this->today, null, null, null)['Status']);
        $this->assertSame(0, $this->pl()->countForGame($private));
    }

    public function testOnlyTheLoggerCanUndoAndOnlyOnTheSameDay(): void
    {
        $g = $this->pubGame();
        $id = $this->pl()->log($this->o['parkOfficer'], $g, $this->o['A'], $this->today, null, null, null)['PlayId'];
        $this->assertSame(3, $this->pl()->undo($this->o['kingOfficer'], $id)['Status']);
        $this->assertSame(3, $this->pl()->undo(0, $id)['Status']);
        $this->assertSame(0, $this->pl()->undo($this->o['parkOfficer'], $id)['Status']);
        $this->assertSame(1, $this->pl()->undo($this->o['parkOfficer'], $id)['Status']);
        $old = $this->pl()->log($this->o['parkOfficer'], $g, $this->o['A'], $this->today, null, null, null)['PlayId'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_play SET created_at = '" . date('Y-m-d H:i:s', strtotime('-1 day')) . "' WHERE play_id = $old");
        $this->assertSame(3, $this->pl()->undo($this->o['parkOfficer'], $old)['Status']);
    }

    public function testLoggingNeverTouchesAttendance(): void
    {
        $g = $this->pubGame();
        $p = $this->player('att', $this->o['A'], $this->o['K']);
        $this->bgaSignIn($this->o['A'], $this->o['K'], $p);
        $before = $this->bgaRowCount($this->o['A']);
        $this->pl()->log($this->o['parkOfficer'], $g, $this->o['A'], $this->today, 3, null, null);
        $this->assertSame($before, $this->bgaRowCount($this->o['A']));
    }

    public function testThePlayListIsForOfficersAndHidesTitlesOfGamesTheyCannotSee(): void
    {
        $pub = $this->pubGame();
        $priv = $this->game($this->o['owner'], ['summary' => 'x'], ['title' => 'BGLTEST Secret']);
        $this->bgaPlay($pub, $this->o['A'], $this->today, $this->o['owner']);
        $this->bgaPlay($priv, $this->o['A'], $this->today, $this->o['owner']);
        $this->assertSame(3, $this->pl()->listForPark($this->o['aMate'], $this->o['A'], null, null)['Status']);
        $this->assertSame(3, $this->pl()->listForPark(0, $this->o['A'], null, null)['Status']);
        $r = $this->pl()->listForPark($this->o['parkOfficer'], $this->o['A'], null, null);
        $this->assertSame(0, $r['Status']);
        $titles = array_map(static fn ($p) => $p['game']['title'], $r['Plays']);
        $this->assertContains('A game you cannot see', $titles);
        $this->assertNotContains('BGLTEST Secret', $titles);
        $this->assertStringNotContainsString('Secret', json_encode($r));
    }

    public function testParksForListsOnlyParksTheCallerMayLogAt(): void
    {
        $this->assertSame([], $this->pl()->parksFor($this->o['aMate']));
        $this->assertSame([], $this->pl()->parksFor(0));
        $ids = array_map(static fn ($p) => $p['id'], $this->pl()->parksFor($this->o['parkOfficer']));
        $this->assertSame([$this->o['A']], $ids);
    }

    public function testTheGamePayloadCarriesThePlayCount(): void
    {
        $g = $this->pubGame();
        $this->bgaPlay($g, $this->o['A'], $this->today, $this->o['owner']);
        $this->bgaPlay($g, $this->o['A2'], $this->today, $this->o['owner']);
        $r = (new BattleGame())->get($g, $this->o['aMate']);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(2, $r['Game']['play_count'] ?? $r['play_count'] ?? null);
    }
}
