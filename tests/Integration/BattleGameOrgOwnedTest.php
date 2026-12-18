<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Phase 11: games kept by a park or a kingdom. Org shape: kingdom K with principality P; parks A, A2 in K, B in P,
 * R (retired) in K; unrelated kingdom X with park XP. Viewers (all fixture players):
 *   Au author (no office), Mem member of A, OA officer of A, OK officer of K, OP officer of P, OB officer of B,
 *   OX officer of X, RO suspended officer of A, PB penalty-boxed officer of A, Adm admin (no officer rows).
 */
final class BattleGameOrgOwnedTest extends TestCase
{
    use BattleGameFixture;

    /** @var array<string, int> */
    private array $o = [];

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $o = &$this->o;
        $o['K']  = $this->kingdom('K');
        $o['P']  = $this->kingdom('P', $o['K']);
        $o['X']  = $this->kingdom('X');
        $o['A']  = $this->park($o['K'], 'A');
        $o['A2'] = $this->park($o['K'], 'A2');
        $o['B']  = $this->park($o['P'], 'B');
        $o['R']  = $this->park($o['K'], 'R');
        $o['XP'] = $this->park($o['X'], 'XP');
        $this->pdo->exec("UPDATE ork_park SET active = 'Retired' WHERE park_id = " . (int) $o['R']);
        $o['Au']  = $this->player('au', $o['A'], $o['K']);
        $o['Mem'] = $this->player('mem', $o['A'], $o['K']);
        $o['OA']  = $this->player('oa', $o['A'], $o['K']);
        $this->officer($o['OA'], 'park', $o['A']);
        $o['OK']  = $this->player('ok', $o['XP'], $o['X']);
        $this->officer($o['OK'], 'kingdom', $o['K']);
        $o['OP']  = $this->player('op', $o['XP'], $o['X']);
        $this->officer($o['OP'], 'kingdom', $o['P']);
        $o['OB']  = $this->player('ob', $o['XP'], $o['X']);
        $this->officer($o['OB'], 'park', $o['B']);
        $o['OX']  = $this->player('ox', $o['XP'], $o['X']);
        $this->officer($o['OX'], 'kingdom', $o['X']);
        $o['RO']  = $this->player('ro', $o['A'], $o['K'], ['suspended' => 1]);
        $this->officer($o['RO'], 'park', $o['A']);
        $o['PB']  = $this->player('pb', $o['A'], $o['K'], ['penalty_box' => 1]);
        $this->officer($o['PB'], 'park', $o['A']);
        $o['Adm'] = $this->player('adm', $o['XP'], $o['X']);
        $this->officer($o['Adm'], 'admin', 0);
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    /** A fresh instance: the viewer cache is per instance, so a change in office shows. */
    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    private function make(int $uid, string $type, int $id, string $title = 'BGLTEST org'): array
    {
        $r = $this->bg()->create($uid, ['core' => ['title' => $title]], $type, $id);
        if ($r['Status'] === 0) {
            $this->trackGame($r['Id']);
        }
        return $r;
    }

    private function gameOf(array $r): int
    {
        $this->assertSame(0, $r['Status'], json_encode($r));
        return (int) $r['Id'];
    }

    private function docOf(array $game, array $coreSet = []): array
    {
        $doc = ['core' => $coreSet + $game['core']];
        foreach (['modes', 'purposes', 'tags', 'teams', 'roles', 'objectives', 'restrictions', 'props', 'variants', 'credits', 'objects', 'zones', 'staff'] as $l) {
            $doc[$l] = $game[$l];
        }
        return $doc;
    }

    // ------------------------------------------------------------------ Task 4: create

