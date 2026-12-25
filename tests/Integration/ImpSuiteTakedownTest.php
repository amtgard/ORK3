<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPlan.php';
require_once DIR_UI . 'controller/controller.ImpPlan.php';

/** Thrown by the takedown probe instead of the bare 404. */
final class ImpSuiteTakedownNotFound extends RuntimeException
{
}

/** Thrown by the takedown probe instead of streaming the file. */
final class ImpSuiteTakedownSent extends RuntimeException
{
    public string $path;

    public function __construct(string $path)
    {
        parent::__construct('sent');
        $this->path = $path;
    }
}

/** Controller_ImpPlan whose byte route answers by throwing. */
final class ImpSuiteTakedownPlanProbe extends Controller_ImpPlan
{
    protected function notFound(): void
    {
        throw new ImpSuiteTakedownNotFound('404');
    }

    protected function sendFile(array $headers, string $path): void
    {
        throw new ImpSuiteTakedownSent($path);
    }
}

/**
 * One library photo taken down everywhere it is used (Task 88; spec §7.8,
 * §11 "Contract tests"): a saved Print Studio design, a Planner attachment on
 * a posted item, a Press Kit PDF published from the design and a public
 * Press Kit photo. Hiding withholds all four and tells the poster once;
 * reinstating frees all four and tells nobody; removing deletes the
 * published PDF and the attachment's file from disk. Real providers only.
 *
 * Org tree: kingdom K (IMP on). kOfficer manages K; memberK is a member at
 * K, uploads the photo and posts the plan item.
 */
final class ImpSuiteTakedownTest extends TestCase
{
    use ImpPrintFixture;
    use ImpPressFixture;
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $kOfficer = 0;
    private int $memberK = 0;

