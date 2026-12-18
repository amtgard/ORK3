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
        if (!BattleGame::orgGamesEnabled() && $this->name() !== 'testSwitchedOffRefusesOrgWritesButKeepsTheRules') {
            $this->markTestSkipped('BGL_ORG_OFF: the org write paths are off; testSwitchedOffRefusesOrgWritesButKeepsTheRules covers this run.');
        }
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

    /** With BGL_ORG_OFF=1 the write paths for org games refuse, while reading and managing existing org games still work. */
    public function testSwitchedOffRefusesOrgWritesButKeepsTheRules(): void
    {
        if (BattleGame::orgGamesEnabled()) {
            $this->markTestSkipped('Runs only with BGL_ORG_OFF=1.');
        }
        $o = $this->o;
        $existing = $this->completeOrgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST off existing']);
        $r = $this->make($o['OA'], 'park', $o['A']);
        $this->assertSame(1, $r['Status'], json_encode($r));
        $this->assertSame('Games for a park or kingdom are switched off.', $r['Error']);
        $this->assertSame(0, $this->bg()->get($existing, $o['OA'])['Status'], 'officers still read what the park keeps');
        $this->assertSame(1, $this->bg()->get($existing, $o['Mem'])['Status']);
        $t = $this->bg()->transfer($existing, $o['OA'], 'kingdom', $o['K']);
        $this->assertSame(1, $t['Status'], json_encode($t));
        $this->assertSame('Not available.', $t['Error']);
        $this->assertSame('park', $this->gameRow($existing)['owner_type']);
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

    // ------------------------------------------------------------------ Task 5: sharing

    private function share(int $id, int $uid, string $vis): array
    {
        return $this->bg()->setVisibility($id, $uid, $vis);
    }

    public function testOrgShareSnapshotsTheOrgNotTheActor(): void
    {
        $o = $this->o;
        $id = $this->completeOrgGame('park', $o['A'], $o['OA']);
        $this->assertSame(0, $this->share($id, $o['OK'], 'park')['Status']);   // OK lives in a park of another kingdom
        $row = $this->gameRow($id);
        $this->assertSame([$o['A'], $o['K']], [(int) $row['scope_park_id'], (int) $row['scope_kingdom_id']]);
        $this->assertSame(0, $this->share($id, $o['OK'], 'kingdom')['Status']);
        $row = $this->gameRow($id);
        $this->assertSame([$o['A'], $o['K']], [(int) $row['scope_park_id'], (int) $row['scope_kingdom_id']]);
        $this->assertSame(0, $this->share($id, $o['OK'], 'public')['Status']);
        $row = $this->gameRow($id);
        $this->assertSame([$o['A'], $o['K']], [(int) $row['scope_park_id'], (int) $row['scope_kingdom_id']]);

        // Who reads it at each level.
        $mate2 = $this->player('a2mate', $o['A2'], $o['K']);
        $xmate = $this->player('xmate', $o['XP'], $o['X']);
        $this->share($id, $o['OA'], 'park');
        $this->assertSame(0, $this->bg()->get($id, $o['Mem'])['Status']);
        $this->assertSame(1, $this->bg()->get($id, $mate2)['Status'], 'a member of another park of K does not see a park share');
        $this->assertSame(1, $this->bg()->get($id, $xmate)['Status']);
        $this->share($id, $o['OA'], 'kingdom');
        $this->assertSame(0, $this->bg()->get($id, $mate2)['Status']);
        $this->assertSame(1, $this->bg()->get($id, $xmate)['Status']);
        $this->assertSame('Shared in ' . $this->scalar("SELECT name FROM ork_kingdom WHERE kingdom_id = {$o['K']}"), $this->bg()->get($id, $o['Mem'])['Game']['scope_label']);

        // A kingdom's game.
        $k = $this->completeOrgGame('kingdom', $o['K'], $o['OK']);
        $r = $this->share($k, $o['OK'], 'park');
        $this->assertSame([1, "A kingdom's game can be shared with the kingdom or everyone."], [$r['Status'], $r['Error']]);
        $this->assertSame(0, $this->share($k, $o['OK'], 'kingdom')['Status']);
        $row = $this->gameRow($k);
        $this->assertSame([0, $o['K']], [(int) $row['scope_park_id'], (int) $row['scope_kingdom_id']]);
        $this->assertSame(0, $this->bg()->get($k, $mate2)['Status']);
        $this->assertSame(1, $this->bg()->get($k, $xmate)['Status']);
        // Sharing needs a manager and the README 6 items.
        $this->assertSame(3, $this->share($k, $o['Mem'], 'public')['Status'], 'a member reads the kingdom share but is not a keeper');
    }

    public function testShareRefusals(): void
    {
        $o = $this->o;
        $id = $this->completeOrgGame('park', $o['A'], $o['OA']);
        foreach (['Mem', 'Au', 'Adm', 'OB', 'OX'] as $who) {
            $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $this->share($id, $o[$who], 'public'), $who);
            $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $this->bg()->setShareLink($id, $o[$who], 'on'), $who);
        }
        $this->assertSame(3, $this->share($id, $o['RO'], 'public')['Status'], 'a read-only officer');
        $this->assertSame("Only the game's keepers can change who sees it.", $this->share($id, $o['RO'], 'public')['Error']);
        $this->assertSame(0, $this->share($id, $o['OK'], 'park')['Status']);
        $this->assertSame(3, $this->share($id, $o['Mem'], 'public')['Status'], 'a member of a park-shared game may read but not share it');
    }

    public function testSharingAGameOfAParkThatNoLongerExists(): void
    {
        $o = $this->o;
        $gone = $this->park($o['K'], 'GONE');
        $go = $this->player('gone', $gone, $o['K']);
        $this->officer($go, 'park', $gone);
        $id = $this->completeOrgGame('park', $gone, $go);
        $this->pdo->exec("DELETE FROM ork_park WHERE park_id = $gone");
        $r = $this->bg()->setVisibility($id, $go, 'park');
        $this->assertSame([1, 'This park could not be found.'], [$r['Status'], $r['Error']]);
        $r = $this->bg()->setVisibility($id, $go, 'kingdom');
        $this->assertSame([1, 'This park could not be found.'], [$r['Status'], $r['Error']]);
        $this->assertSame('private', $this->gameRow($id)['visibility']);
    }

    public function testPlayerOwnerMessageUnchanged(): void
    {
        $o = $this->o;
        $id = $this->completeGame($o['Au'], [], ['visibility' => 'public']);
        $r = $this->share($id, $o['Mem'], 'private');
        $this->assertSame([3, 'Only the owner can change who sees this game.'], [$r['Status'], $r['Error']]);
    }

    public function testShareLinkByOfficers(): void
    {
        $o = $this->o;
        $id = $this->completeOrgGame('park', $o['A'], $o['Au']);
        $r = $this->bg()->setShareLink($id, $o['OA'], 'on');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertNotNull($r['Slug']);
        $this->assertSame(0, $this->bg()->get($id, 0, $r['Slug'])['Status'], 'signed out with the link');
        $this->assertSame(0, $this->bg()->setShareLink($id, $o['OK'], 'regenerate')['Status']);
        $this->assertSame(0, $this->bg()->setShareLink($id, $o['OK'], 'off')['Status']);
        $this->assertNull($this->gameRow($id)['share_slug']);
    }

    public function testHoldOnAnOrgGame(): void
    {
        $o = $this->o;
        $id = $this->completeOrgGame('park', $o['A'], $o['Au']);
        $this->assertSame(0, $this->share($id, $o['OA'], 'park')['Status']);
        $g = $this->bg()->get($id, $o['OA'])['Game'];
        $this->assertFalse($g['can_unshare'], 'the keeping park\'s own officer cannot hold');
        $r = $this->bg()->unshare($id, $o['OA'], 'because');
        $this->assertSame([3, "You can't unshare this game."], [$r['Status'], $r['Error']]);
        $this->assertTrue($this->bg()->get($id, $o['OK'])['Game']['can_unshare']);
        $this->assertSame(0, $this->bg()->unshare($id, $o['OK'], 'BGLTEST reason')['Status']);
        $row = $this->gameRow($id);
        $this->assertSame('kingdom', $row['hold_level']);
        $this->assertSame('private', $row['visibility']);
        // The park's officer cannot raise the visibility or lift the kingdom's hold.
        $r = $this->share($id, $o['OA'], 'park');
        $this->assertSame(3, $r['Status']);
        $this->assertSame(1, $this->bg()->release($id, $o['OA'])['Status']);
        $this->assertNotNull($this->gameRow($id)['hold_by']);
        $this->assertFalse($this->bg()->get($id, $o['OA'])['Game']['can_release']);
        $this->assertTrue($this->bg()->get($id, $o['OK'])['Game']['can_release']);
        $this->assertSame(0, $this->bg()->release($id, $o['OK'])['Status']);
        $this->assertSame(0, $this->share($id, $o['OA'], 'park')['Status']);

        // A kingdom's own game: its officers cannot hold, the parent kingdom's can.
        $k = $this->completeOrgGame('kingdom', $o['P'], $o['Au']);
        $this->assertSame(0, $this->share($k, $o['OP'], 'kingdom')['Status']);
        $this->assertFalse($this->bg()->get($k, $o['OP'])['Game']['can_unshare']);
        $this->assertSame(3, $this->bg()->unshare($k, $o['OP'], 'x')['Status']);
        $this->assertTrue($this->bg()->get($k, $o['OK'])['Game']['can_unshare']);
        $this->assertSame(0, $this->bg()->unshare($k, $o['OK'], 'BGLTEST reason')['Status']);
        $this->assertSame('parent', $this->gameRow($k)['hold_level']);
        $this->assertFalse($this->bg()->get($k, $o['OP'])['Game']['can_release']);
        $this->assertSame(1, $this->bg()->release($k, $o['OP'])['Status']);
        $this->assertSame(0, $this->bg()->release($k, $o['OK'])['Status']);
        // A held private game is never opened to an admin by holding it.
        $this->assertSame(1, $this->bg()->get($k, $o['Adm'])['Status']);
    }

    public function testSetVisibilityRechecksTheOwnerUnderTheLock(): void
    {
        $o = $this->o;
        $id = $this->completeOrgGame('park', $o['A'], $o['OA']);
        $bg = $this->bg();
        $this->assertSame(0, $bg->get($id, $o['OA'])['Status']);
        // The game moves to park B between the first read and the lock: simulated by moving it before a call on a warmed instance.
        $this->pdo->exec("UPDATE ork_battlegame SET owner_id = {$o['B']} WHERE battlegame_id = $id");
        $r = $this->bg()->setVisibility($id, $o['OA'], 'public');
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $r, 'moved away and private: gone for the old keeper');
        $this->assertSame('private', $this->gameRow($id)['visibility']);
    }

    public function testVisibilityOptions(): void
    {
        $p = BattleGame::visibilityOptions('player', 'Dex', 'Rivermoor', 'Kingdom of K', true, false);
        $this->assertSame(['private', 'park', 'kingdom', 'public'], array_column($p, 'key'));
        $this->assertSame(['Only me', 'My park (Rivermoor)', 'My kingdom (Kingdom of K)', 'Everyone'], array_column($p, 'label'));
        $this->assertSame([true, true, false, true], array_column($p, 'enabled'));
        $pk = BattleGame::visibilityOptions('park', 'Rivermoor', 'Rivermoor', 'Kingdom of K', true, true);
        $this->assertSame(['private', 'park', 'kingdom', 'public'], array_column($pk, 'key'));
        $this->assertSame(['Officers of Rivermoor', 'Rivermoor', 'Kingdom of K', 'Everyone'], array_column($pk, 'label'));
        $k = BattleGame::visibilityOptions('kingdom', 'Kingdom of K', '', 'Kingdom of K', false, true);
        $this->assertSame(['private', 'kingdom', 'public'], array_column($k, 'key'), 'a kingdom has no park option');
        $this->assertSame(['Officers of Kingdom of K', 'Kingdom of K', 'Everyone'], array_column($k, 'label'));
        $this->assertSame([true, true, true], array_column($k, 'enabled'));
        $this->assertSame('Only me', BattleGame::visibilityOptions('player', '', '', '', false, false)[0]['label']);
        $this->assertSame('My park', BattleGame::visibilityOptions('player', '', '', '', false, false)[1]['label']);
    }

    public function testScopeLabelForPrivateRows(): void
    {
        $o = $this->o;
        $parkName = (string) $this->scalar("SELECT name FROM ork_park WHERE park_id = {$o['A']}");
        $kName = (string) $this->scalar("SELECT name FROM ork_kingdom WHERE kingdom_id = {$o['K']}");
        $bg = $this->bg();
        $this->assertSame('Only officers of ' . $parkName, $bg->scopeLabel(['visibility' => 'private', 'owner_type' => 'park', 'owner_id' => $o['A'], 'owner_mundane_id' => $o['Au']]));
        $this->assertSame('Only officers of ' . $kName, $bg->scopeLabel(['visibility' => 'private', 'owner_type' => 'kingdom', 'owner_id' => $o['K'], 'owner_mundane_id' => $o['Au']]));
        $this->assertSame('Only you', $bg->scopeLabel(['visibility' => 'private', 'owner_type' => 'player', 'owner_id' => $o['Au'], 'owner_mundane_id' => $o['Au']]));
        $this->assertSame('Only you', $bg->scopeLabel(['visibility' => 'private']));
        $this->assertSame('Everyone', $bg->scopeLabel(['visibility' => 'public', 'owner_type' => 'park', 'owner_id' => $o['A']]));
    }

    // ------------------------------------------------------------------ Task 6: transfer

    private function transfer(int $id, int $uid, string $type, int $ownerId): array
    {
        return $this->bg()->transfer($id, $uid, $type, $ownerId);
    }

    private function logCount(int $id, string $action): int
    {
        return (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_activity WHERE subject_type = 'game' AND subject_id = $id AND action = '$action'");
    }

    public function testTransferPlayerToParkAndTheAuthorLosesAccessWithTheOffice(): void
    {
        $o = $this->o;
        $id = $this->gameOf($this->make($o['OA'], 'player', 0));
        $r = $this->transfer($id, $o['OA'], 'park', $o['A']);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame('park', $r['Owner']['type']);
        $row = $this->gameRow($id);
        $this->assertSame(['park', $o['A']], [$row['owner_type'], (int) $row['owner_id']]);
        $this->assertSame($o['OA'], (int) $row['owner_mundane_id'], 'the author never changes');
        $this->assertSame("player #{$o['OA']} -> park #{$o['A']}", $this->scalar("SELECT detail FROM ork_battlegame_activity WHERE subject_id = $id AND action = 'transfer'"));
        $this->assertSame(0, $this->bg()->get($id, $o['OA'])['Status'], 'still an officer: still manages');
        $this->assertSame(0, $this->bg()->get($id, $o['OK'])['Status']);
        // The author steps down: a fresh viewer, no office.
        $this->pdo->exec("DELETE FROM ork_authorization WHERE mundane_id = {$o['OA']}");
        $bg = $this->bg();
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $bg->get($id, $o['OA']));
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $bg->update($id, $o['OA'], ['core' => ['title' => 'x']], 1));
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $bg->setVisibility($id, $o['OA'], 'public'));
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $bg->transfer($id, $o['OA'], 'player', $o['OA']));
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $bg->delete($id, $o['OA']));
        $this->assertNotContains($id, array_column($bg->listMine($o['OA'])['Rows'], 'id'));
        $this->assertSame(0, $this->bg()->get($id, $o['OK'])['Status']);
    }

    public function testTransferParkToPlayerTakesTheGameOverAndDropsTheSave(): void
    {
        $o = $this->o;
        $id = $this->completeOrgGame('park', $o['A'], $o['Au'], [], ['visibility' => 'public', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]);
        $this->assertSame(0, $this->bg()->save($id, $o['OK'])['Status'], 'officers may save their org\'s games (D94)');
        $this->assertSame(0, $this->bg()->save($id, $o['Mem'])['Status']);
        $this->assertSame(2, (int) $this->gameRow($id)['save_count']);
        $r = $this->transfer($id, $o['OK'], 'player', $o['OK']);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $row = $this->gameRow($id);
        $this->assertSame(['player', $o['OK']], [$row['owner_type'], (int) $row['owner_id']]);
        $this->assertSame($o['Au'], (int) $row['owner_mundane_id']);
        $this->assertSame(1, (int) $row['save_count'], 'the new keeper\'s own bookmark is gone');
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_save WHERE battlegame_id = $id AND mundane_id = {$o['OK']}"));
        // A shared (public) game takes the new owner's home as scope: OK lives in XP / X.
        $this->assertSame([$o['XP'], $o['X']], [(int) $row['scope_park_id'], (int) $row['scope_kingdom_id']]);
        $this->assertTrue($this->bg()->get($id, $o['OK'])['Game']['can_edit']);
        // Officers of the park no longer manage it; it is public so they still read it.
        $this->assertFalse($this->bg()->get($id, $o['OA'])['Game']['can_edit']);
        $this->assertSame(3, $this->bg()->update($id, $o['OA'], ['core' => ['title' => 'x']], 1)['Status']);
    }

    public function testTransferParkToKingdomForcesAKingdomShare(): void
    {
        $o = $this->o;
        $id = $this->completeOrgGame('park', $o['A'], $o['Au'], [], ['visibility' => 'park', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]);
        $r = $this->transfer($id, $o['OK'], 'kingdom', $o['K']);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame('kingdom', $r['Visibility']);
        $row = $this->gameRow($id);
        $this->assertSame(['kingdom', $o['K'], 'kingdom', 0, $o['K']], [$row['owner_type'], (int) $row['owner_id'], $row['visibility'], (int) $row['scope_park_id'], (int) $row['scope_kingdom_id']]);
        $this->assertSame(1, $this->logCount($id, 'transfer'));
        $this->assertSame('park -> kingdom', $this->scalar("SELECT detail FROM ork_battlegame_activity WHERE subject_id = $id AND action = 'visibility'"));
        // OA (park officer) no longer manages it.
        $this->assertFalse($this->bg()->get($id, $o['OA'])['Game']['can_edit']);
    }

    public function testTransferParkToParkAndWhatTheActorMayDo(): void
    {
        $o = $this->o;
        $id = $this->gameOf($this->make($o['OA'], 'park', $o['A']));
        $this->assertSame(0, $this->transfer($id, $o['OK'], 'park', $o['A2'])['Status']);
        $row = $this->gameRow($id);
        $this->assertSame([$o['A2'], 'private', 0], [(int) $row['owner_id'], $row['visibility'], (int) $row['scope_park_id']]);
        // OA no longer sees it at all (private, moved to a park they do not manage).
        $this->assertSame(1, $this->bg()->get($id, $o['OA'])['Status']);
        // OA cannot move a park game to the kingdom (not a target), nor to another park.
        $id2 = $this->gameOf($this->make($o['OA'], 'park', $o['A']));
        $r = $this->transfer($id2, $o['OA'], 'kingdom', $o['K']);
        $this->assertSame([3, "You can't move games to that kingdom."], [$r['Status'], $r['Error']]);
        $r = $this->transfer($id2, $o['OA'], 'park', $o['A2']);
        $this->assertSame([3, "You can't move games to that park."], [$r['Status'], $r['Error']]);
        // No hand-over to someone else.
        $r = $this->transfer($id2, $o['OA'], 'player', $o['Mem']);
        $this->assertSame([3, 'You can only take a game over yourself.'], [$r['Status'], $r['Error']]);
        // Player to another player: never.
        $pid = $this->gameOf($this->make($o['Au'], 'player', 0));
        $r = $this->transfer($pid, $o['Au'], 'player', $o['Mem']);
        $this->assertSame(3, $r['Status']);
        // Same owner, bad type.
        $r = $this->transfer($id2, $o['OA'], 'park', $o['A']);
        $this->assertSame([1, 'It already belongs there.'], [$r['Status'], $r['Error']]);
        $r = $this->transfer($pid, $o['Au'], 'player', $o['Au']);
        $this->assertSame([1, 'It already belongs there.'], [$r['Status'], $r['Error']]);
        $r = $this->transfer($id2, $o['OA'], 'planet', 1);
        $this->assertSame([1, 'Pick who should keep this game.'], [$r['Status'], $r['Error']]);
        // A retired park is not a target.
        $this->assertSame(3, $this->transfer($id2, $o['OK'], 'park', $o['R'])['Status']);
    }

    public function testTransferToMeWithIdZeroResolvesToTheCaller(): void
    {
        // The page posts owner_id 0 for "Me" (battlegame-view.js), as create and copy accept (review 11, I-1).
        $o = $this->o;
        $id = $this->gameOf($this->make($o['OA'], 'park', $o['A']));
        $r = $this->transfer($id, $o['OK'], 'player', 0);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $row = $this->gameRow($id);
        $this->assertSame(['player', $o['OK']], [$row['owner_type'], (int) $row['owner_id']]);
        $this->assertSame($o['OA'], (int) $row['owner_mundane_id'], 'the author never changes');
        // Still refused for another person, and a game you already keep says so.
        $id2 = $this->gameOf($this->make($o['OA'], 'park', $o['A']));
        $this->assertSame([3, 'You can only take a game over yourself.'], array_values(array_intersect_key($this->transfer($id2, $o['OK'], 'player', $o['Mem']), ['Status' => 1, 'Error' => 1])));
        $this->assertSame([1, 'It already belongs there.'], array_values(array_intersect_key($this->transfer($id, $o['OK'], 'player', 0), ['Status' => 1, 'Error' => 1])));
    }

    public function testTransferRefusals(): void
    {
        $o = $this->o;
        $id = $this->completeOrgGame('park', $o['A'], $o['Au'], [], ['visibility' => 'park', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]);
        // Not viewable: not found. Viewable but not a manager: 3. Read-only manager: 3.
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $this->transfer($id, $o['OX'], 'player', $o['OX']));
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $this->transfer($id, 0, 'player', 0));
        $r = $this->transfer($id, $o['Mem'], 'player', $o['Mem']);
        $this->assertSame([3, "You can't move this game."], [$r['Status'], $r['Error']]);
        $r = $this->transfer($id, $o['RO'], 'player', $o['RO']);
        $this->assertSame([3, "You can't move this game."], [$r['Status'], $r['Error']]);
        $this->assertSame(1, $this->transfer(999999999, $o['OK'], 'player', $o['OK'])['Status']);
        // A held game cannot change hands.
        $this->assertSame(0, $this->bg()->unshare($id, $o['OK'], 'BGLTEST reason')['Status']);
        $r = $this->transfer($id, $o['OK'], 'player', $o['OK']);
        $this->assertSame([3, "This game is on hold. It can't change hands until the hold is released."], [$r['Status'], $r['Error']]);
        $this->assertSame('park', $this->gameRow($id)['owner_type']);
        // Deleted games: an admin may read them, nobody moves them.
        $d = $this->orgGame('park', $o['A'], $o['Au'], [], ['status' => 'deleted']);
        $this->assertSame(3, $this->transfer($d, $o['Adm'], 'player', $o['Adm'])['Status']);
    }

    public function testTransferTargetOverItsCap(): void
    {
        $o = $this->o;
        $old = date('Y-m-d H:i:s', time() - 90000);
        $this->pdo->exec(
            "INSERT INTO ork_battlegame (owner_mundane_id, owner_type, owner_id, title, created_at, updated_at)
             SELECT {$o['Au']}, 'park', {$o['A2']}, CONCAT('BGLTEST bulk ', seq), '$old', '$old' FROM seq_1_to_500"
        );
        $id = $this->gameOf($this->make($o['OK'], 'park', $o['A']));
        $r = $this->transfer($id, $o['OK'], 'park', $o['A2']);
        $this->assertSame([1, 'That park has 500 battle games already. Delete one to add another.'], [$r['Status'], $r['Error']]);
        $this->assertSame($o['A'], (int) $this->gameRow($id)['owner_id']);
        $this->pdo->exec("INSERT INTO ork_battlegame (owner_mundane_id, owner_type, owner_id, title, created_at, updated_at)
             SELECT {$o['OK']}, 'player', {$o['OK']}, CONCAT('BGLTEST own ', seq), '$old', '$old' FROM seq_1_to_300");
        $r = $this->transfer($id, $o['OK'], 'player', $o['OK']);
        $this->assertSame([1, 'You have reached the limit of 300 battle games. Delete one to add another.'], [$r['Status'], $r['Error']]);
    }

    public function testTransferToAPlayerNeedsTheHomeTheVisibilityNeeds(): void
    {
        $o = $this->o;
        $homeless = $this->player('homeless', 0, 0);
        $this->officer($homeless, 'park', $o['A']);
        $id = $this->completeOrgGame('park', $o['A'], $o['Au'], [], ['visibility' => 'park', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]);
        $r = $this->transfer($id, $homeless, 'player', $homeless);
        $this->assertSame([1, 'You need a home park to keep this game shared with a park. Change who can see it first.'], [$r['Status'], $r['Error']]);
        $this->assertSame('park', $this->gameRow($id)['owner_type']);
        // A private one needs no home.
        $p = $this->gameOf($this->make($homeless, 'park', $o['A']));
        $this->assertSame(0, $this->transfer($p, $homeless, 'player', $homeless)['Status']);
        $this->assertSame([0, 0], [(int) $this->gameRow($p)['scope_park_id'], (int) $this->gameRow($p)['scope_kingdom_id']]);
    }

    public function testTransferKeepsLineageCreditsLinkAndCounts(): void
    {
        $o = $this->o;
        $src = $this->completeOrgGame('park', $o['A'], $o['OA'], ['title' => 'BGLTEST lineage'], ['visibility' => 'public']);
        $this->assertSame(0, $this->bg()->setShareLink($src, $o['OA'], 'on')['Status']);
        $copy = $this->bg()->copy($src, $o['Mem']);
        $this->assertSame(0, $copy['Status'], json_encode($copy));
        $this->trackGame($copy['Id']);
        $this->child('credits', $src, ['role' => 'editor', 'person_name' => 'BGLTEST credit']);
        $before = $this->gameRow($src);
        $this->assertSame(0, $this->transfer($src, $o['OK'], 'kingdom', $o['K'])['Status']);
        $after = $this->gameRow($src);
        foreach (['parent_id', 'root_id', 'copy_count', 'save_count', 'share_slug', 'published_at', 'updated_at', 'created_at', 'rev', 'owner_mundane_id', 'updated_by'] as $col) {
            $this->assertSame($before[$col], $after[$col], $col);
        }
        $this->assertSame(1, (int) $after['copy_count']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_credit WHERE battlegame_id = $src"));
        $kName = (string) $this->scalar("SELECT name FROM ork_kingdom WHERE kingdom_id = {$o['K']}");
        $g = $this->bg()->get($copy['Id'], $o['Mem'])['Game'];
        $this->assertSame('Copied from “BGLTEST lineage” by ' . $kName, $g['credit']['text']);
        // The copy's own owner and a layout move with the game: a layout row of the source stays linked to it.
        $this->assertSame($o['Mem'], (int) $this->gameRow($copy['Id'])['owner_id']);
    }

    public function testTransferHistoryHasToLabel(): void
    {
        $o = $this->o;
        $id = $this->gameOf($this->make($o['OK'], 'park', $o['A']));
        $this->assertSame(0, $this->transfer($id, $o['OK'], 'kingdom', $o['K'])['Status']);
        $rows = $this->bg()->activity($id, $o['OK'])['Rows'];
        $kName = (string) $this->scalar("SELECT name FROM ork_kingdom WHERE kingdom_id = {$o['K']}");
        $t = null;
        foreach ($rows as $r) {
            if ($r['action'] === 'transfer') {
                $t = $r;
            }
        }
        $this->assertNotNull($t);
        $this->assertSame($kName, $t['to_label']);
        $this->assertArrayNotHasKey('to_label', array_values(array_filter($rows, static fn($r) => $r['action'] === 'create'))[0]);
        // A keeper that no longer exists reads null.
        $this->pdo->exec("UPDATE ork_battlegame_activity SET detail = 'park #888888 -> park #888889' WHERE subject_id = $id AND action = 'transfer'");
        $rows = $this->bg()->activity($id, $o['OK'])['Rows'];
        foreach ($rows as $r) {
            if ($r['action'] === 'transfer') {
                $this->assertNull($r['to_label']);
            }
        }
        // History is for managers: the author with no office, and members, see nothing.
        $this->assertSame(1, $this->bg()->activity($id, $o['Au'])['Status']);
        $this->assertSame(1, $this->bg()->activity($id, $o['Mem'])['Status']);
    }

    public function testConcurrentTransferIsRefused(): void
    {
        $o = $this->o;
        $id = $this->gameOf($this->make($o['OK'], 'park', $o['A']));
        // The game changes hands between the first read and the lock: simulate with a change of visibility the caller has not seen.
        $row = $this->gameRow($id);
        $this->assertSame('private', $row['visibility']);
        // A direct move to park B by another officer, then OA (who managed A) tries to move it on.
        $this->pdo->exec("UPDATE ork_battlegame SET owner_id = {$o['B']} WHERE battlegame_id = $id");
        $r = $this->transfer($id, $o['OA'], 'player', $o['OA']);
        $this->assertSame(1, $r['Status'], 'a private game that is no longer theirs is gone');
        $this->assertSame($o['B'], (int) $this->gameRow($id)['owner_id']);
    }
}
