<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpBrand.php';
require_once DIR_UI . 'controller/controller.ImpBrand.php';
require_once DIR_UI . 'controller/controller.ImpBrandAjax.php';

/** Thrown by the Brand Ajax probe instead of printing and exiting. */
final class ImpBrandRouteJsonOut extends RuntimeException
{
    public array $payload;

    public function __construct(array $payload)
    {
        parent::__construct('jsonOut');
        $this->payload = $payload;
    }
}

/** Controller_ImpBrandAjax whose answer is thrown, so an action can be called in a test. */
final class ImpBrandRouteAjaxProbe extends Controller_ImpBrandAjax
{
    protected function jsonOut(array $data): void
    {
        throw new ImpBrandRouteJsonOut($data);
    }
}

/**
 * Brand's own model and controllers (Task 19): the closed Model_ImpBrand,
 * the gated index page, the public page (404 until its switch is on), the
 * sheet QR from the shared matrix, file paths of removed marks, and the
 * ImpBrandAjax actions. Controllers are built without their constructor (it
 * needs a full request). Brand is made "shipped" through the provider seam
 * with a subclass declaring SUITE_PAGES; the other providers are forced off.
 *
 * Org tree: kingdom K (IMP on) with park Y. yOfficer manages Y, memberY is a
 * member at (K,Y), stranger has no role.
 */
final class ImpBrandRouteTest extends TestCase
{
    use ImpBrandFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $yOfficer = 0;

    private int $memberY = 0;

    private int $stranger = 0;

    private array $getBackup = [];

    private array $postBackup = [];

    private array $filesBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $this->postBackup = $_POST;
        $this->filesBackup = $_FILES;
        $_GET = [];
        $_POST = [];
        $_FILES = [];

