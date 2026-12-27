<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPress.php';
require_once DIR_UI . 'controller/controller.Imp.php';
require_once DIR_UI . 'controller/controller.ImpAjax.php';

/** The JSON a Controller_ImpAjax action would have sent, thrown instead. */
final class ImpPressSeamJson extends RuntimeException
{
    public function __construct(public array $data)
    {
        parent::__construct('json');
    }
}

/** Controller_ImpAjax whose JSON answer is thrown instead of sent (and never exits). */
final class ImpPressSeamAjaxProbe extends Controller_ImpAjax
{
    protected function jsonOut(array $data): void
    {
        throw new ImpPressSeamJson($data);
    }
}

/**
 * The Photo Library's Press Use seam (presskit-design §2.2 S3–S7, §8.5, §8.6):
 * ImpPhoto::search's optional `press` filter, the photo record left untouched
 * by consent, the optional unchecked Press Use checkbox on the upload form,
 * the Ajax photo and search answers, and the source contracts of the Ajax
 * upload and the library panel block (imp-press-library.js), which the
 * browser draws.
 * Org tree: kingdom K with park Y; memberY uploads.
 */
final class ImpPressLibrarySeamTest extends TestCase
{
    use ImpPressFixture;
    use ImpTplRender;

    private const NOT_SHIPPED = ['planner' => null, 'print' => null, 'press' => null, 'brand' => null];

    private int $K = 0;

    private int $Y = 0;

    private int $memberY = 0;

    private array $getBackup = [];

    private array $postBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $this->postBackup = $_POST;
        $_GET = [];
        $_POST = [];
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        ImpSuite::setProviders(self::NOT_SHIPPED);
        $this->K = $this->kingdom('impPlsK');
        $this->Y = $this->park($this->K, 'impPlsY');
        $this->memberY = $this->player('impPlsM', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->impEnable($this->K);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $_POST = $this->postBackup;
        $this->pressCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function consentAs(int $uid): ImpPressConsent
    {
        $c = new ImpPressConsent();
        $c->setActor($uid);
        return $c;
    }

    private function photoAs(int $uid): ImpPhoto
    {
        $p = new ImpPhoto();
        $p->setActor($uid);
        return $p;
    }

    /** @return list<int> */
    private function searchIds(array $f): array
    {
        $r = $this->photoAs($this->memberY)->search($this->K, $this->Y, $f);
        $this->assertSame(0, (int) $r['Status'], (string) ($r['Error'] ?? ''));
        return array_column($r['Photos'], 'PhotoId');
    }

    /** @return array<string, mixed> */
    private function photoRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }

    /** The data Controller_Imp::upload hands Imp_upload.tpl (impGate + upload()). */
    private function uploadData(): array
    {
        $a = new ImpAccess();
        $scope = $a->resolveScope(ImpAccess::scopeToken($this->K, $this->Y));
        $this->assertNotNull($scope);
        $scope += ['enabled' => $a->isEnabled($this->K, $this->Y)];
        $suite = new ImpSuite();
        $suite->setActor($this->memberY);
        $shell = $suite->page($scope, 'member', false, 'library', 'upload');
        $photos = new ImpPhoto();
        return [
            'ImpScope' => $scope,
            'ImpRole' => 'member',
            'ImpIsAdmin' => false,
            'ImpShell' => $shell,
            'ImpScopes' => $shell['Scopes'],
            'ImpPending' => $shell['Pending'],
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
            'Attestation' => $photos->attestationText(),
            'ReleaseVersion' => ImpPhoto::RELEASE_VERSION,
            'UploaderPersona' => 'Member Y',
        ];
    }

