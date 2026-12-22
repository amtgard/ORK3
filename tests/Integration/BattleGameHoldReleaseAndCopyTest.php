<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Holds, releases, copying a held game, principality officers and link-only saves (phase 3 and 4 review). */
final class BattleGameHoldReleaseAndCopyTest extends TestCase
{
    use BattleGameFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $this->o = $this->shareOrg();
        $this->o['pOfficer'] = $this->player('poff', $this->o['XP'], $this->o['X']);
        $this->officer($this->o['pOfficer'], 'kingdom', $this->o['P']);
        $this->o['bOfficer'] = $this->player('boff', $this->o['XP'], $this->o['X']);
        $this->officer($this->o['bOfficer'], 'park', $this->o['B']);
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    private function shared(string $visibility = 'park'): int
    {
        $set = ['visibility' => $visibility, 'scope_park_id' => $visibility === 'park' ? $this->o['A'] : 0, 'scope_kingdom_id' => $this->o['K']];
        if ($visibility === 'public') {
            $set = ['visibility' => 'public'];
        }
        return $this->completeGame($this->o['owner'], [], $set);
    }

    /** A park game in park B of the principality P (whose parent kingdom is K). */
    private function principalityGame(): int
    {
        $this->pdo->exec('UPDATE ork_mundane SET park_id = ' . (int) $this->o['B'] . ', kingdom_id = ' . (int) $this->o['P'] . ' WHERE mundane_id = ' . (int) $this->o['pMember']);
        return $this->completeGame($this->o['pMember'], [], ['visibility' => 'park', 'scope_park_id' => $this->o['B'], 'scope_kingdom_id' => $this->o['P']]);
    }

    private function notFound(array $r, string $msg = ''): void
    {
        $this->assertSame([1, 'Battle game not found.'], [$r['Status'], $r['Error']], $msg . ' ' . json_encode($r));
    }

    // ------------------------------------------------------------------ I1: no copy while held

    public function testAHeldGameCannotBeCopiedByTheOwnerOrAReleasingOfficer(): void
    {
        $id = $this->shared();
        $this->assertSame(0, $this->bg()->unshare($id, $this->o['parkOfficer'], 'Reason')['Status']);
        $before = (int) $this->scalar('SELECT COUNT(*) FROM ork_battlegame');
        foreach (['owner', 'parkOfficer', 'kingOfficer'] as $who) {
            $r = $this->bg()->copy($id, $this->o[$who]);
            $this->assertSame(3, $r['Status'], $who . ' ' . json_encode($r));
            $this->assertStringContainsString('on hold', $r['Error']);
        }
        $this->assertSame($before, (int) $this->scalar('SELECT COUNT(*) FROM ork_battlegame'), 'no copy row was made');
        // Someone who cannot see the held game still gets plain not found.
        $this->notFound($this->bg()->copy($id, $this->o['aMate']), 'a park-mate');
        $this->notFound($this->bg()->copy($id, $this->o['outsider']), 'an outsider');
        // The link is gone too (unshare clears it), so a stale slug opens nothing.
        // After the release the owner can copy again.
        $this->assertSame(0, $this->bg()->release($id, $this->o['parkOfficer'])['Status']);
        $r = $this->bg()->copy($id, $this->o['owner']);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->trackGame((int) $r['Id']);
    }

    public function testCopyRefusalHoldsOnTheLockedRowToo(): void
    {
        // The hold is checked again under the row lock: simulate a hold placed between the first read and the lock
        // by holding the row directly and copying through a viewer who could read it before.
        $id = $this->shared();
        $this->pdo->exec("UPDATE ork_battlegame SET hold_by = {$this->o['parkOfficer']}, hold_at = NOW(), hold_reason = 'x', hold_level = 'park' WHERE battlegame_id = $id");
        $this->assertSame(3, $this->bg()->copy($id, $this->o['owner'])['Status']);
    }

