<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpPrintQr: the public base, ORK-made addresses, URL and contact-card
 * rules, the QR matrices, and build()'s refusals and warnings. Org: kingdom
 * K (IMP on) with park X; an officer of X; a player with no role.
 */
final class ImpPrintQrTest extends TestCase
{
    use ImpPrintFixture;

    private ImpPrintQr $qr;

    private int $k = 0;

    private int $x = 0;

    private int $officer = 0;

    private int $nobody = 0;

    /** @var list<int> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->k = $this->kingdom('qrK');
        $this->x = $this->park($this->k, 'qrX');
        $this->impEnable($this->k);
        $this->officer = $this->player('qrO', $this->x, $this->k);
        $this->officer($this->officer, AUTH_PARK, $this->x, AUTH_CREATE);
        $this->nobody = $this->player('qrN', $this->x, $this->k);
        $this->qr = new ImpPrintQr();
        $this->qr->setActor($this->officer);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->events as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $id);
            }
        }
        $this->events = [];
        $this->printCleanup();
        $this->tearDownFixture();
    }

    private function event(string $status): int
    {
        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, ?, ?)'
        );
        $st->execute([$this->k, $this->x, 'QR test event ' . bin2hex(random_bytes(3)), $status]);
        return $this->events[] = (int) $this->pdo->lastInsertId();
    }

    private function setParkUrl(string $url): void
    {
        $st = $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET url = ? WHERE park_id = ?');
        $st->execute([$url, $this->x]);
    }

    /** @return list<string> */
    private static function codes(array $qr): array
    {
        return array_map(static fn (array $w): string => $w['Code'], $qr['Warnings']);
    }

    private function buildOk(array $target): array
    {
        $r = $this->qr->build($this->k, $this->x, $target);
        $this->assertSame(0, $r['Status'], $r['Error']);
        return $r['Qr'];
    }

    // -----------------------------------------------------------------------
    // Constants, base and ORK addresses
    // -----------------------------------------------------------------------

    public function testConstants(): void
    {
        $this->assertSame(ImpSuite::PRODUCTION_HOSTS, ImpPrintQr::PRODUCTION_HOSTS);
        $this->assertSame(300, ImpPrintQr::MAX_PAYLOAD_BYTES);
        $this->assertSame(['event', 'scope', 'website', 'url', 'vcard'], ImpPrintQr::KINDS);
        $this->assertSame(['Admin', 'Attendance', 'Login', 'SignIn'], ImpPrintQr::LOGIN_CONTROLLERS);
        $this->assertContains('ImpBrand/public', ImpPrintQr::PUBLIC_ROUTES);
        $this->assertContains('ImpBrand/file', ImpPrintQr::PUBLIC_ROUTES);
        $this->assertContains('Imp/release', ImpPrintQr::PUBLIC_ROUTES);
        $this->assertNotContains('Imp/brandpublic', ImpPrintQr::PUBLIC_ROUTES);
    }

    public function testPublicBaseAndTestServer(): void
    {
        $this->assertSame(ImpSuite::publicBase(), ImpPrintQr::publicBase());
        $this->assertStringEndsWith('/', ImpPrintQr::publicBase());
        // The test config's host is not a production host.
        $this->assertTrue(ImpPrintQr::isTestServer());
    }

    public function testEventAndScopeUrls(): void
    {
        $base = ImpSuite::publicBase();
        $this->assertSame($base . 'index.php?Route=Event/detail/55', ImpPrintQr::eventUrl(55));
        $this->assertSame($base . 'index.php?Route=Park/profile/12', ImpPrintQr::scopeUrl(3, 12));
        $this->assertSame($base . 'index.php?Route=Kingdom/profile/3', ImpPrintQr::scopeUrl(3, 0));
        $this->assertSame($base . 'index.php', ImpPrintQr::scopeUrl(0, 0));
    }

