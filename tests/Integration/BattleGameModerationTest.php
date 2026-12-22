<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 4, Task 1: officer unshare and release, admin remove and restore, activity history, the Removed tab. */
final class BattleGameModerationTest extends TestCase
{
    use BattleGameFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $this->o = $this->shareOrg();
        // More officers: a park officer of A2, a kingdom officer of the unrelated kingdom X, a principality officer of P.
        $this->o['a2Officer'] = $this->player('a2off', $this->o['XP'], $this->o['X']);
        $this->officer($this->o['a2Officer'], 'park', $this->o['A2']);
        $this->o['xOfficer'] = $this->player('xoff', $this->o['XP'], $this->o['X']);
        $this->officer($this->o['xOfficer'], 'kingdom', $this->o['X']);
        $this->o['pOfficer'] = $this->player('poff', $this->o['XP'], $this->o['X']);
        $this->officer($this->o['pOfficer'], 'kingdom', $this->o['P']);
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    /** A fresh instance each call: the viewer is cached per instance. */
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

    private function notFound(array $r, string $msg = ''): void
    {
        $this->assertSame([1, 'Battle game not found.'], [$r['Status'], $r['Error']], $msg);
    }

    private function actions(int $id): array
    {
        return $this->pdo->query("SELECT action FROM ork_battlegame_activity WHERE subject_type = 'game' AND subject_id = $id ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN);
    }

    // ------------------------------------------------------------------ unshare

    public function testParkOfficerUnsharesWithAReasonAndTheOwnerSeesIt(): void
    {
        $id = $this->shared();
        $this->pdo->exec("UPDATE ork_battlegame SET share_slug = 'abcdefghij012345' WHERE battlegame_id = $id");
        $r = $this->bg()->unshare($id, $this->o['parkOfficer'], '  Not suitable for the park.  ');
        $this->assertSame([0, 'private', 'active'], [$r['Status'], $r['Visibility'], $r['GameStatus']], json_encode($r));
        $row = $this->gameRow($id);
        $this->assertSame('private', $row['visibility']);
        $this->assertNull($row['share_slug'], 'the link goes too (D7)');
        $this->assertSame([(string) $this->o['parkOfficer'], 'park', 'Not suitable for the park.'], [(string) $row['hold_by'], $row['hold_level'], $row['hold_reason']]);
        $this->assertNotNull($row['hold_at']);
        $this->assertSame((string) $this->o['A'], (string) $row['scope_park_id'], 'the scope snapshot stays');
        $act = $this->pdo->query("SELECT action, detail, mundane_id FROM ork_battlegame_activity WHERE subject_id = $id AND action = 'unshare'")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([['action' => 'unshare', 'detail' => 'Not suitable for the park.', 'mundane_id' => $this->o['parkOfficer']]], $act);

        $g = $this->bg()->get($id, $this->o['owner'])['Game'];
        $this->assertSame('park', $g['hold']['level']);
        $this->assertSame('Not suitable for the park.', $g['hold']['reason']);
        $this->assertSame('BGLTEST parkoff', $g['hold']['by_persona']);
        $this->assertStringContainsString('BGLTEST A', $g['hold']['scope_label']);
        $this->assertFalse($g['can_release']);
        $this->assertFalse($g['can_moderate']);
    }

    public function testHoldBlocksTheOwnerFromSharingAndLinking(): void
    {
        $id = $this->shared();
        $this->bg()->unshare($id, $this->o['parkOfficer'], 'No.');
        foreach (['park', 'kingdom', 'public'] as $v) {
            $r = $this->bg()->setVisibility($id, $this->o['owner'], $v);
            $this->assertSame(3, $r['Status'], $v);
        }
        $this->assertSame(3, $this->bg()->setShareLink($id, $this->o['owner'], 'on')['Status']);
        $this->assertSame(3, $this->bg()->setShareLink($id, $this->o['owner'], 'regenerate')['Status']);
        $this->assertSame('private', $this->gameRow($id)['visibility']);
    }

    public function testKingdomOfficerUnsharesParkAndKingdomRowsAtKingdomLevel(): void
    {
        $id = $this->shared();
        $this->assertSame(0, $this->bg()->unshare($id, $this->o['kingOfficer'], 'Reason')['Status']);
        $this->assertSame('kingdom', $this->gameRow($id)['hold_level']);
        $k = $this->shared('kingdom');
        $this->assertSame(0, $this->bg()->unshare($k, $this->o['kingOfficer'], 'Reason')['Status']);
        $this->assertSame('kingdom', $this->gameRow($k)['hold_level']);
    }

    public function testWhoCannotUnshare(): void
    {
        $id = $this->shared();
        // Another park's officer, another kingdom's officer, a principality officer for a parent-kingdom row, a plain park-mate, the owner.
        $k = $this->shared('kingdom');
        $cases = [
            [$id, 'a2Officer', 'an officer of another park'],
            [$id, 'xOfficer', 'an officer of another kingdom'],
            [$k, 'pOfficer', 'a principality officer for a row scoped to the parent kingdom'],
            [$k, 'parkOfficer', 'a park officer for a kingdom share'],
        ];
        foreach ($cases as [$game, $who, $why]) {
            $r = $this->bg()->unshare($game, $this->o[$who], 'Reason');
            $this->notFound($r, $why);
            $this->assertNull($this->gameRow($game)['hold_by'], $why);
        }
        // A plain player who cannot even see the row: not found. A park-mate who can see it: not allowed.
        $this->notFound($this->bg()->unshare($id, $this->o['outsider'], 'Reason'), 'outsider');
        $this->notFound($this->bg()->unshare($id, $this->o['kMate'], 'Reason'), 'a player of another park');
        $this->assertSame(3, $this->bg()->unshare($id, $this->o['aMate'], 'Reason')['Status'], 'a park-mate can see it but not unshare it');
        $this->assertSame(3, $this->bg()->unshare($id, $this->o['owner'], 'Reason')['Status'], 'the owner is not a moderator');
        $this->notFound($this->bg()->unshare($id, 0, 'Reason'), 'signed out');
        $this->notFound($this->bg()->unshare(99999999, $this->o['kingOfficer'], 'Reason'), 'missing');
        $this->assertNull($this->gameRow($id)['hold_by']);
    }

    public function testNotFoundBeforeNotAllowedForHiddenRows(): void
    {
        $priv = $this->completeGame($this->o['owner']);
        $this->notFound($this->bg()->unshare($priv, $this->o['kingOfficer'], 'Reason'), 'an officer cannot see a private game');
        $this->notFound($this->bg()->unshare($priv, $this->o['outsider'], 'Reason'));
    }

    public function testUnshareAndRemoveStoreTheReasonAsOneCleanLine(): void
    {
        $id = $this->shared();
        $r  = $this->bg()->unshare($id, $this->o['parkOfficer'], "  Bad\nfit\x07 here  ");
        $this->assertSame(0, $r['Status']);
        $this->assertSame('Badfit here', $this->gameRow($id)['hold_reason'], 'no newline or control byte reaches hold_reason');
        $detail = $this->pdo->query("SELECT detail FROM ork_battlegame_activity WHERE subject_id = $id AND action = 'unshare'")->fetchColumn();
        $this->assertSame('Badfit here', $detail);

        $id2 = $this->shared();
        $r   = $this->bg()->remove($id2, $this->o['admin'], "Spam\r\nlink\x07");
        $this->assertSame(0, $r['Status']);
        $detail = $this->pdo->query("SELECT detail FROM ork_battlegame_activity WHERE subject_id = $id2 AND action = 'remove'")->fetchColumn();
        $this->assertSame('Spamlink', $detail);
    }

    public function testReasonIsRequiredAndCapped(): void
    {
        $id = $this->shared();
        foreach (['', '   '] as $bad) {
            $r = $this->bg()->unshare($id, $this->o['parkOfficer'], $bad);
            $this->assertSame(1, $r['Status']);
            $this->assertArrayHasKey('reason', $r['Errors']);
        }
        $r = $this->bg()->unshare($id, $this->o['parkOfficer'], str_repeat('x', 301));
        $this->assertArrayHasKey('reason', $r['Errors']);
        $this->assertNull($this->gameRow($id)['hold_by']);
        $this->assertSame(0, $this->bg()->unshare($id, $this->o['parkOfficer'], str_repeat('é', 300))['Status'], '300 characters, counted as characters');
    }

    public function testAlreadyUnsharedIsRefused(): void
    {
        $id = $this->shared();
        $this->bg()->unshare($id, $this->o['parkOfficer'], 'First');
        $r = $this->bg()->unshare($id, $this->o['kingOfficer'], 'Second');
        $this->assertSame([1, 'This game is already unshared.'], [$r['Status'], $r['Error']]);
        $this->assertSame('First', $this->gameRow($id)['hold_reason']);
    }

    public function testAdminUnsharesAPublicGameAtAdminLevel(): void
    {
        $id = $this->shared('public');
        $r = $this->bg()->unshare($id, $this->o['admin'], 'Policy');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame('admin', $this->gameRow($id)['hold_level']);
        $this->assertSame('private', $this->gameRow($id)['visibility']);
        // A public game cannot be unshared by an officer.
        $pub = $this->shared('public');
        $this->assertSame(3, $this->bg()->unshare($pub, $this->o['kingOfficer'], 'Reason')['Status']);
    }

    // ------------------------------------------------------------------ release

    public function testReleaseRespectsTheHoldLevel(): void
    {
        // A park hold: another park's officer cannot see or release it; the park officer and the kingdom officer can.
        $id = $this->shared();
        $this->bg()->unshare($id, $this->o['parkOfficer'], 'Reason');
        $this->notFound($this->bg()->release($id, $this->o['a2Officer']), 'other park officer');
        $this->notFound($this->bg()->release($id, $this->o['owner']), 'the owner');
        $this->notFound($this->bg()->release($id, $this->o['aMate']), 'a plain player');
        $this->notFound($this->bg()->release($id, 0));
        $this->assertSame(0, $this->bg()->release($id, $this->o['kingOfficer'])['Status'], 'a kingdom officer releases a park hold');
        $row = $this->gameRow($id);
        $this->assertSame([null, null, null, null], [$row['hold_by'], $row['hold_at'], $row['hold_reason'], $row['hold_level']]);
        $this->assertSame('private', $row['visibility'], 'release leaves it private');
        $this->assertSame(['unshare', 'release'], array_slice($this->actions($id), -2));

        // A kingdom hold: the park officer cannot release it.
        $k = $this->shared();
        $this->bg()->unshare($k, $this->o['kingOfficer'], 'Reason');
        $this->notFound($this->bg()->release($k, $this->o['parkOfficer']), 'park officer, kingdom hold');
        $this->assertNotNull($this->gameRow($k)['hold_by']);
        $this->assertSame(0, $this->bg()->release($k, $this->o['kingOfficer'])['Status']);

        // An admin hold: only an admin.
        $a = $this->shared('public');
        $this->bg()->unshare($a, $this->o['admin'], 'Policy');
        $this->notFound($this->bg()->release($a, $this->o['kingOfficer']));
        $this->notFound($this->bg()->release($a, $this->o['parkOfficer']));
        $this->assertSame(0, $this->bg()->release($a, $this->o['admin'])['Status']);
    }

    public function testAfterReleaseTheOwnerCanShareAgainAndNothingHeldMeansNothingToRelease(): void
    {
        $id = $this->shared();
        $this->notFound($this->bg()->release($id, $this->o['kingOfficer']), 'no hold to release');
        $this->bg()->unshare($id, $this->o['parkOfficer'], 'Reason');
        $this->bg()->release($id, $this->o['parkOfficer']);
        $this->assertSame(0, $this->bg()->setVisibility($id, $this->o['owner'], 'park')['Status']);
        $this->assertSame('park', $this->gameRow($id)['visibility']);
    }

    public function testAReleasingOfficerReadsTheHeldGameButAnAdminDoesNotGainReadAccess(): void
    {
        $id = $this->shared();
        $this->bg()->unshare($id, $this->o['parkOfficer'], 'Reason');
        $g = $this->bg()->get($id, $this->o['parkOfficer']);
        $this->assertSame(0, $g['Status'], 'the officer who placed the hold still reads the game');
        $this->assertTrue($g['Game']['can_release']);
        $this->assertSame('Reason', $g['Game']['hold']['reason']);
        $this->assertFalse($g['Game']['can_edit']);
        $this->assertArrayNotHasKey('rules_md', $g['Game']['core'], 'no Markdown source for a non-editor');
        $this->assertSame(0, $this->bg()->get($id, $this->o['kingOfficer'])['Status']);
        $this->notFound($this->bg()->get($id, $this->o['a2Officer']), 'an officer of another park');
        $this->notFound($this->bg()->get($id, $this->o['aMate']), 'a park-mate');
        $this->notFound($this->bg()->get($id, $this->o['admin']), 'an admin gets no read access to a private game');

        // An admin cannot hold a private draft (that would be a way in): it looks missing to them (review I2).
        $draft = $this->completeGame($this->o['owner']);
        $this->notFound($this->bg()->unshare($draft, $this->o['admin'], 'Policy'));
        $this->notFound($this->bg()->get($draft, $this->o['admin']));
        $this->assertNull($this->bg()->get($draft, $this->o['owner'])['Game']['hold']);
    }

    public function testPlayersWhoCannotReleaseNeverSeeTheHold(): void
    {
        $id = $this->shared();
        $this->bg()->unshare($id, $this->o['parkOfficer'], 'Secret reason');
        // The row is private now: everybody else gets not found, so no hold either.
        foreach (['aMate', 'kMate', 'outsider', 'a2Officer'] as $who) {
            $this->notFound($this->bg()->get($id, $this->o[$who]), $who);
        }
        $this->assertNull($this->bg()->get($this->shared(), $this->o['owner'])['Game']['hold']);
    }

    // ------------------------------------------------------------------ remove and restore

    public function testAdminRemovesAndRestores(): void
    {
        $id = $this->shared('public');
        $this->pdo->exec("UPDATE ork_battlegame SET share_slug = 'abcdefghij012345' WHERE battlegame_id = $id");
        $r = $this->bg()->remove($id, $this->o['admin'], 'Spam');
        $this->assertSame([0, 'removed'], [$r['Status'], $r['GameStatus']], json_encode($r));
        $row = $this->gameRow($id);
        $this->assertSame('removed', $row['status']);
        $this->assertNull($row['share_slug']);
        $this->notFound($this->bg()->get($id, $this->o['owner']), 'the owner no longer sees it');
        $this->notFound($this->bg()->get($id, $this->o['outsider']));
        $g = $this->bg()->get($id, $this->o['admin']);
        $this->assertSame('removed', $g['Game']['status'], 'an admin may open a removed game');
        $this->assertTrue($g['Game']['can_restore']);
        $this->assertFalse($g['Game']['can_remove']);

        $names = fn (string $who, array $f) => array_column($this->bg()->search($this->bg()->viewer($this->o[$who]), $f + ['per_page' => 100])['Rows'], 'id');
        $this->assertNotContains($id, $names('owner', ['scope' => 'mine']));
        $this->assertNotContains($id, $names('outsider', []));
        $this->assertContains($id, $names('admin', ['scope' => 'removed']), 'the admin Removed tab lists it');
        $this->assertSame([], $names('owner', ['scope' => 'removed']), 'the Removed tab is for admins only');
        $this->assertSame([], $names('kingOfficer', ['scope' => 'removed']));
        $this->assertSame([], array_column($this->bg()->search(BattleGame::emptyViewer(), ['scope' => 'removed'])['Rows'], 'id'));

        $this->assertSame(0, $this->bg()->restore($id, $this->o['admin'])['Status']);
        $this->assertSame('active', $this->gameRow($id)['status']);
        $this->assertSame('public', $this->gameRow($id)['visibility']);
        $this->assertNull($this->gameRow($id)['share_slug'], 'the link stays off');
        $this->assertSame(0, $this->bg()->get($id, $this->o['outsider'])['Status']);
        $this->assertNotContains($id, $names('admin', ['scope' => 'removed']));
        // The admin's read of the removed game is on the record too (review gatekeeper-10).
        $this->assertSame(['remove', 'admin_read', 'restore'], array_slice($this->actions($id), -3));
        $this->assertSame('Spam', $this->scalar("SELECT detail FROM ork_battlegame_activity WHERE subject_id = $id AND action = 'remove'"));
    }

    public function testRemoveRestoreArePermissionedAndStateChecked(): void
    {
        $id = $this->shared('public');
        // A plain player who can see it gets "not allowed", one who cannot gets not found; officers are not admins.
        $this->assertSame(3, $this->bg()->remove($id, $this->o['outsider'], 'Reason')['Status']);
        $this->assertSame(3, $this->bg()->remove($id, $this->o['kingOfficer'], 'Reason')['Status']);
        $this->assertSame(3, $this->bg()->remove($id, $this->o['owner'], 'Reason')['Status']);
        $this->notFound($this->bg()->remove($id, 0, 'Reason'));
        $priv = $this->completeGame($this->o['owner']);
        $this->notFound($this->bg()->remove($priv, $this->o['outsider'], 'Reason'));
        $this->assertSame('active', $this->gameRow($id)['status']);

        // Reason rules.
        $r = $this->bg()->remove($id, $this->o['admin'], '');
        $this->assertArrayHasKey('reason', $r['Errors']);
        $this->assertArrayHasKey('reason', $this->bg()->remove($id, $this->o['admin'], str_repeat('x', 301))['Errors']);

        // Restoring an active game and removing a deleted one are refused.
        $r = $this->bg()->restore($id, $this->o['admin']);
        $this->assertSame([1, 'Only removed games can be restored.'], [$r['Status'], $r['Error']]);
        $del = $this->completeGame($this->o['owner'], [], ['status' => 'deleted', 'visibility' => 'public']);
        $r = $this->bg()->remove($del, $this->o['admin'], 'Reason');
        $this->assertSame([1, 'Only active games can be removed.'], [$r['Status'], $r['Error']]);
        $this->bg()->remove($id, $this->o['admin'], 'Reason');
        $r = $this->bg()->remove($id, $this->o['admin'], 'Again');
        $this->assertSame([1, 'Only active games can be removed.'], [$r['Status'], $r['Error']]);
        $this->notFound($this->bg()->restore($id, $this->o['kingOfficer']), 'an officer cannot see a removed game');
        $this->notFound($this->bg()->restore($id, $this->o['owner']), 'nor can its owner');
    }

    public function testRemovedAndDeletedGamesCannotBeCopiedSavedOrEditedByTheOwner(): void
    {
        $id = $this->shared('public');
        $this->bg()->remove($id, $this->o['admin'], 'Reason');
        $this->notFound($this->bg()->copy($id, $this->o['aMate']));
        $this->notFound($this->bg()->save($id, $this->o['aMate']));
        $r = $this->bg()->update($id, $this->o['owner'], ['core' => ['title' => 'BGLTEST Revived']], 1);
        $this->notFound($r);
        $this->notFound($this->bg()->delete($id, $this->o['owner']));
        $this->notFound($this->bg()->setVisibility($id, $this->o['owner'], 'private'));
    }

    public function testRemovingACopyRecountsItsRoot(): void
    {
        $root = $this->shared('public');
        $c1 = $this->bg()->copy($root, $this->o['aMate']);
        $c2 = $this->bg()->copy($root, $this->o['kMate']);
        $this->trackGame($c1['Id']);
        $this->trackGame($c2['Id']);
        $this->assertSame('2', (string) $this->gameRow($root)['copy_count']);
        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'public' WHERE battlegame_id IN ({$c1['Id']}, {$c2['Id']})");
        $this->bg()->remove($c1['Id'], $this->o['admin'], 'Reason');
        $this->assertSame('1', (string) $this->gameRow($root)['copy_count']);
        $this->bg()->restore($c1['Id'], $this->o['admin']);
        $this->assertSame('2', (string) $this->gameRow($root)['copy_count']);
        // Removing the root leaves its count alone (it counts its descendants).
        $this->bg()->remove($root, $this->o['admin'], 'Reason');
        $this->assertSame('2', (string) $this->gameRow($root)['copy_count']);
    }

    public function testRemoveRollsBackWholeOnFailure(): void
    {
        $id = $this->shared('public');
        $this->pdo->exec('RENAME TABLE ork_battlegame_activity TO ork_battlegame_activity_x');
        try {
            $r = @$this->bg()->remove($id, $this->o['admin'], 'Reason');
        } finally {
            $this->pdo->exec('RENAME TABLE ork_battlegame_activity_x TO ork_battlegame_activity');
        }
        $this->assertSame(1, $r['Status']);
        $this->assertSame('active', $this->gameRow($id)['status']);
        $held = $this->shared();
        $this->pdo->exec('RENAME TABLE ork_battlegame_activity TO ork_battlegame_activity_x');
        try {
            $r = @$this->bg()->unshare($held, $this->o['parkOfficer'], 'Reason');
        } finally {
            $this->pdo->exec('RENAME TABLE ork_battlegame_activity_x TO ork_battlegame_activity');
        }
        $this->assertSame(1, $r['Status']);
        $row = $this->gameRow($held);
        $this->assertSame(['park', null], [$row['visibility'], $row['hold_by']]);
    }

    // ------------------------------------------------------------------ activity

    public function testActivityIsForTheOwnerModeratorsAndAdminsOnly(): void
    {
        $id = $this->shared();
        $this->bg()->unshare($id, $this->o['parkOfficer'], 'Reason one');
        $rows = $this->bg()->activity($id, $this->o['owner']);
        $this->assertSame(0, $rows['Status']);
        $this->assertSame('unshare', $rows['Rows'][0]['action']);
        $this->assertSame('Reason one', $rows['Rows'][0]['detail']);
        $this->assertSame($this->o['parkOfficer'], $rows['Rows'][0]['by']['id']);
        $this->assertSame('BGLTEST parkoff', $rows['Rows'][0]['by']['persona']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $rows['Rows'][0]['at']);
        foreach (['parkOfficer', 'kingOfficer', 'admin'] as $who) {
            $this->assertSame(0, $this->bg()->activity($id, $this->o[$who])['Status'], $who);
        }
        foreach (['aMate', 'kMate', 'outsider', 'a2Officer', 'xOfficer'] as $who) {
            $this->notFound($this->bg()->activity($id, $this->o[$who]), $who);
        }
        $this->notFound($this->bg()->activity($id, 0));
        $this->notFound($this->bg()->activity(99999999, $this->o['owner']));
    }

    public function testActivityNewestFirstAndOfRemovedGamesOnlyForAdmins(): void
    {
        $id = $this->shared('public');
        $this->bg()->unshare($id, $this->o['admin'], 'A');
        $this->bg()->release($id, $this->o['admin']);
        $this->bg()->remove($id, $this->o['admin'], 'B');
        $this->assertSame(['remove', 'release', 'unshare'], array_column($this->bg()->activity($id, $this->o['admin'])['Rows'], 'action'));
        $this->notFound($this->bg()->activity($id, $this->o['owner']), 'the owner of a removed game learns nothing');
    }

    public function testActivityHidesTheSourceOfACopyFromThoseWhoCannotSeeIt(): void
    {
        $root = $this->shared();
        $copy = $this->bg()->copy($root, $this->o['aMate']);
        $this->trackGame($copy['Id']);
        $rows = $this->bg()->activity($copy['Id'], $this->o['aMate'])['Rows'];
        $this->assertSame("from #$root", $rows[0]['detail']);
        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'private' WHERE battlegame_id = $root");
        $rows = $this->bg()->activity($copy['Id'], $this->o['aMate'])['Rows'];
        $this->assertSame('copy', $rows[0]['action']);
        $this->assertNull($rows[0]['detail'], 'a hidden source is not named');
    }

    // ------------------------------------------------------------------ subject, flags

    public function testUnknownSubjectsAreNotAvailableAndAFieldIdIsNotAGameId(): void
    {
        $id = $this->shared();
        foreach ([
            $this->bg()->unshare($id, $this->o['parkOfficer'], 'Reason', 'bogus'),
            $this->bg()->release($id, $this->o['parkOfficer'], 'bogus'),
            $this->bg()->remove($id, $this->o['admin'], 'Reason', 'bogus'),
            $this->bg()->restore($id, $this->o['admin'], 'bogus'),
            $this->bg()->activity($id, $this->o['admin'], 'bogus'),
        ] as $r) {
            $this->assertSame([1, 'Not available.'], [$r['Status'], $r['Error']]);
        }
        // Phase 5 answers the field subject from the field table: a game's id finds no field here.
        $r = $this->bg()->unshare($id, $this->o['parkOfficer'], 'Reason', 'field');
        $this->assertSame([1, 'Field not found.'], [$r['Status'], $r['Error']]);
        $this->assertNull($this->gameRow($id)['hold_by']);
    }

    public function testGetFlagsForModeratorsAndPlainPlayers(): void
    {
        $id = $this->shared();
        $by = fn (string $who) => $this->bg()->get($id, $this->o[$who])['Game'];
        $g = $by('parkOfficer');
        $this->assertSame([true, false, false, false], [$g['can_moderate'], $g['can_release'], $g['can_remove'], $g['can_restore']]);
        $this->notFound($this->bg()->get($id, $this->o['admin']), 'an admin is not a reader of a park game');
        foreach (['aMate', 'owner'] as $who) {
            $g = $by($who);
            $this->assertSame([false, false, false, false], [$g['can_moderate'], $g['can_release'], $g['can_remove'], $g['can_restore']], $who);
        }
        $pub = $this->shared('public');
        $g = $this->bg()->get($pub, $this->o['admin'])['Game'];
        $this->assertSame([true, false, true, false], [$g['can_moderate'], $g['can_release'], $g['can_remove'], $g['can_restore']], 'an admin may moderate and remove a public game');
        $this->assertTrue($this->bg()->canModerate($this->o['parkOfficer'], $this->gameRow($id)));
        $this->assertFalse($this->bg()->canModerate($this->o['aMate'], $this->gameRow($id)));
        $this->assertFalse($this->bg()->canModerate($this->o['owner'], $this->gameRow($id)));
        $this->assertTrue($this->bg()->canModerate($this->o['admin'], $this->gameRow($id)));
    }
}