    /** What an ImpAjax action answers memberY at park Y. */
    private function ajax(string $action, array $post): array
    {
        $_POST = ['scope' => 'p' . $this->Y] + $post;
        $c = (new ReflectionClass(ImpPressSeamAjaxProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $this->memberY];
        foreach (['Imp' => new Model_Imp(), 'ImpPress' => new Model_ImpPress()] as $name => $model) {
            $model->session = $c->session;
            $c->$name = $model;
        }
        try {
            $c->$action();
        } catch (ImpPressSeamJson $e) {
            return $e->data;
        }
        $this->fail('ImpAjax/' . $action . ' sent no JSON');
    }

    private function src(string $rel): string
    {
        return (string) file_get_contents(DIR_UI . $rel);
    }

    /** The body of one public method of a controller source. */
    private function method(string $src, string $name): string
    {
        $this->assertSame(1, preg_match('#(?:public|private) function ' . $name . '\(.*?\n    \}\n#s', $src, $m), $name);
        return $m[0];
    }

    // -----------------------------------------------------------------------
    // ImpPhoto::search — the `press` filter
    // -----------------------------------------------------------------------

    public function testSearchFilterListsOnlyPhotosWithPressUseGranted(): void
    {
        $a = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $b = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $this->assertSame(0, (int) $this->consentAs($this->memberY)->set($a, true)['Status']);

        $ids = $this->searchIds(['press' => true]);
        $this->assertContains($a, $ids);
        $this->assertNotContains($b, $ids);

        $all = $this->searchIds([]);
        $this->assertContains($a, $all);
        $this->assertContains($b, $all); // no filter: unchanged

        $off = $this->searchIds(['press' => false]);
        $this->assertContains($b, $off); // a false filter is no filter
    }

    public function testWithdrawnConsentLeavesTheFilter(): void
    {
        $a = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $c = $this->consentAs($this->memberY);
        $this->assertSame(0, (int) $c->set($a, true)['Status']);
        $this->assertContains($a, $this->searchIds(['press' => true]));

        $this->assertSame(0, (int) $c->set($a, false)['Status']);
        $this->assertNotContains($a, $this->searchIds(['press' => true]));
        $this->assertContains($a, $this->searchIds([]));
    }

    public function testThePressFilterCombinesWithTheOtherFilters(): void
    {
        $a = $this->pressPhoto($this->K, $this->Y, $this->memberY, true);
        $b = $this->pressPhoto($this->K, $this->Y, $this->memberY, false);
        $c = $this->consentAs($this->memberY);
        $c->set($a, true);
        $c->set($b, true);
        $this->assertSame([$a], array_values(array_intersect([$a, $b], $this->searchIds(['press' => true, 'credit' => 'required']))));
    }

    public function testPhotoRecordIsNeverAlteredByTheSeam(): void
    {
        $a = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $before = $this->photoRow($a);
        $c = $this->consentAs($this->memberY);
        $c->set($a, true);
        $c->set($a, false);
        $after = $this->photoRow($a);
        $this->assertSame($before['release_version'], $after['release_version']);
        $this->assertSame($before['credit_required'], $after['credit_required']);
        $this->assertSame($before, $after);
    }

    // -----------------------------------------------------------------------
    // Upload form (S6)
    // -----------------------------------------------------------------------

    public function testUploadFormOffersPressUseUncheckedAndOptional(): void
    {
        $html = $this->impRender('Imp_upload.tpl', $this->uploadData() + ['PressUseVersion' => 'press-1.0']);
        $this->assertMatchesRegularExpression('#<input[^>]*name="PressUse"(?![^>]*checked)[^>]*>#', $html);
        $this->assertStringContainsString('Optional.', $html);
        $this->assertStringContainsString('ImpPress/pressuse', $html);
        $this->assertStringContainsString('Also allow news media to use what you upload here for coverage of Amtgard (the Press Use terms, version press-1.0).', $html);
        $this->assertStringContainsString('You can change this later.', $html);
        // Under the attestations, not one of them: the submit gate counts only imp-attest boxes.
        $this->assertDoesNotMatchRegularExpression('#name="imp-attest"[^>]*value="press#', $html);
        $this->assertLessThan(strpos($html, 'name="PressUse"'), strrpos($html, 'name="imp-attest"'));
        $this->assertStringNotContainsString(' title=', $html);
    }

    public function testUploadFormWithoutAVersionStillRenders(): void
    {
        $html = $this->impRender('Imp_upload.tpl', $this->uploadData());
        $this->assertStringContainsString('name="PressUse"', $html);
    }

    public function testUploadControllerHandsTheTemplateTheConsentVersion(): void
    {
        $c = (new ReflectionClass(Controller_Imp::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $this->memberY];
        $c->Imp = new Model_Imp();
        $c->Imp->session = $c->session;
        $c->data = [];
        $c->upload('p' . $this->Y);
        $this->assertStringEndsWith('Imp_upload.tpl', (string) $c->template);
        $this->assertSame(ImpPressConsent::VERSION, $c->data['PressUseVersion']);
    }

    public function testUploadScriptSendsPressUseAndShowsPressError(): void
    {
        $js = $this->src('template/revised-frontend/script/imp/imp-upload.js');
        $this->assertStringContainsString('PressUse:', $js);
        $this->assertStringContainsString('press_error', $js);
    }

    // -----------------------------------------------------------------------
    // ImpAjax (S3–S5): every existing key keeps its name and shape
    // -----------------------------------------------------------------------

    /** Read from the source: receive() needs is_uploaded_file(), which is never true outside a request. */
    public function testAjaxUploadGrantsConsentWithoutFailingTheUpload(): void
    {
        $src = $this->src('controller/controller.ImpAjax.php');
        $this->assertStringContainsString("\$this->load_model('ImpPress');", $src);
        $body = $this->method($src, 'receive');
        $this->assertStringContainsString("\$this->boolPost('PressUse')", $body);
        $this->assertStringContainsString('consent_set(', $body);
        $this->assertStringContainsString("'press_error'", $body);
        $this->assertStringContainsString("'photo_id' => ", $body);
    }

    public function testAjaxPhotoAddsPressAndSearchPassesTheFilter(): void
    {
        $a = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $b = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $this->assertSame(0, (int) $this->consentAs($this->memberY)->set($a, true)['Status']);

        $d = $this->ajax('photo', ['photo_id' => (string) $a]);
        $this->assertSame(0, $d['status']);
        foreach (['photo', 'history', 'press', 'urls'] as $k) {
            $this->assertArrayHasKey($k, $d);
        }
        $this->assertTrue($d['press']['Granted']);
        $this->assertFalse($this->ajax('photo', ['photo_id' => (string) $b])['press']['Granted']);

        $on = array_column($this->ajax('search', ['press' => '1'])['photos'], 'id');
        $this->assertContains($a, $on);
        $this->assertNotContains($b, $on);
        $this->assertContains($b, array_column($this->ajax('search', [])['photos'], 'id'));
    }

    // -----------------------------------------------------------------------
    // Library (S7) and the panel block (§8.5)
    // -----------------------------------------------------------------------

    public function testLibraryPageLoadsTheBlockAndOffersThePressFilter(): void
    {
        $tpl = $this->src('template/revised-frontend/Imp_index.tpl');
        $this->assertStringContainsString('imp/imp-press-library.js', $tpl);
        $this->assertLessThan(strpos($tpl, 'imp/imp-library.js'), strpos($tpl, 'imp/imp-press-library.js'));
        $this->assertMatchesRegularExpression('#<input type="checkbox" id="imp-filter-press"(?![^>]*checked)#', $tpl);
        $this->assertStringContainsString('News media may use it', $tpl);

        $js = $this->src('template/revised-frontend/script/imp/imp-library.js');
        $this->assertStringContainsString('press: state.press', $js);
        $this->assertMatchesRegularExpression('#window\.ImpPressLibrary\s*&&#', $js);
        $this->assertStringContainsString('ImpPressLibrary.mount(panel, {', $js);
        $this->assertStringContainsString('press: d.press', $js);
    }

    public function testPanelBlockContract(): void
    {
        $js = $this->src('template/revised-frontend/script/imp/imp-press-library.js');
        $this->assertStringContainsString('window.ImpPressLibrary', $js);
        $this->assertStringContainsString('mount: mount', $js);
        $this->assertStringContainsString("'ImpPressAjax/consent'", $js);
        $this->assertStringContainsString("'ImpPressAjax/addphoto'", $js);
        $this->assertStringNotContainsString('ImpPressApi', $js); // ImpApi with full routes (spec R19)
        foreach ([
            'News media may use it: yes',
            'News media may use it: no',
            'Let news media use it',
            'Stop news media using it',
            'News media will be able to download this photo from public press pages, with the credit.',
            "This photo will leave every public press page now. Coverage already published can't be recalled.",
            'Press kits it’s in: ',
            'Add to press kit',
            'The person who uploaded this photo hasn’t said news media may use it. Ask them.',
            'Use persona names unless the person has agreed to be named.',
        ] as $copy) {
            $this->assertStringContainsString($copy, $js);
        }
        $this->assertStringContainsString('photo.CanPost', $js);
        $this->assertStringContainsString('press.CanSet', $js);
        $this->assertStringNotContainsString('confirm(', $js);
        $this->assertStringNotContainsString('alert(', $js);
        $this->assertStringNotContainsString(' title=', $js);
    }
}