    public function testAnOrkMadeAddressNeverRaisesTheHttpWarning(): void
    {
        $base = ImpSuite::publicBase();
        $this->assertStringStartsWith($base, ImpPrintQr::eventUrl(7));
        $this->assertStringStartsWith($base, ImpPrintQr::scopeUrl($this->k, $this->x));

        $ev = $this->buildOk(['kind' => 'event', 'event_id' => $this->event('published')]);
        $this->assertNotContains('qr_http', self::codes($ev));
        $sc = $this->buildOk(['kind' => 'scope']);
        $this->assertNotContains('qr_http', self::codes($sc));

        $typed = $this->buildOk(['kind' => 'url', 'url' => 'http://example.org']);
        $this->assertContains('qr_http', self::codes($typed));
        $this->setParkUrl('http://example.org');
        $site = $this->buildOk(['kind' => 'website']);
        $this->assertContains('qr_http', self::codes($site));
    }

    public function testNoFixedPublicBaseWarnsOnOrkAddressesOnly(): void
    {
        $expect = !ImpSuite::publicBaseIsFixed() && !ImpPrintQr::isTestServer();
        $ev = $this->buildOk(['kind' => 'event', 'event_id' => $this->event('published')]);
        $this->assertSame($expect, in_array('qr_no_public_base', self::codes($ev), true));
        $sc = $this->buildOk(['kind' => 'scope']);
        $this->assertSame($expect, in_array('qr_no_public_base', self::codes($sc), true));

        $this->setParkUrl('https://example.org');
        $site = $this->buildOk(['kind' => 'website']);
        $this->assertNotContains('qr_no_public_base', self::codes($site));
    }

    // -----------------------------------------------------------------------
    // URLs and contact cards
    // -----------------------------------------------------------------------

    public function testNormalizeUrl(): void
    {
        $this->assertSame('https://example.org', ImpPrintQr::normalizeUrl(' https://example.org '));
        $this->assertSame('http://example.org/a?b=1', ImpPrintQr::normalizeUrl('http://example.org/a?b=1'));
        $this->assertSame('https://e.co/' . str_repeat('a', 287), ImpPrintQr::normalizeUrl('https://e.co/' . str_repeat('a', 287)));
        $bad = [
            'javascript:alert(1)', 'mailto:a@b.co', 'https://nodot', 'https://a b.co', 'https://e.co/' . str_repeat('a', 300),
            '', 'example.org', 'ftp://example.org', "https://example.org/\x01", "https://example.org/\nx",
        ];
        foreach ($bad as $b) {
            $this->assertNull(ImpPrintQr::normalizeUrl($b), $b);
        }
    }

    public function testDisplayUrl(): void
    {
        $this->assertSame('example.org', ImpPrintQr::displayUrl('https://www.example.org/'));
        $this->assertSame('example.org/join', ImpPrintQr::displayUrl('http://example.org/join/'));
        $this->assertSame('ork.amtgard.com/orkui/index.php?Route=Event/detail/5', ImpPrintQr::displayUrl('https://ork.amtgard.com/orkui/index.php?Route=Event/detail/5'));
        $this->assertSame('wwwexample.org', ImpPrintQr::displayUrl('https://wwwexample.org'));
    }

    public function testVcardBuildsAnEscapedCard(): void
    {
        $card = ImpPrintQr::vcard(['org' => 'Rivermoor; Park, of \\ Things', 'email' => 'info@example.org', 'phone' => '+1 (555) 123-4567', 'url' => 'example.org']);
        $this->assertSame(
            "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Rivermoor\\; Park\\, of \\\\ Things\r\nORG:Rivermoor\\; Park\\, of \\\\ Things\r\n"
            . "EMAIL:info@example.org\r\nTEL:+1 (555) 123-4567\r\nURL:https://example.org\r\nEND:VCARD",
            $card
        );
        $only = ImpPrintQr::vcard(['org' => 'Rivermoor', 'phone' => '555 1234']);
        $this->assertSame("BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Rivermoor\r\nORG:Rivermoor\r\nTEL:555 1234\r\nEND:VCARD", $only);
        $this->assertStringContainsString("ORG:Line one\\nLine two\r\n", (string) ImpPrintQr::vcard(['org' => "Line one\nLine two", 'email' => 'a@example.org']));
    }