    public function testOwnersForMatchesTheFieldList(): void
    {
        $field = new BattleGameField();
        foreach (['Au', 'Mem', 'OA', 'OK', 'OP', 'OB', 'OX', 'RO', 'PB', 'Adm'] as $who) {
            $this->assertSame($field->ownersFor($this->o[$who]), $this->bg()->ownersFor($this->o[$who]), $who);
        }
        $this->assertSame([], $this->bg()->ownersFor(0));
        $types = array_column($this->bg()->ownersFor($this->o['OK']), 'type');
        $this->assertContains('kingdom', $types);
        $this->assertContains('park', $types);
        $labels = array_column($this->bg()->ownersFor($this->o['OA']), 'label');
        $this->assertSame('Me', $labels[0]);
        $this->assertCount(2, $labels);
    }

    public function testWhoMayCreateForWhom(): void
    {
        $o = $this->o;
        $id = $this->gameOf($this->make($o['OA'], 'park', $o['A']));
        $row = $this->gameRow($id);
        $this->assertSame('park', $row['owner_type']);
        $this->assertSame($o['A'], (int) $row['owner_id']);
        $this->assertSame($o['OA'], (int) $row['owner_mundane_id']);
        $this->assertSame($o['OA'], (int) $row['updated_by']);
        $this->assertSame('private', $row['visibility']);
        $this->assertSame('for park #' . $o['A'], $this->scalar("SELECT detail FROM ork_battlegame_activity WHERE subject_id = $id AND action = 'create'"));

        $this->gameOf($this->make($o['OK'], 'park', $o['A']));
        $this->gameOf($this->make($o['OK'], 'park', $o['B']));
        $this->gameOf($this->make($o['OK'], 'kingdom', $o['P']));
        $this->gameOf($this->make($o['OK'], 'kingdom', $o['K']));
        $this->gameOf($this->make($o['OP'], 'park', $o['B']));
        $this->gameOf($this->make($o['OP'], 'kingdom', $o['P']));
        $this->assertSame(3, $this->make($o['OP'], 'kingdom', $o['K'])['Status'], 'authority flows down only (D24)');
        $this->assertSame(3, $this->make($o['OP'], 'park', $o['A'])['Status']);
        $this->assertSame(3, $this->make($o['OB'], 'park', $o['A'])['Status']);
        $this->assertSame(3, $this->make($o['Mem'], 'park', $o['A'])['Status']);
        $this->assertSame(3, $this->make($o['Au'], 'park', $o['A'])['Status']);
        $this->assertSame(3, $this->make($o['RO'], 'park', $o['A'])['Status'], 'a read-only officer cannot create');
        $this->assertSame(3, $this->make($o['PB'], 'park', $o['A'])['Status']);
        $this->assertSame(3, $this->make($o['Adm'], 'park', $o['A'])['Status'], 'an admin has no officer row');
        $this->assertSame(3, $this->make($o['OK'], 'park', $o['R'])['Status'], 'a retired park is not a target');
        $r = $this->make($o['OA'], 'planet', 1);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Pick who should keep this game.', $r['Error']);
        $this->assertSame(3, $this->make($o['OA'], 'player', $o['Mem'])['Status'], 'a player owner must be the caller');
        $this->assertSame("You can't make games for someone else.", $this->make($o['OA'], 'player', $o['Mem'])['Error']);
        $this->assertSame("You can't make games for that park.", $this->make($o['OB'], 'park', $o['A'])['Error']);
        $this->assertSame("You can't make games for that kingdom.", $this->make($o['OA'], 'kingdom', $o['K'])['Error']);
        $pid = $this->gameOf($this->make($o['Au'], 'player', 0));
        $this->assertSame('player', $this->gameRow($pid)['owner_type']);
        $this->assertSame($o['Au'], (int) $this->gameRow($pid)['owner_id']);
        $this->assertNull($this->scalar("SELECT detail FROM ork_battlegame_activity WHERE subject_id = $pid AND action = 'create'"));
    }

