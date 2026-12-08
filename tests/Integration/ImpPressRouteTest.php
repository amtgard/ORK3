<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPress.php';
require_once DIR_UI . 'controller/controller.ImpPress.php';
require_once DIR_UI . 'controller/controller.ImpPressAjax.php';

/** Thrown by the Press Ajax probe instead of printing and exiting. */
final class ImpPressRouteJsonOut extends RuntimeException
{
    public array $payload;

    public function __construct(array $payload)
    {
        parent::__construct('jsonOut');
        $this->payload = $payload;
    }
}

/** Thrown by the Press page probe instead of the bare 404 or a byte stream. */
final class ImpPressRouteExit extends RuntimeException
{
    public array $headers;

    public string $body;

    public function __construct(string $what, array $headers = [], string $body = '')
    {
        parent::__construct($what);
        $this->headers = $headers;
        $this->body = $body;
    }
}

/** Controller_ImpPressAjax whose answer is thrown, so an action can be called in a test. */
final class ImpPressRouteAjaxProbe extends Controller_ImpPressAjax
{
    protected function jsonOut(array $data): void
    {
        throw new ImpPressRouteJsonOut($data);
    }
}

/** Controller_ImpPress whose 404 and byte streams are thrown instead of sent. */
final class ImpPressRoutePageProbe extends Controller_ImpPress
{
    protected function notFound(): void
    {
        throw new ImpPressRouteExit('404');
    }

    protected function sendFile(array $headers, string $path): void
    {
        throw new ImpPressRouteExit('file', $headers, (string) file_get_contents($path));
    }

    protected function sendBytes(array $headers, string $bytes): void
    {
        throw new ImpPressRouteExit('bytes', $headers, $bytes);
    }
}

/**
 * Press Kit's own model and controllers (Task 54): the closed
 * Model_ImpPress, the team view and editor on the shared gate, the public
 * routes (kit, read, downloads in two frames, press use) and the
 * access-checked file, photo and logo serving whose every refusal is the
 * same bare 404, plus the first-wave ImpPressAjax actions. Controllers are
 * built without their constructor (it needs a full request). Press is made
 * "shipped" through the provider seam with a subclass of ImpPress declaring
 * the Kit, Downloads and hidden Edit pages.
 *
 * Org tree: kingdom K (IMP on) with park Y. kOfficer manages K, memberK is an
 * IMP member at K, stranger is a signed-in player with no IMP role.
 */
final class ImpPressRouteTest extends TestCase
{
    use ImpBrandFixture;
    use ImpPressFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $kOfficer = 0;

    private int $memberK = 0;

    private int $stranger = 0;

    private array $getBackup = [];

    private array $postBackup = [];

    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->getBackup = $_GET;
        $this->postBackup = $_POST;
        $this->serverBackup = $_SERVER;
        $_GET = [];
        $_POST = [];

