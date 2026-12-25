<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP photos: upload with the Amtgard Media Release attestation, visibility
 * down the scope ladder, search filters and edits. Org tree: kingdom K with
 * parks Y and Z; kingdom D has IMP turned off. Photos are created for real
 * through create(), so files land under the test DIR_IMP and are deleted in
 * tearDown.
 */
final class ImpPhotoTest extends TestCase
{
    use ImpOrgFixture;

    private ImpPhoto $photos;

    private int $k = 0;

    private int $y = 0;

    private int $z = 0;

    private int $d = 0;

    /** Park officer of Y (a manager at [K,Y]). */
    private int $yOfficer = 0;

    /** Kingdom officer of K. */
    private int $kOfficer = 0;

    /** Member at [K,0], no officer role. */
    private int $member = 0;

    /** Kingdom officer of D, where IMP is off. */
    private int $dOfficer = 0;

    /** No role anywhere. */
    private int $nobody = 0;

    private string $marker = '';

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->photos = new ImpPhoto();

        $this->k = $this->kingdom('impPhK');
        $this->y = $this->park($this->k, 'impPhY');
        $this->z = $this->park($this->k, 'impPhZ');
        $this->d = $this->kingdom('impPhD');

        $this->yOfficer = $this->player('impPhYO', $this->y, $this->k);
        $this->officer($this->yOfficer, AUTH_PARK, $this->y, AUTH_CREATE);
        $this->kOfficer = $this->player('impPhKO', $this->y, $this->k);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $this->member = $this->player('impPhM', $this->y, $this->k);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, 0, ?, 'member', 0, NOW())")
            ->execute([$this->k, $this->member]);
        $this->dOfficer = $this->player('impPhDO', 0, $this->d);
        $this->officer($this->dOfficer, AUTH_KINGDOM, $this->d, AUTH_CREATE);
        $this->nobody = $this->player('impPhN', $this->y, $this->k);

        $this->impEnable($this->k);
        $this->marker = substr(md5(random_bytes(8)), 0, 10);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $keys = $this->pdo->query(
                'SELECT file_key FROM ' . DB_PREFIX . 'imp_photo WHERE uploader_id IN ('
                . implode(',', array_map('intval', $this->fx['mundane'] ?: [0])) . ')'
            )->fetchAll(PDO::FETCH_COLUMN);
            $media = new ImpMedia();
            foreach ($keys as $key) {
                $media->delete((string) $key);
            }
            $this->pdo->exec(
                'DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%'
                   AND by_whom_id IN (" . implode(',', array_map('intval', $this->fx['mundane'] ?: [0])) . ')'
            );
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
        imagefill($gd, 0, 0, imagecolorallocate($gd, 40, 90, 160));
        $f = tempnam(sys_get_temp_dir(), 'impp');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->tmp[] = $f;
        return $f;
    }

    /** @return array<string, mixed> valid upload input, overridden by $over */
    private function input(array $over = []): array
    {
        return $over + [
            'Title' => 'Shield wall ' . $this->marker,
            'Description' => 'Park day line fight.',
            'CreditRequired' => true,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Lens of ' . $this->marker,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'FocalX' => 0.25,
            'FocalY' => 0.75,
            'Tags' => ['melee', 'tg-' . $this->marker],
        ];
    }

    private function create(int $actor, int $k, int $p, array $over = []): array
    {
        $this->photos->setActor($actor);
        return $this->photos->create($k, $p, $this->input($over), $this->jpeg(), 'image/jpeg');
    }

    private function createOk(int $actor, int $k, int $p, array $over = []): int
    {
        $r = $this->create($actor, $k, $p, $over);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertGreaterThan(0, $r['PhotoId']);
        return (int) $r['PhotoId'];
    }

    /** @return array<string, mixed> */
    private function dbRow(int $photoId): array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ' . $photoId)->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function photoCount(): int
    {
        return (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_photo WHERE uploader_id IN (' . implode(',', array_map('intval', $this->fx['mundane'])) . ')'
        );
    }

    /** @return list<int> */
    private function ids(array $search): array
    {
        return array_map(static fn (array $r): int => (int) $r['PhotoId'], $search['Photos']);
    }

    public function test_attestation_text_and_release_version(): void
    {
        $this->assertSame('amr-1.0', ImpPhoto::RELEASE_VERSION);
        $this->assertSame([
            "I took every photo shown here, or I have the photographer's permission to share it.",
            'Every identifiable person in every photo shown here agreed to its use.',
            'No one in any photo shown here is under 18.',
            'I grant the Amtgard Media Release for every photo shown here, with the credit choice selected above.',
        ], array_values(ImpPhoto::attestationText()));
    }

    public function test_create_stores_row_tags_and_files(): void
    {
        $id = $this->createOk($this->yOfficer, $this->k, $this->y);
        $row = $this->dbRow($id);

        $this->assertSame([$this->k, $this->y, $this->yOfficer], [(int) $row['owner_kingdom_id'], (int) $row['owner_park_id'], (int) $row['uploader_id']]);
        $this->assertSame('amr-1.0', $row['release_version']);
        $this->assertSame(1, (int) $row['credit_required']);
        $this->assertSame('Lens of ' . $this->marker, $row['photographer_credit']);
        $this->assertSame([24, 16], [(int) $row['width'], (int) $row['height']]);
        $this->assertEqualsWithDelta(0.25, (float) $row['focal_x'], 0.0001);
        $this->assertEqualsWithDelta(0.75, (float) $row['focal_y'], 0.0001);
        $this->assertSame('active', $row['status']);
        $this->assertNotNull((new ImpMedia())->path($row['file_key'], 'master'));

        $got = $this->photos->get($id, $this->k, $this->y);
        $this->assertNotNull($got);
        $this->assertSame(['melee', 'tg-' . $this->marker], $got['Tags']);
        $this->assertSame('p' . $this->y, $got['OwnerToken']);
        $this->assertTrue($got['CanEdit']);
        $this->assertTrue($got['CanManage']);
        $this->assertSame('Lens of ' . $this->marker, $got['Credit']);
        $this->assertTrue($got['CreditRequired']);
        $this->assertCount(1, $got['Reach']);
    }

    public function test_default_photos_load_once_for_everyone_and_stay_down(): void
    {
        $admin = $this->player('impPhAdm', $this->y, $this->k);
        $this->officer($admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $name = 'dflt-' . $this->marker . '.jpg';
        $load = function (int $uid, array $over = []) use ($name): array {
            $this->photos->setActor($uid);
            return $this->photos->addDefault($name, $this->input($over), $this->jpeg());
        };
        $this->assertSame(3, $load($this->kOfficer)['Status'], 'ORK admins only');
        $this->assertSame(1, $load($admin, ['Attest' => []])['Status'], 'the statements are still needed');
        $this->assertSame(1, $load($admin, ['PhotographerUrl' => 'javascript:alert(1)'])['Status'], 'https only');
        $first = $load($admin, ['PhotographerUrl' => 'https://www.facebook.com/someone']);
        $this->assertSame([0, true], [$first['Status'], $first['Added'] ?? null], (string) $first['Error']);
        $id = $first['PhotoId'];
        $this->photos->setActor($this->member);
        $this->assertTrue($this->photos->isVisible($id, $this->k, $this->z), 'a park sees it');
        $this->assertTrue($this->photos->canServe($this->member, $id));
        $this->assertSame('https://www.facebook.com/someone', $this->photos->get($id, $this->k, 0)['CreditUrl']);
        $again = $load($admin);
        $this->assertSame([false, $id], [$again['Added'], $again['PhotoId']]);
        $this->photos->setActor($admin);
        $this->assertSame(0, $this->photos->correctCredit($id, 'Someone else', 'Wrong person')['Status']);
        $this->assertSame('', $this->dbRow($id)['photographer_url'], 'the old link goes with the old credit');
        Ork3::$Lib->imptakedown->setActor($admin);
        $this->assertSame(0, Ork3::$Lib->imptakedown->direct($id, 'other', 'test')['Status']);
        $gone = $load($admin);
        $this->assertSame([false, 'removed'], [$gone['Added'], $gone['PhotoStatus']], 'a takedown is final');
    }

    public function test_the_shipped_default_photos_are_complete(): void
    {
        $dir = dirname(__DIR__, 2) . '/tools/imp-defaults/';
        $set = json_decode((string) file_get_contents($dir . 'photos.json'), true);
        $this->assertTrue($set['credit_required']);
        $this->assertNotSame('', $set['credit']);
        $this->assertStringStartsWith('https://', $set['photographer_url']);
        $files = array_column($set['photos'], 'file');
        $this->assertEqualsCanonicalizing(array_map('basename', glob($dir . '*.jpg')), $files, 'every file is listed, once');
        $seeded = (string) file_get_contents(dirname(__DIR__, 2) . '/db-migrations/2026-12-07-imp-foundation.sql');
        foreach ($set['photos'] as $ph) {
            $this->assertNotSame('', $ph['title']);
            foreach ($ph['tags'] as $tag) {
                $this->assertStringContainsString("('{$tag}', 0, NOW())", $seeded, 'a standard tag');
            }
            foreach ($ph['focal'] as $f) {
                $this->assertTrue($f >= 0 && $f <= 1);
            }
        }
    }

    public function test_create_requires_all_attestations(): void
    {
        $r = $this->create($this->yOfficer, $this->k, $this->y, [
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => false],
        ]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Confirm all four statements to upload.', $r['Error']);

        $r = $this->create($this->yOfficer, $this->k, $this->y, [
            'Attest' => ['permission' => true, 'consent' => true, 'release' => true],
        ]);
        $this->assertSame('Confirm all four statements to upload.', $r['Error']);
        $this->assertSame(0, $this->photoCount());
    }

    public function test_title_and_credit_choice_required(): void
    {
        $this->assertSame('Add a title.', $this->create($this->yOfficer, $this->k, $this->y, ['Title' => '   '])['Error']);
        $in = $this->input();
        unset($in['CreditRequired']);
        $this->photos->setActor($this->yOfficer);
        $r = $this->photos->create($this->k, $this->y, $in, $this->jpeg(), 'image/jpeg');
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Choose whether credit is required.', $r['Error']);
        $this->assertSame(0, $this->photoCount());
    }

    public function test_not_uploader_requires_credit(): void
    {
        $r = $this->create($this->yOfficer, $this->k, $this->y, ['PhotographerIsUploader' => false, 'PhotographerCredit' => '  ']);
        $this->assertSame(1, $r['Status']);
        $this->assertSame("Enter the photographer's name or handle.", $r['Error']);
        $this->assertSame(0, $this->photoCount());
    }

    public function test_uploader_credit_defaults_to_persona(): void
    {
        $id = $this->createOk($this->yOfficer, $this->k, $this->y, ['PhotographerIsUploader' => true, 'PhotographerCredit' => '']);
        $row = $this->dbRow($id);
        $this->assertSame('T11SHARE impPhYO', $row['photographer_credit']);
        $this->assertSame(1, (int) $row['photographer_is_uploader']);
    }

    public function test_member_of_disabled_scope_denied(): void
    {
        $r = $this->create($this->dOfficer, $this->d, 0);
        $this->assertSame(3, $r['Status']);

        $r = $this->create($this->nobody, $this->k, $this->y);
        $this->assertSame(3, $r['Status']);

        // A member at [K,0] may upload there.
        $this->createOk($this->member, $this->k, 0, ['CreditRequired' => false]);
        $this->assertSame(1, $this->photoCount());
    }

    public function test_bad_image_leaves_no_row(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'impp');
        file_put_contents($f, 'not an image');
        $this->tmp[] = $f;
        $this->photos->setActor($this->yOfficer);
        $r = $this->photos->create($this->k, $this->y, $this->input(), $f, 'image/jpeg');
        $this->assertSame(1, $r['Status']);
        $this->assertSame(0, $this->photoCount());
    }

    public function test_visibility_flows_down_not_up(): void
    {
        $kPhoto = $this->createOk($this->kOfficer, $this->k, 0);
        $yPhoto = $this->createOk($this->yOfficer, $this->k, $this->y);

        $this->assertTrue($this->photos->isVisible($kPhoto, $this->k, $this->y));
        $this->assertTrue($this->photos->isVisible($kPhoto, $this->k, 0));
        $this->assertFalse($this->photos->isVisible($kPhoto, 0, 0));

        $this->assertTrue($this->photos->isVisible($yPhoto, $this->k, $this->y));
        $this->assertFalse($this->photos->isVisible($yPhoto, $this->k, $this->z));
        $this->assertFalse($this->photos->isVisible($yPhoto, $this->k, 0));

        $this->photos->setActor($this->kOfficer);
        $this->assertNull($this->photos->get($yPhoto, $this->k, $this->z));
        $this->assertNotNull($this->photos->get($kPhoto, $this->k, $this->z));

        $zIds = $this->ids($this->photos->search($this->k, $this->z, []));
        $this->assertContains($kPhoto, $zIds);
        $this->assertNotContains($yPhoto, $zIds);
        $this->assertNotContains($kPhoto, $this->ids($this->photos->search(0, 0, [])));
    }

    public function test_approved_share_places_photo(): void
    {
        $yPhoto = $this->createOk($this->yOfficer, $this->k, $this->y);
        $this->assertSame([[$this->k, $this->y]], $this->photos->placements($yPhoto));
        $this->assertFalse($this->photos->isVisible($yPhoto, $this->d, 0));

        $share = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'imp_share
            (imp_photo_id, target_kingdom_id, status, requested_by, requested_at) VALUES (?, ?, ?, ?, NOW())');
        $share->execute([$yPhoto, $this->d, 'pending', $this->yOfficer]);
        $this->assertFalse($this->photos->isVisible($yPhoto, $this->d, 0));
        $share->execute([$yPhoto, $this->d, 'approved', $this->yOfficer]);

        $this->assertSame([[$this->k, $this->y], [$this->d, 0]], $this->photos->placements($yPhoto));
        $this->assertTrue($this->photos->isVisible($yPhoto, $this->d, 0));
        // Searching D needs a role there and IMP on.
        $this->photos->setActor($this->dOfficer);
        $this->assertSame(3, $this->photos->search($this->d, 0, [])['Status'], 'IMP is off for D');
        $this->impEnable($this->d);
        $this->assertContains($yPhoto, $this->ids($this->photos->search($this->d, 0, [])));

        $got = $this->photos->get($yPhoto, $this->d, 0);
        $this->assertNotNull($got);
        $this->assertCount(2, $got['Reach']);
        $this->assertTrue($got['CanManage'], 'a manager of an approved placement manages the photo');
    }

    public function test_release_terms_immutable(): void
    {
        $id = $this->createOk($this->yOfficer, $this->k, $this->y, ['CreditRequired' => true]);
        $this->photos->setActor($this->yOfficer);
        $r = $this->photos->update($id, [
            'CreditRequired' => false,
            'ReleaseVersion' => 'cc0',
            'PhotographerCredit' => 'Someone else',
            'Title' => 'Renamed ' . $this->marker,
            'Description' => 'New words',
            'Tags' => ['archery'],
            'FocalX' => 0.1,
            'FocalY' => 0.9,
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));

        $row = $this->dbRow($id);
        $this->assertSame(1, (int) $row['credit_required']);
        $this->assertSame('amr-1.0', $row['release_version']);
        $this->assertSame('Lens of ' . $this->marker, $row['photographer_credit']);
        $this->assertSame('Renamed ' . $this->marker, $row['title']);
        $this->assertSame('New words', $row['description']);
        $this->assertEqualsWithDelta(0.1, (float) $row['focal_x'], 0.0001);
        $this->assertSame(['archery'], $this->photos->get($id, $this->k, $this->y)['Tags']);
    }

    public function test_update_permissions(): void
    {
        $id = $this->createOk($this->yOfficer, $this->k, $this->y);

        $this->photos->setActor($this->nobody);
        $this->assertSame(3, $this->photos->update($id, ['Title' => 'x'])['Status']);
        $this->photos->setActor($this->member);
        $this->assertSame(3, $this->photos->update($id, ['Title' => 'x'])['Status']);

        // The kingdom officer manages park Y through HasAuthority's climb.
        $this->photos->setActor($this->kOfficer);
        $this->assertSame(0, $this->photos->update($id, ['Title' => 'By K ' . $this->marker])['Status']);
        $this->assertSame('Add a title.', $this->photos->update($id, ['Title' => ''])['Error']);
        $this->assertSame('By K ' . $this->marker, $this->dbRow($id)['title']);
    }

    public function test_update_requires_a_live_role_in_an_enabled_scope(): void
    {
        $admin = $this->player('impPhA', $this->y, $this->k);
        $this->officer($admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $id = $this->createOk($this->member, $this->k, 0);
        $this->photos->setActor($this->member);
        $this->assertSame(0, $this->photos->update($id, ['Title' => 'Mine ' . $this->marker])['Status']);

        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_member WHERE mundane_id = ' . $this->member);
        $this->assertSame(3, $this->photos->update($id, ['Title' => 'x'])['Status'], 'the uploader lost their membership');
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, 0, ?, 'member', 0, NOW())")
            ->execute([$this->k, $this->member]);
        $this->assertSame(0, $this->photos->update($id, ['Title' => 'Back ' . $this->marker])['Status']);

        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->k);
        $this->assertSame(3, $this->photos->update($id, ['Title' => 'x'])['Status'], 'uploader, IMP off');
        $this->photos->setActor($this->kOfficer);
        $this->assertSame(3, $this->photos->update($id, ['Title' => 'x'])['Status'], 'placement manager, IMP off');
        $this->photos->setActor($admin);
        $this->assertSame(0, $this->photos->update($id, ['Title' => 'Admin ' . $this->marker])['Status'], 'ORK admin, IMP off');
        $this->assertSame('Admin ' . $this->marker, $this->dbRow($id)['title']);
    }

    public function test_can_request_share_follows_the_share_rule(): void
    {
        $y2 = $this->player('impPhYO2', $this->y, $this->k);
        $this->officer($y2, AUTH_PARK, $this->y, AUTH_CREATE);
        $id = $this->createOk($this->yOfficer, $this->k, $this->y);

        $this->photos->setActor($y2);
        $got = $this->photos->get($id, $this->k, $this->y);
        $this->assertTrue($got['CanEdit']);
        $this->assertTrue($got['CanRequestShare'], 'a manager of the highest placement (park Y)');

        $shares = new ImpShare();
        $shares->setActor($this->yOfficer);
        $req = $shares->request($id);
        $this->assertSame(0, $req['Status'], (string) ($req['Error'] ?? ''));
        $shares->setActor($this->kOfficer);
        $this->assertSame(0, $shares->decide((int) $req['ShareId'], true, '')['Status']);

        $this->photos->setActor($y2);
        $got = $this->photos->get($id, $this->k, $this->y);
        $this->assertTrue($got['CanEdit'], 'still manages the park placement');
        $this->assertFalse($got['CanRequestShare'], 'but not the highest placement, [K,0]');
        $this->photos->setActor($this->yOfficer);
        $this->assertTrue($this->photos->get($id, $this->k, $this->y)['CanRequestShare'], 'the uploader may still ask');
        $this->photos->setActor($this->kOfficer);
        $this->assertTrue($this->photos->get($id, $this->k, $this->y)['CanRequestShare'], 'the kingdom officer manages [K,0]');
    }

    public function test_uploader_with_no_name_must_enter_credit(): void
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET persona = '', given_name = '', surname = ' ' WHERE mundane_id = " . $this->yOfficer);
        $r = $this->create($this->yOfficer, $this->k, $this->y, ['PhotographerIsUploader' => true, 'PhotographerCredit' => '']);
        $this->assertSame(1, $r['Status']);
        $this->assertSame("Enter the photographer's name or handle.", $r['Error']);
        $this->assertSame(0, $this->photoCount());

        // Names but no persona: the credit falls back to them.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET given_name = 'Ada', surname = 'Lens' WHERE mundane_id = " . $this->yOfficer);
        $id = $this->createOk($this->yOfficer, $this->k, $this->y, ['PhotographerIsUploader' => true, 'PhotographerCredit' => '']);
        $this->assertSame('Ada Lens', $this->dbRow($id)['photographer_credit']);
    }

    public function test_description_capped_at_2000(): void
    {
        $msg = 'Keep the description under 2000 characters.';
        $r = $this->create($this->yOfficer, $this->k, $this->y, ['Description' => str_repeat('é', 2001)]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame($msg, $r['Error']);
        $this->assertSame(0, $this->photoCount());

        $id = $this->createOk($this->yOfficer, $this->k, $this->y, ['Description' => str_repeat('é', 2000)]);
        $this->photos->setActor($this->yOfficer);
        $r = $this->photos->update($id, ['Title' => 'Changed', 'Description' => str_repeat('x', 2001)]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame($msg, $r['Error']);
        $this->assertSame('Shield wall ' . $this->marker, $this->dbRow($id)['title'], 'nothing saved on a rejected update');
        $this->assertSame(0, $this->photos->update($id, ['Description' => str_repeat('x', 2000)])['Status']);
    }

    public function test_tag_failure_on_create_rolls_back(): void
    {
        // Only the library's own month folders, and only what this call adds:
        // other modules' folders (brand/, plan/, press/) and files left by
        // earlier tests are not this test's business.
        $before = glob(DIR_IMP . '[0-9]*/*') ?: [];
        $this->withFailingTags(function (): void {
            $r = $this->create($this->yOfficer, $this->k, $this->y);
            $this->assertSame(1, $r['Status']);
        });
        $this->assertSame(0, $this->photoCount());
        $after = glob(DIR_IMP . '[0-9]*/*') ?: [];
        $this->assertSame([], array_values(array_diff($after, $before)), 'the processed files were deleted');
    }

    public function test_tag_failure_on_update_keeps_and_audits_other_changes(): void
    {
        $id = $this->createOk($this->yOfficer, $this->k, $this->y);
        $this->photos->setActor($this->yOfficer);
        $this->withFailingTags(function () use ($id): void {
            $r = $this->photos->update($id, ['Title' => 'Kept ' . $this->marker, 'Tags' => ['archery']]);
            $this->assertSame(1, $r['Status']);
            $this->assertSame("Your other changes were saved, but the tags couldn't be updated.", $r['Error']);
        });
        $this->assertSame('Kept ' . $this->marker, $this->dbRow($id)['title']);
        $audits = (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::updatePhoto' AND entity_id = " . $id
        );
        $this->assertSame(1, $audits);
    }

    /** Run $fn with Ork3::$Lib->imptag swapped for one whose setPhotoTags always fails. */
    private function withFailingTags(callable $fn): void
    {
        $real = Ork3::$Lib->imptag;
        Ork3::$Lib->imptag = new class () extends ImpTag {
            public function setPhotoTags(int $photoId, array $names): bool
            {
                return false;
            }
        };
        try {
            $fn();
        } finally {
            Ork3::$Lib->imptag = $real;
        }
    }

    public function test_search_filters(): void
    {
        $park = $this->createOk($this->yOfficer, $this->k, $this->y, [
            'Title' => 'Archers ' . $this->marker, 'Tags' => ['zz-' . $this->marker], 'PhotographerCredit' => 'Hawk',
        ]);
        $kingdom = $this->createOk($this->kOfficer, $this->k, 0, [
            'Title' => 'Court', 'Description' => '', 'Tags' => [], 'CreditRequired' => false,
            'PhotographerCredit' => 'Shutter ' . $this->marker,
        ]);
        $plain = $this->createOk($this->kOfficer, $this->k, 0, ['Title' => 'Feast hall', 'Tags' => ['feast'], 'PhotographerCredit' => 'Owl']);

        $s = fn (array $f): array => $this->ids($this->photos->search($this->k, $this->y, $f));

        $this->assertEqualsCanonicalizing([$park, $kingdom, $plain], array_intersect($s([]), [$park, $kingdom, $plain]));

        // q matches title, tag and credit.
        $this->assertEqualsCanonicalizing([$park, $kingdom], $s(['q' => $this->marker]));
        $this->assertSame([$park], $s(['q' => 'Archers ' . $this->marker]));
        $this->assertSame([$park], $s(['q' => 'zz-' . $this->marker]));
        $this->assertSame([$kingdom], $s(['q' => 'Shutter ' . $this->marker]));

        $this->assertSame([$park], $s(['tags' => ['zz-' . $this->marker]]));
        $this->assertSame([$plain], array_values(array_intersect($s(['tags' => ['feast'], 'q' => 'Feast hall']), [$park, $kingdom, $plain])));

        $this->assertSame([$kingdom], $s(['q' => $this->marker, 'credit' => 'optional']));
        $this->assertSame([$park], $s(['q' => $this->marker, 'credit' => 'required']));

        // level=park returns only park-owned photos.
        $parkLevel = $this->photos->search($this->k, $this->y, ['level' => 'park']);
        $this->assertContains($park, $this->ids($parkLevel));
        $this->assertNotContains($kingdom, $this->ids($parkLevel));
        foreach ($parkLevel['Photos'] as $p) {
            $this->assertStringStartsWith('p', $p['OwnerToken']);
        }
        $this->assertEqualsCanonicalizing([$kingdom, $plain], array_values(array_intersect($s(['level' => 'kingdom']), [$park, $kingdom, $plain])));

        // mine returns only the actor's photos.
        $this->photos->setActor($this->kOfficer);
        $this->assertEqualsCanonicalizing([$kingdom, $plain], $s(['mine' => true]));
        $this->photos->setActor($this->yOfficer);
        $this->assertSame([$park], $s(['mine' => true]));

        // Newest first, paging and totals.
        $all = $this->photos->search($this->k, $this->y, ['mine' => false, 'q' => '']);
        $this->assertGreaterThanOrEqual(3, $all['Total']);
        $first = $this->photos->search($this->k, $this->y, ['tags' => ['melee', 'feast']], 1, 1);
        $this->assertSame(0, $first['Total'], 'every listed tag must match');
        $this->photos->setActor($this->kOfficer);
        $page1 = $this->photos->search($this->k, $this->y, ['mine' => true], 1, 1);
        $page2 = $this->photos->search($this->k, $this->y, ['mine' => true], 2, 1);
        $this->assertSame(2, $page1['Total']);
        $this->assertSame(2, $page2['Total']);
        $this->assertSame([$plain], $this->ids($page1));
        $this->assertSame([$kingdom], $this->ids($page2));
        $this->assertSame(2, $this->photos->search($this->k, $this->y, ['mine' => true], 5, 1)['Total']);
    }

    /** DR21/LL1: the lib reads check the viewer, not just the controllers. */
    public function test_reads_check_the_viewer(): void
    {
        $kPhoto = $this->createOk($this->kOfficer, $this->k, 0);

        $this->photos->setActor($this->nobody);
        $r = $this->photos->search($this->k, 0, []);
        $this->assertSame([3, [], 0], [$r['Status'], $r['Photos'], $r['Total']], 'no role at K');
        $this->assertNull($this->photos->get($kPhoto, $this->k, 0));

        $this->photos->setActor($this->dOfficer);
        $this->assertSame(3, $this->photos->search($this->k, $this->y, [])['Status'], "another kingdom's park");
        $this->assertNull($this->photos->get($kPhoto, $this->k, $this->y));
        $this->assertSame(1, $this->photos->search($this->d, $this->y, [])['Status'], 'park Y is not in D');

        $this->photos->setActor($this->member);
        $this->assertSame(0, $this->photos->search($this->k, 0, [])['Status']);
        $this->assertNotNull($this->photos->get($kPhoto, $this->k, 0));
        $this->assertSame(3, $this->photos->search($this->k, $this->y, [])['Status'], 'membership does not climb down');

        // IMP switched off: nobody reads, managers included.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->k);
        $this->photos->setActor($this->kOfficer);
        $this->assertSame(3, $this->photos->search($this->k, 0, [])['Status']);
        $this->assertNull($this->photos->get($kPhoto, $this->k, 0));
    }

    /** DR6/LL3: the capability flags the library and studio follow. */
    public function test_capability_flags(): void
    {
        $kPhoto = $this->createOk($this->member, $this->k, 0);

        $this->photos->setActor($this->kOfficer);
        $got = $this->photos->get($kPhoto, $this->k, 0);
        $this->assertSame([true, true, true], [$got['CanPost'], $got['CanTakeDown'], $got['CanCorrectCredit']]);

        // A park officer sees the kingdom's photo from below but manages no placement of it.
        $this->photos->setActor($this->yOfficer);
        $got = $this->photos->get($kPhoto, $this->k, $this->y);
        $this->assertSame([true, false, false], [$got['CanPost'], $got['CanTakeDown'], $got['CanCorrectCredit']]);
        $this->assertFalse($this->photos->canTakeDown($this->yOfficer, $kPhoto));

        // The uploader (a member) may post and edit, not take down.
        $this->photos->setActor($this->member);
        $got = $this->photos->get($kPhoto, $this->k, 0);
        $this->assertSame([true, true, false], [$got['CanPost'], $got['CanEdit'], $got['CanTakeDown']]);

        // Hidden: managers still read it, nobody posts it.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = " . $kPhoto);
        $this->photos->setActor($this->kOfficer);
        $got = $this->photos->get($kPhoto, $this->k, 0);
        $this->assertFalse($got['CanPost']);
        $this->assertTrue($got['CanTakeDown']);
    }

    /** DR9: a credit correction is for managers and admins, needs a reason, and is audited. */
    public function test_correct_credit(): void
    {
        $id = $this->createOk($this->member, $this->k, 0, ['CreditRequired' => true]);

        $this->photos->setActor($this->member);
        $this->assertSame(3, $this->photos->correctCredit($id, 'Someone', 'mine')['Status'], 'the uploader may not');
        $this->photos->setActor($this->yOfficer);
        $this->assertSame(3, $this->photos->correctCredit($id, 'Someone', 'below')['Status'], 'an officer who only sees it from below');

        $this->photos->setActor($this->kOfficer);
        $this->assertSame([1, 'Say why the credit is changing.'], array_values(array_intersect_key(
            $this->photos->correctCredit($id, 'Right Name', '  '),
            ['Status' => 0, 'Error' => 0]
        )));
        $this->assertSame(1, $this->photos->correctCredit($id, '   ', 'blank')['Status']);
        $r = $this->photos->correctCredit($id, 'Right Name ' . $this->marker, 'The photographer asked.');
        $this->assertSame([0, 'Right Name ' . $this->marker], [$r['Status'], $r['Credit']]);

        $row = $this->dbRow($id);
        $this->assertSame('Right Name ' . $this->marker, $row['photographer_credit']);
        $this->assertSame(1, (int) $row['credit_required'], 'the credit choice never changes');
        $this->assertSame('amr-1.0', $row['release_version']);
        $audit = $this->pdo->query('SELECT prior_state, post_state FROM ' . DB_PREFIX . "danger_audit
            WHERE method_call = 'Imp::correctCredit' AND entity_id = {$id}")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $audit);
        $this->assertStringContainsString('Lens of ' . $this->marker, (string) $audit[0]['prior_state']);
        $this->assertStringContainsString('Right Name ' . $this->marker, (string) $audit[0]['post_state']);
        $this->assertStringContainsString('The photographer asked.', (string) $audit[0]['post_state']);
    }

    /** DR34: at most 20 tags per photo, on upload and on edit. */
    public function test_tag_cap(): void
    {
        $many = array_map(fn (int $i): string => 'cap' . $i . '-' . $this->marker, range(1, ImpPhoto::MAX_TAGS + 1));
        $r = $this->create($this->yOfficer, $this->k, $this->y, ['Tags' => $many]);
        $this->assertSame([1, 'Use 20 tags or fewer.'], [$r['Status'], $r['Error']]);
        // Duplicates and blanks don't count against the cap.
        $ok = array_merge(array_slice($many, 0, ImpPhoto::MAX_TAGS), [$many[0], ' ', strtoupper($many[1])]);
        $id = $this->createOk($this->yOfficer, $this->k, $this->y, ['Tags' => $ok]);
        $this->assertCount(ImpPhoto::MAX_TAGS, $this->photos->get($id, $this->k, $this->y)['Tags']);

        $r = $this->photos->update($id, ['Tags' => $many, 'Title' => 'Not saved']);
        $this->assertSame(1, $r['Status']);
        $this->assertNotSame('Not saved', $this->dbRow($id)['title'], 'a refused edit writes nothing');
        $this->assertFalse((new ImpTag())->setPhotoTags($id, $many), 'the tag layer refuses too');
        $this->assertCount(ImpPhoto::MAX_TAGS, $this->photos->get($id, $this->k, $this->y)['Tags']);
    }

    /** DR35: 200 uploads per person per 24 hours. */
    public function test_upload_cap(): void
    {
        $ins = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_photo
            (owner_kingdom_id, owner_park_id, uploader_id, title, description, release_version, credit_required,
             photographer_is_uploader, photographer_credit, attested_at, width, height, file_key, status, created_at, updated_at)
            VALUES (?, 0, ?, 'Cap', '', 'amr-1.0', 0, 0, 'Lens', NOW(), 10, 10, ?, ?, ?, NOW())");
        // An old upload doesn't count; removed ones do.
        $ins->execute([$this->k, $this->member, md5('old' . $this->marker), 'active', date('Y-m-d H:i:s', time() - 25 * 3600)]);
        for ($i = 1; $i < ImpPhoto::UPLOAD_CAP; $i++) {
            $ins->execute([$this->k, $this->member, md5($i . $this->marker), $i % 2 ? 'removed' : 'active', date('Y-m-d H:i:s')]);
        }
        $this->createOk($this->member, $this->k, 0);
        $before = $this->photoCount();
        $r = $this->create($this->member, $this->k, 0);
        $this->assertSame(1, $r['Status']);
        $this->assertStringContainsString('200 photos in the last 24 hours', $r['Error']);
        $this->assertSame($before, $this->photoCount());
        $this->createOk($this->yOfficer, $this->k, $this->y);
    }

    /** DR16: the sweep finds removed and orphaned files, and missing masters; only --apply deletes. */
    public function test_file_sweep(): void
    {
        $media = new ImpMedia();
        $active = $this->createOk($this->yOfficer, $this->k, $this->y);
        $removed = $this->createOk($this->yOfficer, $this->k, $this->y);
        $gone = $this->createOk($this->yOfficer, $this->k, $this->y);
        $removedKey = (string) $this->dbRow($removed)['file_key'];
        $goneKey = (string) $this->dbRow($gone)['file_key'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'removed' WHERE imp_photo_id = " . $removed);
        $media->delete($goneKey);

        // An orphan: files with no row, one fresh, one a day old.
        $fresh = $media->process($this->jpeg(), 'image/jpeg')['FileKey'];
        $old = $media->process($this->jpeg(), 'image/jpeg')['FileKey'];
        foreach (glob(DIR_IMP . '*/' . $old . '*') as $f) {
            touch($f, time() - 25 * 3600);
        }

        $this->photos->setActor(0);
        $dry = $this->photos->fileSweep(false);
        $this->assertSame(0, $dry['Status']);
        $this->assertFalse($dry['Applied']);
        $this->assertContains($removedKey, array_column($dry['Removed'], 'FileKey'));
        $this->assertContains($old, array_column($dry['Orphans'], 'FileKey'));
        $this->assertNotContains($fresh, array_column($dry['Orphans'], 'FileKey'), 'a fresh file may be an upload still saving');
        $this->assertContains($goneKey, array_column($dry['Missing'], 'FileKey'));
        $this->assertContains($gone, array_column($dry['Missing'], 'PhotoId'));
        $activeKey = (string) $this->dbRow($active)['file_key'];
        $this->assertNotContains($activeKey, array_merge(array_column($dry['Removed'], 'FileKey'), array_column($dry['Orphans'], 'FileKey')));
        $this->assertNotNull($media->path($removedKey, 'master'), 'a dry run deletes nothing');

        $wet = $this->photos->fileSweep(true);
        $this->assertTrue($wet['Applied']);
        $this->assertSame([], $wet['Failed']);
        $this->assertNull($media->path($removedKey, 'master'));
        $this->assertNull($media->path($old, 'thumb'));
        $this->assertNotNull($media->path($fresh, 'master'));
        $this->assertNotNull($media->path($activeKey, 'master'));
        $media->delete($fresh);
    }

    public function test_search_q_is_literal(): void
    {
        $this->createOk($this->yOfficer, $this->k, $this->y);
        $this->assertSame([], $this->photos->search($this->k, $this->y, ['q' => '%' . $this->marker . '%x'])['Photos']);
    }

    public function test_hidden_excluded_from_search(): void
    {
        $id = $this->createOk($this->yOfficer, $this->k, $this->y);
        $this->assertContains($id, $this->ids($this->photos->search($this->k, $this->y, ['q' => $this->marker])));

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = " . $id);

        $this->assertSame([], $this->ids($this->photos->search($this->k, $this->y, ['q' => $this->marker])));
        $this->assertFalse($this->photos->isVisible($id, $this->k, $this->y));
        $this->assertTrue($this->photos->isVisible($id, $this->k, $this->y, true));

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'removed' WHERE imp_photo_id = " . $id);
        $this->assertFalse($this->photos->isVisible($id, $this->k, $this->y, true));
    }

    // -----------------------------------------------------------------------
    // Albums, finding, removing one's own, downloads
    // -----------------------------------------------------------------------

    public function test_an_album_groups_photos_without_widening_who_sees_them(): void
    {
        $albums = new ImpAlbum();
        $albums->setActor($this->yOfficer);
        $a = $albums->ensure($this->k, $this->y, ['Name' => 'Feast ' . $this->marker]);
        $this->assertSame(0, $a['Status'], (string) ($a['Error'] ?? ''));
        $same = $albums->ensure($this->k, $this->y, ['Name' => 'Feast ' . $this->marker]);
        $this->assertSame($a['AlbumId'], $same['AlbumId'], 'the same name is the same album');

        $id = $this->createOk($this->yOfficer, $this->k, $this->y, ['Title' => 'One', 'AlbumId' => $a['AlbumId']]);
        $this->createOk($this->yOfficer, $this->k, $this->y, ['Title' => 'Loose']);
        $this->assertSame([$id], $this->ids($this->photos->search($this->k, $this->y, ['album' => $a['AlbumId']])));
        $this->assertSame([$id], $this->ids($this->photos->search($this->k, $this->y, ['q' => 'feast ' . $this->marker])), 'found by album name');
        $row = $albums->visible($this->k, $this->y)['Albums'];
        $this->assertSame([[$a['AlbumId'], 1, $id]], array_map(static fn ($r) => [$r['AlbumId'], $r['Count'], $r['CoverId']], $row));

        // Another park sees neither the album nor what is in it, and can't add to it.
        $this->assertSame([], $albums->visible($this->k, $this->z)['Albums']);
        $this->assertSame([], $this->ids($this->photos->search($this->k, $this->z, ['album' => $a['AlbumId']])));
        $r = $this->create($this->member, $this->k, 0, ['AlbumId' => $a['AlbumId']]);
        $this->assertNotSame(0, $r['Status']);
        $albums->setActor($this->nobody);
        $this->assertNotSame(0, $albums->ensure($this->k, $this->y, ['Name' => 'No'])['Status']);
        $this->assertNotSame(0, $albums->rename($a['AlbumId'], 'Mine now')['Status']);
    }

    public function test_search_matches_words_apart_and_plurals(): void
    {
        $id = $this->createOk($this->yOfficer, $this->k, $this->y, ['Title' => 'Shield by the castle ' . $this->marker, 'Tags' => ['feast']]);
        foreach (['castle feast', 'shields', 'feasts castles'] as $q) {
            $this->assertSame([$id], $this->ids($this->photos->search($this->k, $this->y, ['q' => $q . ' ' . $this->marker])), $q);
        }
        $this->assertSame([], $this->ids($this->photos->search($this->k, $this->y, ['q' => 'dragon ' . $this->marker])));
        $this->assertSame([$id], $this->ids($this->photos->search($this->k, $this->y, ['q' => $this->marker, 'shape' => 'landscape'])));
        $this->assertSame([], $this->ids($this->photos->search($this->k, $this->y, ['q' => $this->marker, 'shape' => 'portrait'])));
    }

    public function test_an_uploader_removes_their_own_photo_until_it_is_shared(): void
    {
        $down = new ImpTakedown();
        $down->setActor($this->member);
        $theirs = $this->createOk($this->kOfficer, $this->k, 0);
        $this->assertSame(3, $down->direct($theirs, 'other', 'Not mine')['Status']);

        $mine = $this->createOk($this->member, $this->k, 0);
        $this->photos->setActor($this->member);
        $this->assertTrue($this->photos->get($mine, $this->k, 0)['CanRemove']);
        $this->assertSame(0, $down->direct($mine, 'other', 'Removed by the uploader')['Status']);
        $this->assertSame('removed', $this->dbRow($mine)['status']);

        $shared = $this->createOk($this->member, $this->k, 0);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_share (imp_photo_id, target_kingdom_id, status, requested_by, requested_at, decided_by, decided_at)
            VALUES (?, 0, 'approved', ?, NOW(), ?, NOW())")->execute([$shared, $this->member, $this->kOfficer]);
        $this->assertSame(3, $down->direct($shared, 'other', 'Too late')['Status']);
    }

    public function test_a_required_credit_is_drawn_on_the_download(): void
    {
        $id = $this->createOk($this->yOfficer, $this->k, $this->y);
        $key = (string) $this->dbRow($id)['file_key'];
        $media = new ImpMedia();
        $plain = imagecreatefromjpeg($media->path($key, 'master'));
        $bytes = $media->credited($key, 'Lens of ' . $this->marker);
        $this->assertIsString($bytes);
        $out = imagecreatefromstring($bytes);
        $this->assertSame([imagesx($plain), imagesy($plain)], [imagesx($out), imagesy($out)]);
        $x = 1;
        $sum = static fn ($im, int $y): int => array_sum(array_slice(imagecolorsforindex($im, imagecolorat($im, $x, $y)), 0, 3));
        $this->assertLessThan($sum($plain, imagesy($plain) - 1), $sum($out, imagesy($out) - 1), 'the strip darkens the bottom edge');
    }
}
