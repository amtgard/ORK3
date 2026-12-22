<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Review gatekeeper-18: a player credited on a game confirms the credit before their name shows, and may remove it at any time.
 * Needs db-migrations/2026-12-22-battle-game-credit-confirm.sql in ork_test.
 */
final class BattleGameCreditConsentTest extends TestCase
{
    use BattleGameFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $this->o = $this->shareOrg();
        $this->o['credited'] = $this->player('credited', $this->o['A2'], $this->o['K']);
        $this->o['other']    = $this->player('othercred', $this->o['A2'], $this->o['K']);
        if ($this->pdo->query("SHOW COLUMNS FROM ork_battlegame_credit LIKE 'confirmed_at'")->fetch() === false) {
            $this->markTestSkipped('2026-12-22-battle-game-credit-confirm.sql is not applied to ork_test.');
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    /** A game the owner writes through the domain, crediting themselves and $this->o['credited']. Returns [id, rev]. */
    private function creditedGame(bool $public = true): array
    {
        $doc = [
            'core' => ['title' => 'BGLTEST consent ' . bin2hex(random_bytes(3))],
            'credits' => [
                ['key' => 'c0', 'role' => 'original_author', 'mundane_id' => $this->o['owner'], 'person_name' => 'BGLTEST owner'],
                ['key' => 'c1', 'role' => 'adapter', 'mundane_id' => $this->o['credited'], 'person_name' => 'BGLTEST credited'],
                ['key' => 'c2', 'role' => 'inspired_by', 'person_name' => 'BGLTEST free text'],
            ],
        ];
        $r = $this->bg()->create($this->o['owner'], $doc);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->trackGame($r['Id']);
        if ($public) {
            $this->pdo->exec('UPDATE ork_battlegame SET visibility = \'public\' WHERE battlegame_id = ' . (int) $r['Id']);
        }
        return [(int) $r['Id'], (int) $r['Rev']];
    }

    private function creditId(int $gameId, int $mundaneId): int
    {
        return (int) $this->scalar("SELECT credit_id FROM ork_battlegame_credit WHERE battlegame_id = $gameId AND mundane_id = $mundaneId");
    }

    private function names(array $get): array
    {
        $this->assertSame(0, $get['Status'], json_encode($get));
        return array_column($get['Game']['credits'], 'person_name');
    }

    private function actions(int $id): array
    {
        return $this->pdo->query("SELECT action FROM ork_battlegame_activity WHERE subject_type = 'game' AND subject_id = $id ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testTheAuthorsOwnCreditIsConfirmedAndAnotherPlayersIsPending(): void
    {
        [$id] = $this->creditedGame();
        $this->assertNotNull($this->scalar("SELECT confirmed_at FROM ork_battlegame_credit WHERE battlegame_id = $id AND mundane_id = {$this->o['owner']}"));
        $this->assertNull($this->scalar("SELECT confirmed_at FROM ork_battlegame_credit WHERE credit_id = " . $this->creditId($id, $this->o['credited'])) ?: null);
    }

    public function testOnlyKeepersAndTheCreditedPlayerSeeAPendingName(): void
    {
        [$id] = $this->creditedGame();
        $this->assertSame(['BGLTEST owner', 'BGLTEST free text'], $this->names($this->bg()->get($id, $this->o['outsider'])));
        $this->assertSame(['BGLTEST owner', 'BGLTEST free text'], $this->names($this->bg()->get($id, 0)), 'signed out');
        $owner = $this->bg()->get($id, $this->o['owner']);
        $this->assertSame(['BGLTEST owner', 'BGLTEST credited', 'BGLTEST free text'], $this->names($owner));
        $this->assertSame([false, true, false], array_column($owner['Game']['credits'], 'pending'));
        $this->assertSame([false], array_column($owner['Game']['my_credits'], 'pending'), 'the owner\'s own credit is confirmed');
        $me = $this->bg()->get($id, $this->o['credited']);
        $this->assertSame(['BGLTEST owner', 'BGLTEST credited', 'BGLTEST free text'], $this->names($me));
        $this->assertSame([['id' => $this->creditId($id, $this->o['credited']), 'role' => 'adapter', 'pending' => true]], $me['Game']['my_credits']);
    }

    public function testSearchByThePlayerOrTheirNameFindsOnlyConfirmedCredits(): void
    {
        [$id] = $this->creditedGame();
        $ids = fn (array $f) => array_column($this->bg()->search(BattleGame::emptyViewer(), $f + ['per_page' => 100])['Rows'], 'id');
        $this->assertNotContains($id, $ids(['credit_id' => (string) $this->o['credited']]));
        $this->assertNotContains($id, $ids(['credit' => 'BGLTEST credited']));
        $this->assertContains($id, $ids(['credit_id' => (string) $this->o['owner']]));
        $this->assertSame(0, $this->bg()->confirmCredit($this->creditId($id, $this->o['credited']), $this->o['credited'])['Status']);
        $this->assertContains($id, $ids(['credit_id' => (string) $this->o['credited']]));
        $this->assertContains($id, $ids(['credit' => 'BGLTEST credited']));
    }

    public function testTheCreditedPlayerConfirmsAndOnlyThey(): void
    {
        [$id] = $this->creditedGame();
        $cid = $this->creditId($id, $this->o['credited']);
        foreach (['other', 'owner', 'admin'] as $who) {
            $this->assertSame([1, 'Credit not found.'], array_values(array_intersect_key($this->bg()->confirmCredit($cid, $this->o[$who]), ['Status' => 1, 'Error' => 1])), $who);
        }
        $this->assertSame(3, $this->bg()->confirmCredit($cid, 0)['Status'], 'signed out');
        $r = $this->bg()->confirmCredit($cid, $this->o['credited']);
        $this->assertSame([0, $cid, $id], [$r['Status'], $r['CreditId'], $r['GameId']], json_encode($r));
        $this->assertContains('BGLTEST credited', $this->names($this->bg()->get($id, $this->o['outsider'])));
        $this->assertSame(0, $this->bg()->confirmCredit($cid, $this->o['credited'])['Status'], 'confirming twice is harmless');
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_activity WHERE subject_type = 'game' AND subject_id = $id AND action = 'credit_confirm' AND mundane_id = {$this->o['credited']}"));
    }

    public function testTheCreditedPlayerSeesWaitingCreditsEvenOnAPrivateGame(): void
    {
        [$priv] = $this->creditedGame(false);
        [$pub]  = $this->creditedGame();
        $r = $this->bg()->creditsWaiting($this->o['credited']);
        $this->assertSame(0, $r['Status']);
        $byGame = array_column($r['Rows'], null, 'game_id');
        $this->assertArrayHasKey($priv, $byGame);
        $this->assertArrayHasKey($pub, $byGame);
        $this->assertFalse($byGame[$priv]['viewable'], 'a private game is listed by title only');
        $this->assertTrue($byGame[$pub]['viewable']);
        $this->assertSame([], $this->bg()->creditsWaiting($this->o['other'])['Rows']);
        $this->assertSame(3, $this->bg()->creditsWaiting(0)['Status']);
        // Confirming takes it off the list; so does a removed game.
        $this->bg()->confirmCredit($byGame[$pub]['credit_id'], $this->o['credited']);
        $this->pdo->exec("UPDATE ork_battlegame SET status = 'removed' WHERE battlegame_id = $priv");
        $this->assertSame([], array_column($this->bg()->creditsWaiting($this->o['credited'])['Rows'], 'game_id'));
    }

    public function testTheCreditedPlayerRemovesTheirCreditAndAStaleEditorCannotPutItBack(): void
    {
        [$id, $rev] = $this->creditedGame();
        $cid = $this->creditId($id, $this->o['credited']);
        $this->bg()->confirmCredit($cid, $this->o['credited']);
        $this->assertSame([1, 'Credit not found.'], [$this->bg()->removeCredit($cid, $this->o['other'])['Status'], $this->bg()->removeCredit($cid, $this->o['other'])['Error']]);
        $editorDoc = $this->bg()->get($id, $this->o['owner'])['Game'];
        $r = $this->bg()->removeCredit($cid, $this->o['credited']);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_credit WHERE credit_id = $cid"));
        $this->assertSame($rev + 1, (int) $this->gameRow($id)['rev'], 'the rev moves on');
        $this->assertContains('credit_remove', $this->actions($id));
        $stale = $this->bg()->update($id, $this->o['owner'], ['core' => $editorDoc['core'], 'credits' => $editorDoc['credits']], $rev);
        $this->assertNotSame(0, $stale['Status'], 'the editor that still had the credit is refused as stale');
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_credit WHERE battlegame_id = $id AND mundane_id = {$this->o['credited']}"));
        $this->assertSame([1, 'Credit not found.'], [$this->bg()->removeCredit($cid, $this->o['credited'])['Status'], $this->bg()->removeCredit($cid, $this->o['credited'])['Error']]);
    }

    public function testAReadOnlyPlayerMayRemoveButNotConfirm(): void
    {
        [$id] = $this->creditedGame();
        $cid = $this->creditId($id, $this->o['credited']);
        $this->pdo->exec('UPDATE ork_mundane SET suspended = 1 WHERE mundane_id = ' . $this->o['credited']);
        $this->assertSame(3, $this->bg()->confirmCredit($cid, $this->o['credited'])['Status']);
        $this->assertSame(0, $this->bg()->removeCredit($cid, $this->o['credited'])['Status']);
    }

    public function testAnEditKeepsConsentUnlessTheCreditNamesSomeoneElse(): void
    {
        [$id, $rev] = $this->creditedGame();
        $cid = $this->creditId($id, $this->o['credited']);
        $this->bg()->confirmCredit($cid, $this->o['credited']);
        $g = $this->bg()->get($id, $this->o['owner'])['Game'];
        $r = $this->bg()->update($id, $this->o['owner'], ['core' => $g['core'] + ['summary' => 'BGLTEST edited'], 'credits' => $g['credits']], $rev);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertNotNull($this->scalar("SELECT confirmed_at FROM ork_battlegame_credit WHERE credit_id = $cid"), 'same player: still confirmed');
        $g = $this->bg()->get($id, $this->o['owner'])['Game'];
        foreach ($g['credits'] as $i => $c) {
            if ((int) $c['id'] === $cid) {
                $g['credits'][$i]['mundane_id'] = $this->o['other'];
                $g['credits'][$i]['person_name'] = 'BGLTEST other';
            }
        }
        $r = $this->bg()->update($id, $this->o['owner'], ['core' => $g['core'], 'credits' => $g['credits']], $r['Rev']);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertNull($this->scalar("SELECT confirmed_at FROM ork_battlegame_credit WHERE credit_id = $cid") ?: null, 'another player: pending again');
        $this->assertNotContains('BGLTEST other', $this->names($this->bg()->get($id, $this->o['outsider'])));
    }

    public function testACopyAsksAgainButTheCopierCreditsThemselvesFreely(): void
    {
        [$id] = $this->creditedGame();
        $this->bg()->confirmCredit($this->creditId($id, $this->o['credited']), $this->o['credited']);
        $c = $this->bg()->copy($id, $this->o['outsider']);
        $this->assertSame(0, $c['Status'], json_encode($c));
        $this->trackGame($c['Id']);
        $this->pdo->exec('UPDATE ork_battlegame SET visibility = \'public\' WHERE battlegame_id = ' . (int) $c['Id']);
        $this->assertSame(['BGLTEST free text'], $this->names($this->bg()->get($c['Id'], $this->o['aMate'])), 'the copy names nobody until they confirm it there');
        // The credited player copying the game confirms their own credit on the copy.
        $c2 = $this->bg()->copy($id, $this->o['credited']);
        $this->trackGame($c2['Id']);
        $this->assertNotNull($this->scalar("SELECT confirmed_at FROM ork_battlegame_credit WHERE battlegame_id = {$c2['Id']} AND mundane_id = {$this->o['credited']}"));
    }
}