    public function testHeldGameFlagsForOwnerAndReleasingOfficer(): void
    {
        $id = $this->shared();
        $this->bg()->unshare($id, $this->o['parkOfficer'], 'Reason');
        $g = $this->bg()->get($id, $this->o['owner'])['Game'];
        $this->assertFalse($g['can_copy'], 'owner cannot copy a held game');
        $this->assertFalse($g['can_save']);
        $this->assertFalse($g['can_unshare']);
        $o = $this->bg()->get($id, $this->o['parkOfficer'])['Game'];
        $this->assertSame([false, false, false, true, true], [$o['can_copy'], $o['can_save'], $o['can_unshare'], $o['can_release'], $o['can_moderate']], 'the releasing officer sees Release only');
        $fresh = $this->shared();
        $f = $this->bg()->get($fresh, $this->o['parkOfficer'])['Game'];
        $this->assertSame([true, true, false], [$f['can_unshare'], $f['can_moderate'], $f['can_release']]);
        $this->assertTrue($this->bg()->get($fresh, $this->o['owner'])['Game']['can_copy']);
        $this->assertFalse($this->bg()->get($fresh, $this->o['owner'])['Game']['can_unshare']);
    }

    // ------------------------------------------------------------------ I2: the admin hold has a release path

    public function testAnAdminReadsAndReleasesAGameHeldAtAdminLevel(): void
    {
        $id = $this->shared('public');
        $this->assertSame(0, $this->bg()->unshare($id, $this->o['admin'], 'Policy')['Status']);
        $g = $this->bg()->get($id, $this->o['admin']);
        $this->assertSame(0, $g['Status'], json_encode($g));
        $this->assertTrue($g['Game']['can_release']);
        $this->assertSame('admin', $g['Game']['hold']['level']);
        $this->assertFalse($g['Game']['can_copy'], 'held');
        $this->assertFalse($g['Game']['can_edit']);
        $this->assertArrayNotHasKey('rules_md', $g['Game']['core']);
        $this->assertSame(0, $this->bg()->release($id, $this->o['admin'])['Status']);
        $this->assertNull($this->gameRow($id)['hold_by']);
        // Once released the game is a plain private game again and the admin loses it.
        $this->notFound($this->bg()->get($id, $this->o['admin']), 'released');
    }

    public function testAdminAuthorityAloneStillOpensNoOtherPrivateGame(): void
    {
        $draft = $this->completeGame($this->o['owner']);
        $this->notFound($this->bg()->get($draft, $this->o['admin']), 'plain private draft');
        // An admin cannot use a hold as a way in: unshare of a private game is not found for them.
        $this->notFound($this->bg()->unshare($draft, $this->o['admin'], 'Peek'), 'admin unshare of a private game');
        $this->assertNull($this->gameRow($draft)['hold_by']);
        $this->notFound($this->bg()->get($draft, $this->o['admin']));
        // A park-level hold does not open the game to an admin either.
        $id = $this->shared();
        $this->bg()->unshare($id, $this->o['parkOfficer'], 'Reason');
        $this->notFound($this->bg()->get($id, $this->o['admin']), 'park hold');
        // Nor a kingdom-level one.
        $k = $this->shared();
        $this->bg()->unshare($k, $this->o['kingOfficer'], 'Reason');
        $this->notFound($this->bg()->get($k, $this->o['admin']), 'kingdom hold');
        // Nor an admin hold, for a non-admin outsider.
        $a = $this->shared('public');
        $this->bg()->unshare($a, $this->o['admin'], 'Policy');
        $this->notFound($this->bg()->get($a, $this->o['outsider']));
        $this->notFound($this->bg()->get($a, $this->o['kingOfficer']));
    }

    public function testHeldTabListsAdminHeldGamesToAdminsOnly(): void
    {
        $adminHeld = $this->shared('public');
        $this->bg()->unshare($adminHeld, $this->o['admin'], 'Policy');
        $parkHeld = $this->shared();
        $this->bg()->unshare($parkHeld, $this->o['parkOfficer'], 'Reason');
        $filters = BattleGame::normalizeFilters(['scope' => 'held']);
        $this->assertSame('held', $filters['scope']);
        $ids = static fn(array $r): array => array_column($r['Rows'], 'id');

        $bgA = $this->bg();
        $r = $bgA->search($bgA->viewer($this->o['admin']), $filters);
        $this->assertSame(0, $r['Status']);
        $this->assertContains($adminHeld, $ids($r));
        $this->assertNotContains($parkHeld, $ids($r), 'park holds are not the admin tab');
        foreach (['owner', 'parkOfficer', 'kingOfficer', 'outsider'] as $who) {
            $b = $this->bg();
            $this->assertSame(0, $b->search($b->viewer($this->o[$who]), $filters)['Total'], $who);
        }
        $b = $this->bg();
        $this->assertSame(0, $b->search($b->viewer(0), $filters)['Total'], 'signed out');
    }

    // ------------------------------------------------------------------ M3: a principality cannot lift its parent's hold