    private array $getBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->getBackup = $_GET;
        ImpSuite::setProviders(null);
        $this->K = $this->kingdom('sTdK');
        $this->Y = $this->park($this->K, 'sTdY');
        $this->impEnable($this->K);
        $this->kOfficer = $this->player('sTdKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('sTdMK', $this->Y, $this->K);
        $this->pressMember($this->K, 0, $this->memberK);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "notification WHERE mundane_id IN ({$m}) AND type LIKE 'imp%'");
        }
        // The Press Kit first: its cleanup reads the photo rows to delete their files.
        $this->pressCleanup();
        $this->printCleanup();
        $this->planCleanup();
        if (isset($this->pdo)) {
            $this->tearDownFixture();
        }
    }

    public function testOneHiddenPhotoIsWithheldEverywhereAndThePosterIsToldOnce(): void
    {
        foreach (['planner', 'print', 'press'] as $key) {
            $this->assertTrue(ImpSuite::shipped($key), $key . ' ships for real');
        }
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);

        // 1. A saved design that places it.
        $saved = $this->designAs($this->memberK)->save($this->K, 0, [
            'DesignId' => 0, 'Name' => 'Takedown flyer', 'Doc' => $this->docWith($photo), 'Rev' => 0, 'TemplateSourceId' => 0,
        ]);
        $this->assertSame(0, $saved['Status'], (string) $saved['Error']);
        $design = (int) $saved['DesignId'];
        $this->assertSame([], $this->designAs($this->memberK)->get($design, $this->K, 0)['Dropped']);

        // 2. A plan attachment made from it, on an item that has been posted.
        $chan = $this->planChannel($this->K, 0, 'instagram', 'Instagram @sTdK');
        $item = $this->itemAs($this->memberK)->create($this->K, 0, [
            'Type' => 'social', 'Title' => 'Takedown post', 'Date' => date('Y-m-d'), 'ChannelIds' => [$chan],
        ]);
        $this->assertSame(0, $item['Status'], (string) $item['Error']);
        $itemId = (int) $item['ItemId'];
        $att = $this->assetAs($this->memberK)->attachFile($itemId, $this->planJpeg(), 'image/jpeg', [
            'Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'ig_portrait', 'AltText' => 'alt', 'PhotoIds' => [$photo],
        ]);
        $this->assertSame(0, $att['Status'], (string) ($att['Error'] ?? ''));
        $assetId = (int) $att['AssetId'];
        $posted = $this->itemAs($this->memberK)->markChannel($itemId, $chan, 'posted');
        $this->assertSame(0, $posted['Status'], (string) ($posted['Error'] ?? ''));
        $this->assertSame('posted', $this->itemStatus($itemId));
        $assetPath = (string) $this->assetAs($this->memberK)->file($assetId, 'full')['Path'];
        $this->assertFileExists($assetPath);
        $this->assertSame($assetPath, $this->planFileServed($assetId));

        // 3. A Press Kit PDF published from the design.
        $pub = $this->pressAs($this->kOfficer)->publishFromDesign($this->K, 0, $design, (int) $saved['Rev'], [], [
            'Title' => 'Takedown flyer', 'Summary' => 's', 'Audience' => 'public',
        ], $this->pressPdf());
        $this->assertSame(0, $pub['Status'], (string) $pub['Error']);
        $pdfItem = (int) $pub['ItemId'];
        $public = new ImpPressPublic();
        $pdfPath = (string) $public->fileFor(0, $pdfItem)['Path'];
        $this->assertFileExists($pdfPath);

        // 4. A public Press Kit photo.
        $this->assertSame(0, (int) $this->consentAs($this->memberK)->set($photo, true)['Status']);
        $ph = $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'Shield wall.', 'public');
        $this->assertSame(0, (int) $ph['Status'], (string) $ph['Error']);
        $photoItem = (int) $ph['ItemId'];
        $this->assertNotNull($public->photoFor(0, $photoItem, 'web'));

        $notices = $this->planNotices($this->memberK);

        // Hide: a report that hides at once.
        $t = $this->takedownAs($this->memberK)->request($photo, 'minor', '');
        $this->assertSame(0, $t['Status'], (string) $t['Error']);
        $this->assertSame('hidden', $this->photoStatus($photo));

        $this->assertContains($photo, $this->designAs($this->memberK)->get($design, $this->K, 0)['Dropped'], 'the design drops it');
        $assets = $this->assetAs($this->memberK)->forItem($itemId);
        $this->assertTrue($assets[0]['Blocked'], 'the attachment is blocked');
        $this->assertNull($this->planFileServed($assetId), 'ImpPlan/file refuses');
        $this->assertNull($public->fileFor(0, $pdfItem), 'the published PDF is withheld');
        $this->assertFileExists($pdfPath, 'hiding never deletes the PDF');
        $this->assertNull($public->photoFor(0, $photoItem, 'web'), 'the press photo is withheld');
        $this->assertSame($notices + 1, $this->planNotices($this->memberK), 'the poster is told once');

        // Reinstate: all four are usable again, and nobody is told.
        $d = $this->takedownAs($this->kOfficer)->decide((int) $t['TakedownId'], 'reinstate', 'Checked: everyone is an adult.');
        $this->assertSame(0, $d['Status'], (string) $d['Error']);
        $this->assertSame('active', $this->photoStatus($photo));
        $this->assertSame([], $this->designAs($this->memberK)->get($design, $this->K, 0)['Dropped']);
        $this->assertFalse($this->assetAs($this->memberK)->forItem($itemId)[0]['Blocked']);
        $this->assertSame($assetPath, $this->planFileServed($assetId));
        $this->assertNotNull($public->fileFor(0, $pdfItem));
        $this->assertNotNull($public->photoFor(0, $photoItem, 'web'));
        $this->assertSame($notices + 1, $this->planNotices($this->memberK), 'no new notification on reinstate');

        // Remove: the published PDF's file and the attachment's file leave the disk.
        $r = $this->takedownAs($this->kOfficer)->direct($photo, 'inappropriate', 'Gone');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame('removed', $this->photoStatus($photo));
        $this->assertFileDoesNotExist($pdfPath, 'ImpPress::suitePhotoStatus deletes the published PDF');
        $this->assertFileDoesNotExist($assetPath, "the plan attachment's file is gone");
        $this->assertTrue($this->assetAs($this->memberK)->forItem($itemId)[0]['Gone']);
        $this->assertNull($this->planFileServed($assetId));
        $this->assertNull($public->fileFor(0, $pdfItem));
        $this->assertNull($public->photoFor(0, $photoItem, 'web'));
        $this->assertContains($photo, $this->designAs($this->memberK)->get($design, $this->K, 0)['Dropped']);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** The path ImpPlan/file would stream to the poster, or null when it answers 404. */
    private function planFileServed(int $assetId): ?string
    {
        $_GET = [];
        $c = (new ReflectionClass(ImpSuiteTakedownPlanProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $this->memberK];
        foreach (['Imp', 'ImpPlan'] as $name) {
            $model = 'Model_' . $name;
            $m = new $model();
            $m->session = (object) ['user_id' => $this->memberK];
            $c->$name = $m;
        }
        $c->data = [];
        try {
            $c->file($assetId . '.full');
        } catch (ImpSuiteTakedownNotFound $e) {
            return null;
        } catch (ImpSuiteTakedownSent $e) {
            return $e->path;
        }
        $this->fail('ImpPlan/file answered nothing.');
    }

    private function docWith(int $photo): array
    {
        return [
            'v' => 1, 'job' => 'recruit', 'layout' => 'photo_hero', 'product' => 'letter', 'orient' => 'portrait',
            'photos' => [['slot' => 'hero', 'id' => $photo, 'fx' => 0.5, 'fy' => 0.4, 'zoom' => 1]],
            'text' => ['title' => 'Come fight with us', 'tagline' => ''],
            'fill' => ['kind' => 'none', 'eventId' => 0, 'detailId' => 0],
        ];
    }

    private function planNotices(int $uid): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE mundane_id = {$uid} AND type = 'imp_plan'")->fetchColumn();
    }

    private function photoStatus(int $photo): string
    {
        return (string) $this->pdo->query('SELECT status FROM ' . DB_PREFIX . "imp_photo WHERE imp_photo_id = {$photo}")->fetchColumn();
    }

    private function itemStatus(int $itemId): string
    {
        return (string) $this->pdo->query('SELECT status FROM ' . DB_PREFIX . "imp_plan_item WHERE imp_plan_item_id = {$itemId}")->fetchColumn();
    }

    private function designAs(int $uid): ImpDesign
    {
        $d = new ImpDesign();
        $d->setActor($uid);
        return $d;
    }

    private function itemAs(int $uid): ImpPlanItem
    {
        $i = new ImpPlanItem();
        $i->setActor($uid);
        return $i;
    }

    private function assetAs(int $uid): ImpPlanAsset
    {
        $a = new ImpPlanAsset();
        $a->setActor($uid);
        return $a;
    }

    private function pressAs(int $uid): ImpPress
    {
        $p = new ImpPress();
        $p->setActor($uid);
        return $p;
    }

    private function consentAs(int $uid): ImpPressConsent
    {
        $c = new ImpPressConsent();
        $c->setActor($uid);
        return $c;
    }

    private function takedownAs(int $uid): ImpTakedown
    {
        $t = new ImpTakedown();
        $t->setActor($uid);
        return $t;
    }
}