        $this->K = $this->kingdom('brRtK');
        $this->Y = $this->park($this->K, 'brRtY');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('brRtYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('brRtMY', $this->Y, $this->K);
        $this->stranger = $this->player('brRtS', $this->Y, $this->K);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                             VALUES (?, ?, ?, 'member', 0, NOW())")->execute([$this->K, $this->Y, $this->memberY]);

        $brand = new class () extends ImpBrand {
            public const SUITE_PAGES = ['main' => ['label' => 'Brand', 'icon' => 'fa-palette', 'route' => 'ImpBrand/index']];
        };
        ImpSuite::setProviders(['brand' => $brand, 'planner' => null, 'print' => null, 'press' => null]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $_POST = $this->postBackup;
        $_FILES = $this->filesBackup;
        http_response_code(200);
        if (isset($this->pdo)) {
            $ids = implode(',', array_map('intval', [$this->yOfficer, $this->memberY]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$ids})");
        }
        $this->impBrandCleanup();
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

    private function brandModelAs(int $uid): Model_ImpBrand
    {
        $m = new Model_ImpBrand();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function brandPageAs(int $uid): Controller_ImpBrand
    {
        $c = (new ReflectionClass(Controller_ImpBrand::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $c->ImpBrand = $this->brandModelAs($uid);
        $c->data = [];
        return $c;
    }

    private function ajaxAs(int $uid, array $post = []): ImpBrandRouteAjaxProbe
    {
        $_POST = $post;
        $c = (new ReflectionClass(ImpBrandRouteAjaxProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $c->ImpBrand = $this->brandModelAs($uid);
        $c->data = [];
        return $c;
    }

    private function answer(ImpBrandRouteAjaxProbe $c, string $action): array
    {
        try {
            $c->$action();
        } catch (ImpBrandRouteJsonOut $e) {
            return $e->payload;
        }
        $this->fail($action . ' answered nothing.');
    }

    private function lib(int $uid): ImpBrand
    {
        $b = new ImpBrand();
        $b->setActor($uid);
        return $b;
    }

    // -----------------------------------------------------------------------
    // Model
    // -----------------------------------------------------------------------

    public function testModelIsClosedToLibOnlyMethods(): void
    {
        $m = $this->brandModelAs($this->yOfficer);
        $this->assertFalse(method_exists($m, 'brand_press_view'));
        $this->assertFalse(method_exists($m, 'brand_own_facts'));
        $this->expectException(BadMethodCallException::class);
        $m->pressView($this->K, $this->Y);
    }

    public function testResolveAcceptsOnlyMemberAndPublicAudiences(): void
    {
        $m = $this->brandModelAs($this->memberY);
        $this->assertSame(0, (int) $m->brand_resolve($this->K, $this->Y)['Status']);
        $this->assertSame(1, (int) $m->brand_resolve($this->K, $this->Y, 'press')['Status']);
        $this->assertSame(3, (int) $this->brandModelAs($this->stranger)->brand_resolve($this->K, $this->Y)['Status']);
    }

    public function testModelSheetQrUsesTheSharedMatrix(): void
    {
        $qr = $this->brandModelAs($this->yOfficer)->brand_sheet_qr($this->K, $this->Y);
        $this->assertIsArray($qr);
        $this->assertSame(count($qr['rows']), $qr['size']);
        $this->assertSame(ImpPrintQr::matrixEnvelope(ImpPrintQr::scopeUrl($this->K, $this->Y))['Rows'], $qr['rows']);

        $this->lib($this->yOfficer)->setPublic($this->K, $this->Y, true, false);
        $on = $this->brandModelAs($this->yOfficer)->brand_sheet_qr($this->K, $this->Y);
        $url = ImpSuite::publicUrl('ImpBrand/public/p' . $this->Y);
        $this->assertSame(ImpPrintQr::matrixEnvelope($url)['Rows'], $on['rows']);
    }

    public function testFilePathIsNullForARemovedMark(): void
    {
        $markId = $this->brandMark($this->K, $this->Y, ['name' => 'Shield'], [['version' => 'full', 'ext' => 'png', 'src' => $this->tinyPng(true)]]);
        $fileId = (int) $this->pdo->query('SELECT imp_brand_mark_file_id FROM ' . DB_PREFIX . "imp_brand_mark_file WHERE imp_brand_mark_id = {$markId}")->fetchColumn();
        $m = $this->brandModelAs($this->yOfficer);
        $path = $m->brand_file_path($fileId, 'master');
        $this->assertIsString($path);
        $this->assertFileExists($path);
        $this->assertNull($m->brand_file_path($fileId, 'huge'));
        $this->assertTrue($m->brand_can_serve_file($this->memberY, $fileId));
        $this->assertFalse($m->brand_can_serve_file(0, $fileId));

        $this->assertSame(0, (int) $m->brand_mark_remove($this->K, $this->Y, $markId)['Status']);
        $this->assertNull($m->brand_file_path($fileId, 'master'));
        $this->assertFalse($m->brand_can_serve_file($this->memberY, $fileId));
    }

    public function testStaticReadsPassThrough(): void
    {
        $m = $this->brandModelAs($this->memberY);
        $this->assertSame(ImpBrand::STARTER_RULES, $m->brand_starter_rules());
        $this->assertSame(ImpBrandMedia::sizeError(), $m->brand_mark_size_error());
        $this->assertSame(['On' => false, 'Listed' => false, 'Url' => ''], $m->brand_public_state($this->K, $this->Y));
        $this->assertFalse($m->brand_has_own($this->K, $this->Y));
    }

    // -----------------------------------------------------------------------
    // Pages
    // -----------------------------------------------------------------------

    public function testPageHelpersAreProtected(): void
    {
        foreach (['impBoot', 'impGate', 'impLanding', 'impContext', 'impDeny', 'impUid'] as $m) {
            $this->assertTrue((new ReflectionMethod(Controller_ImpBrand::class, $m))->isProtected(), $m);
        }
        foreach (['jsonOut', 'requireLogin', 'requireCsrf', 'requireScope', 'fail', 'ok'] as $m) {
            $this->assertTrue((new ReflectionMethod(Controller_ImpBrandAjax::class, $m))->isProtected(), $m);
        }
    }

    public function testIndexSetsTheBrandAndOwnOnlyForManagers(): void
    {
        $c = $this->brandPageAs($this->memberY);
        $c->index('p' . $this->Y);
        $this->assertStringEndsWith('ImpBrand_index.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertSame(1, $c->data['Brand']['v']);
        $this->assertNull($c->data['BrandOwn']);
        $this->assertNull($c->data['BrandAboutDraft']);
        $this->assertSame([], $c->data['BrandStarterRules']);
        $this->assertSame(count($c->data['BrandQr']['rows']), $c->data['BrandQr']['size']);
        $this->assertSame(['brand', 'main'], [$c->data['ImpShell']['Module']['key'], $c->data['ImpShell']['Page']]);

        $m = $this->brandPageAs($this->yOfficer);
        $m->index('p' . $this->Y);
        $this->assertIsArray($m->data['BrandOwn']);
        $this->assertArrayHasKey('marks', $m->data['BrandOwn']);
        $this->assertIsArray($m->data['BrandAboutDraft']);
        $this->assertNotSame('', $m->data['BrandAboutDraft']['base']);
        $this->assertArrayHasKey('loaner', $m->data['BrandAboutDraft']);
    }

    public function testIndexRefusesAStranger(): void
    {
        $c = $this->brandPageAs($this->stranger);
        $c->index('p' . $this->Y);
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $c->template);
        $this->assertArrayNotHasKey('Brand', $c->data);
    }

    public function testPublicPageIsUnavailableUntilTheSwitchIsOn(): void
    {
        $c = $this->brandPageAs(0);
        $c->public('p' . $this->Y);
        $this->assertStringEndsWith('ImpBrand_public.tpl', (string) $c->template);
        $this->assertTrue($c->data['BrandUnavailable']);
        $this->assertSame(404, http_response_code());
        $this->assertArrayNotHasKey('BrandPublic', $c->data);

        http_response_code(200);
        $bad = $this->brandPageAs(0);
        $bad->public('p999999999');
        $this->assertTrue($bad->data['BrandUnavailable']);
        $this->assertSame(404, http_response_code());

        http_response_code(200);
        $this->lib($this->yOfficer)->setPublic($this->K, $this->Y, true, false);
        $on = $this->brandPageAs(0);
        $on->public('p' . $this->Y);
        $this->assertSame(200, http_response_code());
        $this->assertFalse($on->data['BrandUnavailable']);
        $this->assertSame(1, $on->data['BrandPublic']['v']);
        $this->assertNull($on->data['BrandPublic']['lastChange']);
        $this->assertStringNotContainsString('T11SHARE brRtYO', json_encode($on->data['BrandPublic']));
        $this->assertSame(count($on->data['BrandQr']['rows']), $on->data['BrandQr']['size']);
        $this->assertSame('', $on->data['PressRoute']);
        $og = $on->data['og'];
        $this->assertStringEndsWith(' — Brand guide', $og['title']);
        $this->assertStringContainsString('ImpBrand/public/p' . $this->Y, $og['url']);
        $this->assertNotSame('', $og['description']);
        $this->assertStringStartsWith('http', $og['image'] ?? 'http');
        $this->assertTrue($on->data['page_title_verbatim']);
        $this->assertTrue($on->data['no_index']);
    }

    // -----------------------------------------------------------------------
    // Ajax
    // -----------------------------------------------------------------------

    public function testGetAnswersTheBrandOrUnchanged(): void
    {
        $scope = 'p' . $this->Y;
        $r = $this->answer($this->ajaxAs($this->memberY, ['scope' => $scope]), 'get');
        $this->assertSame(0, $r['status']);
        $etag = $r['brand']['etag'];
        $same = $this->answer($this->ajaxAs($this->memberY, ['scope' => $scope, 'etag' => $etag]), 'get');
        $this->assertSame(['status' => 0, 'changed' => false, 'etag' => $etag], $same);
        $diff = $this->answer($this->ajaxAs($this->memberY, ['scope' => $scope, 'etag' => 'b-stale']), 'get');
        $this->assertTrue($diff['changed']);
        $this->assertSame(1, $diff['brand']['v']);

        $this->assertSame(3, $this->answer($this->ajaxAs($this->stranger, ['scope' => $scope]), 'get')['status']);
        $this->assertSame(5, $this->answer($this->ajaxAs(0, ['scope' => $scope]), 'get')['status']);
    }

    public function testSaveNeedsAManagerAndAnswersBrandAndOwn(): void
    {
        $scope = 'p' . $this->Y;
        $denied = $this->answer($this->ajaxAs($this->memberY, ['scope' => $scope, 'element' => 'short_name', 'value' => 'Ambient']), 'save');
        $this->assertSame(3, $denied['status']);

        $r = $this->answer($this->ajaxAs($this->yOfficer, ['scope' => $scope, 'element' => 'short_name', 'value' => 'Ambient']), 'save');
        $this->assertSame(0, $r['status'], (string) ($r['error'] ?? ''));
        $this->assertSame('Ambient', $r['own']['shortName']);
        $this->assertSame('Ambient', $r['brand']['scope']['shortName']);
        $this->assertIsString($r['saved']);

        $h = $this->answer($this->ajaxAs($this->yOfficer, ['scope' => $scope, 'element' => 'hashtags', 'value' => json_encode([['tag' => 'amtgard']])]), 'save');
        $this->assertSame(0, $h['status'], (string) ($h['error'] ?? ''));
        $this->assertSame('amtgard', $h['own']['hashtags'][0]['tag']);

        $log = $this->answer($this->ajaxAs($this->yOfficer, ['scope' => $scope]), 'log');
        $this->assertSame(0, $log['status']);
        $this->assertCount(2, $log['entries']);
    }

    public function testPublicSwitchAnswersStateBrandAndOwn(): void
    {
        $r = $this->answer($this->ajaxAs($this->yOfficer, ['scope' => 'p' . $this->Y, 'on' => '1', 'listed' => '1']), 'public');
        $this->assertSame(0, $r['status'], (string) ($r['error'] ?? ''));
        $this->assertTrue($r['public']['on']);
        $this->assertTrue($r['public']['listed']);
        $this->assertStringContainsString('ImpBrand/public/p' . $this->Y, $r['public']['url']);
        $this->assertTrue($r['own']['public']['on']);
        $this->assertTrue($r['brand']['public']['on']);
    }

    public function testMarkUploadWithoutAFileAsksForOne(): void
    {
        $r = $this->answer($this->ajaxAs($this->yOfficer, ['scope' => 'p' . $this->Y, 'mark_id' => '0', 'version' => 'full', 'Name' => 'Shield', 'attest' => '1']), 'markupload');
        $this->assertSame(['status' => 1, 'error' => 'Choose an image to upload.'], $r);

        $_FILES = ['mark' => ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]];
        $big = $this->answer($this->ajaxAs($this->yOfficer, ['scope' => 'p' . $this->Y, 'mark_id' => '0', 'version' => 'full']), 'markupload');
        $this->assertSame(['status' => 1, 'error' => ImpBrandMedia::sizeError()], $big);
    }

    public function testMarkSaveAndRemoveAnswerBrandAndOwn(): void
    {
        $markId = $this->brandMark($this->K, $this->Y, ['name' => 'Shield'], [['version' => 'full', 'ext' => 'png', 'src' => $this->tinyPng(true)]]);
        $scope = 'p' . $this->Y;
        $r = $this->answer($this->ajaxAs($this->yOfficer, ['scope' => $scope, 'mark_id' => (string) $markId, 'fields' => json_encode(['Name' => 'Crest'])]), 'marksave');
        $this->assertSame(0, $r['status'], (string) ($r['error'] ?? ''));
        $this->assertSame('Crest', $r['own']['marks'][0]['name']);
        $this->assertArrayHasKey('brand', $r);

        $gone = $this->answer($this->ajaxAs($this->yOfficer, ['scope' => $scope, 'mark_id' => (string) $markId]), 'markremove');
        $this->assertSame(0, $gone['status'], (string) ($gone['error'] ?? ''));
        $this->assertSame([], $gone['own']['marks']);

        $member = $this->answer($this->ajaxAs($this->memberY, ['scope' => $scope, 'mark_id' => (string) $markId]), 'markremove');
        $this->assertSame(3, $member['status']);
    }

    public function testResetAnswersBrandAndOwn(): void
    {
        $scope = 'p' . $this->Y;
        $this->answer($this->ajaxAs($this->yOfficer, ['scope' => $scope, 'element' => 'font_title', 'value' => 'cinzel']), 'save');
        $r = $this->answer($this->ajaxAs($this->yOfficer, ['scope' => $scope, 'element' => 'font_title']), 'reset');
        $this->assertSame(0, $r['status'], (string) ($r['error'] ?? ''));
        $this->assertSame('', $r['own']['fontTitle']);
        $this->assertArrayHasKey('saved', $r);
    }
}