    public function testVcardRequiredFieldsAndFilters(): void
    {
        $this->assertNull(ImpPrintQr::vcard(['org' => '', 'email' => 'a@example.org']));
        $this->assertNull(ImpPrintQr::vcard(['org' => str_repeat('a', 81), 'email' => 'a@example.org']));
        $this->assertNull(ImpPrintQr::vcard(['org' => 'Rivermoor']));
        // A field that fails its filter is left off; with nothing left, no card.
        $this->assertNull(ImpPrintQr::vcard(['org' => 'Rivermoor', 'email' => 'not an email', 'phone' => 'call me', 'url' => 'javascript:x']));
        $card = (string) ImpPrintQr::vcard(['org' => 'Rivermoor', 'email' => 'not an email', 'phone' => '555-1234']);
        $this->assertStringNotContainsString('EMAIL:', $card);
        $this->assertStringContainsString("TEL:555-1234\r\n", $card);
        $this->assertNull(ImpPrintQr::vcard(['org' => 'Rivermoor', 'phone' => str_repeat('5', 31)]));
        $this->assertNull(ImpPrintQr::vcard(['org' => 'Rivermoor', 'email' => str_repeat('a', 110) . '@example.org']));
    }

    // -----------------------------------------------------------------------
    // Matrices
    // -----------------------------------------------------------------------

    public function testMatrixIsSquareBinaryAndMIsNeverLargerThanQ(): void
    {
        foreach (['https://example.org/event/55', ImpPrintQr::eventUrl(123456), str_repeat('x', 300)] as $payload) {
            $q = ImpPrintQr::matrix($payload, 'Q');
            $m = ImpPrintQr::matrix($payload, 'M');
            foreach ([$q, $m] as $mx) {
                $this->assertGreaterThanOrEqual(21, $mx['n']);
                $this->assertCount($mx['n'], $mx['rows']);
                foreach ($mx['rows'] as $r) {
                    $this->assertMatchesRegularExpression('/^[01]{' . $mx['n'] . '}$/', $r);
                }
            }
            $this->assertLessThanOrEqual($q['n'], $m['n']);
            // Finder pattern: the top-left corner is dark (no quiet zone).
            $this->assertSame('1111111', substr($q['rows'][0], 0, 7));
        }
    }

    public function testMatrixEnvelopeRefusesEmptyAndOversizeText(): void
    {
        $this->assertSame(1, ImpPrintQr::matrixEnvelope('')['Status']);
        $this->assertSame(1, ImpPrintQr::matrixEnvelope('   ')['Status']);
        $this->assertSame(1, ImpPrintQr::matrixEnvelope(str_repeat('a', 301))['Status']);
        $ok = ImpPrintQr::matrixEnvelope('https://example.org');
        $this->assertSame(0, $ok['Status']);
        $this->assertSame('', $ok['Error']);
        $this->assertSame(count($ok['Rows']), $ok['Size']);
        $this->assertSame(ImpPrintQr::matrix('https://example.org', 'Q')['rows'], $ok['Rows']);
    }

    // -----------------------------------------------------------------------
    // The park's website
    // -----------------------------------------------------------------------

    public function testParkWebsite(): void
    {
        $this->setParkUrl('rivermoor.example.org');
        $this->assertSame('https://rivermoor.example.org', $this->qr->parkWebsite($this->x));
        $this->setParkUrl(' http://rivermoor.example.org/ ');
        $this->assertSame('http://rivermoor.example.org/', $this->qr->parkWebsite($this->x));
        $this->setParkUrl('see facebook');
        $this->assertSame('', $this->qr->parkWebsite($this->x));
        $this->setParkUrl('');
        $this->assertSame('', $this->qr->parkWebsite($this->x));
        $this->assertSame('', $this->qr->parkWebsite(0));
    }

    // -----------------------------------------------------------------------
    // build()
    // -----------------------------------------------------------------------