    public function testOrgCreateDefaultCreditNamesTheOrg(): void
    {
        $o = $this->o;
        $id = $this->gameOf($this->make($o['OA'], 'park', $o['A']));
        $credit = $this->pdo->query("SELECT * FROM ork_battlegame_credit WHERE battlegame_id = $id")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('original_author', $credit['role']);
        $this->assertSame($o['OA'], (int) $credit['mundane_id']);
        $this->assertSame($o['A'], (int) $credit['park_id']);
        $kid = $this->gameOf($this->make($o['OK'], 'kingdom', $o['K']));
        $credit = $this->pdo->query("SELECT * FROM ork_battlegame_credit WHERE battlegame_id = $kid")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($o['K'], (int) $credit['kingdom_id']);
        $pid = $this->gameOf($this->make($o['Au'], 'player', 0));
        $credit = $this->pdo->query("SELECT * FROM ork_battlegame_credit WHERE battlegame_id = $pid")->fetch(PDO::FETCH_ASSOC);
        $this->assertNull($credit['park_id']);
    }

    public function testOrgLimitAndDailyLimit(): void
    {
        $o = $this->o;
        $old = date('Y-m-d H:i:s', time() - 90000);
        $this->pdo->exec(
            "INSERT INTO ork_battlegame (owner_mundane_id, owner_type, owner_id, title, created_at, updated_at)
             SELECT {$o['Au']}, 'park', {$o['A']}, CONCAT('BGLTEST bulk ', seq), '$old', '$old' FROM seq_1_to_500"
        );
        $r = $this->make($o['OA'], 'park', $o['A']);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('That park has 500 battle games already. Delete one to add another.', $r['Error']);
        // Another park, and the same person's own games, are unaffected.
        $this->gameOf($this->make($o['OK'], 'park', $o['A2']) ?: []);
        $this->gameOf($this->make($o['OA'], 'player', 0));
        // The 500 games above were authored by Au and are old: the daily limit counts the AUTHOR.
        for ($i = 0; $i < 28; $i++) {
            $this->game($o['OK']);
        }
        $this->assertSame(0, $this->make($o['OK'], 'kingdom', $o['K'])['Status']);     // 30th today (1 above + 28 + this)
        $r = $this->make($o['OK'], 'kingdom', $o['K']);
        $this->assertSame(1, $r['Status']);
        $this->assertSame("You've added 30 battle games today. Try again tomorrow.", $r['Error']);
    }

    public function testKingdomCap(): void
    {
        $o = $this->o;
        $old = date('Y-m-d H:i:s', time() - 90000);
        $this->pdo->exec(
            "INSERT INTO ork_battlegame (owner_mundane_id, owner_type, owner_id, title, created_at, updated_at)
             SELECT {$o['Au']}, 'kingdom', {$o['K']}, CONCAT('BGLTEST kbulk ', seq), '$old', '$old' FROM seq_1_to_500"
        );
        $this->assertSame('That kingdom has 500 battle games already. Delete one to add another.', $this->make($o['OK'], 'kingdom', $o['K'])['Error']);
    }

    public function testPlayerLimitCountsLegacyRowsAndNotOrgGamesTheyAuthored(): void
    {
        $o = $this->o;
        $old = date('Y-m-d H:i:s', time() - 90000);
        // 299 legacy rows (owner_id 0) plus 50 org games the same person only authored: the personal count is 299.
        $this->pdo->exec(
            "INSERT INTO ork_battlegame (owner_mundane_id, title, created_at, updated_at)
             SELECT {$o['Au']}, CONCAT('BGLTEST leg ', seq), '$old', '$old' FROM seq_1_to_299"
        );
        $this->pdo->exec(
            "INSERT INTO ork_battlegame (owner_mundane_id, owner_type, owner_id, title, created_at, updated_at)
             SELECT {$o['Au']}, 'park', {$o['A2']}, CONCAT('BGLTEST org ', seq), '$old', '$old' FROM seq_1_to_50"
        );
        $this->gameOf($this->make($o['Au'], 'player', 0));
        $r = $this->make($o['Au'], 'player', 0);
        $this->assertSame('You have reached the limit of 300 battle games. Delete one to add another.', $r['Error']);
    }

