<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPress.php';
require_once DIR_UI . 'controller/controller.ImpPress.php';

/** Thrown by the kit page probe instead of the bare 404. */
final class ImpPressPublicKitExit extends RuntimeException
{
}

/** Controller_ImpPress whose 404 is thrown instead of sent. */
final class ImpPressPublicKitPageProbe extends Controller_ImpPress
{
    protected function notFound(): void
    {
        throw new ImpPressPublicKitExit('404');
    }
}

/**
 * The public press page end to end (final review G02): the Brand sheet's QR
 * back to the press page reaches the page, a press photo whose library photo
 * is no longer visible from the item's scope leaves the page (as its bytes
 * already 404), "Customize this" links come from ImpPressPublic in one pass,
 * and the footer states the Press Use terms.
 *
 * Org tree: kingdom K (IMP on) with park Y. kOfficer manages K, memberK is an
 * IMP member at K, memberY is an IMP member at Y (and uploads the park's
 * library photo), stranger is a signed-in player with no IMP role.
 */
final class ImpPressPublicKitTest extends TestCase
{
    use ImpBrandFixture;
    use ImpPressFixture;
    use ImpTplRender;

    private int $K = 0;

    private int $Y = 0;

    private int $kOfficer = 0;

    private int $memberK = 0;

    private int $memberY = 0;

    private int $stranger = 0;

    /** @var list<int> designs made by design() */
    private array $designRows = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');

