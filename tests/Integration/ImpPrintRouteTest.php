<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPrint.php';
require_once DIR_UI . 'controller/controller.ImpPrint.php';
require_once DIR_UI . 'controller/controller.ImpPrintAjax.php';

/** Thrown by the Print Ajax probe instead of printing and exiting. */
final class ImpPrintRouteJsonOut extends RuntimeException
{
    public array $payload;

    public function __construct(array $payload)
    {
        parent::__construct('jsonOut');
        $this->payload = $payload;
    }
}

/** Controller_ImpPrintAjax whose answer is thrown, so an action can be called in a test. */
final class ImpPrintRouteAjaxProbe extends Controller_ImpPrintAjax
{
    protected function jsonOut(array $data): void
    {
        throw new ImpPrintRouteJsonOut($data);
    }
}

/**
 * Print Studio's own model and controllers (Task 40): the closed
 * Model_ImpPrint, the gated index and designs pages (format read before
 * product, unknown job/product dropped), and the ImpPrintAjax actions with
 * their lowercase payloads. Controllers are built without their constructor
 * (it needs a full request). Print is made "shipped" through the provider
 * seam with a subclass of ImpPrint declaring SUITE_PAGES make + designs.
 *
 * Org tree: kingdom K (IMP on) with park Y. yOfficer manages Y, memberY is a
 * member at (K,Y), stranger has no role.
 */
final class ImpPrintRouteTest extends TestCase
{
    use ImpPrintFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $yOfficer = 0;

    private int $memberY = 0;

    private int $stranger = 0;

    private array $getBackup = [];

    private array $postBackup = [];

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $this->postBackup = $_POST;
        $_GET = [];
        $_POST = [];

