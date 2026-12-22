<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 2, Task 2: visibility, share link, slug reads and profanity on shared games (README 5.7, 6). */
final class BattleGameShareTest extends TestCase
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

    private function sees(string $who, int $gameId, ?string $slug = null): bool
    {
        $uid = $who === 'nobody' ? 0 : $this->o[$who];
        return $this->bg()->get($gameId, $uid, $slug)['Status'] === 0;
    }

    private static function badWord(): string
    {
        foreach (file(__DIR__ . '/../../system/lib/ork3/data/profanity-words.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $t = trim($line);
            if ($t !== '' && $t[0] !== '#' && preg_match('/^[a-z]{4,}$/', $t)) {
                return $t;
            }
        }
        self::fail('no usable word in the profanity list');
    }

    // ------------------------------------------------------------------ visibility

    public function testIncompleteDraftCannotBeShared(): void
    {
        $id = $this->game($this->o['owner'], ['summary' => 'x']);
        $r = $this->bg()->setVisibility($id, $this->o['owner'], 'park');
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Add these before sharing:', $r['Error']);
        $this->assertSame(
            ['modes', 'core.players_min', 'core.team_structure', 'core.lives_mode', 'core.respawn_trigger', 'objectives'],
            array_column($r['Problems'], 'field')
        );
        $this->assertSame('private', $this->gameRow($id)['visibility']);
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_activity WHERE subject_id = $id"));
    }

    public function testCompleteGameSharesToParkWithSnapshotAndActivity(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $before = $this->gameRow($id);
        sleep(1);
        $r = $this->bg()->setVisibility($id, $this->o['owner'], 'park');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame('park', $r['Visibility']);
        $this->assertStringStartsWith('Shared with BGLTEST A', $r['ScopeLabel']);
        $row = $this->gameRow($id);
        $this->assertSame((string) $this->o['A'], (string) $row['scope_park_id']);
        $this->assertSame((string) $this->o['K'], (string) $row['scope_kingdom_id']);
        $this->assertNotNull($row['published_at']);
        $this->assertSame($before['updated_at'], $row['updated_at'], 'sharing is not a content edit');
        $this->assertSame('private -> park', $this->scalar("SELECT detail FROM ork_battlegame_activity WHERE subject_id = $id AND action = 'visibility'"));
    }

    public function testSameVisibilityIsANoOpAndPublishedAtIsKept(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->bg()->setVisibility($id, $this->o['owner'], 'public');
        $first = $this->gameRow($id)['published_at'];
        $r = $this->bg()->setVisibility($id, $this->o['owner'], 'public');
        $this->assertSame(0, $r['Status']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_activity WHERE subject_id = $id"));
        sleep(1);
        $this->bg()->setVisibility($id, $this->o['owner'], 'private');
        $this->bg()->setVisibility($id, $this->o['owner'], 'park');
        $this->assertSame($first, $this->gameRow($id)['published_at']);
    }

    public function testBadVisibilityKey(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $r = $this->bg()->setVisibility($id, $this->o['owner'], 'everyone');
        $this->assertSame([1, 'Pick who can see this game.'], [$r['Status'], $r['Error']]);
    }

    public function testScopeSnapshotSurvivesTheOwnerMoving(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->assertSame(0, $this->bg()->setVisibility($id, $this->o['owner'], 'park')['Status']);
        $this->pdo->exec('UPDATE ork_mundane SET park_id = ' . $this->o['B'] . ', kingdom_id = ' . $this->o['P'] . ' WHERE mundane_id = ' . $this->o['owner']);
        $this->assertSame((string) $this->o['A'], (string) $this->gameRow($id)['scope_park_id']);
        $this->assertTrue($this->sees('aMate', $id), 'the old park still sees it');
        $this->assertFalse($this->sees('pMember', $id), 'a player of the new park does not');
    }

    public function testKingdomShareReachesPrincipalitiesBothWays(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->assertSame(0, $this->bg()->setVisibility($id, $this->o['owner'], 'kingdom')['Status']);
        $this->assertTrue($this->sees('kMate', $id));
        $this->assertTrue($this->sees('pMember', $id), 'principality member sees the parent kingdom share');
        $this->assertFalse($this->sees('outsider', $id));

        // A principality-owned game shared to kingdom P is seen by a K player (parent), README D18.
        $pOwned = $this->completeGame($this->o['pMember']);
        $this->assertSame(0, $this->bg()->setVisibility($pOwned, $this->o['pMember'], 'kingdom')['Status']);
        $this->assertTrue($this->sees('kMate', $pOwned));
        $this->assertFalse($this->sees('outsider', $pOwned));
    }

    public function testSignedOutSeesOnlyPublic(): void
    {
        $park = $this->completeGame($this->o['owner']);
        $king = $this->completeGame($this->o['owner']);
        $pub  = $this->completeGame($this->o['owner']);
        $this->bg()->setVisibility($park, $this->o['owner'], 'park');
        $this->bg()->setVisibility($king, $this->o['owner'], 'kingdom');
        $this->bg()->setVisibility($pub, $this->o['owner'], 'public');
        $this->assertFalse($this->sees('nobody', $park));
        $this->assertFalse($this->sees('nobody', $king));
        $this->assertTrue($this->sees('nobody', $pub));
    }

    public function testOfficersSeeSharedGamesOnlyWhileShared(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->assertFalse($this->sees('parkOfficer', $id));
        $this->bg()->setVisibility($id, $this->o['owner'], 'park');
        $this->assertTrue($this->sees('parkOfficer', $id));
        $this->assertTrue($this->sees('kingOfficer', $id));
        $this->bg()->setVisibility($id, $this->o['owner'], 'private');
        $this->assertFalse($this->sees('parkOfficer', $id));
        $this->assertFalse($this->sees('kingOfficer', $id));
    }

    public function testWhoMayChangeVisibility(): void
    {
        $private = $this->completeGame($this->o['owner']);
        $r = $this->bg()->setVisibility($private, $this->o['aMate'], 'public');
        $this->assertSame([1, 'Battle game not found.'], [$r['Status'], $r['Error']], 'private rows look missing');

        $park = $this->completeGame($this->o['owner']);
        $this->bg()->setVisibility($park, $this->o['owner'], 'park');
        $r = $this->bg()->setVisibility($park, $this->o['aMate'], 'public');
        $this->assertSame([3, 'Only the owner can change who sees this game.'], [$r['Status'], $r['Error']]);

        $this->pdo->exec('UPDATE ork_mundane SET suspended = 1 WHERE mundane_id = ' . $this->o['owner']);
        $r = $this->bg()->setVisibility($private, $this->o['owner'], 'public');
        $this->assertSame(3, $r['Status'], 'a suspended owner is read-only');
    }

    public function testHomelessPlayerCannotShareWithAParkOrKingdom(): void
    {
        $id = $this->completeGame($this->o['homeless']);
        $r = $this->bg()->setVisibility($id, $this->o['homeless'], 'park');
        $this->assertSame([1, 'You need a home park to share with your park.'], [$r['Status'], $r['Error']]);
        $r = $this->bg()->setVisibility($id, $this->o['homeless'], 'kingdom');
        $this->assertSame([1, 'You need a home kingdom to share with your kingdom.'], [$r['Status'], $r['Error']]);
        $this->assertSame(0, $this->bg()->setVisibility($id, $this->o['homeless'], 'public')['Status']);
    }

    public function testHoldBlocksRaisingVisibilityAndLinkOnButNotOff(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->bg()->setVisibility($id, $this->o['owner'], 'park');
        $this->bg()->setShareLink($id, $this->o['owner'], 'on');
        $this->pdo->exec("UPDATE ork_battlegame SET hold_by = {$this->o['parkOfficer']}, hold_at = NOW(), hold_level = 'park' WHERE battlegame_id = $id");
        $msg = "An officer has unshared this game. It can't be shared again until they release it.";
        $r = $this->bg()->setVisibility($id, $this->o['owner'], 'public');
        $this->assertSame([3, $msg], [$r['Status'], $r['Error']]);
        $r = $this->bg()->setShareLink($id, $this->o['owner'], 'regenerate');
        $this->assertSame([3, $msg], [$r['Status'], $r['Error']]);
        $this->assertSame(0, $this->bg()->setVisibility($id, $this->o['owner'], 'private')['Status'], 'lowering is allowed');
        $this->assertSame(0, $this->bg()->setShareLink($id, $this->o['owner'], 'off')['Status'], 'link off is allowed');
        $r = $this->bg()->setShareLink($id, $this->o['owner'], 'on');
        $this->assertSame([3, $msg], [$r['Status'], $r['Error']]);
    }

    public function testHeldGameGetCarriesAHoldKeyForTheOwnerOnly(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->assertNull($this->bg()->get($id, $this->o['owner'])['Game']['hold'], 'no hold, no key value');
        $this->bg()->setVisibility($id, $this->o['owner'], 'park');
        $this->pdo->exec("UPDATE ork_battlegame SET hold_by = {$this->o['parkOfficer']}, hold_at = NOW(), hold_level = 'park' WHERE battlegame_id = $id");
        $this->assertNotNull($this->bg()->get($id, $this->o['owner'])['Game']['hold']);
        $r = $this->bg()->get($id, $this->o['outsider']);
        $this->assertSame([1, 'Battle game not found.'], [$r['Status'], $r['Error']], 'others still see nothing');
    }

    public function testProfanityBlocksSharing(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->child('roles', $id, ['name' => self::badWord()]);
        $r = $this->bg()->setVisibility($id, $this->o['owner'], 'public');
        $this->assertSame(1, $r['Status']);
        $this->assertSame(ProfanityFilter::ERROR_MESSAGE, $r['Error']);
        $this->assertArrayHasKey('roles.0.name', $r['Errors']);
        $this->assertSame('private', $this->gameRow($id)['visibility']);
        $r = $this->bg()->setShareLink($id, $this->o['owner'], 'on');
        $this->assertArrayHasKey('roles.0.name', $r['Errors']);
    }

    // ------------------------------------------------------------------ link

    public function testShareLinkLifecycle(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $r = $this->bg()->setShareLink($id, $this->o['owner'], 'on');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $slug = $r['Slug'];
        $this->assertMatchesRegularExpression('/^[a-z0-9]{16}$/', $slug);
        $this->assertSame($slug, $this->bg()->setShareLink($id, $this->o['owner'], 'on')['Slug'], 'on again returns the same slug');

        foreach (['outsider', 'nobody'] as $who) {
            $g = $this->bg()->get($id, $who === 'nobody' ? 0 : $this->o[$who], $slug);
            $this->assertSame(0, $g['Status'], $who);
            $this->assertTrue($g['Game']['via_slug']);
            $this->assertArrayNotHasKey('share_slug', $g['Game']);
            $this->assertFalse($g['Game']['can_edit']);
        }
        $this->assertFalse($this->sees('outsider', $id), 'without the slug the private game is still hidden');
        $this->assertFalse($this->sees('outsider', $id, 'aaaaaaaaaaaaaaaa'), 'a wrong slug is not found');
        $this->assertSame($slug, $this->bg()->get($id, $this->o['owner'])['Game']['share_slug']);

        $new = $this->bg()->setShareLink($id, $this->o['owner'], 'regenerate')['Slug'];
        $this->assertNotSame($slug, $new);
        $this->assertFalse($this->sees('outsider', $id, $slug), 'the old link stops working');
        $this->assertTrue($this->sees('outsider', $id, $new));

        $this->assertNull($this->bg()->setShareLink($id, $this->o['owner'], 'off')['Slug']);
        $this->assertNull($this->gameRow($id)['share_slug']);
        $this->assertFalse($this->sees('outsider', $id, $new));
        $this->assertSame(['link_on', 'link_regen', 'link_off'], $this->pdo->query("SELECT action FROM ork_battlegame_activity WHERE subject_id = $id ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(0, $this->bg()->setShareLink($id, $this->o['owner'], 'off')['Status']);
        $this->assertSame(3, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_activity WHERE subject_id = $id"), 'off again is a no-op');
    }

    public function testRegenerateWithNoLinkIsLoggedAsLinkOn(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->assertSame(0, $this->bg()->setShareLink($id, $this->o['owner'], 'regenerate')['Status']);
        $actions = $this->pdo->query("SELECT action FROM ork_battlegame_activity WHERE subject_type = 'game' AND subject_id = $id AND action LIKE 'link%'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['link_on'], $actions);
    }

    public function testLinkNeedsTheShareCheckAndAnOwner(): void
    {
        $draft = $this->game($this->o['owner']);
        $r = $this->bg()->setShareLink($draft, $this->o['owner'], 'on');
        $this->assertSame(1, $r['Status']);
        $this->assertNotEmpty($r['Problems']);
        $id = $this->completeGame($this->o['owner']);
        $this->bg()->setVisibility($id, $this->o['owner'], 'park');
        $this->assertSame(3, $this->bg()->setShareLink($id, $this->o['aMate'], 'on')['Status']);
        $this->assertSame(1, $this->bg()->setShareLink($id, $this->o['owner'], 'sideways')['Status']);
    }

    public function testALinkNeedsOnlyTitleSummaryAndRules(): void
    {
        $id = $this->game($this->o['owner'], ['summary' => 'BGLTEST one line', 'rules_md' => 'BGLTEST rules']);
        $on = $this->bg()->setShareLink($id, $this->o['owner'], 'on');
        $this->assertSame(0, $on['Status'], json_encode($on));
        $this->assertNotNull($this->bg()->getBySlug($on['Slug']));
        // The other levels keep their rules, and the link outlives the refusal.
        $park = $this->bg()->setVisibility($id, $this->o['owner'], 'park');
        $this->assertSame(1, $park['Status']);
        $this->assertContains('modes', array_column($park['Problems'], 'field'));
        $this->assertNotNull($this->bg()->getBySlug($on['Slug']));
    }

    public function testALinkWithoutRulesIsRefusedAndSaysWhatIsMissing(): void
    {
        $id = $this->game($this->o['owner'], ['summary' => 'BGLTEST one line']);
        $r = $this->bg()->setShareLink($id, $this->o['owner'], 'on');
        $this->assertSame([1, 'Add these before making a link:'], [$r['Status'], $r['Error']]);
        $this->assertSame(['core.rules_md'], array_column($r['Problems'], 'field'));
        $this->assertNull($this->gameRow($id)['share_slug']);
    }

    public function testALinkStillPassesTheLanguageCheck(): void
    {
        $id = $this->game($this->o['owner'], ['summary' => 'BGLTEST one line', 'rules_md' => 'BGLTEST ' . self::badWord()]);
        $r = $this->bg()->setShareLink($id, $this->o['owner'], 'on');
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']]);
        $this->assertNull($this->gameRow($id)['share_slug']);
    }

    public function testGetBySlug(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $slug = $this->bg()->setShareLink($id, $this->o['owner'], 'on')['Slug'];
        $this->assertSame($id, (int) $this->bg()->getBySlug($slug)['battlegame_id']);
        $this->assertNull($this->bg()->getBySlug(strtoupper($slug)));
        $this->assertNull($this->bg()->getBySlug("x' OR '1'='1"));
        $this->assertNull($this->bg()->getBySlug('short'));
    }

    public function testScopeLabels(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $bg = $this->bg();
        $this->assertSame('Only you', $bg->scopeLabel($this->gameRow($id)));
        $bg->setVisibility($id, $this->o['owner'], 'kingdom');
        $this->assertStringStartsWith('Shared in BGLTEST K', $bg->scopeLabel($this->gameRow($id)));
        $bg->setVisibility($id, $this->o['owner'], 'public');
        $this->assertSame('Everyone', $bg->scopeLabel($this->gameRow($id)));
    }

    // ------------------------------------------------------------------ profanity on update

    private function updateDoc(string $roleName): array
    {
        return ['core' => ['title' => 'BGLTEST edited'], 'roles' => [['key' => 'r1', 'name' => $roleName]]];
    }

    public function testProfanityOnUpdateOfASharedGame(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->bg()->setVisibility($id, $this->o['owner'], 'park');
        $r = $this->bg()->update($id, $this->o['owner'], $this->updateDoc(self::badWord()), 1);
        $this->assertSame(1, $r['Status']);
        $this->assertSame(ProfanityFilter::ERROR_MESSAGE, $r['Error']);
        $this->assertArrayHasKey('roles.0.name', $r['Errors']);
        $this->assertSame('1', (string) $this->gameRow($id)['rev'], 'nothing was saved');
    }

    public function testProfanityOnUpdateOfALinkedGame(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->bg()->setShareLink($id, $this->o['owner'], 'on');
        $r = $this->bg()->update($id, $this->o['owner'], $this->updateDoc(self::badWord()), 1);
        $this->assertArrayHasKey('roles.0.name', $r['Errors']);
    }

    public function testALinkedGameCannotGainBannedWordsInItsRules(): void
    {
        $doc = ['core' => ['title' => 'BGLTEST edited', 'summary' => 'BGLTEST one line', 'rules_md' => 'BGLTEST ' . self::badWord()]];
        foreach (['private', 'public'] as $visibility) {
            $id = $this->completeGame($this->o['owner']);
            $this->bg()->setVisibility($id, $this->o['owner'], $visibility);
            $this->assertSame(0, $this->bg()->setShareLink($id, $this->o['owner'], 'on')['Status']);
            $r = $this->bg()->update($id, $this->o['owner'], $doc, 1);
            $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], $visibility);
            $this->assertArrayHasKey('core.rules_md', $r['Errors']);
            $this->assertSame('BGLTEST rules', $this->gameRow($id)['rules_md'], 'nothing was saved');
            // With the link off the rules text is not read, as before.
            $this->bg()->setShareLink($id, $this->o['owner'], 'off');
            $r = $this->bg()->update($id, $this->o['owner'], $doc, 1);
            $this->assertSame(0, $r['Status'], json_encode($r));
        }
    }

    public function testPrivateGameWithoutLinkAcceptsAnyWords(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $r = $this->bg()->update($id, $this->o['owner'], $this->updateDoc(self::badWord()), 1);
        $this->assertSame(0, $r['Status'], json_encode($r));
    }

    public function testGetCarriesVisibilityAndScopeLabel(): void
    {
        $id = $this->completeGame($this->o['owner']);
        $this->bg()->setVisibility($id, $this->o['owner'], 'public');
        $g = $this->bg()->get($id, $this->o['outsider'])['Game'];
        $this->assertSame('public', $g['visibility']);
        $this->assertSame('Everyone', $g['scope_label']);
        $this->assertFalse($g['via_slug']);
        $this->assertArrayNotHasKey('share_slug', $g);
    }
}
