<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner credit lines (ImpPlanAsset::creditLine, onPhotoCredit):
 * a required credit is never cut, an attachment names at most MAX_PHOTOS
 * library photos counting the design's own, and a credit correction in the
 * library (ImpPhoto::correctCredit) reaches every attachment made from the
 * photo, the captions of items not yet posted, and drops a Ready item back
 * to Draft.
 *
 * Org tree: kingdom K (IMP on) with park Y; memberY attaches, posterY marks
 * channels posted; an ORK admin corrects credits.
 */
final class ImpPlanCreditTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $memberY = 0;
    private int $posterY = 0;
    private int $admin = 0;
    private int $ig = 0;
    private int $fb = 0;

    /** @var list<int> */
    private array $designs = [];

    private int $prevAccessActor = 0;
    private int $prevSuiteActor = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('crdK');
        $this->Y = $this->park($this->K, 'crdY');
        $this->impEnable($this->K);
        $this->memberY = $this->player('crdYMem', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->memberY);
        $this->posterY = $this->player('crdYPost', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->posterY);
        $this->admin = $this->player('crdAdmin', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->prevAccessActor = Ork3::$Lib->impaccess->actor();
        $this->prevSuiteActor = Ork3::$Lib->impsuite->actor();

        $this->ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Y Insta');
        $this->fb = $this->planChannel($this->K, $this->Y, 'facebook_page', 'Y Facebook');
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
    // Never cut, capped at MAX_PHOTOS
    // -----------------------------------------------------------------------

    public function testFiveLongRequiredCreditsReachTheCreditLineAndTheCaptionWhole(): void
    {
        $photos = [];
        $lines = [];
        foreach (range(1, 5) as $n) {
            // 120 characters each, the library's longest credit.
            $credit = str_pad('Photographer ' . $n . ' ', 120, (string) $n);
            $this->assertSame(120, mb_strlen($credit));
            $photos[] = $this->creditPhoto($credit);
            $lines[] = 'Photo: ' . $credit;
        }
        $expected = implode("\n", $lines);
        $this->assertGreaterThan(500, mb_strlen($expected), 'longer than the old VARCHAR(500)');
        $design = $this->design($this->K, $this->Y, 2, $photos);
        $a = $this->assetAs($this->memberY);

        $post = $this->newPost('Long credits', 'See you there!', [$this->ig]);
        $ref = $a->attachDesign($post, $design, 2, 'Flyer', []);
        $this->assertSame(0, $ref['Status'], (string) $ref['Error']);
        $this->assertSame($expected, $this->assetRow($ref['AssetId'])['credit_line']);
        $this->assertSame("See you there!\n" . $expected, $this->itemRow($post)['caption']);

        $post2 = $this->newPost('Long credits PDF', 'Words', [$this->ig]);
        $pdf = $a->attachFile($post2, $this->tmpFile("%PDF-1.4\n%%EOF\n"), 'application/pdf', [
            'Kind' => 'pdf', 'Origin' => 'print', 'SizeKey' => 'letter', 'DesignId' => $design, 'DesignRev' => 2, 'PhotoIds' => [],
        ]);
        $this->assertSame(0, $pdf['Status'], (string) $pdf['Error']);
        $this->assertTrue($pdf['CaptionAdded']);
        $this->assertSame($expected, $this->assetRow($pdf['AssetId'])['credit_line']);
        $this->assertSame("Words\n" . $expected, $this->itemRow($post2)['caption']);
        foreach ($lines as $line) {
            $this->assertStringContainsString($line, (new ImpPlanAsset())->forItem($post2)[0]['CreditLine']);
        }
    }

    public function testAnAttachmentOverTwelvePhotosCountingTheDesignsIsRefused(): void
    {
        $photos = [];
        foreach (range(1, 13) as $n) {
            $photos[] = $this->creditPhoto('Lens ' . $n);
        }
        $a = $this->assetAs($this->memberY);
        $post = $this->newPost('Too many', 'Words', [$this->ig]);

        // The design alone names 13.
        $big = $this->design($this->K, $this->Y, 1, $photos);
        $this->assertSame([1, ImpPlanAsset::E_TOO_MANY], $this->statusError($a->attachDesign($post, $big, 1, 'Flyer', [])));
        $this->assertSame([1, ImpPlanAsset::E_TOO_MANY], $this->statusError($a->attachFile($post, $this->tmpFile("%PDF-1.4\n"), 'application/pdf', [
            'Kind' => 'pdf', 'Origin' => 'print', 'DesignId' => $big, 'DesignRev' => 1, 'PhotoIds' => [],
        ])));

        // Eight in the design plus five more from the browser: 13 in the union.
        $eight = $this->design($this->K, $this->Y, 1, array_slice($photos, 0, 8));
        $extra = array_slice($photos, 8, 5);
        $this->assertSame([1, ImpPlanAsset::E_TOO_MANY], $this->statusError($a->attachDesign($post, $eight, 1, 'Flyer', $extra)));
        $this->assertSame([1, ImpPlanAsset::E_TOO_MANY], $this->statusError($a->attachFile($post, $this->tmpFile("%PDF-1.4\n"), 'application/pdf', [
            'Kind' => 'pdf', 'Origin' => 'print', 'DesignId' => $eight, 'DesignRev' => 1, 'PhotoIds' => $extra,
        ])));
        $this->assertSame([], $this->assetRows($post), 'nothing stored');
        $this->assertSame('Words', $this->itemRow($post)['caption']);

        // Exactly twelve fits, and every credit is there.
        $ok = $a->attachDesign($post, $eight, 1, 'Flyer', array_slice($photos, 8, 4));
        $this->assertSame(0, $ok['Status'], (string) $ok['Error']);
        $credit = $this->assetRow($ok['AssetId'])['credit_line'];
        $this->assertCount(12, explode("\n", $credit));
        foreach (array_slice($photos, 0, 12) as $i => $unused) {
            $this->assertStringContainsString('Photo: Lens ' . ($i + 1) . "\n", $credit . "\n");
        }
    }

    // -----------------------------------------------------------------------
    // Credit correction
    // -----------------------------------------------------------------------

    public function testACreditCorrectionReachesUnpostedItemsAndDropsReadyToDraft(): void
    {
        $photo = $this->creditPhoto('Jo Smith');
        $twin = $this->creditPhoto('Jo Smith');                                                    // same photographer, not corrected
        $a = $this->assetAs($this->memberY);

        // A Ready post: shared caption, an Instagram override, a Facebook override already posted.
        $ready = $this->newPost('Spring War', 'See you there!', [$this->ig, $this->fb]);
        $this->setOverride($ready, $this->ig, 'Insta words');
        $this->setOverride($ready, $this->fb, 'FB words');
        $img = $a->attachFile($ready, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]]);
        $this->assertSame(0, $img['Status'], (string) $img['Error']);
        $this->assertSame(0, $this->itemAs($this->memberY)->setStatus($ready, 'ready')['Status']);
        $this->assertSame(0, $this->itemAs($this->posterY)->markChannel($ready, $this->fb, 'posted')['Status']);
        $this->assertSame('ready', $this->itemRow($ready)['status']);
        $fbBefore = $this->channelRow($ready, $this->fb)['caption_override'];
        $this->assertSame("FB words\nPhoto: Jo Smith", $fbBefore);

        // A Posted post: its caption is history.
        $posted = $this->newPost('Last week', 'Thanks all', [$this->ig]);
        $postedAsset = $a->attachFile($posted, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]])['AssetId'];
        $this->assertSame(0, $this->itemAs($this->posterY)->markChannel($posted, $this->ig, 'posted')['Status']);
        $this->assertSame('posted', $this->itemRow($posted)['status']);

        // A Draft post whose other image still carries "Photo: Jo Smith" (the twin).
        $shared = $this->newPost('Two images', 'Two shots', [$this->ig]);
        $a->attachFile($shared, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$photo]]);
        $a->attachFile($shared, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'PhotoIds' => [$twin]]);
        $this->assertSame("Two shots\nPhoto: Jo Smith", $this->itemRow($shared)['caption']);

        $v = (int) $this->itemRow($ready)['version'];
        $photos = new ImpPhoto();
        $photos->setActor($this->admin);
        $r = $photos->correctCredit($photo, 'Jo Smythe', 'Misspelled');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));

        // Ready: credit, caption and the unposted override swapped in place; the posted override kept; back to Draft.
        $this->assertSame('Photo: Jo Smythe', $this->assetRow($img['AssetId'])['credit_line']);
        $this->assertSame("See you there!\nPhoto: Jo Smythe", $this->itemRow($ready)['caption']);
        $this->assertSame("Insta words\nPhoto: Jo Smythe", $this->channelRow($ready, $this->ig)['caption_override']);
        $this->assertSame($fbBefore, $this->channelRow($ready, $this->fb)['caption_override']);
        $this->assertSame('draft', $this->itemRow($ready)['status']);
        $this->assertSame($v + 1, (int) $this->itemRow($ready)['version']);
        $log = $this->logDetail($ready, 'credit_corrected');
        $this->assertCount(1, $log);
        $this->assertSame(['photo_id' => $photo, 'from' => 'ready', 'to' => 'draft'], array_intersect_key($log[0], ['photo_id' => 0, 'from' => 0, 'to' => 0]));

        // Posted: the attachment row takes the new credit; caption and status stay.
        $this->assertSame('Photo: Jo Smythe', $this->assetRow($postedAsset)['credit_line']);
        $this->assertSame("Thanks all\nPhoto: Jo Smith", $this->itemRow($posted)['caption']);
        $this->assertSame('posted', $this->itemRow($posted)['status']);
        $this->assertSame([], $this->logDetail($posted, 'credit_corrected'));

        // Shared: the twin still needs "Photo: Jo Smith", so it stays and the new line joins it; a Draft stays Draft.
        $this->assertSame("Two shots\nPhoto: Jo Smith\nPhoto: Jo Smythe", $this->itemRow($shared)['caption']);
        $this->assertSame('draft', $this->itemRow($shared)['status']);
        $sharedLog = $this->logDetail($shared, 'credit_corrected');
        $this->assertCount(1, $sharedLog);
        $this->assertArrayNotHasKey('from', $sharedLog[0]);

        // Running the hook again changes nothing.
        $again = (new ImpPlanAsset())->onPhotoCredit($photo);
        $this->assertSame([0, 0, 0, 0], [$again['Status'], $again['Assets'], $again['Items'], $again['Reset']]);
        $this->assertCount(1, $this->logDetail($ready, 'credit_corrected'));
    }

    public function testCorrectCreditCallsTheSuiteHookOnlyAfterAWrite(): void
    {
        $seen = new ArrayObject();
        ImpSuite::setProviders(['planner' => new class ($seen) {
            public function __construct(public ArrayObject $s)
            {
            }

            public function suitePhotoCredit(int $id): void
            {
                $this->s[] = $id;
            }
        }, 'print' => null, 'press' => null, 'brand' => null]);
        $photo = $this->creditPhoto('Jo Smith');
        $photos = new ImpPhoto();
        $photos->setActor($this->admin);

        $this->assertSame(1, $photos->correctCredit($photo, '', 'Empty')['Status']);
        $this->assertSame(0, $photos->correctCredit($photo, 'Jo Smith', 'Same')['Status']);       // unchanged: no write
        $this->assertSame([], $seen->getArrayCopy());
        $this->assertSame(0, $photos->correctCredit($photo, 'Jo Smythe', 'Misspelled')['Status']);
        $this->assertSame([$photo], $seen->getArrayCopy());
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function newPost(string $title, string $caption, array $channels): int
    {
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'social', 'Title' => $title, 'Date' => gmdate('Y-m-d', time() + 7 * 86400),
            'Caption' => $caption, 'ChannelIds' => $channels,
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
    private function design(int $k, int $p, int $rev, array $photoIds): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_design
             (module, kingdom_id, park_id, name, job, product, layout, doc, rev, status, created_by, created_at, updated_by, updated_at)
             VALUES ('print', ?, ?, 'Credit test design', 'custom', 'letter', 'photo_hero', '{}', ?, 'active', ?, NOW(), ?, NOW())"
        )->execute([$k, $p, $rev, $this->memberY, $this->memberY]);
        $id = $this->designs[] = (int) $this->pdo->lastInsertId();
        foreach ($photoIds as $i => $photo) {
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'imp_design_photo (imp_design_id, imp_photo_id, slot) VALUES (?, ?, ?)')
                ->execute([$id, $photo, 'slot' . $i]);
        }
        return $id;
    }

    private function setOverride(int $itemId, int $channelId, string $caption): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_plan_item_channel SET caption_override = ? WHERE imp_plan_item_id = ? AND imp_plan_channel_id = ?')
            ->execute([$caption, $itemId, $channelId]);
    }

    /** @return array{0:int, 1:string} */
    private function statusError(array $r): array
    {
        return [(int) $r['Status'], (string) ($r['Error'] ?? '')];
    }

    private function tmpFile(string $bytes): string
    {
        $f = tempnam(sys_get_temp_dir(), 'impcredit');
        file_put_contents($f, $bytes);
        $this->planFx['tmp'][] = $f;
        return $f;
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

    private function member(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$k, $p, $uid]);
    }

    private function assetRow(int $assetId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_asset WHERE imp_plan_asset_id = ?');
        $st->execute([$assetId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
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

    /** @return list<array<string, mixed>> the decoded detail of each log row, oldest first */
    private function logDetail(int $itemId, string $action): array
    {
        $st = $this->pdo->prepare('SELECT detail FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'item' AND entity_id = ? AND action = ? ORDER BY imp_plan_log_id");
        $st->execute([$itemId, $action]);
        return array_map(static fn ($d): array => (array) json_decode((string) $d, true), $st->fetchAll(PDO::FETCH_COLUMN));
    }
}
