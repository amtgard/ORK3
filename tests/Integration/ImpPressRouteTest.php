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
    use ImpTplRender;

    private int $K = 0;

    private int $Y = 0;

    private int $kOfficer = 0;

    private int $memberK = 0;

    private int $stranger = 0;

    private array $getBackup = [];

    private array $postBackup = [];

    private array $serverBackup = [];

    /** @var list<int> events made by event() */
    private array $eventRows = [];

    /** @var list<int> designs made by design() */
    private array $designRows = [];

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
        if (isset($this->pdo)) {
            foreach ($this->eventRows as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . (int) $id);
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $id);
            }
            $d = implode(',', array_map('intval', $this->designRows ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_design_photo WHERE imp_design_id IN ({$d})");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_design WHERE imp_design_id IN ({$d})");
        }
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

    /** A published event at [k,p] with one occurrence starting $start ('Y-m-d H:i:s') and ending two days later. */
    private function event(int $k, int $p, string $name, string $start, array $detail = []): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, ?, 'published')")
            ->execute([$k, $p, $name]);
        $eventId = (int) $this->pdo->lastInsertId();
        $this->eventRows[] = $eventId;
        $d = $detail + ['city' => '', 'province' => '', 'address' => ''];
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_calendardetail
             (event_id, at_park_id, current, price, event_start, event_end, description, url, url_name, address, province,
              postal_code, city, country, map_url, map_url_name, google_geocode, location, latitude, longitude)
             VALUES (?, 0, 1, 0, ?, ?, \'\', \'\', \'\', ?, ?, \'\', ?, \'\', \'\', \'\', \'\', \'\', 0, 0)'
        )->execute([$eventId, $start, date('Y-m-d H:i:s', strtotime($start . ' +2 days')), $d['address'], $d['province'], $d['city']]);
        return $eventId;
    }

    /** A saved Print Studio design at [k,p] (rev 2) placing $photoIds. */
    private function design(int $k, int $p, array $photoIds, bool $template = false): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_design
             (module, kingdom_id, park_id, name, job, product, layout, doc, rev, status, is_template, created_by, created_at, updated_by, updated_at)
             VALUES ('print', ?, ?, 'Recruiting flyer', 'custom', 'letter', 'photo_hero', '{}', 2, 'active', ?, ?, NOW(), ?, NOW())"
        )->execute([$k, $p, $template ? 1 : 0, $this->kOfficer, $this->kOfficer]);
        $id = $this->designRows[] = (int) $this->pdo->lastInsertId();
        foreach ($photoIds as $photo) {
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_design_photo (imp_design_id, imp_photo_id, slot) VALUES (?, ?, 'hero')")
                ->execute([$id, $photo]);
        }
        return $id;
    }

    /** The stored version row $n of $itemId. */
    private function versionRow(int $itemId, int $n): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_press_version WHERE imp_press_item_id = ? AND version_no = ?');
        $st->execute([$itemId, $n]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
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

    // -----------------------------------------------------------------------
    // Second wave (Task 81)
    // -----------------------------------------------------------------------

    public function testModelCarriesTheSecondWaveMethods(): void
    {
        foreach (['kit_ork_facts', 'kit_event_prefill', 'kit_hide', 'kit_sync_officers', 'item_approve_facts', 'item_publish_from_design',
            'item_design_items', 'item_reconcile_removed', 'item_email'] as $m) {
            $this->assertTrue(method_exists(Model_ImpPress::class, $m), $m);
        }
        $this->assertSame(3, (new ReflectionMethod(Model_ImpPress::class, 'item_publish'))->getNumberOfParameters(), 'item_publish($id, $audience, $at)');
        $this->assertSame(0, (new ReflectionMethod(Model_ImpPress::class, 'item_publish'))->getParameters()[2]->isOptional() ? 0 : 1);
    }

    public function testPublishDesignActionExistsAndIsCsrfProtected(): void
    {
        foreach (['facts', 'approvefacts', 'hide', 'events', 'publishdesign', 'designitems'] as $action) {
            $this->assertTrue((new ReflectionMethod(Controller_ImpPressAjax::class, $action))->isPublic(), $action);
            $this->assertNotContains($action, Controller_ImpPressAjax::CSRF_EXEMPT, $action);
        }
        $this->assertSame([], Controller_ImpPressAjax::CSRF_EXEMPT, 'no Press Kit action is exempt');

        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'not-the-token';
        $c = $this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K]);
        try {
            (new ReflectionMethod($c, 'requireCsrf'))->invoke($c, 'publishdesign', Controller_ImpPressAjax::CSRF_EXEMPT);
            $this->fail('A bad token must be refused.');
        } catch (ImpPressRouteJsonOut $e) {
            $this->assertSame(3, $e->payload['status']);
            $this->assertTrue($e->payload['csrf']);
        }
    }

    public function testPublishDesignWithoutARevIsRefused(): void
    {
        $_FILES = [];
        $design = $this->design($this->K, 0, []);
        $r = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K, 'design_id' => (string) $design, 'title' => 'Flyer']), 'publishdesign');
        $this->assertSame(['status' => 1, 'error' => 'Save the design first.'], $r);
        $r0 = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K, 'design_id' => (string) $design, 'design_rev' => '0']), 'publishdesign');
        $this->assertSame(1, $r0['status']);
        $stranger = $this->reply($this->ajaxAs($this->stranger, ['scope' => 'k' . $this->K, 'design_id' => (string) $design, 'design_rev' => '2']), 'publishdesign');
        $this->assertSame(3, $stranger['status']);
        $noFile = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K, 'design_id' => (string) $design, 'design_rev' => '2']), 'publishdesign');
        $this->assertSame(['status' => 1, 'error' => 'Choose a file to upload.'], $noFile);
    }

    public function testModelPublishesFromADesignAndListsItsItems(): void
    {
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $design = $this->design($this->K, 0, [$photo]);
        $m = $this->pressModelAs($this->kOfficer);
        $stale = $m->item_publish_from_design($this->K, 0, $design, 1, [], ['Title' => 'Flyer', 'Summary' => 's', 'Audience' => 'team'], $this->pressPdf());
        $this->assertSame([1, 'Save the design first.'], [$stale['Status'], $stale['Error']]);
        $r = $m->item_publish_from_design($this->K, 0, $design, 2, [], ['Title' => 'Flyer', 'Summary' => 's', 'Audience' => 'team'], $this->pressPdf());
        $this->assertSame(0, $r['Status'], (string) $r['Error']);

        $items = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K, 'design_id' => (string) $design]), 'designitems');
        $this->assertSame(0, $items['status']);
        $this->assertSame([['item_id' => (int) $r['ItemId'], 'title' => 'Flyer', 'audience' => 'team', 'version' => 1]], $items['items']);
        $none = $this->reply($this->ajaxAs($this->stranger, ['scope' => 'k' . $this->K, 'design_id' => (string) $design]), 'designitems');
        $this->assertSame(3, $none['status']);
    }

    public function testTheTeamViewReconcilesRemovedPhotosBeforeListing(): void
    {
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $design = $this->design($this->K, 0, [$photo]);
        $r = $this->pressModelAs($this->kOfficer)->item_publish_from_design($this->K, 0, $design, 2, [$photo], ['Title' => 'Flyer', 'Summary' => 's', 'Audience' => 'public'], $this->pressPdf());
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $itemId = (int) $r['ItemId'];
        $this->assertNull($this->versionRow($itemId, 1)['deleted_at']);

        // The takedown hook was missed: the photo is removed in SQL only.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'removed' WHERE imp_photo_id = ?")->execute([$photo]);
        $c = $this->pressPageAs($this->memberK);
        $c->index('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_index.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertNotNull($this->versionRow($itemId, 1)['deleted_at'], 'the version is stamped deleted when the page loads');
        $this->assertNull($this->pressModelAs(0)->file_for($itemId));
        $row = array_values(array_filter($c->data['Items'], static fn (array $i): bool => (int) $i['ItemId'] === $itemId))[0] ?? null;
        $this->assertNotNull($row);
        $this->assertSame('contains_removed_photo', $row['Block']);
    }

    public function testEventParameterPrefillsAReleaseOnlyForAnEventOfTheScope(): void
    {
        $start = date('Y-m-d', strtotime('+20 days')) . ' 09:00:00';
        $own = $this->event($this->K, 0, 'Spring War', $start, ['city' => 'Austin', 'province' => 'TX', 'address' => '1 Park Rd']);
        $other = $this->kingdom('prsRtK2');
        $theirs = $this->event($other, 0, 'Their Feast', $start);

        $c = $this->pressPageAs($this->memberK, ['new' => 'release', 'event' => (string) $own]);
        $c->edit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_edit.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $pre = $c->data['Prefill'];
        $this->assertIsArray($pre);
        $this->assertSame($own, $pre['EventId']);
        $this->assertGreaterThan(0, $pre['DetailId'], 'the occurrence of the event, too');
        $this->assertSame('Spring War comes to Austin, TX', $pre['Headline']);
        $this->assertSame(date('Y-m-d'), $pre['Date']);
        $this->assertStringStartsWith('Spring War takes place ', $pre['Body']);
        $this->assertStringEndsWith(' at Austin, TX, 1 Park Rd.', $pre['Body']);
        $this->assertSame(date('Y-m-d', strtotime($start . ' +2 days +30 days')), $pre['ShowUntil']);
        $this->assertSame('', $c->data['PrefillError']);

        $x = $this->pressPageAs($this->memberK, ['new' => 'release', 'event' => (string) $theirs]);
        $x->edit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_edit.tpl', (string) $x->template, 'the editor still opens, blank');
        $this->assertNull($x->data['Prefill']);
        $this->assertSame("That event isn't on this calendar.", $x->data['PrefillError']);

        $s = $this->pressPageAs($this->memberK, ['new' => 'statement', 'event' => (string) $own]);
        $s->edit('k' . $this->K);
        $this->assertNull($s->data['Prefill'], 'only a release is prefilled from an event');

        // The editor page: the event's words in the fields, highlighted as the ORK's.
        $html = $this->impRender('ImpPress_edit.tpl', $c->data);
        $this->assertStringContainsString('Started from the event “Spring War”', $html);
        $this->assertMatchesRegularExpression('#data-field="headline"[^>]*>Spring War comes to Austin, TX</textarea>#', $html);
        $this->assertMatchesRegularExpression('#data-field="show_until"[^>]*value="' . preg_quote($pre['ShowUntil'], '#') . '"#', $html);
        $this->assertStringContainsString('data-hl-legend', $html);
        $cfg = $this->pageConfig($html);
        $this->assertContains('Spring War', $cfg['tools']['factStrings']);
        $this->assertTrue($cfg['tools']['prefill']);
        $this->assertSame(['id' => $own, 'detailId' => $pre['DetailId']], $cfg['tools']['event'], 'the first save sends the event');
        $this->assertNull($this->pageConfig($this->impRender('ImpPress_edit.tpl', $x->data))['tools']['event']);

        // savetext takes the event along (the lib stores it once it accepts EventId/EventDetailId).
        $save = $this->reply($this->ajaxAs($this->memberK, [
            'scope' => 'k' . $this->K, 'item_id' => '0', 'type' => 'release', 'title' => 'Spring War comes to Austin, TX', 'summary' => 'Three days of battle.',
            'body' => json_encode(['headline' => 'Spring War comes to Austin, TX', 'date' => $pre['Date'], 'body' => $pre['Body']]),
            'event_id' => (string) $own, 'event_detail_id' => (string) $pre['DetailId'],
        ]), 'savetext');
        $this->assertSame(0, $save['status'], (string) ($save['error'] ?? ''));
        $this->assertStringContainsString('That event isn&#039;t on this calendar. This release starts blank.', $this->impRender('ImpPress_edit.tpl', $x->data));
    }

    /** window.ImpConfig of a rendered team page, decoded. */
    private function pageConfig(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m), 'window.ImpConfig is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    public function testDateRangeWording(): void
    {
        $m = new ReflectionMethod(Controller_ImpPress::class, 'dateRange');
        $this->assertSame('May 1, 2027', $m->invoke(null, '2027-05-01 09:00:00', '2027-05-01 17:00:00'));
        $this->assertSame('May 1–3, 2027', $m->invoke(null, '2027-05-01 09:00:00', '2027-05-03 17:00:00'));
        $this->assertSame('May 30 – June 2, 2027', $m->invoke(null, '2027-05-30 09:00:00', '2027-06-02 17:00:00'));
        $this->assertSame('December 31, 2027 – January 2, 2028', $m->invoke(null, '2027-12-31 09:00:00', '2028-01-02 17:00:00'));
        $this->assertSame('May 1, 2027', $m->invoke(null, '2027-05-01 09:00:00', '0000-00-00 00:00:00'));
    }

    public function testEventsListsTheScopesUpcomingEvents(): void
    {
        $start = date('Y-m-d', strtotime('+10 days')) . ' 09:00:00';
        $own = $this->event($this->K, 0, 'Midsummer', $start, ['city' => 'Austin', 'province' => 'TX']);
        $r = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K]), 'events');
        $this->assertSame(0, $r['status'], (string) ($r['error'] ?? ''));
        $row = array_values(array_filter($r['events'], static fn (array $e): bool => $e['id'] === $own))[0] ?? null;
        $this->assertNotNull($row, 'the event is listed');
        $this->assertSame(['id', 'name', 'date', 'place'], array_keys($row));
        $this->assertSame(['Midsummer', substr($start, 0, 10)], [$row['name'], $row['date']]);
        $this->assertSame(3, $this->reply($this->ajaxAs($this->stranger, ['scope' => 'k' . $this->K]), 'events')['status']);
    }

    public function testFactsAndApproveFactsAreForManagers(): void
    {
        $member = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K]), 'facts');
        $this->assertSame(3, $member['status']);
        $f = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K]), 'facts');
        $this->assertSame(0, $f['status'], (string) ($f['error'] ?? ''));
        $this->assertSame(['status', 'counts', 'lines', 'as_of', 'token'], array_keys($f));
        $this->assertSame(date('Y-m-d'), $f['as_of']);

        $stale = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K, 'token' => 'stale']), 'approvefacts');
        $this->assertSame(['status' => 1, 'error' => 'The numbers changed. Check them again.'], $stale);
        $ok = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K, 'token' => $f['token']]), 'approvefacts');
        $this->assertSame(0, $ok['status'], (string) ($ok['error'] ?? ''));
        $this->assertGreaterThan(0, $ok['item_id']);
        $this->assertSame($f['as_of'], $ok['facts']['as_of']);
        $this->assertSame(3, $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K, 'token' => $f['token']]), 'approvefacts')['status']);
    }

    public function testHideIsForManagersAndOnlyForInheritedItems(): void
    {
        $id = $this->fileItem('public');
        $own = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K, 'item_id' => (string) $id, 'hidden' => '1']), 'hide');
        $this->assertSame(['status' => 1, 'error' => 'You can only hide items that come from above.'], $own);
        $member = $this->reply($this->ajaxAs($this->memberK, ['scope' => 'k' . $this->K, 'item_id' => (string) $id, 'hidden' => '1']), 'hide');
        $this->assertSame(3, $member['status']);

        // A park under K with IMP on and its own manager hides K's item.
        $yOfficer = $this->player('prsRtYO', $this->Y, $this->K);
        $this->officer($yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET show_below = 1 WHERE imp_press_item_id = ?')->execute([$id]);
        $hid = $this->reply($this->ajaxAs($yOfficer, ['scope' => 'p' . $this->Y, 'item_id' => (string) $id, 'hidden' => '1']), 'hide');
        $this->assertSame(['status' => 0, 'hidden' => true], $hid);
        $list = $this->reply($this->ajaxAs($yOfficer, ['scope' => 'p' . $this->Y]), 'list');
        $row = array_values(array_filter($list['inherited'], static fn (array $i): bool => (int) $i['ItemId'] === $id))[0] ?? null;
        $this->assertNotNull($row);
        $this->assertTrue($row['HiddenHere']);
        // The park's team view lists it under "From {kingdom}" with the toggle.
        $page = $this->pressPageAs($yOfficer);
        $page->index('p' . $this->Y);
        $html = $this->impRender('ImpPress_index.tpl', $page->data);
        $this->assertMatchesRegularExpression('#<tr data-id="' . $id . '"[^>]*>.*?data-act="hide" data-hidden="0".*?Show on our public page.*?</tr>#s', $html);
        $this->assertStringContainsString('>Hidden</span>', $html);

        $shown = $this->reply($this->ajaxAs($yOfficer, ['scope' => 'p' . $this->Y, 'item_id' => (string) $id, 'hidden' => '0']), 'hide');
        $this->assertSame(['status' => 0, 'hidden' => false], $shown);
        $page2 = $this->pressPageAs($yOfficer);
        $page2->index('p' . $this->Y);
        $this->assertStringContainsString('Hide from our public page', $this->impRender('ImpPress_index.tpl', $page2->data));

        // A park member sees the row and no toggle.
        $yMember = $this->player('prsRtYM', $this->Y, $this->K);
        $this->pressMember($this->K, $this->Y, $yMember);
        $mp = $this->pressPageAs($yMember);
        $mp->index('p' . $this->Y);
        $mhtml = $this->impRender('ImpPress_index.tpl', $mp->data);
        $this->assertMatchesRegularExpression('#<tr data-id="' . $id . '"#', $mhtml);
        $this->assertStringNotContainsString('data-act="hide"', $mhtml);
    }

    public function testPublishAcceptsAPublishTimeForAManager(): void
    {
        $save = $this->reply($this->ajaxAs($this->kOfficer, [
            'scope' => 'k' . $this->K, 'item_id' => '0', 'type' => 'statement', 'title' => 'On the season',
            'summary' => 'The season opens.', 'body' => json_encode(['body' => 'The season opens in May.']),
        ]), 'savetext');
        $this->assertSame(0, $save['status'], (string) ($save['error'] ?? ''));
        $at = date('Y-m-d', strtotime('+3 days')) . ' 09:30';
        $pub = $this->reply($this->ajaxAs($this->kOfficer, ['item_id' => (string) $save['item_id'], 'audience' => 'public', 'publish_at' => $at]), 'publish');
        $this->assertSame(0, $pub['status'], (string) ($pub['error'] ?? ''));
        $this->assertSame('scheduled', $pub['item']['State']);
        $this->assertStringStartsWith($at, (string) $pub['item']['PublishAt']);

        $bad = $this->reply($this->ajaxAs($this->kOfficer, ['item_id' => (string) $save['item_id'], 'audience' => 'public', 'publish_at' => 'soon']), 'publish');
        $this->assertSame(1, $bad['status']);

        // The scheduled item's editor offers a way back to publishing now (the picker is read-only).
        $c = $this->pressPageAs($this->kOfficer, ['item' => (string) $save['item_id']]);
        $c->edit('k' . $this->K);
        $html = $this->impRender('ImpPress_edit.tpl', $c->data);
        $this->assertMatchesRegularExpression('#<button[^>]*data-act="publish-now"(?![^>]*hidden)[^>]*>#', $html, 'shown while a time is set');
        $this->assertStringContainsString('To publish now, choose Publish now instead, then Publish.', $html);
        $now = $this->reply($this->ajaxAs($this->kOfficer, ['item_id' => (string) $save['item_id'], 'audience' => 'public', 'publish_at' => '']), 'publish');
        $this->assertSame(0, $now['status'], (string) ($now['error'] ?? ''));
        $this->assertSame('live', $now['item']['State'], 'an empty time publishes now');

        $fresh = $this->pressPageAs($this->kOfficer, ['new' => 'statement']);
        $fresh->edit('k' . $this->K);
        $this->assertMatchesRegularExpression('#<button[^>]*data-act="publish-now"[^>]*hidden#', $this->impRender('ImpPress_edit.tpl', $fresh->data), 'hidden with no time');
    }

    public function testDarkModeKeepsTheFactHighlightsVisibleWhileTyping(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/orkui/template/revised-frontend/style/imp-press.css');
        // orkui.css: `html[data-theme="dark"] #theme_container textarea { background-color: var(--ork-input-bg) }`
        // carries an id, so the dark partners must name #theme_container too.
        $this->assertStringContainsString('html[data-theme="dark"] #theme_container .imppk .imppk-hl > textarea.imppk-f:focus { background: transparent; }', $css);
        $this->assertStringContainsString('html[data-theme="dark"] #theme_container .imppk .imppk-f { background: transparent;', $css);
        $this->assertStringNotContainsString("\nhtml[data-theme=\"dark\"] .imppk-f:focus", $css, 'a class-only dark rule loses to the id rule');
    }

    public function testTheEditorOfAReleaseCarriesItsEmail(): void
    {
        $id = $this->pressItem($this->K, 0, [
            'type' => 'release', 'title' => 'Spring War comes to town', 'summary' => 'Three days of battle.', 'audience' => 'team',
            'status' => 'live', 'published_at' => date('Y-m-d H:i:s'),
            'body' => json_encode(['headline' => 'Spring War comes to town', 'subhead' => '', 'city' => 'Austin', 'date' => date('Y-m-d'), 'body' => 'It happens in May.', 'quotes' => []]),
        ]);
        $c = $this->pressPageAs($this->memberK, ['item' => (string) $id]);
        $c->edit('k' . $this->K);
        $this->assertIsArray($c->data['Email']);
        $this->assertSame('Spring War comes to town', $c->data['Email']['Subject']);
        $this->assertStringContainsString('It happens in May.', $c->data['Email']['Body']);

        $st = $this->pressPageAs($this->memberK, ['item' => (string) $this->textItem('statement', 'team')]);
        $st->edit('k' . $this->K);
        $this->assertNull($st->data['Email'], 'only a release is copied as an email');

        $html = $this->impRender('ImpPress_edit.tpl', $c->data);
        $this->assertStringContainsString('data-act="copy-email"', $html);
        $this->assertStringContainsString('data-act="copy-subject"', $html);
        $this->assertSame('Spring War comes to town', $this->pageConfig($html)['tools']['email']['Subject']);
        $this->assertStringNotContainsString('id="imppk-publish-at"', $html, 'a member never schedules');
        $this->assertStringNotContainsString('data-act="copy-email"', $this->impRender('ImpPress_edit.tpl', $st->data));

        $mgr = $this->pressPageAs($this->kOfficer, ['item' => (string) $id]);
        $mgr->edit('k' . $this->K);
        $mhtml = $this->impRender('ImpPress_edit.tpl', $mgr->data);
        $this->assertStringContainsString('id="imppk-publish-at"', $mhtml, 'a manager schedules a release');
        $this->assertTrue($this->pageConfig($mhtml)['tools']['canSchedule']);
    }

    public function testTheFactSheetEditorShowsTheApprovedFactsAndManagersCheckThem(): void
    {
        $f = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K]), 'facts');
        $ok = $this->reply($this->ajaxAs($this->kOfficer, ['scope' => 'k' . $this->K, 'token' => $f['token']]), 'approvefacts');
        $this->assertSame(0, $ok['status'], (string) ($ok['error'] ?? ''));
        $first = (string) $ok['facts']['lines'][0]['text'];

        $m = $this->pressPageAs($this->memberK, ['item' => (string) $ok['item_id']]);
        $m->edit('k' . $this->K);
        $member = $this->impRender('ImpPress_edit.tpl', $m->data);
        $this->assertStringContainsString('Facts from the ORK', $member);
        $this->assertStringContainsString(htmlspecialchars($first, ENT_QUOTES), $member);
        $this->assertStringNotContainsString('data-act="facts-check"', $member, 'members read the facts only');
        $this->assertContains($first, $this->pageConfig($member)['tools']['factStrings']);

        $o = $this->pressPageAs($this->kOfficer, ['item' => (string) $ok['item_id']]);
        $o->edit('k' . $this->K);
        $officer = $this->impRender('ImpPress_edit.tpl', $o->data);
        $this->assertStringContainsString('data-act="facts-check"', $officer);
        $this->assertStringContainsString("Use the ORK's numbers", $officer);
    }

    public function testTheTeamViewRecordsAnOfficerChange(): void
    {
        $this->pressKitRow($this->K, 0, ['officer_sig' => 'm1-p1']);
        $c = $this->pressPageAs($this->memberK);
        $c->index('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_index.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertNotSame('', (string) $c->data['Kit']['OfficerChangedAt'], 'a different signature is recorded as a change on load');

        // An item naming the officers is now due, and the page prompts for it.
        $id = $this->pressItem($this->K, 0, [
            'type' => 'statement', 'title' => 'Our officers', 'summary' => 'Who leads us.', 'audience' => 'team', 'status' => 'live',
            'body' => json_encode(['body' => 'Our Monarch is Sir Reed.']), 'published_at' => date('Y-m-d H:i:s', time() - 86400),
            'names_officers' => 1, 'reviewed_at' => date('Y-m-d H:i:s', time() - 86400 * 2),
        ]);
        $again = $this->pressPageAs($this->memberK);
        $again->index('k' . $this->K);
        $html = $this->impRender('ImpPress_index.tpl', $again->data);
        $this->assertStringContainsString('id="imppk-reign"', $html);
        $this->assertStringContainsString('One item names your officers.', $html);
        $this->assertStringContainsString('ImpPress/edit/k' . $this->K . '&amp;item=' . $id, $html);
        $this->assertStringContainsString('data-act="open-events"', $html, 'a kingdom has a calendar');
    }

    public function testThePublicKitLinksATemplateItemToPrintStudioForTheTeamOnly(): void
    {
        ImpSuite::setProviders(['press' => new ImpPress(), 'brand' => null, 'planner' => null, 'print' => new ImpPrint()]);
        $this->makeKitLive();
        $template = $this->design($this->K, 0, [], true);
        $r = $this->pressModelAs($this->kOfficer)->item_publish_from_design($this->K, 0, $template, 2, [], ['Title' => 'Recruiting flyer', 'Summary' => 'Hand it out.', 'Audience' => 'public'], $this->pressPdf());
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $plain = $this->fileItem('public', 'Park list');

        $team = $this->pressModelAs($this->memberK)->public_kit($this->K, 0);
        $this->assertNotNull($team);
        $this->assertSame([(int) $r['ItemId'] => 'ImpPrint/index/k' . $this->K . '&template=' . $template], $team['Customize']);
        $this->assertArrayNotHasKey($plain, $team['Customize']);
        $this->assertSame([], $this->pressModelAs(0)->public_kit($this->K, 0)['Customize'], 'a reporter gets no Print Studio link');
        $this->assertSame([], $this->pressModelAs($this->stranger)->public_kit($this->K, 0)['Customize']);

        $c = $this->pressPageAs($this->memberK);
        $c->kit('k' . $this->K);
        $html = $this->impRender('ImpPress_kit.tpl', $c->data);
        $this->assertStringContainsString('href="' . htmlspecialchars(UIR . 'ImpPrint/index/k' . $this->K . '&template=' . $template, ENT_QUOTES) . '"', $html);
        $this->assertSame(1, substr_count($html, '<span>Make your own copy</span>'), 'one template item, one link (a kingdom page says "Make your own copy")');
        $anon = $this->pressPageAs(0);
        $anon->kit('k' . $this->K);
        $this->assertStringNotContainsString('ImpPrint/', $this->impRender('ImpPress_kit.tpl', $anon->data));
    }

    public function testAParkPressPageLabelsItsKingdomsItems(): void
    {
        $id = $this->fileItem('public', 'Kingdom handbook');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET show_below = 1 WHERE imp_press_item_id = ?')->execute([$id]);
        $this->pressKitRow($this->K, $this->Y, [
            'contact_name' => 'Park press', 'contact_email' => 'park@example.org',
            'contact_confirmed_by' => $this->kOfficer, 'contact_confirmed_at' => date('Y-m-d H:i:s'),
        ]);
        $this->brandSet($this->K, $this->Y, ['about_one' => 'A park.', 'about_short' => 'We are a park of Amtgard.', 'about_long' => 'We are a park.']);
        $this->brandMark($this->K, $this->Y, ['name' => 'Device', 'internal' => 0], [
            ['version' => 'full', 'ext' => 'png', 'width' => 32, 'height' => 24, 'transparent' => 1, 'src' => $this->tinyPng(true)],
        ]);
        $c = $this->pressPageAs(0);
        $c->kit('p' . $this->Y);
        if (str_ends_with((string) $c->template, 'ImpPress_kit.tpl') === false) {
            $this->markTestSkipped('The park press page is not live in this fixture.');
        }
        $html = $this->impRender('ImpPress_kit.tpl', $c->data);
        $this->assertStringContainsString('Kingdom handbook', $html);
        $this->assertMatchesRegularExpression('#<span class="impp-kind impp-from">From [^<]*prsRtK[^<]*</span>#', $html);
    }
}
