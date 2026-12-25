<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Photos donated by players with no Marketing role, and players tagged in
 * photos. Org tree: kingdom K (IMP on) with parks Y and Z; kingdom D has IMP
 * off. Files land under the test DIR_IMP and go in tearDown.
 */
final class ImpDonationTest extends TestCase
{
    use ImpOrgFixture;
    use ImpTplRender;

    private int $k = 0;
    private int $y = 0;
    private int $z = 0;
    private int $d = 0;
    private int $yOfficer = 0;
    private int $zOfficer = 0;
    private int $kOfficer = 0;
    private int $member = 0;
    private int $donor = 0;
    private int $friend = 0;

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->k = $this->kingdom('impDnK');
        $this->y = $this->park($this->k, 'impDnY');
        $this->z = $this->park($this->k, 'impDnZ');
        $this->d = $this->kingdom('impDnD');
        $this->impEnable($this->k);
        $this->yOfficer = $this->player('impDnYO', $this->y, $this->k);
        $this->officer($this->yOfficer, AUTH_PARK, $this->y, AUTH_CREATE);
        $this->zOfficer = $this->player('impDnZO', $this->z, $this->k);
        $this->officer($this->zOfficer, AUTH_PARK, $this->z, AUTH_CREATE);
        $this->kOfficer = $this->player('impDnKO', $this->z, $this->k);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $this->member = $this->player('impDnM', $this->y, $this->k);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())")
            ->execute([$this->k, $this->y, $this->member]);
        $this->donor = $this->player('impDnDonor', $this->y, $this->k);
        $this->friend = $this->player('impDnFriend', $this->y, $this->k);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET active = 1 WHERE mundane_id IN (' . $this->donor . ',' . $this->friend . ')');
    }

    protected function tearDown(): void
    {
        ImpAccess::remember(false);
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [0]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "notification WHERE mundane_id IN ({$m})");
            $k = implode(',', array_map('intval', $this->fx['kingdom'] ?: [0]));
            $this->pdo->exec('DELETE ap FROM ' . DB_PREFIX . 'imp_album_photo ap JOIN ' . DB_PREFIX . "imp_album a ON a.imp_album_id = ap.imp_album_id WHERE a.kingdom_id IN ({$k})");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_album WHERE kingdom_id IN ({$k})");
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function lib(string $name, int $actor): object
    {
        $o = Ork3::$Lib->{$name};
        $o->setActor($actor);
        return $o;
    }

    private function input(array $over = []): array
    {
        return $over + [
            'Title' => 'Shield wall',
            'CreditRequired' => true,
            'PhotographerIsUploader' => true,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
        ];
    }

    private function jpeg(): string
    {
        $gd = imagecreatetruecolor(24, 16);
        $f = tempnam(sys_get_temp_dir(), 'impd');
        imagejpeg($gd, $f, 85);
        $this->tmp[] = $f;
        return $f;
    }

    private function donate(array $over = [], ?int $actor = null, ?int $k = null, ?int $p = null): array
    {
        return $this->lib('impphoto', $actor ?? $this->donor)->donate($k ?? $this->k, $p ?? $this->y, $this->input($over), $this->jpeg(), 'image/jpeg');
    }

    private function donateOk(array $over = []): int
    {
        $r = $this->donate($over);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['PhotoId'];
    }

    private function upload(array $over = []): int
    {
        $r = $this->lib('impphoto', $this->member)->create($this->k, $this->y, $this->input($over), $this->jpeg(), 'image/jpeg');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['PhotoId'];
    }

    private function cell(string $sql): string
    {
        return (string) $this->pdo->query($sql)->fetchColumn();
    }

    private function photoStatus(int $photoId): string
    {
        return $this->cell('SELECT status FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ' . $photoId);
    }

    /** @return list<string> */
    private function notices(int $uid): array
    {
        return $this->pdo->query('SELECT message FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . $uid)->fetchAll(PDO::FETCH_COLUMN);
    }

    private function names(int $photoId): array
    {
        return array_column(Ork3::$Lib->impphotoplayer->playersFor([$photoId])[$photoId] ?? [], 'Id');
    }

    private function thePast(int $daysAgo): array
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, 'impDn War', 'published')")->execute([$this->k, $this->y]);
        $e = (int) $this->pdo->lastInsertId();
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "event_calendardetail (event_id, event_start, event_end, current) VALUES ({$e}, NOW() - INTERVAL {$daysAgo} DAY, NOW() - INTERVAL {$daysAgo} DAY, 1)");
        return [$e, (int) $this->pdo->lastInsertId()];
    }

    private function dropEvent(int $e): void
    {
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . $e);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . $e);
    }

    // -----------------------------------------------------------------------
    // Giving
    // -----------------------------------------------------------------------

    public function testWhoMayDonateAndWhere(): void
    {
        $this->assertSame(0, $this->donate()['Status']);
        $this->assertSame(0, $this->donate([], null, $this->k, 0)['Status'], 'to the kingdom');
        $this->assertSame(3, $this->donate([], 0)['Status'], 'signed out');
        $this->assertSame(3, $this->donate([], null, $this->d, 0)['Status'], 'Marketing is off');
        $this->assertSame(1, $this->donate([], null, $this->d, $this->y)['Status'], 'a park under the wrong kingdom');
        $this->assertSame(1, $this->donate(['Attest' => []])['Status'], 'the statements are needed');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET suspended = 1 WHERE mundane_id = ' . $this->donor);
        $this->assertSame(3, $this->donate()['Status'], 'suspended');
        $this->assertSame(3, $this->lib('impphoto', $this->donor)->create($this->k, $this->y, $this->input(), $this->jpeg(), 'image/jpeg')['Status'], 'donating is not uploading');
        $groups = array_column(Ork3::$Lib->impdonation->groupsFor($this->friend), 'ParkId');
        $this->assertSame([$this->y, 0], array_slice($groups, 0, 2), 'own park, then the kingdom');
    }

    public function testTheDailyCap(): void
    {
        $this->donateOk();
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . 'imp_photo (owner_kingdom_id, owner_park_id, uploader_id, title, release_version, credit_required, photographer_credit, attested_at, width, height, file_key, status, created_at, updated_at)
            SELECT owner_kingdom_id, owner_park_id, uploader_id, title, release_version, credit_required, photographer_credit, attested_at, width, height, MD5(CONCAT(RAND(), seq)), status, NOW(), NOW()
              FROM ' . DB_PREFIX . 'imp_photo JOIN seq_1_to_' . (ImpPhoto::DONATE_CAP - 1) . ' WHERE uploader_id = ' . $this->donor);
        $r = $this->donate();
        $this->assertSame(1, $r['Status']);
        $this->assertStringContainsString((string) ImpPhoto::DONATE_CAP, $r['Error']);
    }

    public function testAPendingPhotoIsInNoLibraryAndOnlyItsDonorAndDecidersSeeIt(): void
    {
        $id = $this->donateOk(['Players' => [$this->friend]]);
        $this->assertSame('pending', $this->photoStatus($id));
        $photos = $this->lib('impphoto', $this->yOfficer);
        $this->assertSame(0, $photos->search($this->k, $this->y, [])['Total']);
        $this->assertNull($photos->get($id, $this->k, $this->y));
        $this->assertNotSame(0, $photos->update($id, ['Title' => 'x'])['Status']);
        $this->assertNull($photos->downloadInfo($id));
        $this->assertNotSame(0, $this->lib('impshare', $this->yOfficer)->request($id)['Status']);
        $this->assertNotSame(0, $this->lib('imptakedown', $this->yOfficer)->direct($id, 'other', 'x')['Status']);
        $this->assertNotSame(0, $this->lib('imptakedown', $this->donor)->request($id, 'other', 'x')['Status']);

        $this->assertTrue($photos->canServe($this->yOfficer, $id));
        $this->assertTrue($photos->canServe($this->kOfficer, $id), 'a kingdom manager manages its parks');
        foreach ([$this->zOfficer, $this->member, $this->friend, $this->donor, 0] as $uid) {
            $this->assertFalse($photos->canServe($uid, $id));
        }
        $this->assertTrue($photos->canServeOwn($this->donor, $id));
        $this->assertFalse($photos->canServeOwn($this->friend, $id), 'a tagged player sees it once it is accepted');
        $this->assertSame([], $this->notices($this->friend), 'and is told then');
        $this->assertSame([], $this->lib('impphotoplayer', $this->friend)->mine());
    }

    // -----------------------------------------------------------------------
    // Deciding
    // -----------------------------------------------------------------------

    public function testTheQueueAndCountsAreForTheGroupsManagers(): void
    {
        $id = $this->donateOk(['Players' => [$this->friend], 'Title' => 'One']);
        $this->donateOk(['Title' => 'Two']);
        $q = $this->lib('impdonation', $this->yOfficer)->queue($this->k, $this->y);
        $this->assertSame([$id, 2], [$q['Donations'][0]['PhotoId'], count($q['Donations'])]);
        $this->assertCount(1, $q['Donations'][0]['Players']);
        $this->assertSame(3, $this->lib('impdonation', $this->member)->queue($this->k, $this->y)['Status']);
        $this->assertSame(0, $this->lib('impdonation', $this->member)->pendingCount($this->k, $this->y));
        $this->assertSame([], $this->lib('impdonation', $this->kOfficer)->queue($this->k, 0)['Donations'], 'given to the park, not the kingdom');

        $needs = $this->lib('impsuite', $this->yOfficer)->needsYou($this->k, $this->y);
        $this->assertSame([2, 2, 0], [$needs['Counts']['Donations'], $needs['Total'], $needs['More']]);
        $this->assertSame(['donation', 2, '2 donated photos'], [$needs['Items'][0]['Kind'], $needs['Items'][0]['Count'], $needs['Items'][0]['What']], 'one line per donor');
    }

    public function testAcceptingFilesItTellsEveryoneAndOpensIt(): void
    {
        [$e, $d] = $this->thePast(20);
        try {
            $this->assertSame(1, $this->donate(['EventId' => $e, 'DetailId' => $d + 999999])['Status']);
            $id = $this->donateOk(['Players' => [$this->friend, $this->donor], 'EventId' => $e, 'DetailId' => $d]);
            $this->assertStringContainsString('&event=' . $e, $this->lib('impdonation', $this->donor)->eventRoute($e));
            // Waiting a long time changes nothing.
            $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_calendardetail SET event_start = NOW() - INTERVAL 400 DAY WHERE event_id = {$e}");
            foreach ([$this->zOfficer, $this->member, $this->donor] as $uid) {
                $this->assertSame(3, $this->lib('impdonation', $uid)->decide($id, true)['Status']);
            }
            $this->assertSame(0, $this->lib('impdonation', $this->yOfficer)->decide($id, true)['Status']);
            $this->assertSame('active', $this->photoStatus($id));
            $ph = $this->lib('impphoto', $this->member)->get($id, $this->k, $this->y);
            $this->assertSame('impDn War', $ph['Album']);
            $this->assertCount(2, $ph['Players']);
            $this->assertCount(1, $this->notices($this->friend));
            $this->assertCount(1, $this->notices($this->donor), 'the thank-you alone, not a tag notice too');
            $this->assertSame(1, $this->lib('impdonation', $this->yOfficer)->decide($id, false, 'fit')['Status'], 'decided once');
            $this->assertSame('active', $this->photoStatus($id));
            $photos = Ork3::$Lib->impphoto;
            $this->assertTrue($photos->canServeOwn($this->friend, $id));
            $this->assertFalse($photos->canServe($this->friend, $id), 'no full-size file, no download');
        } finally {
            $this->dropEvent($e);
        }
    }

    public function testDecliningNeedsAReasonAndDeletesTheFiles(): void
    {
        $id = $this->donateOk(['Players' => [$this->friend]]);
        $key = $this->cell('SELECT file_key FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ' . $id);
        $this->assertFileExists((string) Ork3::$Lib->impmedia->path($key, 'thumb'));
        $don = $this->lib('impdonation', $this->yOfficer);
        $this->assertSame(1, $don->decide($id, false, 'nonsense')['Status']);
        $this->assertSame(1, $don->decide($id, false, 'other')['Status']);
        $this->assertSame(0, $don->decide($id, false, 'quality', 'Too dark.')['Status']);
        $this->assertSame('removed', $this->photoStatus($id));
        $path = Ork3::$Lib->impmedia->path($key, 'thumb');
        $this->assertFalse($path !== null && is_file($path));
        $this->assertSame([], $this->names($id));
        $this->assertSame([], $this->notices($this->friend));
        $mine = $this->lib('impdonation', $this->donor)->mine();
        $this->assertSame(['declined', ImpDonation::REASONS['quality'], 'Too dark.'], [$mine[0]['State'], $mine[0]['Reason'], $mine[0]['Note']]);
    }

    public function testTheDonorCanTakeItBackUntilItIsDecided(): void
    {
        $id = $this->donateOk();
        $this->assertSame(1, $this->lib('impdonation', $this->friend)->withdraw($id)['Status']);
        $this->assertSame(0, $this->lib('impdonation', $this->donor)->withdraw($id)['Status']);
        $this->assertSame('removed', $this->photoStatus($id));
        $this->assertSame([], $this->lib('impdonation', $this->donor)->mine());
        $kept = $this->donateOk();
        $this->lib('impdonation', $this->yOfficer)->decide($kept, true);
        $this->assertSame(1, $this->lib('impdonation', $this->donor)->withdraw($kept)['Status']);
        // From then on they ask for a takedown; this reason hides it at once.
        $r = $this->lib('imptakedown', $this->donor)->request($kept, 'photographer', '');
        $this->assertSame([0, true], [$r['Status'], $r['Hidden']]);
        $this->assertSame('review', $this->lib('impdonation', $this->donor)->mine()[0]['State']);
    }

    // -----------------------------------------------------------------------
    // Player tags
    // -----------------------------------------------------------------------

    public function testTaggingFindingAndTheTaggedPlayersLastWord(): void
    {
        $id = $this->upload(['Players' => [$this->friend, 999999999]]);
        $this->assertSame([$this->friend], $this->names($id));
        $this->assertCount(1, $this->notices($this->friend));
        $this->upload(['Players' => [$this->friend]]);
        $this->assertCount(1, $this->notices($this->friend), 'one unread notice for a batch');

        $photos = $this->lib('impphoto', $this->member);
        $persona = $this->cell('SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->friend);
        $this->assertSame(2, $photos->search($this->k, $this->y, ['q' => $persona])['Total']);
        $this->assertSame(2, $photos->search($this->k, $this->y, ['players' => [$this->friend]])['Total']);
        $this->assertSame(0, $photos->search($this->k, $this->y, ['players' => [$this->friend, $this->donor]])['Total']);

        $people = $this->lib('impphotoplayer', $this->friend);
        $this->assertCount(2, $people->mine());
        $this->assertSame(0, $people->untag($id)['Status']);
        $this->assertSame(1, $people->untag($id)['Status']);
        $this->assertSame(0, $photos->update($id, ['Players' => [$this->friend, $this->donor]])['Status']);
        $this->assertSame([$this->donor], $this->names($id), 'a name taken off stays off');
        $this->assertSame(0, $photos->update($id, ['Title' => 'New'])['Status']);
        $this->assertSame([$this->donor], $this->names($id), 'an edit without Players leaves them');
        $this->assertSame(1, $photos->update($id, ['Players' => range(1, ImpPhotoPlayer::MAX_PER_PHOTO + 1)])['Status']);
    }

    public function testATaggedPlayerWithNoRoleCanHaveThePhotoTakenDown(): void
    {
        $id = $this->upload(['Players' => [$this->friend]]);
        $this->assertSame(3, $this->lib('imptakedown', $this->donor)->request($id, 'no_consent', '')['Status'], 'not theirs');
        $r = $this->lib('imptakedown', $this->friend)->request($id, 'no_consent', '');
        $this->assertSame([0, true], [$r['Status'], $r['Hidden']]);
        $this->assertFalse(Ork3::$Lib->impphoto->canServeOwn($this->friend, $id));
    }

    public function testSuggestIsPersonaOnlyAndLeavesOutWhoeverOptedOut(): void
    {
        $persona = $this->cell('SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->friend);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET surname = ? WHERE mundane_id = ?')->execute(['Zqxlegalname', $this->friend]);
        $people = $this->lib('impphotoplayer', $this->donor);
        $this->assertContains($this->friend, array_column($people->suggest($persona, $this->k, $this->y), 'Id'));
        $this->assertSame([], $people->suggest('Zqxlegalname', $this->k, $this->y));
        $this->assertSame([], $people->suggest('%%', $this->k, $this->y));

        $id = $this->upload(['Players' => [$this->friend]]);
        $this->assertSame(0, $this->lib('impphotoplayer', $this->friend)->setOptOut(true)['Status']);
        $this->assertSame([], $this->names($id));
        $people->setActor($this->donor);
        $this->assertNotContains($this->friend, array_column($people->suggest($persona, $this->k, $this->y), 'Id'));
        $this->assertSame([], $this->names($this->upload(['Players' => [$this->friend]])));
        $this->lib('impphotoplayer', $this->friend)->setOptOut(false);
        $this->assertSame([$this->friend], $this->names($this->upload(['Players' => [$this->friend]])));
    }

    public function testAPlayerMergeKeepsTagsAndKeepsRemovedOnesOff(): void
    {
        $dup = $this->friend;
        $a = $this->upload(['Players' => [$dup]]);
        $b = $this->upload(['Players' => [$dup, $this->donor]]);
        $this->lib('impphotoplayer', $dup)->untag($b);
        $this->assertTrue(Ork3::$Lib->impaccess->mergePlayer($dup, $this->donor));
        $this->assertSame([$this->donor], $this->names($a));
        $this->assertSame([], $this->names($b), 'the merged player had taken their name off');
    }

    // -----------------------------------------------------------------------
    // Pages
    // -----------------------------------------------------------------------

    public function testTheDonateFormHasNoTeamToolsAndNoFreeTags(): void
    {
        $scope = Ork3::$Lib->impaccess->resolveScope('p' . $this->y);
        $html = $this->impRender('Imp_upload.tpl', [
            'Donate' => true, 'DonateGroups' => [['Token' => 'p' . $this->y, 'Name' => 'Y'], ['Token' => 'k' . $this->k, 'Name' => 'K']],
            'ImpScope' => $scope, 'ImpCsrf' => 't', 'AlbumChoices' => ['Events' => [['EventId' => 4, 'DetailId' => 5, 'Name' => 'War', 'Date' => '2026-12-01', 'Next' => 1]], 'Albums' => []],
            'UploadCap' => 40, 'Attestation' => ImpPhoto::attestationText(), 'ReleaseVersion' => 'x', 'PressUseVersion' => 'y', 'UploaderPersona' => 'Me',
        ]);
        $this->assertStringContainsString('"donate":true', $html);
        $this->assertStringContainsString('id="imp-donate-to"', $html);
        $this->assertStringContainsString('id="imp-people"', $html);
        $this->assertSame(4, substr_count($html, 'name="imp-attest"'));
        foreach (['id="imp-suite-nav"', 'id="imp-tags"', 'value="new"', 'id="imp-shell-data"'] as $team) {
            $this->assertStringNotContainsString($team, $html);
        }
    }

    public function testMyPhotosOffersWhatEachStateAllows(): void
    {
        $row = static fn (int $id, string $state, string $reason = ''): array => ['PhotoId' => $id, 'Title' => '<b>T' . $id . '</b>', 'Group' => 'Y', 'State' => $state,
            'DonatedAt' => '2026-12-01 10:00:00', 'Reason' => $reason, 'Note' => '', 'PressUse' => false];
        $html = $this->impRender('Imp_myphotos.tpl', [
            'Donated' => [$row(1, 'waiting'), $row(2, 'library'), $row(3, 'declined', 'Too dark')],
            'TaggedIn' => [['PhotoId' => 9, 'Title' => 'Me', 'Credit' => 'C', 'Group' => 'Y', 'TaggedAt' => '']],
            'Reports' => [], 'OptedOut' => true, 'CanDonate' => true, 'ImpCsrf' => 't',
        ]);
        $this->assertStringNotContainsString('<b>T1', $html);
        $this->assertSame([1, 2, 1], [substr_count($html, 'data-act="withdraw"'), substr_count($html, 'data-act="report"'), substr_count($html, 'data-act="untag"')]);
        $this->assertStringContainsString('Imp/file/2.thumb', $html);
        $this->assertStringNotContainsString('Imp/file/3.thumb', $html, 'a declined photo is gone');
        $this->assertMatchesRegularExpression('/id="imp-tag-optout" checked/', $html);
    }
}