    public function testBuildEventScopeUrlAndShape(): void
    {
        $id = $this->event('published');
        $ev = $this->buildOk(['kind' => 'event', 'event_id' => $id]);
        $this->assertSame(['Kind', 'Payload', 'Opens', 'Display', 'Fields', 'Matrix', 'Warnings'], array_keys($ev));
        $this->assertSame('event', $ev['Kind']);
        $this->assertSame(ImpPrintQr::eventUrl($id), $ev['Payload']);
        $this->assertSame($ev['Payload'], $ev['Opens']);
        $this->assertSame(ImpPrintQr::displayUrl($ev['Payload']), $ev['Display']);
        $this->assertSame([], $ev['Fields']);
        $this->assertSame(ImpPrintQr::matrix($ev['Payload'], 'Q'), $ev['Matrix']['q']);
        $this->assertSame(ImpPrintQr::matrix($ev['Payload'], 'M'), $ev['Matrix']['m']);
        foreach ($ev['Warnings'] as $w) {
            $this->assertSame(['Code', 'Message'], array_keys($w));
        }

        $sc = $this->buildOk(['kind' => 'scope']);
        $this->assertSame(ImpPrintQr::scopeUrl($this->k, $this->x), $sc['Payload']);

        $u = $this->buildOk(['kind' => 'url', 'url' => ' https://www.example.org/join/ ']);
        $this->assertSame('https://www.example.org/join/', $u['Payload']);
        $this->assertSame('example.org/join', $u['Display']);
        $this->assertSame([], $u['Warnings']);
    }

    public function testBuildWebsiteAndVcard(): void
    {
        $this->setParkUrl('rivermoor.example.org');
        $site = $this->buildOk(['kind' => 'website']);
        $this->assertSame('https://rivermoor.example.org', $site['Payload']);

        $vc = $this->buildOk(['kind' => 'vcard', 'vcard' => ['org' => 'Rivermoor', 'email' => 'info@example.org', 'phone' => 'nope', 'url' => '']]);
        $this->assertSame('vcard', $vc['Kind']);
        $this->assertSame(ImpPrintQr::vcard(['org' => 'Rivermoor', 'email' => 'info@example.org']), $vc['Payload']);
        $this->assertSame('', $vc['Opens']);
        $this->assertSame('', $vc['Display']);
        $this->assertSame(['org' => 'Rivermoor', 'email' => 'info@example.org', 'phone' => '', 'url' => ''], $vc['Fields']);
        $this->assertSame([], $vc['Warnings']);
    }