        $this->K = $this->kingdom('prRtK');
        $this->Y = $this->park($this->K, 'prRtY');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('prRtYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('prRtMY', $this->Y, $this->K);
        $this->printMember($this->K, $this->Y, $this->memberY);
        $this->stranger = $this->player('prRtS', $this->Y, $this->K);

        $print = new class () extends ImpPrint {
            public const SUITE_PAGES = [
                'make'    => ['label' => 'Make', 'icon' => 'fa-print', 'route' => 'ImpPrint/index'],
                'designs' => ['label' => 'Designs', 'icon' => 'fa-folder-open', 'route' => 'ImpPrint/designs'],
            ];
        };
        ImpSuite::setProviders(['print' => $print, 'brand' => null, 'planner' => null, 'press' => null]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $_POST = $this->postBackup;
        foreach ($this->tmpFiles as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        if (isset($this->pdo)) {
            $ids = implode(',', array_map('intval', [$this->yOfficer, $this->memberY]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$ids})");
        }
        $this->printCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function impModelAs(int $uid): Model_Imp
    {
        $m = new Model_Imp();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function printModelAs(int $uid): Model_ImpPrint
    {
        $m = new Model_ImpPrint();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function printPageAs(int $uid, array $get = []): Controller_ImpPrint
    {
        $_GET = $get;
        $c = (new ReflectionClass(Controller_ImpPrint::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $c->ImpPrint = $this->printModelAs($uid);
        $c->data = [];
        return $c;
    }

    private function ajaxAs(int $uid, array $post = []): ImpPrintRouteAjaxProbe
    {
        $_POST = $post;
        $c = (new ReflectionClass(ImpPrintRouteAjaxProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $c->ImpPrint = $this->printModelAs($uid);
        $c->data = [];
        return $c;
    }

    private function reply(ImpPrintRouteAjaxProbe $c, string $action): array
    {
        try {
            $c->$action();
        } catch (ImpPrintRouteJsonOut $e) {
            return $e->payload;
        }
        $this->fail($action . ' answered nothing.');
    }

    private function doc(?int $photo = null): array
    {
        return [
            'v' => 1,
            'job' => 'recruit',
            'layout' => 'photo_hero',
            'product' => 'letter',
            'orient' => 'portrait',
            'photos' => $photo === null ? [] : [['slot' => 'hero', 'id' => $photo, 'fx' => 0.5, 'fy' => 0.4, 'zoom' => 1]],
            'text' => ['title' => 'Come fight with us', 'tagline' => ''],
            'fill' => ['kind' => 'none', 'eventId' => 0, 'detailId' => 0],
        ];
    }

    private function saveDesign(int $uid, string $name = 'Spring flyer', ?int $photo = null): array
    {
        $r = $this->printModelAs($uid)->design_save($this->K, $this->Y, ['DesignId' => 0, 'Name' => $name, 'Doc' => $this->doc($photo), 'Rev' => 0]);
        $this->assertSame(0, (int) $r['Status'], (string) ($r['Error'] ?? ''));
        return $r;
    }

    private function makePhoto(int $uploader, bool $creditRequired = true): int
    {
        $gd = imagecreatetruecolor(24, 16);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 40, 90, 160));
        $f = tempnam(sys_get_temp_dir(), 'impprt');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->tmpFiles[] = $f;
        $photos = new ImpPhoto();
        $photos->setActor($uploader);
        $r = $photos->create($this->K, $this->Y, [
            'Title' => 'Route fixture photo',
            'Description' => '',
            'CreditRequired' => $creditRequired,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Route Lens',
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $f, 'image/jpeg');
        $this->assertSame(0, (int) $r['Status'], 'makePhoto: ' . (string) ($r['Error'] ?? ''));
        return (int) $r['PhotoId'];
    }

    // -----------------------------------------------------------------------
    // Model
    // -----------------------------------------------------------------------

    public function testModelIsClosed(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->printModelAs($this->yOfficer)->suiteParkRows($this->Y, $this->K);
    }

    public function testModelSaveConflictShape(): void
    {
        $m = $this->printModelAs($this->memberY);
        $first = $this->saveDesign($this->memberY);
        $id = (int) $first['DesignId'];
        $ok = $m->design_save($this->K, $this->Y, ['DesignId' => $id, 'Name' => 'Spring flyer', 'Doc' => $this->doc(), 'Rev' => 1]);
        $this->assertSame(0, (int) $ok['Status']);
        $stale = $m->design_save($this->K, $this->Y, ['DesignId' => $id, 'Name' => 'Spring flyer', 'Doc' => $this->doc(), 'Rev' => 1]);
        $this->assertSame(1, $stale['Status']);
        $this->assertTrue($stale['Conflict']);
        $this->assertSame(2, $stale['Rev']);
    }

    public function testModelReadsAndSummaryCarryRev(): void
    {
        $m = $this->printModelAs($this->memberY);
        $id = (int) $this->saveDesign($this->memberY)['DesignId'];
        $sum = $m->design_summary($id, $this->K, $this->Y);
        $this->assertSame(1, $sum['Rev']);
        $this->assertSame('ImpPrint/index/p' . $this->Y . '&design=' . $id, $sum['Route']);
        $this->assertNull($this->printModelAs($this->stranger)->design_summary($id, $this->K, $this->Y));
        $this->assertSame([$id], array_column($m->design_list($this->K, $this->Y)['Designs'], 'DesignId'));
        $this->assertSame('Spring flyer', $m->design_get($id, $this->K, $this->Y)['Design']['Name']);

        $env = $m->print_qr_env();
        $this->assertSame(['PublicHost', 'IsTestServer'], array_keys($env));
        $this->assertSame((string) parse_url(ImpPrintQr::publicBase(), PHP_URL_HOST), $env['PublicHost']);
        $this->assertSame(ImpPrintQr::isTestServer(), $env['IsTestServer']);

        $this->assertSame(0, (int) $m->print_events($this->K, $this->Y)['Status']);
        $this->assertSame(0, (int) $m->print_park($this->K, $this->Y)['Status']);
        $this->assertSame(3, (int) $this->printModelAs($this->stranger)->print_events($this->K, $this->Y)['Status']);
        $qr = $m->print_qr($this->K, $this->Y, ['kind' => 'scope']);
        $this->assertSame(0, (int) $qr['Status'], (string) ($qr['Error'] ?? ''));
    }

    // -----------------------------------------------------------------------
    // Pages
    // -----------------------------------------------------------------------

    public function testPageHelpersAreProtected(): void
    {
        foreach (['impBoot', 'impGate', 'impLanding', 'impContext', 'impDeny', 'impUid'] as $m) {
            $this->assertTrue((new ReflectionMethod(Controller_ImpPrint::class, $m))->isProtected(), $m);
        }
        foreach (['jsonOut', 'requireLogin', 'requireCsrf', 'requireScope', 'fail', 'ok'] as $m) {
            $this->assertTrue((new ReflectionMethod(Controller_ImpPrintAjax::class, $m))->isProtected(), $m);
        }
    }

    public function testIndexGatesAndReadsFormatBeforeProduct(): void
    {
        $c = $this->printPageAs($this->memberY, ['format' => 'a5', 'product' => 'letter', 'job' => 'recruit', 'event' => '55']);
        $c->index('p' . $this->Y);
        $this->assertStringEndsWith('ImpPrint_index.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertSame(['print', 'make'], [$c->data['ImpShell']['Module']['key'], $c->data['ImpShell']['Page']]);
        $this->assertSame('a5', $c->data['Print']['Open']['product']);
        $this->assertSame('recruit', $c->data['Print']['Open']['job']);
        $this->assertSame(55, $c->data['Print']['Open']['event']);
        $this->assertSame('p' . $this->Y, $c->data['Print']['Token']);
        $this->assertSame('park', $c->data['Print']['Level']);
        $this->assertSame(ImpPrint::JOBS, $c->data['Print']['Jobs']);
        $this->assertSame(ImpPrint::PRODUCTS, $c->data['Print']['Products']);
        $this->assertSame(ImpPrint::LAYOUTS, $c->data['Print']['Layouts']);
        $this->assertSame(['PublicHost', 'IsTestServer'], array_keys($c->data['Print']['QrEnv']));
        $this->assertSame(['Rank', 'Name'], array_keys($c->data['Print']['Wordmark']));
        $this->assertSame(
            ['design', 'template', 'job', 'event', 'detail', 'photo', 'product', 'occ', 'from'],
            array_keys($c->data['Print']['Open'])
        );
        $this->assertArrayHasKey('ImpContext', $c->data);

        $p = $this->printPageAs($this->memberY, ['product' => 'tabloid']);
        $p->index('p' . $this->Y);
        $this->assertSame('tabloid', $p->data['Print']['Open']['product']);
    }

    public function testUnknownJobAndProductAreDropped(): void
    {
        $c = $this->printPageAs($this->memberY, ['job' => 'x', 'format' => 'poster', 'product' => 'letter', 'from' => 'elsewhere', 'design' => 'abc']);
        $c->index('p' . $this->Y);
        $this->assertSame('', $c->data['Print']['Open']['job']);
        $this->assertSame('', $c->data['Print']['Open']['product']);
        $this->assertSame('', $c->data['Print']['Open']['from']);
        $this->assertSame(0, $c->data['Print']['Open']['design']);

        $s = $this->printPageAs($this->memberY, ['from' => 'studio', 'job' => ['recruit']]);
        $s->index('p' . $this->Y);
        $this->assertSame('studio', $s->data['Print']['Open']['from']);
        $this->assertSame('', $s->data['Print']['Open']['job']);
    }

    public function testAStrangerIsRefused(): void
    {
        $c = $this->printPageAs($this->stranger);
        $c->index('p' . $this->Y);
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $c->template);
        $this->assertArrayNotHasKey('Print', $c->data);

        $d = $this->printPageAs($this->stranger);
        $d->designs('p' . $this->Y);
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $d->template);
        $this->assertArrayNotHasKey('Designs', $d->data);
    }

    public function testDesignsPageListsTheScopesDesigns(): void
    {
        $id = (int) $this->saveDesign($this->memberY)['DesignId'];
        $c = $this->printPageAs($this->memberY);
        $c->designs('p' . $this->Y);
        $this->assertStringEndsWith('ImpPrint_designs.tpl', (string) $c->template);
        $this->assertSame(['print', 'designs'], [$c->data['ImpShell']['Module']['key'], $c->data['ImpShell']['Page']]);
        $this->assertSame([$id], array_column($c->data['Designs'], 'DesignId'));
    }

    // -----------------------------------------------------------------------
    // Ajax
    // -----------------------------------------------------------------------

    public function testEventsAndEvent(): void
    {
        [$eventId, $detailId] = $this->printEvent(['kingdom' => $this->K, 'park' => $this->Y, 'name' => 'Spring War', 'price' => 15, 'city' => 'Ambient']);
        $scope = 'p' . $this->Y;
        $r = $this->reply($this->ajaxAs($this->memberY, ['scope' => $scope]), 'events');
        $this->assertSame(0, $r['status'], (string) ($r['error'] ?? ''));
        $this->assertSame(['id', 'detail_id', 'name', 'start', 'end', 'draft', 'place'], array_keys($r['events'][0]));
        $this->assertSame($eventId, $r['events'][0]['id']);
        $this->assertSame($detailId, $r['events'][0]['detail_id']);

        $e = $this->reply($this->ajaxAs($this->memberY, ['scope' => $scope, 'event_id' => (string) $eventId, 'detail_id' => (string) $detailId]), 'event');
        $this->assertSame(0, $e['status'], (string) ($e['error'] ?? ''));
        $this->assertSame('Spring War', $e['event']['name']);
        $this->assertSame(15.0, $e['event']['fee']);
        $this->assertSame('Ambient', $e['event']['place']['city']);
        $this->assertArrayHasKey('line', $e['event']['host']);
        $this->assertArrayHasKey('qr_url', $e['event']);
        $this->assertArrayHasKey('snapshot', $e['event']);

        $this->assertSame(1, $this->reply($this->ajaxAs($this->memberY, ['scope' => $scope, 'event_id' => '0']), 'event')['status']);
        $this->assertSame(3, $this->reply($this->ajaxAs($this->stranger, ['scope' => $scope]), 'events')['status']);
        $this->assertSame(5, $this->reply($this->ajaxAs(0, ['scope' => $scope]), 'events')['status']);
    }

    public function testParkAnswersDays(): void
    {
        $this->printParkDay($this->Y, ['week_day' => 'Sunday', 'time' => '12:00:00']);
        $r = $this->reply($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y]), 'park');
        $this->assertSame(0, $r['status'], (string) ($r['error'] ?? ''));
        $this->assertSame($this->Y, $r['park']['id']);
        $this->assertSame('Sunday', $r['park']['days'][0]['week_day']);
        $this->assertSame('12:00', $r['park']['days'][0]['time']);
        $this->assertArrayHasKey('ork_url', $r['park']);
    }

    public function testPhotosAreActiveAndVisibleWithPrintFields(): void
    {
        $photo = $this->makePhoto($this->memberY);
        $hidden = $this->makePhoto($this->memberY, false);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = ?")->execute([$hidden]);
        $r = $this->reply($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y, 'per' => '500']), 'photos');
        $this->assertSame(0, $r['status'], (string) ($r['error'] ?? ''));
        $this->assertSame(100, $r['per']);
        $this->assertSame([$photo], array_column($r['photos'], 'id'));
        $ph = $r['photos'][0];
        foreach (['id', 'title', 'credit', 'credit_required', 'w', 'h', 'focal_x', 'focal_y', 'thumb'] as $key) {
            $this->assertArrayHasKey($key, $ph);
        }
        $this->assertSame('Route Lens', $ph['credit']);
        $this->assertTrue($ph['credit_required']);
        $this->assertStringEndsWith('Imp/file/' . $photo . '.thumb', $ph['thumb']);
        $this->assertSame(1, $r['total']);
    }

    public function testQr(): void
    {
        $r = $this->reply($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y, 'target' => json_encode(['kind' => 'scope'])]), 'qr');
        $this->assertSame(0, $r['status'], (string) ($r['error'] ?? ''));
        $this->assertSame('scope', $r['qr']['kind']);
        $this->assertSame(count($r['qr']['matrix']['q']['rows']), $r['qr']['matrix']['q']['n']);
        $this->assertArrayHasKey('m', $r['qr']['matrix']);
        $this->assertIsArray($r['qr']['warnings']);
        foreach ($r['qr']['warnings'] as $w) {
            $this->assertSame(['code', 'message'], array_keys($w));
        }

        $bad = $this->reply($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y, 'target' => json_encode(['kind' => 'nope'])]), 'qr');
        $this->assertSame(1, $bad['status']);
    }

    public function testSaveGetListAndConflict(): void
    {
        $scope = 'p' . $this->Y;
        $r = $this->reply($this->ajaxAs($this->memberY, [
            'scope' => $scope, 'design_id' => '0', 'name' => 'Spring flyer', 'doc' => json_encode($this->doc()), 'rev' => '0',
        ]), 'save');
        $this->assertSame(0, $r['status'], (string) ($r['error'] ?? ''));
        $this->assertSame(['status', 'design_id', 'rev', 'dropped', 'updated_at'], array_keys($r));
        $id = $r['design_id'];
        $this->assertSame(1, $r['rev']);

        $again = $this->reply($this->ajaxAs($this->memberY, [
            'scope' => $scope, 'design_id' => (string) $id, 'name' => 'Spring flyer', 'doc' => json_encode($this->doc()), 'rev' => '1',
        ]), 'save');
        $this->assertSame(2, $again['rev']);

        $stale = $this->reply($this->ajaxAs($this->yOfficer, [
            'scope' => $scope, 'design_id' => (string) $id, 'name' => 'Mine', 'doc' => json_encode($this->doc()), 'rev' => '1',
        ]), 'save');
        $this->assertSame(1, $stale['status']);
        $this->assertTrue($stale['conflict']);
        $this->assertSame(2, $stale['rev']);
        $this->assertStringContainsString('saved this design', $stale['error']);

        $big = $this->reply($this->ajaxAs($this->memberY, [
            'scope' => $scope, 'design_id' => '0', 'name' => 'Big', 'doc' => str_repeat(' ', 65536), 'rev' => '0',
        ]), 'save');
        $this->assertSame(1, $big['status']);

        $g = $this->reply($this->ajaxAs($this->memberY, ['scope' => $scope, 'design_id' => (string) $id]), 'get');
        $this->assertSame(0, $g['status'], (string) ($g['error'] ?? ''));
        $this->assertSame($id, $g['design']['id']);
        $this->assertSame(2, $g['design']['rev']);
        $this->assertSame($scope, $g['design']['scope']);
        $this->assertFalse($g['design']['is_copy']);
        $this->assertSame(['save', 'rename', 'delete', 'template'], array_keys($g['design']['can']));
        $this->assertSame('Come fight with us', $g['doc']['text']['title']);
        $this->assertSame('{}', json_encode($g['photos']));
        $this->assertNull($g['event']);
        $this->assertFalse($g['event_gone']);
        $this->assertSame([], $g['event_changes']);

        $l = $this->reply($this->ajaxAs($this->memberY, ['scope' => $scope]), 'list');
        $this->assertSame(0, $l['status']);
        $this->assertSame($id, $l['designs'][0]['id']);
        $this->assertSame(['rename', 'delete', 'template'], array_keys($l['designs'][0]['can']));
        $this->assertTrue($l['designs'][0]['can']['rename']);
        $this->assertFalse($l['designs'][0]['can']['template']);
    }

    public function testGetPhotosAreKeyedById(): void
    {
        $photo = $this->makePhoto($this->memberY);
        $id = (int) $this->saveDesign($this->memberY, 'With photo', $photo)['DesignId'];
        $g = $this->reply($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y, 'design_id' => (string) $id]), 'get');
        $this->assertSame(0, $g['status'], (string) ($g['error'] ?? ''));
        $this->assertArrayHasKey((string) $photo, json_decode(json_encode($g['photos']), true));
        $this->assertSame([], $g['dropped']);
    }

    public function testRenameDeleteAndDuplicate(): void
    {
        $id = (int) $this->saveDesign($this->memberY)['DesignId'];
        $scope = 'p' . $this->Y;

        $this->assertSame(3, $this->reply($this->ajaxAs($this->stranger, ['design_id' => (string) $id, 'name' => 'Nope']), 'rename')['status']);
        $r = $this->reply($this->ajaxAs($this->memberY, ['design_id' => (string) $id, 'name' => 'Autumn flyer']), 'rename');
        $this->assertSame(['status' => 0, 'name' => 'Autumn flyer'], $r);

        $d = $this->reply($this->ajaxAs($this->memberY, ['scope' => $scope, 'design_id' => (string) $id]), 'duplicate');
        $this->assertSame(0, $d['status'], (string) ($d['error'] ?? ''));
        $this->assertGreaterThan($id, $d['design_id']);
        $this->assertNull($d['next']);

        $del = $this->reply($this->ajaxAs($this->memberY, ['design_id' => (string) $id]), 'delete');
        $this->assertSame(['status' => 0], $del);
        $this->assertSame(1, $this->reply($this->ajaxAs($this->memberY, ['scope' => $scope, 'design_id' => (string) $id]), 'get')['status']);
    }
}
