<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner attachments and takedown propagation (ImpPlanAsset,
 * planner-design §5.4, spec PL-M6 / PL-M13, §7.4 items 5–6, §7.8, Ruling
 * R43): the server writes the credit, refuses photos that are no longer
 * placeable, refuses stale or unreadable designs, and a takedown blocks the
 * attachment, drops the item back to Draft and tells whoever posted it.
 *
 * Org tree: kingdom K (IMP on) with park Y; kingdom K2 (IMP on); members at Y
 * (memberY uploads and attaches, posterY marks a channel posted); an ORK
 * admin; an outsider with no role.
 */
final class ImpPlanAssetTest extends TestCase
{
    use ImpPlanFixture;

    private const TAKEDOWN_COPY = 'A photo you posted on %s on %s was taken down. Please remove that post.';

    private int $K = 0;
    private int $Y = 0;
    private int $K2 = 0;
    private int $memberY = 0;
    private int $posterY = 0;
    private int $admin = 0;
    private int $outsider = 0;
    private int $ig = 0;
    private int $fb = 0;
    private int $post = 0;

    /** @var list<int> */
    private array $designs = [];

    private int $prevAccessActor = 0;
    private int $prevSuiteActor = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('astK');
        $this->Y = $this->park($this->K, 'astY');
        $this->K2 = $this->kingdom('astK2');
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
        $this->memberY = $this->player('astYMem', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->memberY);
        $this->posterY = $this->player('astYPost', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->posterY);
        $this->admin = $this->player('astAdmin', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->outsider = $this->player('astOut', $this->Y, $this->K);
        $this->prevAccessActor = Ork3::$Lib->impaccess->actor();
        $this->prevSuiteActor = Ork3::$Lib->impsuite->actor();

        $this->ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Y Insta');
        $this->fb = $this->planChannel($this->K, $this->Y, 'facebook_page', 'Y Facebook');
        $this->post = $this->newPost('Spring War is coming', 'See you there!', [$this->ig, $this->fb]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            Ork3::$Lib->impaccess->setActor($this->prevAccessActor);
            Ork3::$Lib->impsuite->setActor($this->prevSuiteActor);
            $d = implode(',', array_map('intval', $this->designs ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_design_photo WHERE imp_design_id IN ({$d})");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_design WHERE imp_design_id IN ({$d})");
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // attachFile
    // -----------------------------------------------------------------------

    public function testAttachImageStoresAReencodedJpegWithAThumb(): void
    {
        $r = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', [
            'Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'ig_portrait', 'AltText' => 'Shield wall',
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(1, $r['Count']);
        $this->assertFalse($r['CaptionAdded']);
        $row = $this->assetRow($r['AssetId']);
        $this->assertSame(['image', 'studio', 'ig_portrait', 'Shield wall', ''], [$row['kind'], $row['origin'], $row['size_key'], $row['alt_text'], $row['credit_line']]);
        $this->assertSame([1080, 1350], [(int) $row['width'], (int) $row['height']]);
        $this->assertSame(1, $this->logRows($this->post, 'attach'));

        $f = $this->assetAs($this->memberY)->file($r['AssetId'], 'full');
        $this->assertNotNull($f);
        $this->assertSame('image/jpeg', $f['Mime']);
        $this->assertSame('spring-war-is-coming-ig_portrait.jpg', $f['Name']);
        $this->assertSame(IMAGETYPE_JPEG, getimagesize($f['Path'])[2]);
        $this->assertNotNull($this->assetAs($this->memberY)->file($r['AssetId'], 'thumb'));
        $this->assertNull($this->assetAs($this->memberY)->file($r['AssetId'], 'nonsense'));

        // Not an image; not a PDF; an unknown kind.
        $txt = $this->tmpFile('hello');
        $bad = $this->assetAs($this->memberY)->attachFile($this->post, $txt, 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio']);
        $this->assertSame(1, $bad['Status']);
        $bad = $this->assetAs($this->memberY)->attachFile($this->post, $txt, 'application/pdf', ['Kind' => 'pdf', 'Origin' => 'studio']);
        $this->assertSame([1, 'That file is not a PDF.'], [$bad['Status'], $bad['Error']]);
        $this->assertSame(1, $this->assetAs($this->memberY)->attachFile($this->post, $txt, 'image/jpeg', ['Kind' => 'zip', 'Origin' => 'studio'])['Status']);
        $this->assertSame(1, $this->assetCount($this->post));

        // A real PDF is stored as-is.
        $pdf = $this->assetAs($this->memberY)->attachFile($this->post, $this->tmpFile("%PDF-1.4\n%%EOF\n"), 'application/pdf', ['Kind' => 'pdf', 'Origin' => 'studio', 'SizeKey' => 'letter']);
        $this->assertSame(0, $pdf['Status'], (string) $pdf['Error']);
        $this->assertSame(1, $pdf['Count']);                                                          // images only
        $this->assertSame('application/pdf', $this->assetAs($this->memberY)->file($pdf['AssetId'], 'full')['Mime']);
        $this->assertNull($this->assetAs($this->memberY)->file($pdf['AssetId'], 'thumb'));

        // No role, no attach; an unknown item.
        $this->assertSame(3, $this->assetAs($this->outsider)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio'])['Status']);
        $this->assertSame(1, $this->assetAs($this->memberY)->attachFile(0, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio'])['Status']);
    }

    public function testTheServerWritesTheCreditAndAppendsItOnce(): void
    {
        $photo = $this->creditPhoto('Jo Smith');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_plan_item_channel SET caption_override = 'Insta words' WHERE imp_plan_item_id = ? AND imp_plan_channel_id = ?")
            ->execute([$this->post, $this->ig]);
        $v = (int) $this->itemRow($this->post)['version'];
        $r = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'ig_portrait', 'AltText' => 'Shield wall', 'PhotoIds' => [$photo], 'CreditLine' => 'Photo: Someone Else']);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertTrue($r['CaptionAdded']);
        $this->assertSame('Photo: Jo Smith', $this->assetRow($r['AssetId'])['credit_line']);     // the client's idea of the credit is ignored
        $this->assertSame([$photo], $this->assetPhotos($r['AssetId']));
        $this->assertSame("See you there!\nPhoto: Jo Smith", $this->itemRow($this->post)['caption']);
        $this->assertSame("Insta words\nPhoto: Jo Smith", $this->channelRow($this->post, $this->ig)['caption_override']);
        $this->assertSame('', $this->channelRow($this->post, $this->fb)['caption_override']);    // empty override = the caption
        $this->assertSame($v + 1, (int) $this->itemRow($this->post)['version']);

        $again = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'story', 'PhotoIds' => [$photo]]);
        $this->assertSame(0, $again['Status'], (string) $again['Error']);
        $this->assertFalse($again['CaptionAdded']);
        $this->assertSame(1, substr_count($this->itemRow($this->post)['caption'], 'Photo: Jo Smith'));
        $this->assertSame(1, substr_count($this->channelRow($this->post, $this->ig)['caption_override'], 'Photo: Jo Smith'));

        // A photo whose credit is not required writes no credit line.
        $free = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $r = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$free]]);
        $this->assertSame('', $this->assetRow($r['AssetId'])['credit_line']);
        $this->assertFalse($r['CaptionAdded']);

        // A non-social item keeps its "what" untouched.
        $print = $this->planItem($this->K, $this->Y, $this->memberY, ['type' => 'print', 'status' => 'todo', 'caption' => 'Flyers']);
        $r = $this->assetAs($this->memberY)->attachFile($print, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]]);
        $this->assertSame('Photo: Jo Smith', $this->assetRow($r['AssetId'])['credit_line']);
        $this->assertFalse($r['CaptionAdded']);
        $this->assertSame('Flyers', $this->itemRow($print)['caption']);
    }

    public function testATakenDownPhotoCannotBeAttached(): void
    {
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, true);
        $this->hidePhoto($photo);
        $r = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]]);
        $this->assertSame('A photo in this image is no longer available. Make a new image.', $r['Error']);
        $this->assertSame(0, $this->assetCount($this->post));

        // A photo of another kingdom is not placeable here either.
        $k2Member = $this->player('astK2Mem', 0, $this->K2);
        $this->member($this->K2, 0, $k2Member);
        $foreign = $this->planPhoto($this->K2, 0, $k2Member, false);
        $r = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$foreign]]);
        $this->assertSame([1, 'A photo in this image is no longer available. Make a new image.'], [$r['Status'], $r['Error']]);
        $this->assertSame(0, $this->assetCount($this->post));
    }

    public function testEleventhImageRefusedAndReplaceKeepsOrder(): void
    {
        $a = $this->assetAs($this->memberY);
        $ids = [];
        for ($i = 0; $i < ImpPlanAsset::MAX_IMAGES; $i++) {
            $r = $a->attachFile($this->post, $this->planJpeg(200, 200), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'ig_square']);
            $this->assertSame(0, $r['Status'], (string) $r['Error']);
            $ids[] = $r['AssetId'];
        }
        $this->assertSame(10, $r['Count']);
        $r = $a->attachFile($this->post, $this->planJpeg(200, 200), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio']);
        $this->assertSame([1, 'An item can hold 10 images.'], [$r['Status'], $r['Error']]);
        $this->assertSame(10, $this->assetCount($this->post));

        // Replace the fourth: it takes the old sort order; the old row and file go.
        $old = $ids[3];
        $oldOrder = (int) $this->assetRow($old)['sort_order'];
        $oldPath = $a->file($old, 'full')['Path'];
        $r = $a->attachFile($this->post, $this->planJpeg(200, 200), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'story', 'ReplaceAssetId' => $old]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(10, $r['Count']);
        $this->assertSame($oldOrder, (int) $this->assetRow($r['AssetId'])['sort_order']);
        $this->assertNull($this->assetRowOrNull($old));
        $this->assertFileDoesNotExist($oldPath);
        $order = array_column((new ImpPlanAsset())->forItem($this->post), 'AssetId');
        $this->assertSame($r['AssetId'], $order[3]);

        // Replacing an asset of another item is refused.
        $other = $this->newPost('Other', 'x', [$this->ig]);
        $o = $a->attachFile($other, $this->planJpeg(200, 200), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio']);
        $r = $a->attachFile($this->post, $this->planJpeg(200, 200), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'ReplaceAssetId' => $o['AssetId']]);
        $this->assertSame(1, $r['Status']);
        $this->assertNotNull($this->assetRowOrNull($o['AssetId']));
    }

    public function testLockedItemRefusesAttach(): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_plan_item SET status = 'posted' WHERE imp_plan_item_id = ?")->execute([$this->post]);
        $r = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio']);
        $this->assertSame('This item is done. Choose Edit anyway first.', $r['Error']);
        $design = $this->design($this->K, $this->Y, 3, []);
        $r = $this->assetAs($this->memberY)->attachDesign($this->post, $design, 3, 'Flyer', []);
        $this->assertSame('This item is done. Choose Edit anyway first.', $r['Error']);
        $this->assertSame(0, $this->assetCount($this->post));
    }

    public function testAttachAnswersReadyOk(): void
    {
        $blank = $this->newPost('No caption yet', '', [$this->ig], 0);
        $r = $this->assetAs($this->memberY)->attachFile($blank, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio']);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertFalse($r['ReadyOk']);

        $captioned = $this->newPost('Captioned', 'Come play', [$this->ig], 0);
        $r = $this->assetAs($this->memberY)->attachFile($captioned, $this->tmpFile("%PDF-1.4\n"), 'application/pdf', ['Kind' => 'pdf', 'Origin' => 'studio']);
        $this->assertFalse($r['ReadyOk']);                                                          // a PDF is not the image
        $r = $this->assetAs($this->memberY)->attachFile($captioned, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio']);
        $this->assertTrue($r['ReadyOk']);

        $design = $this->design($this->K, $this->Y, 1, []);
        $d = $this->assetAs($this->memberY)->attachDesign($captioned, $design, 1, 'Flyer', []);
        $this->assertSame(0, $d['Status'], (string) $d['Error']);
        $this->assertTrue($d['ReadyOk']);
    }

    // -----------------------------------------------------------------------
    // Design-derived attachments (Ruling R43)
    // -----------------------------------------------------------------------

    public function testAPrintAttachmentRecordsTheDesignsPhotosEvenWhenTheClientSendsNone(): void
    {
        $photo = $this->creditPhoto('Jo Smith');
        $design = $this->design($this->K, $this->Y, 3, [$photo]);
        $a = $this->assetAs($this->memberY);
        $ref = $a->attachDesign($this->post, $design, 3, 'Flyer', []);
        $this->assertSame(0, $ref['Status'], (string) $ref['Error']);
        $this->assertSame([$photo], $this->assetPhotos($ref['AssetId']));
        $this->assertSame('Photo: Jo Smith', $this->assetRow($ref['AssetId'])['credit_line']);

        $pdf = $a->attachFile($this->post, $this->tmpFile("%PDF-1.4\n"), 'application/pdf', ['Kind' => 'pdf', 'Origin' => 'print', 'SizeKey' => 'letter', 'DesignId' => $design, 'DesignRev' => 3, 'PhotoIds' => []]);
        $this->assertSame(0, $pdf['Status'], (string) $pdf['Error']);
        $this->assertSame([$photo], $this->assetPhotos($pdf['AssetId']));
        $this->assertSame('Photo: Jo Smith', $this->assetRow($pdf['AssetId'])['credit_line']);
        $this->assertSame('print', $this->assetRow($pdf['AssetId'])['origin']);

        $this->hidePhoto($photo);
        $blocked = [];
        foreach ((new ImpPlanAsset())->forItem($this->post) as $row) {
            $blocked[$row['AssetId']] = $row['Blocked'];
        }
        $this->assertSame([$ref['AssetId'] => true, $pdf['AssetId'] => true], $blocked);
    }

    public function testAStaleRevAnUnsavedDesignAndAnotherKingdomsDesignAreRefused(): void
    {
        $design = $this->design($this->K, $this->Y, 3, []);
        $foreign = $this->design($this->K2, 0, 1, []);
        $deleted = $this->design($this->K, $this->Y, 1, [], 'deleted');
        $a = $this->assetAs($this->memberY);
        $pdf = fn (int $id, int $rev): array => $a->attachFile($this->post, $this->tmpFile("%PDF-1.4\n"), 'application/pdf', ['Kind' => 'pdf', 'Origin' => 'print', 'DesignId' => $id, 'DesignRev' => $rev]);
        foreach ([
            $a->attachDesign($this->post, $design, 2, 'Flyer', []),
            $pdf($design, 2),
            $pdf(0, 3),
            $a->attachDesign($this->post, 0, 1, 'Flyer', []),
            $a->attachDesign($this->post, $foreign, 1, 'Flyer', []),
            $pdf($foreign, 1),
            $a->attachDesign($this->post, $deleted, 1, 'Flyer', []),
        ] as $i => $r) {
            $this->assertSame([1, 'Save the design first.'], [$r['Status'], $r['Error']], 'case ' . $i);
        }
        $this->assertSame(0, $this->assetCount($this->post));
    }

    public function testDesignReferenceIsOnePerDesignAndIsBlockedByItsPhotos(): void
    {
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $extra = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $design = $this->design($this->K, $this->Y, 1, [$photo]);
        $a = $this->assetAs($this->memberY);
        $first = $a->attachDesign($this->post, $design, 1, 'Flyer', [], 'letter');
        $this->assertSame(0, $first['Status'], (string) $first['Error']);
        $second = $a->attachDesign($this->post, $design, 1, 'Flyer, take two', [$extra], 'tabloid');
        $this->assertSame(0, $second['Status'], (string) $second['Error']);
        $this->assertSame($first['AssetId'], $second['AssetId']);
        $this->assertSame(1, $this->assetCount($this->post));
        $row = $this->assetRow($first['AssetId']);
        $this->assertSame(['design', 'print', 'Flyer, take two', 'tabloid', $design, ''], [$row['kind'], $row['origin'], $row['ref_label'], $row['size_key'], (int) $row['ref_id'], $row['file_key']]);
        $this->assertSame([$photo, $extra], $this->assetPhotos($first['AssetId']));

        $this->hidePhoto($photo);
        $this->assertTrue((new ImpPlanAsset())->forItem($this->post)[0]['Blocked']);
        $this->assertFalse($a->canServe($this->memberY, $first['AssetId']));                        // no file, never served
    }

    // -----------------------------------------------------------------------
    // remove, canServe, usesOfPhoto
    // -----------------------------------------------------------------------

    public function testRemoveCanServeAndUsesOfPhoto(): void
    {
        $photo = $this->creditPhoto('Jo Smith');
        $a = $this->assetAs($this->memberY);
        $r = $a->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]]);
        $assetId = $r['AssetId'];
        $this->assertTrue($a->canServe($this->memberY, $assetId));
        $this->assertTrue($a->canServe($this->posterY, $assetId));
        $this->assertTrue($a->canServe($this->admin, $assetId));
        $this->assertFalse($a->canServe($this->outsider, $assetId));
        $this->assertFalse($a->canServe(0, $assetId));
        $this->assertFalse($a->canServe($this->memberY, 0));

        $uses = $a->usesOfPhoto($photo);
        $this->assertCount(1, $uses);
        $this->assertSame($this->post, $uses[0]['ItemId']);
        $this->assertSame('Spring War is coming', $uses[0]['Title']);
        $this->assertSame('p' . $this->Y, $uses[0]['Token']);
        $this->assertSame('draft', $uses[0]['Status']);
        $this->assertSame([], $this->assetAs($this->outsider)->usesOfPhoto($photo));

        $this->assertSame(3, $this->assetAs($this->outsider)->remove($assetId)['Status']);
        $path = $a->file($assetId, 'full')['Path'];
        $caption = $this->itemRow($this->post)['caption'];
        $gone = $a->remove($assetId);
        $this->assertSame(0, $gone['Status'], (string) $gone['Error']);
        $this->assertNull($this->assetRowOrNull($assetId));
        $this->assertSame([], $this->assetPhotos($assetId));
        $this->assertFileDoesNotExist($path);
        $this->assertSame($caption, $this->itemRow($this->post)['caption']);                     // never touches the caption
        $this->assertSame(1, $this->logRows($this->post, 'asset_remove'));
        $this->assertSame(1, $a->remove($assetId)['Status']);
    }

    // -----------------------------------------------------------------------
    // Takedowns (PL-M13)
    // -----------------------------------------------------------------------

    public function testTakedownBlocksTheAttachmentResetsTheItemAndTellsThePosterOnce(): void
    {
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, true);
        $a = $this->assetAs($this->memberY);
        $assetId = $a->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]])['AssetId'];
        $this->assertSame(0, $this->itemAs($this->memberY)->setStatus($this->post, 'ready')['Status']);
        $mark = $this->itemAs($this->posterY)->markChannel($this->post, $this->ig, 'posted', 'https://www.instagram.com/p/abc');
        $this->assertSame(0, $mark['Status'], (string) $mark['Error']);
        $this->assertSame('ready', $this->itemRow($this->post)['status']);                        // facebook still pending
        $path = $a->file($assetId, 'full')['Path'];

        $this->hidePhoto($photo);
        $r = (new ImpPlanAsset())->onPhotoStatus($photo, 'hidden');
        $this->assertSame([0, 1, 1], [$r['Status'], $r['Reset'], $r['Notified']]);
        $this->assertTrue((new ImpPlanAsset())->forItem($this->post)[0]['Blocked']);
        foreach ([$this->memberY, $this->posterY, $this->admin] as $uid) {
            $this->assertFalse($a->canServe($uid, $assetId));
        }
        $this->assertSame('draft', $this->itemRow($this->post)['status']);
        $this->assertSame(1, $this->logRows($this->post, 'takedown_reset'));
        $notes = $this->notices($this->posterY);
        $this->assertCount(1, $notes);
        $this->assertSame(sprintf(self::TAKEDOWN_COPY, 'Y Insta', $this->postedOn($this->post, $this->ig)), $notes[0]['message']);
        $this->assertSame('https://www.instagram.com/p/abc', $notes[0]['link']);
        $this->assertSame([], $this->notices($this->memberY));
        $this->assertFileExists($path);                                                             // hidden: the file stays

        $again = (new ImpPlanAsset())->onPhotoStatus($photo, 'hidden');
        $this->assertSame([0, 0], [$again['Reset'], $again['Notified']]);
        $this->assertCount(1, $this->notices($this->posterY));

        // Reinstated: usable again, nobody notified.
        $this->setPhotoStatus($photo, 'active');
        $back = (new ImpPlanAsset())->onPhotoStatus($photo, 'active');
        $this->assertSame([0, 0], [$back['Reset'], $back['Notified']]);
        $this->assertFalse((new ImpPlanAsset())->forItem($this->post)[0]['Blocked']);
        $this->assertTrue($a->canServe($this->memberY, $assetId));
        $this->assertCount(1, $this->notices($this->posterY));

        // Removed for good: the file goes, the row stays flagged gone; the poster hears again.
        $this->setPhotoStatus($photo, 'removed');
        $gone = (new ImpPlanAsset())->onPhotoStatus($photo, 'removed');
        $this->assertSame(1, $gone['Notified']);
        $row = $this->assetRow($assetId);
        $this->assertSame([1, ''], [(int) $row['gone'], $row['file_key']]);
        $this->assertFileDoesNotExist($path);
        $this->assertTrue((new ImpPlanAsset())->forItem($this->post)[0]['Gone']);
        $this->assertFalse($a->canServe($this->memberY, $assetId));
        $this->assertNull($a->file($assetId, 'full'));
        $this->assertCount(2, $this->notices($this->posterY));
    }

    public function testReconcileDoesTheSameWithoutTheHook(): void
    {
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, true);
        $a = $this->assetAs($this->memberY);
        $assetId = $a->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]])['AssetId'];
        $this->assertSame(0, $this->itemAs($this->memberY)->setStatus($this->post, 'ready')['Status']);
        $this->assertSame(0, $this->itemAs($this->posterY)->markChannel($this->post, $this->fb, 'posted')['Status']);
        $path = $a->file($assetId, 'full')['Path'];

        $this->setPhotoStatus($photo, 'removed');                                                   // no hook
        $r = $this->assetAs($this->memberY)->reconcile($this->K, $this->Y);
        $this->assertSame([0, 1, 1], [$r['Status'], $r['Reset'], $r['Notified']]);
        $this->assertSame('draft', $this->itemRow($this->post)['status']);
        $notes = $this->notices($this->posterY);
        $this->assertCount(1, $notes);
        $this->assertSame(sprintf(self::TAKEDOWN_COPY, 'Y Facebook', $this->postedOn($this->post, $this->fb)), $notes[0]['message']);
        $this->assertStringContainsString('ImpPlan/item/p' . $this->Y . '&id=' . $this->post, (string) $notes[0]['link']);
        $this->assertSame(1, (int) $this->assetRow($assetId)['gone']);
        $this->assertFileDoesNotExist($path);

        $again = $this->assetAs($this->memberY)->reconcile($this->K, $this->Y);
        $this->assertSame([0, 0], [$again['Reset'], $again['Notified']]);
        $this->assertCount(1, $this->notices($this->posterY));
        $this->assertSame(3, $this->assetAs($this->outsider)->reconcile($this->K, $this->Y)['Status']);
    }

    public function testTheRealTakedownClassesTriggerTheHook(): void
    {
        $seen = new ArrayObject();
        ImpSuite::setProviders(['planner' => new class ($seen) {
            public function __construct(public ArrayObject $s)
            {
            }

            public function suitePhotoStatus(int $id, string $st): void
            {
                $this->s[] = [$id, $st];
                (new ImpPlanAsset())->onPhotoStatus($id, $st);
            }
        }, 'print' => null, 'press' => null, 'brand' => null]);
        Ork3::$Lib->impaccess->setActor($this->admin);

        $one = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $two = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $a = $this->assetAs($this->memberY);
        $post2 = $this->newPost('Second post', 'Words', [$this->ig]);
        $a->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$one]]);
        $a->attachFile($post2, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$two]]);
        $this->assertSame(0, $this->itemAs($this->memberY)->setStatus($this->post, 'ready')['Status']);
        $this->assertSame(0, $this->itemAs($this->memberY)->setStatus($post2, 'ready')['Status']);

        // request (a hide reason) -> hidden
        $t = $this->takedownAs($this->posterY)->request($one, 'minor', '');
        $this->assertSame(0, $t['Status'], (string) $t['Error']);
        $this->assertSame('draft', $this->itemRow($this->post)['status']);

        // decide reinstate -> active: the asset is usable again
        $this->assertSame(0, $this->takedownAs($this->admin)->decide((int) $t['TakedownId'], 'reinstate', 'Checked: everyone is an adult.')['Status']);
        $this->assertFalse((new ImpPlanAsset())->forItem($this->post)[0]['Blocked']);

        // direct -> removed: gone
        $this->assertSame(0, $this->takedownAs($this->admin)->direct($two, 'inappropriate', 'Gone')['Status']);
        $this->assertSame('draft', $this->itemRow($post2)['status']);
        $this->assertSame(1, (int) $this->assetRows($post2)[0]['gone']);

        $this->assertSame([[$one, 'hidden'], [$one, 'active'], [$two, 'removed']], $seen->getArrayCopy());
    }

    // -----------------------------------------------------------------------
    // copyToItem and images made elsewhere (PL-S1, PL-S11)
    // -----------------------------------------------------------------------

    public function testCopyToItemRefusesABlockedAsset(): void
    {
        $photo = $this->creditPhoto('Jo Smith');
        $a = $this->assetAs($this->memberY);
        $src = $a->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'ig_portrait', 'AltText' => 'Shield wall', 'PhotoIds' => [$photo]]);
        $this->assertSame(0, $src['Status'], (string) $src['Error']);
        $target = $this->newPost('Our copy', 'Our words', []);

        $this->hidePhoto($photo);
        $this->assertFalse($a->copyToItem($src['AssetId'], $target, $this->K, $this->Y));
        $this->assertSame(0, $this->assetCount($target));

        $this->setPhotoStatus($photo, 'active');
        $this->assertFalse($a->copyToItem($src['AssetId'], $target, $this->K2, 0));               // not the target's scope
        $this->assertFalse($this->assetAs($this->outsider)->copyToItem($src['AssetId'], $target, $this->K, $this->Y));
        $this->assertTrue($a->copyToItem($src['AssetId'], $target, $this->K, $this->Y));
        $rows = $this->assetRows($target);
        $this->assertCount(1, $rows);
        $this->assertSame(['image', 'cascade', 'ig_portrait', 'Shield wall', 'Photo: Jo Smith'], [$rows[0]['kind'], $rows[0]['origin'], $rows[0]['size_key'], $rows[0]['alt_text'], $rows[0]['credit_line']]);
        $this->assertNotSame($this->assetRow($src['AssetId'])['file_key'], $rows[0]['file_key']);   // its own file
        $this->assertSame([$photo], $this->assetPhotos((int) $rows[0]['imp_plan_asset_id']));
        $this->assertNotNull($a->file((int) $rows[0]['imp_plan_asset_id'], 'full'));
        $this->assertNotNull($a->file((int) $rows[0]['imp_plan_asset_id'], 'thumb'));
        $this->assertSame("Our words\nPhoto: Jo Smith", $this->itemRow($target)['caption']);

        // A photo not placeable in the target's scope; a design reference.
        $k2Item = $this->planItem($this->K2, 0, $this->admin, ['title' => 'K2 post']);
        $this->assertFalse($this->assetAs($this->admin)->copyToItem($src['AssetId'], $k2Item, $this->K2, 0));
        $this->assertSame(0, $this->assetCount($k2Item));
        $design = $this->design($this->K, $this->Y, 1, [$photo]);
        $ref = $a->attachDesign($this->post, $design, 1, 'Flyer', []);
        $this->assertSame(0, $ref['Status'], (string) $ref['Error']);
        $this->assertFalse($a->copyToItem($ref['AssetId'], $target, $this->K, $this->Y));
        $this->assertCount(1, $this->assetRows($target));
    }

    public function testAnImageMadeElsewhereNeedsBothAttestationsAndCarriesNoPhotoIds(): void
    {
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $meta = ['Kind' => 'image', 'Origin' => 'upload', 'AttestNoMinors' => true, 'AttestConsent' => false];
        $this->assertSame('Tick both boxes to attach this image.', $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', $meta)['Error']);
        $this->assertSame('Tick both boxes to attach this image.', $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['AttestNoMinors' => false, 'AttestConsent' => true] + $meta)['Error']);
        $this->assertSame(1, $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['AttestConsent' => true, 'PhotoIds' => [$photo]] + $meta)['Status']);
        $this->assertSame(1, $this->assetAs($this->memberY)->attachFile($this->post, $this->tmpFile("%PDF-1.4\n%%EOF\n"), 'application/pdf', ['Kind' => 'pdf', 'AttestConsent' => true] + $meta)['Status']);
        $this->assertSame(0, $this->assetCount($this->post));
        $r = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['AttestConsent' => true] + $meta);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $row = $this->assetRow($r['AssetId']);
        $this->assertSame(['upload', '', $this->memberY], [$row['origin'], $row['credit_line'], (int) $row['attested_by']]);
        $this->assertNotEmpty($row['attested_at']);
        $this->assertSame([], $this->assetPhotos($r['AssetId']));
        $studio = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio']);
        $this->assertSame([0, null], [(int) $this->assetRow($studio['AssetId'])['attested_by'], $this->assetRow($studio['AssetId'])['attested_at']]);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function newPost(string $title, string $caption, array $channels, int $imageElsewhere = 0): int
    {
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'social', 'Title' => $title, 'Date' => gmdate('Y-m-d', time() + 7 * 86400),
            'Caption' => $caption, 'ChannelIds' => $channels, 'ImageElsewhere' => $imageElsewhere,
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['ItemId'];
    }

    /** A credit-required library photo at Y whose credit is $credit. */
    private function creditPhoto(string $credit): int
    {
        $id = $this->planPhoto($this->K, $this->Y, $this->memberY, true);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_photo SET photographer_credit = ? WHERE imp_photo_id = ?')->execute([$credit, $id]);
        return $id;
    }

    /** A saved Print Studio design at [k,p] at $rev that places $photoIds. */
    private function design(int $k, int $p, int $rev, array $photoIds, string $status = 'active'): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_design
             (module, kingdom_id, park_id, name, job, product, layout, doc, rev, status, created_by, created_at, updated_by, updated_at)
             VALUES ('print', ?, ?, 'Asset test design', 'custom', 'letter', 'photo_hero', '{}', ?, ?, ?, NOW(), ?, NOW())"
        )->execute([$k, $p, $rev, $status, $this->memberY, $this->memberY]);
        $id = $this->designs[] = (int) $this->pdo->lastInsertId();
        foreach ($photoIds as $photo) {
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_design_photo (imp_design_id, imp_photo_id, slot) VALUES (?, ?, 'hero')")
                ->execute([$id, $photo]);
        }
        return $id;
    }

    private function hidePhoto(int $photoId): void
    {
        $this->setPhotoStatus($photoId, 'hidden');
    }

    private function setPhotoStatus(int $photoId, string $status): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_photo SET status = ? WHERE imp_photo_id = ?')->execute([$status, $photoId]);
    }

    private function tmpFile(string $bytes): string
    {
        $f = tempnam(sys_get_temp_dir(), 'impasset');
        file_put_contents($f, $bytes);
        $this->planFx['tmp'][] = $f;
        return $f;
    }

    /** The posted_at of a channel row, as the takedown notice prints it. */
    private function postedOn(int $itemId, int $channelId): string
    {
        return gmdate('j M Y', (int) strtotime($this->channelRow($itemId, $channelId)['posted_at'] . ' UTC'));
    }

    /** @return list<array<string, mixed>> the player's imp_plan bell rows, oldest first */
    private function notices(int $uid): array
    {
        $st = $this->pdo->prepare('SELECT message, link FROM ' . DB_PREFIX . "notification WHERE mundane_id = ? AND type = 'imp_plan' ORDER BY notification_id");
        $st->execute([$uid]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function assetAs(int $uid): ImpPlanAsset
    {
        $a = new ImpPlanAsset();
        $a->setActor($uid);
        return $a;
    }

    private function itemAs(int $uid): ImpPlanItem
    {
        $i = new ImpPlanItem();
        $i->setActor($uid);
        return $i;
    }

    private function takedownAs(int $uid): ImpTakedown
    {
        $t = new ImpTakedown();
        $t->setActor($uid);
        return $t;
    }

    private function member(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$k, $p, $uid]);
    }

    private function assetRowOrNull(int $assetId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_asset WHERE imp_plan_asset_id = ?');
        $st->execute([$assetId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function assetRow(int $assetId): array
    {
        $row = $this->assetRowOrNull($assetId);
        $this->assertIsArray($row, 'asset ' . $assetId);
        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function assetRows(int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_asset WHERE imp_plan_item_id = ? ORDER BY sort_order, imp_plan_asset_id');
        $st->execute([$itemId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function assetCount(int $itemId): int
    {
        return count($this->assetRows($itemId));
    }

    /** @return list<int> */
    private function assetPhotos(int $assetId): array
    {
        $st = $this->pdo->prepare('SELECT imp_photo_id FROM ' . DB_PREFIX . 'imp_plan_asset_photo WHERE imp_plan_asset_id = ? ORDER BY imp_photo_id');
        $st->execute([$assetId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function itemRow(int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ?');
        $st->execute([$itemId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'item ' . $itemId);
        return $row;
    }

    private function channelRow(int $itemId, int $channelId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_item_id = ? AND imp_plan_channel_id = ?');
        $st->execute([$itemId, $channelId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'channel ' . $channelId . ' on item ' . $itemId);
        return $row;
    }

    private function logRows(int $itemId, string $action): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'item' AND entity_id = ? AND action = ?");
        $st->execute([$itemId, $action]);
        return (int) $st->fetchColumn();
    }

    public function testAMembersNewPictureNeedsTheOfficersOkAgain(): void
    {
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_setting (kingdom_id, park_id, default_post_time, needs_ok, onboarding_dismissed, updated_by, updated_at)
                          VALUES ({$this->K}, {$this->Y}, '18:00:00', 1, 0, 0, NOW())");
        $meta = ['Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'ig_portrait'];
        $first = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', $meta);
        $ok = function (): void {
            $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item SET status = 'ready', approved_by = {$this->admin}, approved_at = NOW() WHERE imp_plan_item_id = {$this->post}");
        };
        $ok();
        $swap = $this->assetAs($this->memberY)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', $meta + ['ReplaceAssetId' => $first['AssetId']]);
        $this->assertSame(0, $swap['Status'], (string) $swap['Error']);
        $row = $this->itemRow($this->post);
        $this->assertSame(['awaiting_ok', 0, null, $this->memberY], [$row['status'], (int) $row['approved_by'], $row['approved_at'], (int) $row['ok_requested_by']]);

        // The person who gives the OK may change the picture and leave it approved.
        $ok();
        $this->assetAs($this->admin)->attachFile($this->post, $this->planJpeg(), 'image/jpeg', $meta);
        $this->assertSame('ready', $this->itemRow($this->post)['status']);

        // Instagram needs an image: without one the post is a draft again, whoever removed it.
        foreach ($this->assetAs($this->admin)->forItem($this->post) as $a) {
            $this->assertSame(0, $this->assetAs($this->admin)->remove((int) $a['AssetId'])['Status']);
        }
        $this->assertSame('draft', $this->itemRow($this->post)['status']);
    }
}