        $this->K = $this->kingdom('prsRtK');
        $this->Y = $this->park($this->K, 'prsRtY');
        $this->kOfficer = $this->player('prsRtKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('prsRtMK', $this->Y, $this->K);
        $this->pressMember($this->K, 0, $this->memberK);
        $this->stranger = $this->player('prsRtS', $this->Y, $this->K);
        $this->impEnable($this->K);

        $press = new class () extends ImpPress {
            public const SUITE_PAGES = [
                'kit'       => ['label' => 'Kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index'],
                'downloads' => ['label' => 'Downloads', 'icon' => 'fa-download', 'route' => 'ImpPress/downloads'],
                'edit'      => ['label' => 'Edit', 'icon' => 'fa-pen', 'route' => 'ImpPress/edit', 'nav' => false],
            ];
        };
        ImpSuite::setProviders(['press' => $press, 'brand' => null, 'planner' => null, 'print' => null]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $_POST = $this->postBackup;
        $_SERVER = $this->serverBackup;
        $this->pressCleanup();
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

    private function pressModelAs(int $uid): Model_ImpPress
    {
        $m = new Model_ImpPress();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function pressPageAs(int $uid, array $get = []): ImpPressRoutePageProbe
    {
        $_GET = $get;
        $c = (new ReflectionClass(ImpPressRoutePageProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $c->ImpPress = $this->pressModelAs($uid);
        $c->data = [];
        return $c;
    }

    private function ajaxAs(int $uid, array $post = []): ImpPressRouteAjaxProbe
    {
        $_POST = $post;
        $c = (new ReflectionClass(ImpPressRouteAjaxProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $c->ImpPress = $this->pressModelAs($uid);
        $c->data = [];
        return $c;
    }

    private function reply(ImpPressRouteAjaxProbe $c, string $action): array
    {
        try {
            $c->$action();
        } catch (ImpPressRouteJsonOut $e) {
            return $e->payload;
        }
        $this->fail($action . ' answered nothing.');
    }

    /** Run a page action that must end in the bare 404 or a byte stream; returns the thrown exit. */
    private function exitOf(callable $fn): ImpPressRouteExit
    {
        try {
            $fn();
        } catch (ImpPressRouteExit $e) {
            return $e;
        }
        $this->fail('The action neither 404ed nor streamed.');
    }

    private function lib(int $uid): ImpPress
    {
        $p = new ImpPress();
        $p->setActor($uid);
        return $p;
    }

    /** A live document at K uploaded by the officer at $audience; returns the item id. */
    private function fileItem(string $audience, string $title = 'Park list'): int
    {
        $r = $this->lib($this->kOfficer)->createFile($this->K, 0, [
            'Title' => $title, 'Summary' => 'Where we play.', 'Audience' => $audience, 'Attest' => true,
        ], $this->pressPdf(), 'kit.pdf');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        return (int) $r['ItemId'];
    }

    /** A text item inserted live at audience $audience. */
    private function textItem(string $type, string $audience = 'public'): int
    {
        return $this->pressItem($this->K, 0, [
            'type' => $type, 'title' => 'Text ' . $type, 'summary' => 'Summary of ' . $type, 'audience' => $audience,
            'status' => 'live', 'body' => json_encode(['body' => 'We fought in the park.']), 'published_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Contact confirmed, About written, a mark of its own: the checklist is complete. */
    private function makeKitLive(): void
    {
        $this->pressKitRow($this->K, 0, [
            'contact_name' => 'Kingdom Communications', 'contact_email' => 'press@example.org',
            'contact_confirmed_by' => $this->kOfficer, 'contact_confirmed_at' => date('Y-m-d H:i:s'),
        ]);
        $this->brandSet($this->K, 0, [
            'about_one' => 'A kingdom of Amtgard.', 'about_short' => 'We are a kingdom of Amtgard.',
            'about_long' => 'We are a kingdom of Amtgard, and we fight with foam.',
        ]);
        $this->brandMark($this->K, 0, ['name' => 'Device', 'internal' => 0], [
            ['version' => 'full', 'ext' => 'png', 'width' => 32, 'height' => 24, 'transparent' => 1, 'src' => $this->tinyPng(true)],
        ]);
    }

    private function matchesFile(string $arg): bool
    {
        return preg_match(Controller_ImpPress::FILE_ARG, $arg) === 1;
    }

    private function matchesPhoto(string $arg): bool
    {
        return preg_match(Controller_ImpPress::PHOTO_ARG, $arg) === 1;
    }

    private function matchesLogo(string $arg): bool
    {
        return preg_match(Controller_ImpPress::LOGO_ARG, $arg) === 1;
    }

    /** @return array<string, string> header name (lowercase) => value */
    private function headerMap(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            [$name, $value] = array_map('trim', explode(':', (string) $l, 2));
            $out[strtolower($name)] = $value;
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Model
    // -----------------------------------------------------------------------

    public function testModelIsClosed(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->pressModelAs($this->kOfficer)->fileSweep(false);
    }

    public function testModelPassesTheViewerToThePublicReads(): void
    {
        $public = $this->fileItem('public', 'Public list');
        $team = $this->fileItem('team', 'Team list');
        $players = $this->fileItem('players', 'Players list');

        $anon = $this->pressModelAs(0);
        $this->assertNotNull($anon->file_for($public));
        $this->assertNull($anon->file_for($team));
        $this->assertNull($anon->file_for($players));

        $signed = $this->pressModelAs($this->stranger);
        $this->assertNotNull($signed->file_for($players));
        $this->assertNull($signed->file_for($team));

        $this->assertNotNull($this->pressModelAs($this->memberK)->file_for($team));

        $dl = $signed->public_downloads($this->K, 0);
        $this->assertSame(0, (int) $dl['Status']);
        $this->assertEqualsCanonicalizing([$public, $players], array_column($dl['Items'], 'ItemId'));
        $this->assertSame(3, (int) $anon->public_downloads($this->K, 0)['Status']);
    }

    public function testModelStaticsAndTheTeamReads(): void
    {
        $m = $this->pressModelAs($this->memberK);
        $this->assertSame('press-1.0', $m->consent_version());
        $this->assertSame(ImpPress::attestationText('graphic'), $m->attestation_text('graphic'));
        $this->assertSame(ImpPressMedia::sizeError(), $m->media_size_error());
        $this->assertSame(ImpPressMedia::headersFor('pdf', 'a.pdf', 10), $m->media_headers('pdf', 'a.pdf', 10));
        $this->assertSame(ImpPressPublic::takedownContact(), $m->takedown_contact());
        $this->assertSame(0, (int) $m->kit_get($this->K, 0)['Status']);
        $this->assertSame(3, (int) $this->pressModelAs($this->stranger)->kit_get($this->K, 0)['Status']);
        $this->assertFalse($m->kit_is_live($this->K, 0));
        $this->assertArrayHasKey('Lines', $m->kit_checklist($this->K, 0));
        $this->assertArrayHasKey('Logos', $m->press_assets($this->K, 0));
        $this->assertSame(['Awaiting', 'ReviewDue', 'Blocked', 'ContactStale', 'Total'], array_keys($m->item_attention($this->K, 0)));

        $r = $m->item_save_text($this->K, 0, 0, 'statement', ['Title' => 'On the storm', 'Summary' => 'Practice moves indoors.', 'Body' => ['body' => 'We move indoors.']]);
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $id = (int) $r['ItemId'];
        $this->assertSame($id, (int) $m->item_get($id, $this->K, 0)['ItemId']);
        $this->assertNull($this->pressModelAs($this->stranger)->item_get($id, $this->K, 0));
        $this->assertSame([$id], array_column($m->item_team_list($this->K, 0)['Items'], 'ItemId'));
    }

    public function testPublicKitCarriesAQrBackToThePressPage(): void
    {
        $this->assertNull($this->pressModelAs(0)->public_kit($this->K, 0));
        $this->makeKitLive();
        $kit = $this->pressModelAs(0)->public_kit($this->K, 0);
        $this->assertIsArray($kit);
        $this->assertArrayHasKey('Brand', $kit);
        $this->assertArrayHasKey('News', $kit);
        $this->assertSame(['size', 'rows'], array_keys($kit['BrandQr']));
        $env = ImpPrintQr::matrixEnvelope(ImpSuite::publicUrl('ImpPress/kit/k' . $this->K));
        $this->assertSame($env['Rows'], $kit['BrandQr']['rows']);
    }

    // -----------------------------------------------------------------------
    // Team pages
    // -----------------------------------------------------------------------

    public function testPageHelpersAreProtected(): void
    {
        foreach (['impBoot', 'impGate', 'impLanding', 'impContext', 'impDeny', 'impUid'] as $m) {
            $this->assertTrue((new ReflectionMethod(Controller_ImpPress::class, $m))->isProtected(), $m);
        }
        foreach (['jsonOut', 'requireLogin', 'requireCsrf', 'requireScope', 'fail', 'ok'] as $m) {
            $this->assertTrue((new ReflectionMethod(Controller_ImpPressAjax::class, $m))->isProtected(), $m);
        }
        foreach (['notFound', 'sendFile', 'sendBytes'] as $m) {
            $this->assertFalse((new ReflectionMethod(Controller_ImpPress::class, $m))->isPublic(), $m);
        }
    }

    public function testTeamViewGatesOnTheSharedGate(): void
    {
        $c = $this->pressPageAs($this->memberK);
        $c->index('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_index.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertSame(['press', 'kit'], [$c->data['ImpShell']['Module']['key'], $c->data['ImpShell']['Page']]);
        $this->assertSame('press-1.0', $c->data['PressUseVersion']);
        foreach (['Kit', 'Checklist', 'Items', 'Inherited', 'PublicUrl', 'DownloadsUrl', 'Assets', 'IsManager'] as $key) {
            $this->assertArrayHasKey($key, $c->data, $key);
        }
        $this->assertFalse($c->data['IsManager']);
        $this->assertStringEndsWith('ImpPress/kit/k' . $this->K, $c->data['PublicUrl']);
        $this->assertStringEndsWith('ImpPress/downloads/k' . $this->K, $c->data['DownloadsUrl']);
        $this->assertArrayNotHasKey('Status', $c->data['Kit']);

        $o = $this->pressPageAs($this->kOfficer);
        $o->index('k' . $this->K);
        $this->assertTrue($o->data['IsManager']);
    }

    public function testAStrangerIsRefused(): void
    {
        $c = $this->pressPageAs($this->stranger);
        $c->index('k' . $this->K);
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $c->template);
        $this->assertArrayNotHasKey('Kit', $c->data);

        $e = $this->pressPageAs($this->stranger, ['new' => 'release']);
        $e->edit('k' . $this->K);
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $e->template);
    }

    public function testNewAboutIsNotARoute(): void
    {
        $c = $this->pressPageAs($this->memberK, ['new' => 'about']);
        $c->edit('k' . $this->K);
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $c->template);
        $this->assertArrayNotHasKey('Item', $c->data);
    }

    public function testEditANewItemOnTheHiddenPage(): void
    {
        $c = $this->pressPageAs($this->memberK, ['new' => 'release', 'date' => '2026-12-10']);
        $c->edit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_edit.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertSame(['press', 'kit'], [$c->data['ImpShell']['Module']['key'], $c->data['ImpShell']['Page']]);
        $this->assertNull($c->data['Item']);
        $this->assertSame('release', $c->data['Type']);
        $this->assertTrue($c->data['IsNew']);
        $this->assertSame('2026-12-10', $c->data['Date']);
        $this->assertFalse($c->data['IsManager']);
        $this->assertArrayHasKey('ImpContext', $c->data);

        $bad = $this->pressPageAs($this->memberK, ['new' => 'statement', 'date' => '2026-02-30']);
        $bad->edit('k' . $this->K);
        $this->assertSame('', $bad->data['Date']);
    }

    public function testEditOpensAnItemAndRefusesAnUnknownOne(): void
    {
        $id = $this->textItem('statement', 'team');
        $c = $this->pressPageAs($this->memberK, ['item' => (string) $id]);
        $c->edit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_edit.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertSame($id, (int) $c->data['Item']['ItemId']);
        $this->assertSame('statement', $c->data['Type']);
        $this->assertFalse($c->data['IsNew']);

        $gone = $this->pressPageAs($this->memberK, ['item' => '999999999']);
        $gone->edit('k' . $this->K);
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $gone->template);
        $this->assertSame('This item is no longer available.', $gone->data['Error']);
    }

    public function testAnExistingFactSheetOpensInsteadOfASecond(): void
    {
        $id = $this->textItem('factsheet', 'team');
        $c = $this->pressPageAs($this->memberK, ['new' => 'factsheet']);
        $c->edit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_edit.tpl', (string) $c->template);
        $this->assertSame($id, (int) $c->data['Item']['ItemId']);
        $this->assertFalse($c->data['IsNew']);
    }

    // -----------------------------------------------------------------------
    // Public pages
    // -----------------------------------------------------------------------

    public function testThereIsNoPdfRoute(): void
    {
        $this->assertFalse(method_exists('Controller_ImpPress', 'pdf'));
    }

    public function testKitIsTheBare404UntilLive(): void
    {
        $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs(0)->kit('k' . $this->K))->getMessage());
        $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs(0)->kit('zz'))->getMessage());
        $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs(0)->kit(null))->getMessage());

        $this->makeKitLive();
        $c = $this->pressPageAs(0);
        $c->kit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_kit.tpl', (string) $c->template);
        $this->assertSame($c->data['Kit']['Og'], $c->data['og']);
        $this->assertStringEndsWith(' — Press kit', $c->data['page_title']);
        $this->assertArrayHasKey('BrandQr', $c->data['Kit']);
    }

    public function testReadHonoursTheAudience(): void
    {
        $public = $this->textItem('release', 'public');
        $team = $this->textItem('statement', 'team');

        $c = $this->pressPageAs(0);
        $c->read((string) $public);
        $this->assertStringEndsWith('ImpPress_read.tpl', (string) $c->template);
        $this->assertSame($public, (int) $c->data['Read']['Item']['ItemId']);
        $this->assertSame($c->data['Read']['Og'], $c->data['og']);

        $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs(0)->read((string) $team))->getMessage());
        $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs(0)->read('abc'))->getMessage());

        $m = $this->pressPageAs($this->memberK);
        $m->read((string) $team);
        $this->assertTrue($m->data['no_index']);

        $p = $this->pressPageAs($this->memberK, ['preview' => '1']);
        $p->read((string) $team);
        $this->assertTrue($p->data['Read']['Preview']);
        $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs($this->stranger, ['preview' => '1'])->read((string) $team))->getMessage());
    }

    public function testDownloadsHasTwoFrames(): void
    {
        $this->fileItem('players');

        $team = $this->pressPageAs($this->memberK);
        $team->downloads('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_downloads.tpl', (string) $team->template, (string) ($team->data['Error'] ?? ''));
        $this->assertSame(['press', 'downloads'], [$team->data['ImpShell']['Module']['key'], $team->data['ImpShell']['Page']]);
        $this->assertArrayNotHasKey('ImpPublicChrome', $team->data);
        $this->assertCount(1, $team->data['Downloads']['Items']);

        $player = $this->pressPageAs($this->stranger);
        $player->downloads('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_downloads.tpl', (string) $player->template);
        $this->assertTrue($player->data['ImpPublicChrome']);
        $this->assertArrayNotHasKey('ImpShell', $player->data);
        $this->assertTrue($player->data['no_index']);
        $this->assertCount(1, $player->data['Downloads']['Items']);

        $none = $this->pressPageAs($this->stranger);
        $none->downloads('k99999999');
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $none->template);
        $this->assertSame('There are no downloads here.', $none->data['Error']);
    }

    public function testPressUseRendersTheLegalText(): void
    {
        $c = $this->pressPageAs(0);
        $c->pressuse();
        $this->assertStringEndsWith('ImpPress_pressuse.tpl', (string) $c->template);
        $this->assertNotSame('', $c->data['PressUseHtml']);
        $this->assertSame('press-1.0', $c->data['PressUseVersion']);
    }

    // -----------------------------------------------------------------------
    // Bytes
    // -----------------------------------------------------------------------

    public function testArgumentPatterns(): void
    {
        foreach (['12', '12.v3'] as $ok) {
            $this->assertTrue($this->matchesFile($ok), $ok);
        }
        foreach (['0', '12.v0', '12.pdf', '../12', '12.v3.x'] as $bad) {
            $this->assertFalse($this->matchesFile($bad), $bad);
        }
        $this->assertTrue($this->matchesPhoto('12.thumb'));
        $this->assertTrue($this->matchesPhoto('12.hires'));
        $this->assertFalse($this->matchesPhoto('12.master'));
        $this->assertFalse($this->matchesPhoto('12'));
        $this->assertTrue($this->matchesLogo('k7.royal-device.full'));
        $this->assertTrue($this->matchesLogo('a.heraldry.png'));
        $this->assertFalse($this->matchesLogo('k7.Royal_Device.full'));
        $this->assertFalse($this->matchesLogo('k0.device.full'));
    }

    public function testFileServesWithItsHeadersAndCountsTheDownload(): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh)';
        $id = $this->fileItem('public');
        $out = $this->exitOf(fn () => $this->pressPageAs(0)->file((string) $id));
        $this->assertSame('file', $out->getMessage());
        $h = $this->headerMap($out->headers);
        $this->assertSame('application/pdf', $h['content-type']);
        $this->assertSame('nosniff', $h['x-content-type-options']);
        $this->assertStringStartsWith('%PDF', $out->body);
        $this->assertSame(1, (int) $this->scalar('SELECT SUM(n) FROM ' . DB_PREFIX . 'imp_press_download WHERE imp_press_item_id = ' . $id));

        $out2 = $this->exitOf(fn () => $this->pressPageAs(0)->file($id . '.v1'));
        $this->assertSame('file', $out2->getMessage());
    }

    public function testEveryByteRefusalIsTheBare404(): void
    {
        $team = $this->fileItem('team');
        foreach (['../12', '0', (string) $team, $team . '.v9', '999999999'] as $arg) {
            $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs(0)->file($arg))->getMessage(), 'file ' . $arg);
        }
        $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs(0)->photo($team . '.web'))->getMessage());
        $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs(0)->photo('12.master'))->getMessage());
        $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs(0)->logo('k' . $this->K . '.device.full'))->getMessage());
        $this->assertSame('404', $this->exitOf(fn () => $this->pressPageAs(0)->logo('../x'))->getMessage());
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_press_download WHERE imp_press_item_id = ' . $team));
    }

    public function testPhotoThumbIsInlineAndNotCounted(): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh)';
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $this->assertSame(0, (int) $this->pressModelAs($this->memberK)->consent_set($photo, true)['Status']);
        $r = $this->lib($this->kOfficer)->addPhoto($this->K, 0, $photo, 'Shield wall.', 'public');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $item = (int) $r['ItemId'];

        $thumb = $this->exitOf(fn () => $this->pressPageAs(0)->photo($item . '.thumb'));
        $this->assertSame('bytes', $thumb->getMessage());
        $this->assertArrayNotHasKey('content-disposition', $this->headerMap($thumb->headers));
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_press_download WHERE imp_press_item_id = ' . $item));

        $web = $this->exitOf(fn () => $this->pressPageAs(0)->photo($item . '.web'));
        $h = $this->headerMap($web->headers);
        $this->assertSame('image/jpeg', $h['content-type']);
        $this->assertStringStartsWith('attachment; filename="', $h['content-disposition']);
        $this->assertSame((string) strlen($web->body), $h['content-length']);
        $this->assertSame(1, (int) $this->scalar('SELECT SUM(n) FROM ' . DB_PREFIX . 'imp_press_download WHERE imp_press_item_id = ' . $item));
    }

    // -----------------------------------------------------------------------
    // Ajax
    // -----------------------------------------------------------------------

    public function testSummaryAndList(): void
    {
        $id = $this->fileItem('team');
        $s = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K]), 'summary');
        $this->assertSame(0, $s['status']);
        $this->assertSame(['status', 'kit', 'checklist', 'attention', 'public_url'], array_keys($s));
        $this->assertArrayNotHasKey('Status', $s['kit']);

        $l = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K]), 'list');
        $this->assertSame([$id], array_column($l['items'], 'ItemId'));
        $this->assertSame([], $l['inherited']);

        $this->assertSame(3, $this->reply($this->ajaxAs($this->stranger, ['scope' => 'k' . $this->K]), 'list')['status']);
        $this->assertSame(5, $this->reply($this->ajaxAs(0, ['scope' => 'k' . $this->K]), 'list')['status']);
    }

    public function testItemAnswersOrSaysItIsGone(): void
    {
        $id = $this->fileItem('team');
        $r = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K, 'item_id' => (string) $id]), 'item');
        $this->assertSame($id, (int) $r['item']['ItemId']);
        $gone = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K, 'item_id' => '999999999']), 'item');
        $this->assertSame(['status' => 1, 'error' => 'This item is no longer available.'], $gone);
    }

    public function testSaveTextPublishAndTheLifecycle(): void
    {
        $save = $this->reply($this->ajaxAs($this->memberK, [
            'scope' => 'k' . $this->K, 'item_id' => '0', 'type' => 'statement', 'title' => 'On the storm',
            'summary' => 'Practice moves indoors.', 'body' => json_encode(['body' => 'We move indoors this week.']),
        ]), 'savetext');
        $this->assertSame(0, $save['status'], (string) ($save['error'] ?? ''));
        $id = (int) $save['item_id'];
        $this->assertIsArray($save['warnings']);

        $pub = $this->reply($this->ajaxAs($this->memberK, ['item_id' => (string) $id, 'audience' => 'team']), 'publish');
        $this->assertSame(0, $pub['status'], (string) ($pub['error'] ?? ''));
        $this->assertSame($id, (int) $pub['item']['ItemId']);

        $refused = $this->reply($this->ajaxAs($this->memberK, ['item_id' => (string) $id, 'audience' => 'public']), 'publish');
        $this->assertSame(3, $refused['status']);

        $req = $this->reply($this->ajaxAs($this->memberK, ['item_id' => (string) $id]), 'requestpublic');
        $this->assertSame(0, $req['status']);
        foreach (['markreviewed', 'unpublish', 'archive', 'restore'] as $action) {
            $r = $this->reply($this->ajaxAs($this->memberK, ['item_id' => (string) $id]), $action);
            $this->assertSame(0, $r['status'], $action . ': ' . (string) ($r['error'] ?? ''));
            $this->assertArrayHasKey('item', $r, $action);
        }
        $meta = $this->reply($this->ajaxAs($this->memberK, ['item_id' => (string) $id, 'summary' => 'Indoors on Saturday.']), 'setmeta');
        $this->assertSame(0, $meta['status'], (string) ($meta['error'] ?? ''));
        $this->assertSame('Indoors on Saturday.', (string) $meta['item']['Summary']);

        $del = $this->reply($this->ajaxAs($this->memberK, ['item_id' => (string) $id]), 'delete');
        $this->assertSame(['status' => 0], $del);
    }

    public function testContactAndQuota(): void
    {
        $member = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K, 'name' => 'Press', 'email' => 'press@example.org']), 'savecontact');
        $this->assertSame(3, $member['status']);
        $ok = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K, 'name' => 'Press office', 'email' => 'press@example.org', 'phone' => '', 'reply' => '']), 'savecontact');
        $this->assertSame(0, $ok['status'], (string) ($ok['error'] ?? ''));
        $this->assertSame(['status', 'contact', 'checklist'], array_keys($ok));
        $c = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K]), 'confirmcontact');
        $this->assertSame(0, $c['status']);
        $this->assertArrayHasKey('contact', $c);

        $q = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K, 'mb' => '500']), 'setquota');
        $this->assertSame(3, $q['status']);
    }

    public function testUploadWithoutAFileAsksForOne(): void
    {
        $_FILES = [];
        $r = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K, 'title' => 'x']), 'upload');
        $this->assertSame(['status' => 1, 'error' => 'Choose a file to upload.'], $r);
        $r2 = $this->reply($this->ajaxAs($this->memberK, ['item_id' => '1', 'note' => 'x']), 'replace');
        $this->assertSame(['status' => 1, 'error' => 'Choose a file to upload.'], $r2);

        $_SERVER['CONTENT_LENGTH'] = '99999999';
        $big = $this->reply($this->ajaxAs($this->memberK, []), 'upload');
        $this->assertSame(['status' => 1, 'error' => ImpPressMedia::sizeError()], $big);
    }

    public function testPhotoPickAddPhotoAndConsent(): void
    {
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $pick = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K, 'q' => '', 'page' => '1']), 'photopick');
        $this->assertSame(0, $pick['status'], (string) ($pick['error'] ?? ''));
        $row = array_values(array_filter($pick['photos'], fn (array $p): bool => $p['id'] === $photo))[0] ?? null;
        $this->assertNotNull($row);
        $this->assertSame(['id', 'title', 'credit', 'credit_required', 'thumb', 'press'], array_keys($row));
        $this->assertFalse($row['press']);

        $notUploader = $this->reply($this->ajaxAs($this->kOfficer, ['photo_id' => (string) $photo, 'on' => '1']), 'consent');
        $this->assertNotSame(0, $notUploader['status']);
        $on = $this->reply($this->ajaxAs($this->memberK, ['photo_id' => (string) $photo, 'on' => '1']), 'consent');
        $this->assertSame(0, $on['status'], (string) ($on['error'] ?? ''));
        $this->assertTrue($on['press']['Granted']);

        $add = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K, 'photo_id' => (string) $photo, 'caption' => 'Shield wall.', 'audience' => 'public']), 'addphoto');
        $this->assertSame(0, $add['status'], (string) ($add['error'] ?? ''));
        $this->assertSame(['status', 'item_id', 'audience', 'notice'], array_keys($add));
        $this->assertSame('team', $add['audience']);
        $this->assertNotSame('', $add['notice']);
    }

    public function testDeleteVersionNeedsAManager(): void
    {
        $id = $this->fileItem('team');
        $r = $this->reply($this->ajaxAs($this->memberK, ['item_id' => (string) $id, 'version' => '1']), 'deleteversion');
        $this->assertSame(3, $r['status']);
    }
}