    public function testPrincipalityOfficerCannotReleaseTheParentKingdomsHold(): void
    {
        $id = $this->principalityGame();
        $this->assertSame(0, $this->bg()->unshare($id, $this->o['kingOfficer'], 'Parent says no')['Status']);
        $this->assertSame('parent', $this->gameRow($id)['hold_level']);
        $this->notFound($this->bg()->release($id, $this->o['pOfficer']), 'principality officer');
        $this->notFound($this->bg()->release($id, $this->o['bOfficer']), 'park officer of B');
        $this->assertNotNull($this->gameRow($id)['hold_by']);
        $g = $this->bg()->get($id, $this->o['pOfficer']);
        $this->notFound($g, 'the principality officer cannot even read it');
        $own = $this->bg()->get($id, $this->o['pMember'])['Game'];
        $this->assertSame('parent', $own['hold']['level']);
        $this->assertStringContainsString('BGLTEST K', $own['hold']['scope_label'], 'named for the parent kingdom');
        $this->assertSame(0, $this->bg()->release($id, $this->o['kingOfficer'])['Status']);
    }

    public function testParentOfficerReleasesAPrincipalitysHold(): void
    {
        $id = $this->principalityGame();
        $this->assertSame(0, $this->bg()->unshare($id, $this->o['pOfficer'], 'P says no')['Status']);
        $this->assertSame('kingdom', $this->gameRow($id)['hold_level']);
        $this->assertSame(0, $this->bg()->release($id, $this->o['kingOfficer'])['Status'], 'K may lift its principality\'s hold');
    }

    public function testParkOfficerOfAPrincipalityParkStillHoldsAtParkLevel(): void
    {
        $id = $this->principalityGame();
        $this->assertSame(0, $this->bg()->unshare($id, $this->o['bOfficer'], 'B says no')['Status']);
        $this->assertSame('park', $this->gameRow($id)['hold_level']);
        $this->assertSame(0, $this->bg()->release($id, $this->o['pOfficer'])['Status']);
    }

    public function testHoldLevelAndReleaseArePureOverTheViaParentList(): void
    {
        $row = ['status' => 'active', 'visibility' => 'kingdom', 'scope_park_id' => 0, 'scope_kingdom_id' => 7, 'hold_by' => 1, 'hold_level' => 'parent'];
        $parent = ['uid' => 5, 'officer_kingdom_ids' => [3, 7], 'officer_via_parent_kingdom_ids' => [7]];
        $child  = ['uid' => 6, 'officer_kingdom_ids' => [7], 'officer_via_parent_kingdom_ids' => []];
        $this->assertSame('parent', BattleGame::holdLevelFor($row + ['hold_by' => null], $parent));
        $this->assertSame('kingdom', BattleGame::holdLevelFor($row + ['hold_by' => null], $child));
        $this->assertTrue(BattleGame::canRelease($row, $parent));
        $this->assertFalse(BattleGame::canRelease($row, $child));
        $this->assertTrue(BattleGame::canRelease(['hold_level' => 'kingdom'] + $row, $child));
        $this->assertTrue(BattleGame::canRelease(['hold_level' => 'kingdom'] + $row, $parent));
    }

    // ------------------------------------------------------------------ M4: no saves through a link only

    public function testAGameOpenedOnlyByItsLinkCannotBeSaved(): void
    {
        $id = $this->game($this->o['owner'], [], ['share_slug' => 'abcdefghij012345']);
        $r = $this->bg()->save($id, $this->o['outsider'], 'abcdefghij012345');
        $this->assertSame(1, $r['Status'], json_encode($r));
        $this->assertSame("Games opened by a link can't be saved. Copy it to keep it.", $r['Error']);
        $this->assertSame('0', (string) $this->gameRow($id)['save_count']);
        $g = $this->bg()->get($id, $this->o['outsider'], 'abcdefghij012345')['Game'];
        $this->assertFalse($g['can_save']);
        $this->assertTrue($g['can_copy'], 'copying through a link still works');
        // A game that is visible to the player anyway can still be saved while they hold the link.
        $pub = $this->game($this->o['owner'], [], ['visibility' => 'public', 'share_slug' => 'zbcdefghij012345']);
        $this->assertSame(0, $this->bg()->save($pub, $this->o['outsider'], 'zbcdefghij012345')['Status']);
        $this->assertTrue($this->bg()->get($pub, $this->o['outsider'], 'zbcdefghij012345')['Game']['can_save']);
    }
}