        $this->K = $this->kingdom('prsPkK');
        $this->Y = $this->park($this->K, 'prsPkY');
        $this->kOfficer = $this->player('prsPkKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('prsPkMK', $this->Y, $this->K);
        $this->pressMember($this->K, 0, $this->memberK);
        $this->memberY = $this->player('prsPkMY', $this->Y, $this->K);
        $this->pressMember($this->K, $this->Y, $this->memberY);
        $this->stranger = $this->player('prsPkS', $this->Y, $this->K);
        $this->impEnable($this->K);
        ImpSuite::setProviders(['press' => new ImpPress(), 'brand' => null, 'planner' => null, 'print' => null]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            $d = implode(',', array_map('intval', $this->designRows ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_design_photo WHERE imp_design_id IN ({$d})");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_design WHERE imp_design_id IN ({$d})");
        }
        $this->pressCleanup();
        $this->impBrandCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function pressModelAs(int $uid): Model_ImpPress
    {
        $m = new Model_ImpPress();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function kitPageAs(int $uid): ImpPressPublicKitPageProbe
    {
        $c = (new ReflectionClass(ImpPressPublicKitPageProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = new Model_Imp();
        $c->Imp->session = (object) ['user_id' => $uid];
        $c->ImpPress = $this->pressModelAs($uid);
        $c->data = [];
        return $c;
    }

    private function pressAs(int $uid): ImpPress
    {
        $p = new ImpPress();
        $p->setActor($uid);
        return $p;
    }

    /** Contact confirmed, About written, a mark of its own: K's checklist is complete. */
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

    /** A saved Print Studio design at [k,p] (rev 2). */
    private function design(int $k, int $p, bool $template): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_design
             (module, kingdom_id, park_id, name, job, product, layout, doc, rev, status, is_template, created_by, created_at, updated_by, updated_at)
             VALUES ('print', ?, ?, 'Recruiting flyer', 'custom', 'letter', 'photo_hero', '{}', 2, 'active', ?, ?, NOW(), ?, NOW())"
        )->execute([$k, $p, $template ? 1 : 0, $this->kOfficer, $this->kOfficer]);
        return $this->designRows[] = (int) $this->pdo->lastInsertId();
    }

    /** A public document at K published from design $designId; returns the item id. */
    private function fromDesign(int $designId, string $title): int
    {
        $r = $this->pressAs($this->kOfficer)->publishFromDesign($this->K, 0, $designId, 2, [], [
            'Title' => $title, 'Summary' => 'Hand it out.', 'Audience' => 'public',
        ], $this->pressPdf());
        $this->assertSame(0, (int) $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['ItemId'];
    }

    // -----------------------------------------------------------------------
    // 1. The Brand sheet's QR
    // -----------------------------------------------------------------------

    public function testThePressPageCarriesTheBrandSheetQrBackToItself(): void
    {
        $this->makeKitLive();
        $c = $this->kitPageAs(0);
        $c->kit('k' . $this->K);
        $this->assertStringEndsWith('ImpPress_kit.tpl', (string) $c->template);

        $qr = $c->data['Kit']['BrandQr'] ?? null;
        $this->assertIsArray($qr, 'the press page carries a QR for the Brand sheet');
        $this->assertSame(['size', 'rows'], array_keys($qr));
        $this->assertGreaterThan(0, $qr['size']);
        $this->assertCount($qr['size'], $qr['rows']);
        $env = ImpPrintQr::matrixEnvelope(ImpSuite::publicUrl('ImpPress/kit/k' . $this->K));
        $this->assertSame($env['Rows'], $qr['rows'], 'the code points at this press page');

        $html = $this->impRender('ImpPress_kit.tpl', $c->data);
        $this->assertSame(1, preg_match('#<script>window\.ImpPressBrandQr = (.*?);</script>#s', $html, $m));
        $printed = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($qr['size'], $printed['size']);
        $this->assertSame($qr['rows'], $printed['rows']);
    }

    // -----------------------------------------------------------------------
    // 2. A press photo whose bytes would 404 is not listed
    // -----------------------------------------------------------------------

    public function testAPressPhotoLeavesThePageWhenItsShareIsRejected(): void
    {
        $this->makeKitLive();
        // Y's photo reaches K through an approved share (ImpPhoto::placementsOf).
        $photo = $this->pressPhoto($this->K, $this->Y, $this->memberY);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_photo SET credit_required = 0 WHERE imp_photo_id = ?')->execute([$photo]);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_share (imp_photo_id, target_kingdom_id, status, requested_by, requested_at) VALUES (?, ?, 'approved', ?, NOW())")
            ->execute([$photo, $this->K, $this->memberY]);
        $consent = new ImpPressConsent();
        $consent->setActor($this->memberY);
        $this->assertSame(0, (int) $consent->set($photo, true)['Status']);
        $r = $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'Shield wall at Spring War.', 'public');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $item = (int) $r['ItemId'];

        $pub = new ImpPressPublic();
        $kit = $pub->kit($this->K, 0);
        $this->assertSame([$item], array_column($kit['Sections']['photos'], 'ItemId'));
        $this->assertNotNull($pub->photoFor(0, $item, 'thumb'));
        $this->assertStringContainsString('ImpPress/photo/' . $item . '.web', $kit['Og']['image']);

        // The share is rejected (as a park transfer does): the bytes 404, so the tile goes too.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_share SET status = 'rejected' WHERE imp_photo_id = ?")->execute([$photo]);
        $this->assertNull((new ImpPressPublic())->photoFor(0, $item, 'thumb'));
        $after = (new ImpPressPublic())->kit($this->K, 0);
        $this->assertSame([], $after['Sections']['photos'], 'no tile whose bytes 404');
        $this->assertStringNotContainsString('ImpPress/photo/', $after['Og']['image'], 'nor a share image that 404s');

        $c = $this->kitPageAs(0);
        $c->kit('k' . $this->K);
        $this->assertStringNotContainsString('ImpPress/photo/' . $item, $this->impRender('ImpPress_kit.tpl', $c->data));
    }

    public function testAnInheritedPressPhotoIsCheckedAtItsOwnScope(): void
    {
        $this->makeKitLive();
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $consent = new ImpPressConsent();
        $consent->setActor($this->memberK);
        $this->assertSame(0, (int) $consent->set($photo, true)['Status']);
        $r = $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'Banner line.', 'public');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $item = (int) $r['ItemId'];
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET show_below = 1 WHERE imp_press_item_id = ?')->execute([$item]);
        $this->pressKitRow($this->K, $this->Y, [
            'contact_name' => 'Park Communications', 'contact_email' => 'park@example.org',
            'contact_confirmed_by' => $this->kOfficer, 'contact_confirmed_at' => date('Y-m-d H:i:s'),
        ]);
        $this->brandSet($this->K, $this->Y, ['about_one' => 'A park.', 'about_short' => 'A park of Amtgard.', 'about_long' => 'A park of Amtgard.']);
        $this->brandMark($this->K, $this->Y, ['name' => 'Park device', 'internal' => 0], [
            ['version' => 'full', 'ext' => 'png', 'width' => 32, 'height' => 24, 'transparent' => 1, 'src' => $this->tinyPng(true)],
        ]);

        $kit = (new ImpPressPublic())->kit($this->K, $this->Y);
        $this->assertNotNull($kit);
        $this->assertSame([$item], array_column($kit['Sections']['photos'], 'ItemId'), 'K\'s photo shows on Y\'s page, as its bytes are served');
        $this->assertNotNull((new ImpPressPublic())->photoFor(0, $item, 'thumb'));
    }

    // -----------------------------------------------------------------------
    // 3. The footer's licence line
    // -----------------------------------------------------------------------

    public function testTheFooterStatesThePressUseTerms(): void
    {
        $this->makeKitLive();
        $c = $this->kitPageAs(0);
        $c->kit('k' . $this->K);
        $html = $this->impRender('ImpPress_kit.tpl', $c->data);
        $this->assertStringNotContainsString('with the credit shown', $html);
        $this->assertMatchesRegularExpression(
            '#Photos may be used for coverage of [^<]+ under the <a href="[^"]*ImpPress/pressuse">Press Use terms</a>; a photo marked “Photo: …” must run with that credit\.#u',
            $html
        );
    }

    // -----------------------------------------------------------------------
    // 5. "Customize this" from the lib
    // -----------------------------------------------------------------------

    public function testCustomizeLinksComeFromTheLibForTheTeamOnly(): void
    {
        ImpSuite::setProviders(['press' => new ImpPress(), 'brand' => null, 'planner' => null, 'print' => new ImpPrint()]);
        $this->makeKitLive();
        $template = $this->design($this->K, 0, true);
        $plainDesign = $this->design($this->K, 0, false);
        $a = $this->fromDesign($template, 'Recruiting flyer');
        $b = $this->fromDesign($template, 'Recruiting flyer, half page');
        $notTemplate = $this->fromDesign($plainDesign, 'One-off poster');

        $pub = new ImpPressPublic();
        $kit = $pub->kit($this->K, 0);
        $route = 'ImpPrint/index/k' . $this->K . '&template=' . $template;
        $links = $pub->customizeLinks($this->memberK, $this->K, 0, $kit);
        ksort($links);
        $this->assertSame([$a => $route, $b => $route], $links, 'two items of one template both link; a plain design does not');
        $this->assertArrayNotHasKey($notTemplate, $links);
        $this->assertSame([], $pub->customizeLinks(0, $this->K, 0, $kit), 'a reporter gets none');
        $this->assertSame([], $pub->customizeLinks($this->stranger, $this->K, 0, $kit), 'nor a player without a role');

        // The model only delegates.
        $this->assertSame($pub->customizeLinks($this->memberK, $this->K, 0, $kit), $this->pressModelAs($this->memberK)->public_kit($this->K, 0)['Customize']);

        // A template no longer a template stops linking.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_design SET is_template = 0 WHERE imp_design_id = ?')->execute([$template]);
        $this->assertSame([], (new ImpPressPublic())->customizeLinks($this->memberK, $this->K, 0, $kit));

        // Print Studio not shipped: none.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_design SET is_template = 1 WHERE imp_design_id = ?')->execute([$template]);
        ImpSuite::setProviders(['press' => new ImpPress(), 'brand' => null, 'planner' => null, 'print' => null]);
        $this->assertSame([], (new ImpPressPublic())->customizeLinks($this->memberK, $this->K, 0, $kit));
    }

    public function testAnInheritedTemplateItemLinksToTheParksOwnCopy(): void
    {
        ImpSuite::setProviders(['press' => new ImpPress(), 'brand' => null, 'planner' => null, 'print' => new ImpPrint()]);
        $this->makeKitLive();
        $template = $this->design($this->K, 0, true);
        $item = $this->fromDesign($template, 'Recruiting flyer');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET show_below = 1 WHERE imp_press_item_id = ?')->execute([$item]);
        $this->pressKitRow($this->K, $this->Y, [
            'contact_name' => 'Park Communications', 'contact_email' => 'park@example.org',
            'contact_confirmed_by' => $this->kOfficer, 'contact_confirmed_at' => date('Y-m-d H:i:s'),
        ]);
        $this->brandSet($this->K, $this->Y, ['about_one' => 'A park.', 'about_short' => 'A park of Amtgard.', 'about_long' => 'A park of Amtgard.']);
        $this->brandMark($this->K, $this->Y, ['name' => 'Park device', 'internal' => 0], [
            ['version' => 'full', 'ext' => 'png', 'width' => 32, 'height' => 24, 'transparent' => 1, 'src' => $this->tinyPng(true)],
        ]);

        $pub = new ImpPressPublic();
        $kit = $pub->kit($this->K, $this->Y);
        $this->assertNotNull($kit);
        $this->assertSame(
            [$item => 'ImpPrint/index/p' . $this->Y . '&template=' . $template],
            $pub->customizeLinks($this->memberY, $this->K, $this->Y, $kit)
        );
    }

    // -----------------------------------------------------------------------
    // 5. The event release goes through the model
    // -----------------------------------------------------------------------

    public function testTheModelHandsBackTheLibsEventRelease(): void
    {
        $event = ['EventId' => 7, 'DetailId' => 9, 'Name' => 'Spring War', 'Place' => 'Austin, TX', 'Address' => '1 Park Rd',
            'City' => 'Austin', 'Start' => '2027-05-01 09:00:00', 'End' => '2027-05-03 17:00:00'];
        $this->assertSame(ImpPressPublic::eventRelease($event), $this->pressModelAs($this->memberK)->kit_event_release($event));
        $this->assertFalse(method_exists(Controller_ImpPress::class, 'releasePrefill'), 'the controller builds no release text');
    }
}
