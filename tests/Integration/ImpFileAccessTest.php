<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpPhoto::canServe() — the decision behind Imp/file/{id}.{size}. The bytes
 * go out only to a viewer with a role at some scope the photo is visible
 * from; a hidden photo only to managers of a placement (and ORK admins); a
 * removed photo to no one. Org tree: kingdom K with park Y; kingdom L apart.
 */
final class ImpFileAccessTest extends TestCase
{
    use ImpOrgFixture;

    private ImpPhoto $photos;

    private ImpTakedown $takedowns;

    private int $k = 0;

    private int $y = 0;

    private int $l = 0;

    /** Kingdom officer of K: the owner-scope manager. */
    private int $kOfficer = 0;

    /** Member at [K,0]. */
    private int $member = 0;

    /** Member at [Y]: sees K's photos down the ladder. */
    private int $parkMember = 0;

    /** Member at [L,0] only: a sideways scope. */
    private int $lMember = 0;

    /** No IMP role anywhere. */
    private int $stranger = 0;

    /** ORK admin (global AUTH_ADMIN grant), no IMP membership. */
    private int $admin = 0;

    private string $marker = '';

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->photos = new ImpPhoto();
        $this->takedowns = new ImpTakedown();

        $this->k = $this->kingdom('impFaK');
        $this->y = $this->park($this->k, 'impFaY');
        $this->l = $this->kingdom('impFaL');
        $lPark = $this->park($this->l, 'impFaLP');