    public function testBuildRefusals(): void
    {
        $cases = [
            [['kind' => 'event', 'event_id' => 0], 'That event could not be found.'],
            [['kind' => 'event', 'event_id' => 2147483000], 'That event could not be found.'],
            [['kind' => 'website'], 'This park has no website on its ORK page.'],
            [['kind' => 'url', 'url' => 'javascript:alert(1)'], 'Enter a web address that starts with https://'],
            [['kind' => 'url'], 'Enter a web address that starts with https://'],
            [['kind' => 'vcard', 'vcard' => ['org' => 'Rivermoor']], 'Add a group name and at least one of email, phone or website.'],
            [['kind' => 'vcard'], 'Add a group name and at least one of email, phone or website.'],
        ];
        foreach ($cases as [$target, $error]) {
            $r = $this->qr->build($this->k, $this->x, $target);
            $this->assertSame(1, $r['Status'], json_encode($target));
            $this->assertSame($error, $r['Error']);
            $this->assertArrayNotHasKey('Qr', $r);
        }
        $this->assertSame(1, $this->qr->build($this->k, $this->x, ['kind' => 'poster'])['Status']);
        $this->assertSame(1, $this->qr->build($this->k, $this->x, [])['Status']);

        // A kingdom scope has no park website.
        $this->setParkUrl('https://example.org');
        $kOfficer = $this->player('qrKO', $this->x, $this->k);
        $this->officer($kOfficer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $this->qr->setActor($kOfficer);
        $r = $this->qr->build($this->k, 0, ['kind' => 'website']);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('This park has no website on its ORK page.', $r['Error']);
        $this->assertSame(0, $this->qr->build($this->k, 0, ['kind' => 'scope'])['Status']);
    }

    public function testBuildRefusesAPayloadOverTheCap(): void
    {
        $long = str_repeat('x', 60);
        $r = $this->qr->build($this->k, $this->x, ['kind' => 'vcard', 'vcard' => [
            'org' => str_repeat('O', 80), 'email' => $long . '@' . str_repeat('e', 50) . '.org',
            'phone' => '+1 (555) 123-4567', 'url' => 'https://example.org/' . str_repeat('u', 120),
        ]]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame("That's too much for one QR code. Use a shorter address.", $r['Error']);
    }

    public function testBuildWarnsOnATestServerADraftEventAndALoginRoute(): void
    {
        // Test server: the ORK's own (test) host, localhost, IP literals, .test and .local.
        $ev = $this->buildOk(['kind' => 'event', 'event_id' => $this->event('published')]);
        $this->assertContains('qr_test_server', self::codes($ev));
        $this->assertNotContains('qr_draft_event', self::codes($ev));
        foreach (['https://club.test/x', 'https://box.local', 'https://192.168.1.20/', 'https://[2001:db8::1]/a'] as $url) {
            $r = $this->qr->build($this->k, $this->x, ['kind' => 'url', 'url' => $url]);
            if ($r['Status'] === 0) {
                $this->assertContains('qr_test_server', self::codes($r['Qr']), $url);
            }
        }
        $this->assertNotContains('qr_test_server', self::codes($this->buildOk(['kind' => 'url', 'url' => 'https://example.org'])));

        // Draft event.
        $draft = $this->buildOk(['kind' => 'event', 'event_id' => $this->event('draft')]);
        $this->assertContains('qr_draft_event', self::codes($draft));
        $this->assertSame(
            "This event is still a draft. People who scan the code won't see it until it's published.",
            $draft['Warnings'][array_search('qr_draft_event', self::codes($draft), true)]['Message']
        );

        // Sign-in routes on a production host.
        $prod = 'https://ork.amtgard.com/orkui/index.php?Route=';
        foreach (['ImpPrint/index/p1', 'ImpPress/index/k3', 'Imp/index/p1', 'Admin/index', 'SignIn/index/abc', 'Login/login', 'ImpPress'] as $route) {
            $this->assertContains('qr_login_route', self::codes($this->buildOk(['kind' => 'url', 'url' => $prod . $route])), $route);
        }
        foreach (['ImpPress/kit/k3', 'ImpBrand/public/p1', 'ImpBrand/file/9', 'Imp/release', 'Event/detail/5', 'Park/profile/1'] as $route) {
            $this->assertNotContains('qr_login_route', self::codes($this->buildOk(['kind' => 'url', 'url' => $prod . $route])), $route);
        }
        $this->assertNotContains('qr_login_route', self::codes($this->buildOk(['kind' => 'url', 'url' => 'https://example.org/index.php?Route=Admin/index'])));
        $this->assertNotContains('qr_test_server', self::codes($this->buildOk(['kind' => 'url', 'url' => $prod . 'ImpPrint/index/p1'])));

        // The ORK's own (test) host counts too.
        $own = ImpSuite::publicBase() . 'index.php?Route=ImpPrint/index/p1';
        if (ImpPrintQr::normalizeUrl($own) !== null) {
            $this->assertContains('qr_login_route', self::codes($this->buildOk(['kind' => 'url', 'url' => $own])));
        }

        $msgs = [];
        foreach ($this->buildOk(['kind' => 'url', 'url' => 'http://club.test/?Route=x'])['Warnings'] as $w) {
            $msgs[$w['Code']] = $w['Message'];
        }
        $this->assertSame("This address isn't secure (http). Use https:// if the site supports it.", $msgs['qr_http']);
        $this->assertSame('This code points to a test server.', $msgs['qr_test_server']);
        $login = $this->buildOk(['kind' => 'url', 'url' => $prod . 'ImpPrint/index/p1'])['Warnings'][0];
        $this->assertSame(['Code' => 'qr_login_route', 'Message' => 'This page needs a sign-in. People who scan the code will see a login page.'], $login);
    }

    public function testBuildRefusesAScopeTheActorCannotUse(): void
    {
        $this->qr->setActor($this->nobody);
        $r = $this->qr->build($this->k, $this->x, ['kind' => 'scope']);
        $this->assertSame(3, $r['Status']);
        $this->assertArrayNotHasKey('Qr', $r);

        $this->qr->setActor(0);
        $this->assertSame(3, $this->qr->build($this->k, $this->x, ['kind' => 'scope'])['Status']);

        // IMP off for the kingdom: refused too.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . (int) $this->k);
        $this->qr->setActor($this->officer);
        $this->assertSame(3, $this->qr->build($this->k, $this->x, ['kind' => 'scope'])['Status']);

        // A scope tuple that names no real scope.
        $this->assertSame(1, $this->qr->build($this->k + 999999, 0, ['kind' => 'scope'])['Status']);
    }
}