    // ------------------------------------------------------------------ Task 4: edit and delete by officers

    public function testOfficersEditAndDeleteTheParksGame(): void
    {
        $o = $this->o;
        $id = $this->gameOf($this->make($o['OA'], 'park', $o['A']));
        $game = $this->bg()->get($id, $o['OA'])['Game'];
        $doc = $this->docOf($game, ['title' => 'BGLTEST edited by K']);
        $r = $this->bg()->update($id, $o['OK'], $doc, $game['rev']);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $row = $this->gameRow($id);
        $this->assertSame($o['OK'], (int) $row['updated_by']);
        $this->assertSame($o['OA'], (int) $row['owner_mundane_id'], 'the author never changes');
        $this->assertSame('BGLTEST edited by K', $row['title']);
        // The same private game: outsiders and the author-with-no-office see "not found", never "not allowed".
        foreach (['OB', 'Au', 'Mem', 'Adm', 'OX', 'OP'] as $who) {
            $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $this->bg()->update($id, $o[$who], $doc, $row['rev']), $who);
            $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $this->bg()->delete($id, $o[$who]), $who);
        }
        $this->assertSame(3, $this->bg()->update($id, $o['RO'], $doc, (int) $row['rev'])['Status'], 'a read-only officer reads but cannot edit');
        $this->assertSame(3, $this->bg()->delete($id, $o['RO'])['Status']);
        // A shared game: a viewer who is not a manager is refused with 3, not 1.
        $shared = $this->completeOrgGame('park', $o['A'], $o['OA'], [], ['visibility' => 'public']);
        $this->assertSame(3, $this->bg()->update($shared, $o['Mem'], $doc, 1)['Status']);
        $this->assertSame(3, $this->bg()->delete($shared, $o['Mem'])['Status']);
        $this->assertSame(3, $this->bg()->delete($shared, $o['Au'])['Status'], 'the author is a stranger once not an officer');
        // Delete by an officer of the kingdom.
        $this->assertSame(0, $this->bg()->delete($id, $o['OK'])['Status']);
        $this->assertSame('deleted', $this->gameRow($id)['status']);
    }

    public function testUpdateRechecksTheOwner(): void
    {
        $o = $this->o;
        $id = $this->gameOf($this->make($o['OA'], 'park', $o['A']));
        $game = $this->bg()->get($id, $o['OA'])['Game'];
        $doc = $this->docOf($game);
        // The viewer cache was filled by get(); a transfer lands before the lock is taken.
        $bg = $this->bg();
        $bg->viewer($o['OA']);
        $this->pdo->exec("UPDATE ork_battlegame SET owner_id = {$o['B']} WHERE battlegame_id = $id");
        $r = $bg->update($id, $o['OA'], $doc, $game['rev']);
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $r, 'a private game that moved to a park the officer does not manage is gone');
        $this->assertSame(1, (int) $this->gameRow($id)['rev']);
        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'public' WHERE battlegame_id = $id");
        $this->assertSame(3, $this->bg()->update($id, $o['OA'], $doc, $game['rev'])['Status']);
        $this->assertSame(3, $this->bg()->delete($id, $o['OA'])['Status']);
        $this->assertSame('active', $this->gameRow($id)['status']);
    }

    // ------------------------------------------------------------------ Task 4: payloads

    public function testGetPayload(): void
    {
        $o = $this->o;
        $id = $this->gameOf($this->make($o['OA'], 'park', $o['A'], 'BGLTEST payload'));
        $g = $this->bg()->get($id, $o['OK'])['Game'];
        $parkName = (string) $this->scalar("SELECT name FROM ork_park WHERE park_id = {$o['A']}");
        $this->assertSame(['type' => 'park', 'id' => $o['A'], 'label' => $parkName, 'persona' => $parkName], $g['owner']);
        $this->assertSame($o['OA'], $g['author']['id']);
        $this->assertSame($g['author']['persona'], (string) $this->scalar("SELECT persona FROM ork_mundane WHERE mundane_id = {$o['OA']}"));
        $this->assertSame($o['OA'], $g['last_edited']['id']);
        $this->assertFalse($g['is_personal_owner']);
        $this->assertTrue($g['can_edit']);
        $this->assertTrue($g['can_transfer']);
        $this->assertTrue($g['can_save'], 'an officer may bookmark their org\'s game they did not author');
        // A fixture row with updated_by NULL has no last-edited line.
        $legacy = $this->legacyGame($o['Au']);
        $this->pdo->exec("UPDATE ork_battlegame SET updated_by = NULL WHERE battlegame_id = $legacy");
        $lg = $this->bg()->get($legacy, $o['Au'])['Game'];
        $this->assertNull($lg['last_edited']);
        $this->assertSame('player', $lg['owner']['type']);
        $this->assertSame($o['Au'], $lg['owner']['id'], 'the legacy rule: an owner_id 0 row is its author\'s');
        $this->assertTrue($lg['is_personal_owner']);
        $this->assertFalse($lg['can_save'], 'the player-owner cannot save their own game');
        $this->assertTrue($lg['can_transfer']);
        // The author of an org game, no longer an officer: a stranger. A park game is not saved/owned by them.
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $this->bg()->get($id, $o['Au']));
        // A held game cannot be transferred (can_transfer false).
        $held = $this->completeOrgGame('park', $o['A'], $o['OA'], [], ['visibility' => 'park', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]);
        $this->assertSame(0, $this->bg()->unshare($held, $o['OK'], 'BGLTEST reason')['Status']);
        $this->assertFalse($this->bg()->get($held, $o['OA'])['Game']['can_transfer']);
    }

    public function testCardsCarryOwnerTypeAndLabel(): void
    {
        $o = $this->o;
        $id = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST card'], ['visibility' => 'park', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]);
        $parkName = (string) $this->scalar("SELECT name FROM ork_park WHERE park_id = {$o['A']}");
        $res = $this->bg()->search($this->bg()->viewer($o['OK']), ['q' => 'BGLTEST card']);
        $card = null;
        foreach ($res['Rows'] as $r) {
            if ($r['id'] === $id) {
                $card = $r;
            }
        }
        $this->assertNotNull($card);
        $this->assertSame(['id' => $o['A'], 'persona' => $parkName, 'type' => 'park', 'label' => $parkName], $card['owner']);
        $this->assertFalse($card['is_mine']);
        $this->assertTrue($card['can_manage']);
        $res = $this->bg()->search($this->bg()->viewer($o['Mem']), ['q' => 'BGLTEST card']);
        $this->assertFalse($res['Rows'][0]['can_manage']);
        $this->assertFalse($res['Rows'][0]['is_mine']);
        // The author, now a plain member, sees the card as a stranger's.
        $res = $this->bg()->search($this->bg()->viewer($o['Au']), ['q' => 'BGLTEST card']);
        $this->assertFalse($res['Rows'][0]['is_mine']);
        $this->assertFalse($res['Rows'][0]['can_manage']);
    }

    public function testListMineIsPlayerOwnedOnly(): void
    {
        $o = $this->o;
        $mine = $this->gameOf($this->make($o['OA'], 'player', 0, 'BGLTEST mine'));
        $this->gameOf($this->make($o['OA'], 'park', $o['A'], 'BGLTEST parks'));
        $leg = $this->legacyGame($o['OA'], ['title' => 'BGLTEST legacy']);
        $res = $this->bg()->listMine($o['OA']);
        $ids = array_column($res['Rows'], 'id');
        $this->assertEqualsCanonicalizing([$mine, $leg], $ids);
        $this->assertSame(2, $res['Total']);
    }
}