        $this->kOfficer = $this->player('impFaKO', $this->y, $this->k);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $this->member = $this->player('impFaM', $this->y, $this->k);
        $this->parkMember = $this->player('impFaPM', $this->y, $this->k);
        $this->lMember = $this->player('impFaLM', $lPark, $this->l);
        $this->stranger = $this->player('impFaS', $this->y, $this->k);
        $this->admin = $this->player('impFaA', $lPark, $this->l);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);

        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())");
        $st->execute([$this->k, 0, $this->member]);
        $st->execute([$this->k, $this->y, $this->parkMember]);
        $st->execute([$this->l, 0, $this->lMember]);

        $this->impEnable($this->k);
        $this->impEnable($this->l);
        $this->marker = substr(md5(random_bytes(8)), 0, 10);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [0]));
            $keys = $this->pdo->query('SELECT file_key FROM ' . DB_PREFIX . "imp_photo WHERE uploader_id IN ({$m})")->fetchAll(PDO::FETCH_COLUMN);
            $media = new ImpMedia();
            foreach ($keys as $key) {
                $media->delete((string) $key);
            }
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    private function jpeg(): string
    {
        $gd = imagecreatetruecolor(24, 16);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 40, 60, 160));
        $f = tempnam(sys_get_temp_dir(), 'impfa');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->tmp[] = $f;
        return $f;
    }

    /** A photo owned by kingdom K (or by park Y with $atPark), uploaded by a member there. */
    private function photo(bool $atPark = false): int
    {
        $this->photos->setActor($atPark ? $this->parkMember : $this->member);
        $r = $this->photos->create($this->k, $atPark ? $this->y : 0, [
            'Title' => 'File access ' . $this->marker,
            'Description' => '',
            'CreditRequired' => false,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Lens of ' . $this->marker,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $this->jpeg(), 'image/jpeg');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['PhotoId'];
    }

    public function testActiveVisiblePhotoIsServedToEveryRoleThatCanSeeIt(): void
    {
        $id = $this->photo();
        $this->assertTrue($this->photos->canServe($this->member, $id), 'member at the owner scope');
        $this->assertTrue($this->photos->canServe($this->parkMember, $id), 'member of a park below the owner scope');
        $this->assertTrue($this->photos->canServe($this->kOfficer, $id), 'manager of the owner scope');
    }

    public function testActivePhotoIsRefusedToViewersWithNoScopeThatSeesIt(): void
    {
        $id = $this->photo();
        $this->assertFalse($this->photos->canServe($this->stranger, $id), 'no IMP role anywhere');
        $this->assertFalse($this->photos->canServe($this->lMember, $id), 'role only in a sideways kingdom');
        $this->assertFalse($this->photos->canServe(0, $id), 'logged out');
        $this->assertFalse($this->photos->canServe($this->member, 0), 'no such photo');
        $this->assertFalse($this->photos->canServe($this->member, $id + 1000000), 'unknown photo id');
    }

    public function testRoleInADisabledScopeDoesNotServe(): void
    {
        $id = $this->photo();
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->k);
        $this->assertFalse($this->photos->canServe($this->member, $id));
    }

    public function testMinorReportHidesFromMembersButNotFromTheOwnerScopeManager(): void
    {
        $id = $this->photo();
        $this->takedowns->setActor($this->parkMember);
        $r = $this->takedowns->request($id, 'minor', '');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertTrue($r['Hidden']);

        $this->assertFalse($this->photos->canServe($this->member, $id), 'member, hidden photo');
        $this->assertFalse($this->photos->canServe($this->parkMember, $id), 'the reporter, hidden photo');
        $this->assertTrue($this->photos->canServe($this->kOfficer, $id), 'owner-scope manager reviews it');
    }

    public function testOrkAdminIsServedActiveAndHiddenPhotos(): void
    {
        $id = $this->photo();
        $this->assertTrue($this->photos->canServe($this->admin, $id), 'admin, active');

        $this->takedowns->setActor($this->member);
        $this->assertSame(0, $this->takedowns->request($id, 'no_consent', '')['Status']);
        $this->assertTrue($this->photos->canServe($this->admin, $id), 'admin, hidden');
        $this->assertFalse($this->photos->canServe($this->member, $id), 'control: member, hidden');
    }

    /**
     * A park-owned photo shared up to its kingdom has a second placement at
     * [K,0]. Once hidden, a manager of that share placement still gets it for
     * review; a member of the owner park does not.
     */
    public function testManagerOfASharePlacementIsServedAHiddenPhoto(): void
    {
        $id = $this->photo(true);
        $shares = new ImpShare();
        $shares->setActor($this->parkMember);
        $req = $shares->request($id);
        $this->assertSame(0, $req['Status'], (string) ($req['Error'] ?? ''));
        $shares->setActor($this->kOfficer);
        $dec = $shares->decide((int) $req['ShareId'], true, '');
        $this->assertSame(0, $dec['Status'], (string) ($dec['Error'] ?? ''));
        $this->assertContains([$this->k, 0], $this->photos->placements($id));
        $this->assertTrue($this->photos->canServe($this->member, $id), 'kingdom member sees it once shared up');

        $this->takedowns->setActor($this->member);
        $this->assertSame(0, $this->takedowns->request($id, 'minor', '')['Status']);

        $this->assertTrue($this->photos->canServe($this->kOfficer, $id), 'manager of the [K,0] share placement');
        $this->assertFalse($this->photos->canServe($this->parkMember, $id), 'owner-park member, hidden');
        $this->assertFalse($this->photos->canServe($this->member, $id), 'kingdom member, hidden');
    }

    public function testKingdomOfficerSeesAParkPhotoWhileItsShareToTheKingdomIsPending(): void
    {
        // A kingdom-only officer: officer row at [K,0], no park office, no IMP membership.
        $reviewer = $this->player('impFaRev', $this->y, $this->k);
        $this->officer($reviewer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $lOfficer = $this->player('impFaLO', $this->y, $this->k);
        $this->officer($lOfficer, AUTH_KINGDOM, $this->l, AUTH_CREATE);

        $id = $this->photo(true);
        $this->photos->setActor($reviewer);
        $this->assertNull($this->photos->get($id, $this->k, 0), 'no pending share yet: not placed at [K,0]');
        // Bytes follow the placement: a kingdom officer manages park Y (HasAuthority climbs), share or not.
        $this->assertTrue($this->photos->canServe($reviewer, $id), 'kingdom officer manages the owner park');

        $shares = new ImpShare();
        $shares->setActor($this->parkMember);
        $req = $shares->request($id);
        $this->assertSame(0, $req['Status'], (string) ($req['Error'] ?? ''));

        $this->photos->setActor($reviewer);
        $got = $this->photos->get($id, $this->k, 0);
        $this->assertNotNull($got, 'the reviewer sees the photo they are asked to approve');
        // Reviewing grants no edit rights of its own: CanEdit/CanManage follow placement management
        // (here a kingdom officer also manages park Y through HasAuthority's upward walk).
        $managesOwner = Ork3::$Lib->impaccess->isManager($reviewer, $this->k, $this->y);
        $this->assertSame($managesOwner, $got['CanEdit']);
        $this->assertSame($managesOwner, $got['CanManage']);
        $this->assertTrue($this->photos->canServe($reviewer, $id), 'and is served its bytes');

        $this->photos->setActor($lOfficer);
        $this->assertNull($this->photos->get($id, $this->l, 0), 'an unrelated kingdom officer sees nothing');
        $this->assertFalse($this->photos->canServe($lOfficer, $id), 'an unrelated kingdom officer is not served');
        $this->assertFalse($this->photos->canServe($this->member, $id), 'a kingdom member is not a reviewer');

        $shares->setActor($reviewer);
        $this->assertSame(0, $shares->decide((int) $req['ShareId'], false, 'Not for the kingdom feed.')['Status']);
        $this->photos->setActor($reviewer);
        $this->assertNull($this->photos->get($id, $this->k, 0), 'after rejection: no longer visible from [K,0]');
        $this->assertTrue($this->photos->canServe($reviewer, $id), 'after rejection: still served as the owner-park manager');
    }

    /**
     * Authority from a higher scope: a kingdom officer reaches park Y's
     * library through roleFor's climb, so they get park Y's photo bytes too,
     * hidden ones included (they manage the placement). A member of a
     * sibling park of the same kingdom still gets nothing.
     */
    public function testKingdomOfficerIsServedAParkOwnedPhoto(): void
    {
        $z = $this->park($this->k, 'impFaZ');
        $zMember = $this->player('impFaZM', $z, $this->k);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())")
            ->execute([$this->k, $z, $zMember]);

        $id = $this->photo(true);
        $this->assertTrue($this->photos->canServe($this->kOfficer, $id), 'kingdom officer, park-owned active photo');
        $this->assertFalse($this->photos->canServe($zMember, $id), 'member of a sibling park');
        $this->assertFalse($this->photos->canServe($this->member, $id), 'kingdom member: membership does not climb down');

        $this->takedowns->setActor($this->parkMember);
        $this->assertSame(0, $this->takedowns->request($id, 'minor', '')['Status']);
        $this->assertTrue($this->photos->canServe($this->kOfficer, $id), 'kingdom officer manages the park placement: hidden too');
        $this->assertFalse($this->photos->canServe($zMember, $id), 'sibling member, hidden');

        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->k);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'active' WHERE imp_photo_id = {$id}");
        $this->assertFalse($this->photos->canServe($this->kOfficer, $id), 'IMP off for the kingdom: not served');
    }

    /** A parent-kingdom officer reaches a principality's library and gets its photos. */
    public function testParentKingdomOfficerIsServedAPrincipalityPhoto(): void
    {
        $pr = $this->kingdom('impFaPr', $this->k);
        $prMember = $this->player('impFaPrM', $this->y, $this->k);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, 0, ?, 'member', 0, NOW())")
            ->execute([$pr, $prMember]);
        $this->impEnable($pr);

        $this->photos->setActor($prMember);
        $r = $this->photos->create($pr, 0, [
            'Title' => 'Principality ' . $this->marker,
            'Description' => '',
            'CreditRequired' => false,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Lens of ' . $this->marker,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $this->jpeg(), 'image/jpeg');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $id = (int) $r['PhotoId'];

        $this->assertTrue($this->photos->canServe($this->kOfficer, $id), 'parent-kingdom officer, principality photo');
        $this->assertFalse($this->photos->canServe($this->member, $id), 'parent-kingdom member: photos never flow up');
        $this->assertFalse($this->photos->canServe($this->lMember, $id), 'sideways kingdom');
    }

    /**
     * A reviewer of a pending share who manages no placement sees the active
     * photo, but never a hidden one. (Shares only target the rung above, so
     * such a reviewer arises only from an off-ladder row; written directly.)
     */
    public function testHiddenPhotoStaysInvisibleToAPendingShareReviewerWhoManagesNoPlacement(): void
    {
        $lOfficer = $this->player('impFaLO2', $this->y, $this->k);
        $this->officer($lOfficer, AUTH_KINGDOM, $this->l, AUTH_CREATE);
        $id = $this->photo();
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_share (imp_photo_id, target_kingdom_id, status, requested_by, requested_at) VALUES (?, ?, 'pending', ?, NOW())")
            ->execute([$id, $this->l, $this->member]);
        $this->assertTrue($this->photos->canServe($lOfficer, $id), 'reviewer, active photo');

        $this->takedowns->setActor($this->member);
        $this->assertSame(0, $this->takedowns->request($id, 'minor', '')['Status']);
        $this->assertFalse($this->photos->canServe($lOfficer, $id), 'reviewer, hidden photo');
        $this->assertTrue($this->photos->canServe($this->kOfficer, $id), 'control: placement manager, hidden photo');
    }

    public function testRemovedPhotoIsServedToNoOne(): void
    {
        $id = $this->photo();
        $this->takedowns->setActor($this->kOfficer);
        $r = $this->takedowns->direct($id, 'inappropriate', 'Test removal ' . $this->marker);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));

        foreach ([$this->member, $this->parkMember, $this->kOfficer, $this->stranger] as $uid) {
            $this->assertFalse($this->photos->canServe($uid, $id), 'uid ' . $uid);
        }
    }

    public function testFileKeyIsTheStoredKeyAndLocatesTheBytes(): void
    {
        $id = $this->photo();
        $key = $this->photos->fileKey($id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $key);
        $this->assertNotNull(Ork3::$Lib->impmedia->path((string) $key, 'thumb'));
        $this->assertNull($this->photos->fileKey(0));
    }
}
