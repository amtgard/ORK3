<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Publish from a Print Studio design (presskit-design 5.7 publishFromDesign,
 * designItems; spec 7.6, 7.8, Rulings R43 and R46; S-SHOULD-6).
 *
 * A PDF published from a saved design is the one copy of a photo's pixels the
 * Press Kit can hold. The server names the photos (the client's list joined
 * with the design's own), withholds the file while any of them is hidden and
 * deletes it once one is removed.
 *
 * Org tree: kingdom K with park Y, and kingdom K2. kOfficer manages K,
 * memberK is an IMP member at K and uploads the library photos.
 */
final class ImpPressDesignTest extends TestCase
{
    use ImpPressFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $K2 = 0;

    private int $kOfficer = 0;

    private int $memberK = 0;

    private int $outsider = 0;

    private int $photo = 0;

    private int $design = 0;

    private int $designRev = 3;

    /** @var list<int> */
    private array $designs = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');

        $this->K = $this->kingdom('impPdKing');
        $this->Y = $this->park($this->K, 'impPdPark');
        $this->K2 = $this->kingdom('impPdOther');
        $this->kOfficer = $this->player('impPdKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('impPdMem', $this->Y, $this->K);
        $this->impMember($this->K, 0, $this->memberK);
        $this->outsider = $this->player('impPdOut', $this->Y, $this->K);
        $this->impEnable($this->K);
        $this->impEnable($this->K2);

        $this->photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $this->design = $this->makeDesign($this->K, 0, $this->designRev, [$this->photo]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            $d = implode(',', array_map('intval', $this->designs ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_design_photo WHERE imp_design_id IN ({$d})");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_design WHERE imp_design_id IN ({$d})");
        }
        $this->pressCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function pressAs(int $uid): ImpPress
    {
        $p = new ImpPress();
        $p->setActor($uid);
        return $p;
    }

    /** A saved Print Studio design at [k,p] at $rev that places $photoIds. */
    private function makeDesign(int $k, int $p, int $rev, array $photoIds, string $status = 'active'): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_design
             (module, kingdom_id, park_id, name, job, product, layout, doc, rev, status, created_by, created_at, updated_by, updated_at)
             VALUES ('print', ?, ?, 'Spring flyer design', 'custom', 'letter', 'photo_hero', '{}', ?, ?, ?, NOW(), ?, NOW())"
        )->execute([$k, $p, $rev, $status, $this->kOfficer, $this->kOfficer]);
        $id = $this->designs[] = (int) $this->pdo->lastInsertId();
        foreach ($photoIds as $photo) {
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_design_photo (imp_design_id, imp_photo_id, slot) VALUES (?, ?, 'hero')")
                ->execute([$id, $photo]);
        }
        return $id;
    }

    private function setPhotoStatus(int $photo, string $status): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_photo SET status = ? WHERE imp_photo_id = ?')->execute([$status, $photo]);
    }

    private function hidePhoto(int $photo): void
    {
        $this->setPhotoStatus($photo, 'hidden');
    }

    private function publish(array $photoIds = [], array $in = [], int $design = 0, int $rev = 0): array
    {
        return $this->pressAs($this->kOfficer)->publishFromDesign(
            $this->K,
            0,
            $design ?: $this->design,
            $rev ?: $this->designRev,
            $photoIds,
            $in + ['Title' => 'Spring flyer', 'Summary' => 's', 'Audience' => 'public'],
            $this->pressPdf()
        );
    }

    /** Provenance photo ids of the item's version $n. @return list<int> */
    private function provenance(int $itemId, int $n): array
    {
        $st = $this->pdo->prepare(
            'SELECT vp.imp_photo_id FROM ' . DB_PREFIX . 'imp_press_version_photo vp
               JOIN ' . DB_PREFIX . 'imp_press_version v ON v.imp_press_version_id = vp.imp_press_version_id
              WHERE v.imp_press_item_id = ? AND v.version_no = ? ORDER BY vp.imp_photo_id'
        );
        $st->execute([$itemId, $n]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function versionRow(int $itemId, int $n): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_press_version WHERE imp_press_item_id = ? AND version_no = ?');
        $st->execute([$itemId, $n]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
    }

    private function itemCount(): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_press_item WHERE kingdom_id IN (?, ?)');
        $st->execute([$this->K, $this->K2]);
        return (int) $st->fetchColumn();
    }

    private function storedFileCount(): int
    {
        return count((new ImpPressMedia())->storedFiles());
    }

    // -----------------------------------------------------------------------
    // Tests
    // -----------------------------------------------------------------------

    public function testAnArchivedItemTakesNoNewVersion(): void
    {
        $first = $this->publish();
        $this->assertSame(0, $first['Status'], $first['Error']);
        $press = $this->pressAs($this->kOfficer);
        $this->assertSame(0, $press->archive((int) $first['ItemId'])['Status']);
        $this->assertSame([], $press->designItems($this->K, 0, $this->design));
        $this->assertSame(1, $this->publish([], ['ItemId' => $first['ItemId']])['Status']);
        $again = $this->publish();
        $this->assertSame(0, $again['Status'], $again['Error']);
        $this->assertNotSame((int) $first['ItemId'], (int) $again['ItemId']);
        $this->assertSame([(int) $again['ItemId']], array_column($press->designItems($this->K, 0, $this->design), 'ItemId'));
    }

    public function testPublishMakesADocumentItemWithTheDesignAndItsPhotos(): void
    {
        $r = $this->publish([$this->photo]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(1, $r['Version']);
        $this->assertSame('ImpPress/file/' . $r['ItemId'], $r['Url']);
        $item = $this->pressAs($this->kOfficer)->get($r['ItemId'], $this->K, 0);
        $this->assertSame('document', $item['Type']);
        $this->assertSame('public', $item['Audience']);
        $this->assertSame($this->design, $item['SourceDesignId']);
        $this->assertSame('pdf', $item['Ext']);
        $this->assertSame([$this->photo], $this->provenance($r['ItemId'], 1));
        $this->assertNotNull((new ImpPressPublic())->fileFor(0, $r['ItemId']));
    }

    public function testAPublishedDesignPdfIsWithheldWhenOneOfItsPhotosIsTakenDown(): void
    {
        $r = $this->pressAs($this->kOfficer)->publishFromDesign($this->K, 0, $this->design, $this->designRev, [$this->photo], ['Title' => 'Spring flyer', 'Summary' => 's', 'Audience' => 'public'], $this->pressPdf());
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertNotNull((new ImpPressPublic())->fileFor(0, $r['ItemId']));
        $this->hidePhoto($this->photo);
        $this->assertNull((new ImpPressPublic())->fileFor(0, $r['ItemId']));
        $this->assertSame('contains_removed_photo', $this->pressAs($this->kOfficer)->get($r['ItemId'], $this->K, 0)['Block']);
    }

    public function testPublishRecordsTheDesignsPhotosEvenWhenTheClientSendsNone(): void
    {
        $r = $this->publish([]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame([$this->photo], $this->provenance($r['ItemId'], 1));
        $this->assertNotNull((new ImpPressPublic())->fileFor(0, $r['ItemId']));
        $this->hidePhoto($this->photo);
        $this->assertNull((new ImpPressPublic())->fileFor(0, $r['ItemId']), 'Hiding the design\'s photo withholds the file.');
    }

    public function testSecondPublishOfTheSameDesignIsVersionTwoOfTheSameItem(): void
    {
        $first = $this->publish([$this->photo]);
        $this->assertSame(0, $first['Status'], (string) $first['Error']);
        $extra = $this->pressPhoto($this->K, 0, $this->memberK);
        $second = $this->publish([$extra]);
        $this->assertSame(0, $second['Status'], (string) $second['Error']);
        $this->assertSame($first['ItemId'], $second['ItemId']);
        $this->assertSame(2, $second['Version']);
        $this->assertSame([$this->photo, $extra], $this->provenance($first['ItemId'], 2), 'The client\'s ids joined with the design\'s own.');
        $this->assertSame('Updated from Flyers', (string) $this->versionRow($first['ItemId'], 2)['note']);

        // Naming the item explicitly works too; another design's item is refused.
        $third = $this->publish([], ['ItemId' => $first['ItemId'], 'Note' => 'New date']);
        $this->assertSame(3, $third['Version']);
        $this->assertSame('New date', (string) $this->versionRow($first['ItemId'], 3)['note']);
        $other = $this->makeDesign($this->K, 0, 1, []);
        $wrong = $this->publish([], ['ItemId' => $first['ItemId']], $other, 1);
        $this->assertSame(1, $wrong['Status']);
    }

    public function testAStaleRevOrAnotherKingdomsDesignIsRefused(): void
    {
        $items = $this->itemCount();
        $files = $this->storedFileCount();
        $stale = $this->publish([$this->photo], [], $this->design, $this->designRev - 1);
        $this->assertSame([1, 'Save the design first.'], [$stale['Status'], $stale['Error']]);

        $foreign = $this->makeDesign($this->K2, 0, 1, []);
        $r = $this->publish([], [], $foreign, 1);
        $this->assertSame([1, 'Save the design first.'], [$r['Status'], $r['Error']]);

        $deleted = $this->makeDesign($this->K, 0, 1, [], 'deleted');
        $this->assertSame('Save the design first.', $this->publish([], [], $deleted, 1)['Error']);

        $this->assertSame($items, $this->itemCount(), 'No item.');
        $this->assertSame($files, $this->storedFileCount(), 'No file.');
    }

    public function testAPhotoThatIsNotPlaceableOrAFileThatIsNotAPdfIsRefused(): void
    {
        $hidden = $this->pressPhoto($this->K, 0, $this->memberK);
        $this->hidePhoto($hidden);
        $r = $this->publish([$hidden]);
        $this->assertSame([1, 'This design uses a photo that is no longer available.'], [$r['Status'], $r['Error']]);

        $elsewhere = $this->pressMemberPhotoElsewhere();
        $this->assertSame(1, $this->publish([$elsewhere])['Status'], 'A photo the scope cannot see.');

        $png = $this->pressAs($this->kOfficer)->publishFromDesign($this->K, 0, $this->design, $this->designRev, [], ['Title' => 'T', 'Summary' => 's', 'Audience' => 'team'], $this->pressPng());
        $this->assertSame(1, $png['Status']);
        $this->assertSame(0, $this->itemCount());
    }

    public function testMembersPublishForTheTeamAndOutsidersAreDenied(): void
    {
        $member = $this->pressAs($this->memberK);
        $r = $member->publishFromDesign($this->K, 0, $this->design, $this->designRev, [], ['Title' => 'Flyer', 'Summary' => 's', 'Audience' => 'public'], $this->pressPdf());
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame('team', $r['Audience']);
        $this->assertNotSame('', $r['Notice']);
        $this->assertTrue($this->pressAs($this->kOfficer)->get($r['ItemId'], $this->K, 0)['PublicRequested']);

        $this->assertSame(3, $this->pressAs($this->outsider)->publishFromDesign($this->K, 0, $this->design, $this->designRev, [], ['Title' => 'Flyer', 'Summary' => 's'], $this->pressPdf())['Status']);
    }

    public function testDesignItemsListsWhatTheDesignWasPublishedTo(): void
    {
        $r = $this->publish();
        $this->publish([], [], $this->makeDesign($this->K, 0, 1, []), 1);
        $list = $this->pressAs($this->memberK)->designItems($this->K, 0, $this->design);
        $this->assertSame([$r['ItemId']], array_column($list, 'ItemId'));
        $this->assertSame([], $this->pressAs($this->outsider)->designItems($this->K, 0, $this->design));
        $this->assertSame([], $this->pressAs($this->memberK)->designItems($this->K, 0, 0));
    }

    public function testRemovingAPhotoDeletesThePublishedPdfAndHidingOnlyWithholdsIt(): void
    {
        $second = $this->pressPhoto($this->K, 0, $this->memberK);
        $r = $this->publish([$this->photo]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $item = $r['ItemId'];
        $pub = new ImpPressPublic();
        $path = $pub->fileFor(0, $item)['Path'];

        // hide: withheld, the file stays on disk; reinstate: served again
        $this->hidePhoto($this->photo);
        $this->assertNull($pub->fileFor(0, $item));
        $this->assertFileExists($path);
        $this->setPhotoStatus($this->photo, 'active');
        $this->assertNotNull($pub->fileFor(0, $item));

        // a direct takedown removes the photo: the PDF goes too
        ImpSuite::setProviders(['press' => Ork3::$Lib->imppress]);
        $t = new ImpTakedown();
        $t->setActor($this->kOfficer);
        $this->assertSame(0, $t->direct($this->photo, 'inappropriate', 'Gone')['Status']);
        $this->assertFileDoesNotExist($path);
        $this->assertNotNull($this->versionRow($item, 1)['deleted_at']);
        $this->assertNull($pub->fileFor(0, $item));
        $got = $this->pressAs($this->kOfficer)->get($item, $this->K, 0);
        $this->assertSame('contains_removed_photo', $got['Block']);
        $this->assertSame('live', $got['Status'], 'The item stays, blocked.');

        // hiding never deletes: the hook does nothing for hidden
        $this->pressAs($this->kOfficer)->suitePhotoStatus($second, 'hidden');

        // a removal the hook missed: the lazy pass catches it
        $again = $this->publish([$second], [], $this->makeDesign($this->K, 0, 1, [$second]), 1);
        $this->assertSame(0, $again['Status'], (string) $again['Error']);
        $path2 = $pub->fileFor(0, $again['ItemId'])['Path'];
        $this->setPhotoStatus($second, 'removed');
        $this->assertFileExists($path2);
        $this->assertSame(1, $this->pressAs($this->kOfficer)->reconcileRemoved($this->K, 0)['Deleted']);
        $this->assertFileDoesNotExist($path2);
        $this->assertSame(0, $this->pressAs($this->kOfficer)->reconcileRemoved($this->K, 0)['Deleted'], 'Nothing left to do.');
    }

    /** A library photo owned by K2 that K cannot see. */
    private function pressMemberPhotoElsewhere(): int
    {
        $u = $this->player('impPdK2M', $this->Y, $this->K);
        $this->impMember($this->K2, 0, $u);
        return $this->pressPhoto($this->K2, 0, $u);
    }

    public function testAFileWhosePhotoRowIsGoneIsBlockedInListsAsOnItsOwnPage(): void
    {
        $r = $this->publish([$this->photo]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $unblocked = fn (): bool => (bool) $this->pdo->query(
            'SELECT 1 FROM ' . DB_PREFIX . "imp_press_item i WHERE i.imp_press_item_id = {$r['ItemId']} AND " . ImpPressText::sqlUnblocked('i')
        )->fetchColumn();
        $this->assertTrue($unblocked());
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'imp_press_version_photo SET imp_photo_id = 999999999 WHERE imp_photo_id = ' . $this->photo);
        $this->assertSame('contains_removed_photo', $this->pressAs($this->kOfficer)->get($r['ItemId'], $this->K, 0)['Block']);
        $this->assertFalse($unblocked());
    }
}
