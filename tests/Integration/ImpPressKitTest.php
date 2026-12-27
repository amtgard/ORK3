<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Press Kit row (presskit-design 5.6, spec 5.6 "Changes"): the media
 * contact as a confirmed role, the go-live checklist, the storage quota and
 * the profile links; and ImpPressBrand, the one adapter that takes logos and
 * usage notes from Brand through its two actor-free reads.
 *
 * Org tree: kingdom K with park Y. kOfficer manages K, yOfficer manages Y,
 * memberK is an IMP member at K, admin is an ORK admin.
 */
final class ImpPressKitTest extends TestCase
{
    use ImpBrandFixture;
    use ImpPressFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $kOfficer = 0;

    private int $yOfficer = 0;

    private int $memberK = 0;

    private int $admin = 0;

    /** Heraldry files this test wrote. @var list<string> */
    private array $heraldryFiles = [];

    /** Heraldry directories this test made. @var list<string> */
    private array $heraldryDirs = [];

    /** ork_officer rows this test wrote. @var list<int> */
    private array $officerRows = [];

    /** ork_event rows this test wrote (their calendar details go with them). @var list<int> */
    private array $eventRows = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');

        $this->K = $this->kingdom('impPkK');
        $this->Y = $this->park($this->K, 'impPkY');
        $this->kOfficer = $this->player('impPkKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->yOfficer = $this->player('impPkYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberK = $this->player('impPkM', $this->Y, $this->K);
        $this->impMember($this->K, 0, $this->memberK);
        $this->admin = $this->player('impPkA', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->impEnable($this->K);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            foreach ($this->officerRows as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'officer WHERE officer_id = ' . (int) $id);
            }
            foreach ($this->eventRows as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . (int) $id);
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $id);
            }
        }
        foreach ($this->heraldryFiles as $f) {
            @unlink($f);
        }
        foreach ($this->heraldryDirs as $d) {
            @rmdir($d);
        }
        $this->pressCleanup();
        $this->impBrandCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function kitAs(int $uid): ImpPressKit
    {
        $kit = new ImpPressKit();
        $kit->setActor($uid);
        return $kit;
    }

    private function contactIn(): array
    {
        return ['Name' => 'Press Officer', 'Email' => 'press@example.org', 'Phone' => '', 'Reply' => ''];
    }

    private function impDisable(int $k): void
    {
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ?')->execute([$k]);
    }

    private function hasHeraldry(int $k, int $p = 0): bool
    {
        $url = (string) (Ork3::$Lib->heraldry->GetHeraldryUrl(['Type' => $p > 0 ? 'Park' : 'Kingdom', 'Id' => $p > 0 ? $p : $k])['Url'] ?? '');
        return strpos($url, '?v=') !== false;
    }

    /** Writes an ORK heraldry file for a park or kingdom; removed in tearDown. */
    private function orkHeraldry(string $type, int $id): void
    {
        $dir = $type === 'park' ? DIR_PARK_HERALDRY : DIR_KINGDOM_HERALDRY;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
            $this->heraldryDirs[] = $dir;
        }
        $path = $dir . sprintf($type === 'park' ? '%05d' : '%04d', $id) . '.png';
        copy($this->tinyPng(false), $path);
        $this->heraldryFiles[] = $path;
    }

    /** A non-internal uploaded mark with a stored full-colour file. */
    private function uploadMark(int $k, int $p, string $name, int $internal = 0, array $more = []): int
    {
        return $this->brandMark($k, $p, ['name' => $name, 'internal' => $internal] + $more, [
            ['version' => 'full', 'ext' => 'png', 'width' => 32, 'height' => 24, 'transparent' => 1, 'src' => $this->tinyPng(true)],
        ]);
    }

    /** Contact confirmed, about_short set, a non-internal mark; public_on stays 0. */
    private function completeChecklist(int $k, int $p = 0): void
    {
        $this->pressKitRow($k, $p, [
            'contact_name' => 'Kingdom Communications', 'contact_email' => 'press@example.org',
            'contact_confirmed_by' => $this->kOfficer, 'contact_confirmed_at' => date('Y-m-d H:i:s'),
        ]);
        $this->brandSet($k, $p, ['about_short' => 'We are a kingdom of Amtgard.']);
        $this->uploadMark($k, $p, 'Device');
    }

    private function kitRow(int $k, int $p): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_press_kit WHERE kingdom_id = ? AND park_id = ?');
        $st->execute([$k, $p]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    private function auditCount(string $method): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'danger_audit WHERE method_call = ? AND by_whom_id IN (' . implode(',', array_map('intval', $this->fx['mundane'])) . ')');
        $st->execute([$method]);
        return (int) $st->fetchColumn();
    }

    /** Seats $uid in $role at [k,p] (replacing whoever held it). */
    private function seat(int $k, int $p, string $role, int $uid): void
    {
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'officer WHERE kingdom_id = ? AND park_id = ? AND role = ?')->execute([$k, $p, $role]);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'officer (kingdom_id, park_id, mundane_id, role, system, authorization_id) VALUES (?, ?, ?, ?, 0, 0)')
            ->execute([$k, $p, $uid, $role]);
        $this->officerRows[] = (int) $this->pdo->lastInsertId();
    }

    /** An event with one calendar detail per start in $starts ('Y-m-d H:i:s'). */
    private function event(int $k, int $p, string $name, array $starts, string $status = 'published', array $detail = []): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, ?, ?)')
            ->execute([$k, $p, $name, $status]);
        $eventId = (int) $this->pdo->lastInsertId();
        $this->eventRows[] = $eventId;
        foreach ($starts as $start) {
            $d = $detail + ['at_park_id' => 0, 'city' => '', 'province' => '', 'address' => ''];
            $this->pdo->prepare(
                'INSERT INTO ' . DB_PREFIX . 'event_calendardetail
                 (event_id, at_park_id, current, price, event_start, event_end, description, url, url_name, address, province,
                  postal_code, city, country, map_url, map_url_name, google_geocode, location, latitude, longitude)
                 VALUES (?, ?, 1, 0, ?, ?, \'\', \'\', \'\', ?, ?, \'\', ?, \'\', \'\', \'\', \'\', \'\', 0, 0)'
            )->execute([$eventId, $d['at_park_id'], $start, date('Y-m-d H:i:s', strtotime($start . ' +2 days')), $d['address'], $d['province'], $d['city']]);
        }
        return $eventId;
    }

    private function hideRows(int $k, int $p): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_press_hide WHERE kingdom_id = ? AND park_id = ?');
        $st->execute([$k, $p]);
        return (int) $st->fetchColumn();
    }

    private function logoKeysFrom(array $assets, string $from): array
    {
        return array_values(array_map(
            static fn (array $l) => $l['Key'],
            array_filter($assets['Logos'], static fn (array $l) => $l['From'] === $from)
        ));
    }

    // -----------------------------------------------------------------------
    // Constants and defaults
    // -----------------------------------------------------------------------

    public function testConstantsAndDefaults(): void
    {
        $this->assertSame(180, ImpPressKit::CONTACT_STALE_DAYS);
        $this->assertSame(262144000, ImpPressKit::DEFAULT_QUOTA);
        $g = $this->kitAs($this->memberK)->get($this->K, 0);
        $this->assertSame(0, $g['Status'], (string) $g['Error']);
        $this->assertSame(['Name' => '', 'Email' => '', 'Phone' => '', 'Reply' => '', 'Confirmed' => false, 'ConfirmedAt' => '',
            'ConfirmedByPersona' => '', 'Stale' => false, 'StaleReason' => ''], $g['Contact']);
        $this->assertSame(262144000, $g['QuotaBytes']);
        $this->assertSame(0, $g['UsedBytes']);
        $this->assertSame('', $g['OfficerChangedAt']);
        $this->assertNull($this->kitRow($this->K, 0), 'A read never creates the kit row.');
        $this->assertSame(3, $this->kitAs(0)->get($this->K, 0)['Status']);
    }

    // -----------------------------------------------------------------------
    // Contact
    // -----------------------------------------------------------------------

    public function testMembersCannotSaveTheContact(): void
    {
        $this->assertSame(3, $this->kitAs($this->memberK)->saveContact($this->K, 0, $this->contactIn())['Status']);
        $this->assertSame(3, $this->kitAs($this->memberK)->confirmContact($this->K, 0)['Status']);
        $this->assertSame(3, $this->kitAs($this->yOfficer)->saveContact($this->K, 0, $this->contactIn())['Status'], 'A park officer is not a kingdom manager.');
        $this->assertNull($this->kitRow($this->K, 0));
    }

    public function testManagerSavesAndSavingConfirms(): void
    {
        $r = $this->kitAs($this->kOfficer)->saveContact($this->K, 0, [
            'Name' => '  Kingdom Communications ', 'Email' => 'press@example.org', 'Phone' => '+1 (555) 010-2000', 'Reply' => 'Within two days',
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $c = $r['Contact'];
        $this->assertSame(
            ['Kingdom Communications', 'press@example.org', '+1 (555) 010-2000', 'Within two days', true, false],
            [$c['Name'], $c['Email'], $c['Phone'], $c['Reply'], $c['Confirmed'], $c['Stale']]
        );
        $this->assertSame('T11SHARE impPkKO', $c['ConfirmedByPersona']);
        $row = $this->kitRow($this->K, 0);
        $this->assertSame($this->kOfficer, (int) $row['contact_confirmed_by']);
        $this->assertNotNull($row['contact_confirmed_at']);
        $this->assertSame(1, $this->auditCount('Imp::pressContact'));

        // A park's row is its own.
        $r = $this->kitAs($this->yOfficer)->saveContact($this->K, $this->Y, $this->contactIn());
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertNotNull($this->kitRow($this->K, $this->Y));
    }

    public function testContactValidationMessages(): void
    {
        $kit = $this->kitAs($this->kOfficer);
        $cases = [
            [['Name' => ''] , "Add a name or title for the contact, like 'Kingdom Communications'."],
            [['Email' => 'not-an-email'], 'Enter a valid email address.'],
            [['Email' => ''], 'Enter a valid email address.'],
            [['Phone' => 'call me'], 'Enter a phone number, or leave it blank.'],
            [['Phone' => '12'], 'Enter a phone number, or leave it blank.'],
        ];
        foreach ($cases as [$over, $msg]) {
            $r = $kit->saveContact($this->K, 0, $over + $this->contactIn());
            $this->assertSame([1, $msg], [$r['Status'], $r['Error']], json_encode($over));
        }
        $this->assertNull($this->kitRow($this->K, 0), 'A refused save writes nothing.');
    }

    public function testPublicContactIsNullUntilConfirmedAndNeverCarriesAPersona(): void
    {
        $kit = $this->kitAs(0);
        $this->assertNull($kit->publicContact($this->K, 0));
        // Saved fields without a confirm stamp are not public.
        $this->pressKitRow($this->K, 0, ['contact_name' => 'Comms', 'contact_email' => 'press@example.org']);
        $this->assertNull($kit->publicContact($this->K, 0));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_kit SET contact_confirmed_by = ?, contact_confirmed_at = NOW() WHERE kingdom_id = ? AND park_id = 0')
            ->execute([$this->kOfficer, $this->K]);
        $pc = $kit->publicContact($this->K, 0);
        $this->assertSame(['Name' => 'Comms', 'Email' => 'press@example.org', 'Phone' => '', 'Reply' => ''], $pc);
        $this->assertStringNotContainsString('T11SHARE', (string) json_encode($pc));
    }

    public function testConfirmNeedsASavedContact(): void
    {
        $r = $this->kitAs($this->kOfficer)->confirmContact($this->K, 0);
        $this->assertSame([1, 'Add the contact first.'], [$r['Status'], $r['Error']]);
    }

    public function testContactGoesStaleAfter181DaysAndAfterAnOfficerChange(): void
    {
        $this->pressKitRow($this->K, 0, [
            'contact_name' => 'Comms', 'contact_email' => 'press@example.org', 'contact_confirmed_by' => $this->kOfficer,
            'contact_confirmed_at' => date('Y-m-d H:i:s', strtotime('-181 days')),
        ]);
        $c = $this->kitAs($this->kOfficer)->get($this->K, 0)['Contact'];
        $this->assertSame([true, true, 'age'], [$c['Confirmed'], $c['Stale'], $c['StaleReason']]);
        $this->assertNotNull($this->kitAs(0)->publicContact($this->K, 0), 'A stale contact is still published.');

        $r = $this->kitAs($this->kOfficer)->confirmContact($this->K, 0);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame([false, ''], [$r['Contact']['Stale'], $r['Contact']['StaleReason']]);
        $this->assertSame(1, $this->auditCount('Imp::pressContactConfirm'));

        // Officers changed after the confirm.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_kit SET contact_confirmed_at = NOW() - INTERVAL 2 DAY, officer_changed_at = NOW() - INTERVAL 1 DAY WHERE kingdom_id = ? AND park_id = 0')
            ->execute([$this->K]);
        $g = $this->kitAs($this->kOfficer)->get($this->K, 0);
        $this->assertSame([true, 'officers'], [$g['Contact']['Stale'], $g['Contact']['StaleReason']]);
        $this->assertNotSame('', $g['OfficerChangedAt']);
        $this->kitAs($this->kOfficer)->confirmContact($this->K, 0);
        $this->assertFalse($this->kitAs($this->kOfficer)->get($this->K, 0)['Contact']['Stale']);
    }

    // -----------------------------------------------------------------------
    // Checklist and isLive
    // -----------------------------------------------------------------------

    public function testEachRequiredLineFlipsLive(): void
    {
        $kit = $this->kitAs($this->kOfficer);
        $this->assertFalse($kit->isLive($this->K, 0));
        $kit->saveContact($this->K, 0, $this->contactIn());                                // save stamps the confirm
        $this->assertFalse($kit->isLive($this->K, 0));                                     // no About yet
        $this->brandSet($this->K, 0, ['about_short' => 'We are a kingdom of Amtgard.']);
        $this->assertSame($this->hasHeraldry($this->K), $kit->isLive($this->K, 0));        // the mark line decides
        $this->uploadMark($this->K, 0, 'Device');
        $this->assertTrue($kit->isLive($this->K, 0));
        $this->impDisable($this->K);
        $this->assertFalse($kit->isLive($this->K, 0));
    }

    public function testAnInternalMarkDoesNotCountButHeraldryDoes(): void
    {
        $kit = $this->kitAs(0);
        $kit2 = $this->kitAs($this->yOfficer);
        $kit2->saveContact($this->K, $this->Y, $this->contactIn());
        $this->brandSet($this->K, $this->Y, ['about_short' => 'A park of Amtgard.']);
        $this->uploadMark($this->K, $this->Y, 'Secret', 1);
        $lines = array_column($kit->checklist($this->K, $this->Y)['Lines'], null, 'Key');
        $this->assertSame($this->hasHeraldry($this->K, $this->Y), $lines['mark']['Done']);
        $this->orkHeraldry('park', $this->Y);
        $this->assertTrue($kit->isLive($this->K, $this->Y));
    }

    public function testChecklistLinesInOrderAndRecommendedLineDoesNotDecide(): void
    {
        $this->completeChecklist($this->K);
        $c = $this->kitAs(0)->checklist($this->K, 0);
        $this->assertSame(['on', 'contact', 'about', 'mark', 'handout'], array_column($c['Lines'], 'Key'));
        $this->assertSame([true, true, true, true, false], array_column($c['Lines'], 'Required'));
        $lines = array_column($c['Lines'], null, 'Key');
        $this->assertSame('Write your About text', $lines['about']['Label']);
        $this->assertSame('Add a flyer, fact sheet or press release', $lines['handout']['Label']);
        $this->assertSame([true, true, true, true, false], array_column($c['Lines'], 'Done'));
        $this->assertTrue($c['Live']);

        // A public, live document completes the recommended line.
        $this->pressItem($this->K, 0, ['type' => 'document', 'audience' => 'public', 'status' => 'live', 'current_version' => 1]);
        $lines = array_column($this->kitAs(0)->checklist($this->K, 0)['Lines'], null, 'Key');
        $this->assertTrue($lines['handout']['Done']);
        // A team-only one would not have.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_press_item SET audience = 'team' WHERE kingdom_id = ?")->execute([$this->K]);
        $lines = array_column($this->kitAs(0)->checklist($this->K, 0)['Lines'], null, 'Key');
        $this->assertFalse($lines['handout']['Done']);
    }

    public function testChecklistMarksManagerOnlyLinesAndBuildsTheAboutRouteThroughTheShell(): void
    {
        $c = $this->kitAs(0)->checklist($this->K, 0);
        $lines = array_column($c['Lines'], null, 'Key');
        foreach (['on' => true, 'contact' => true, 'about' => true, 'mark' => false, 'handout' => false] as $key => $mo) {
            $this->assertSame($mo, $lines[$key]['ManagerOnly'], $key);
        }
        $this->assertSame(ImpSuite::route('brand', 'k' . $this->K), $lines['about']['Route']);
        $this->assertStringStartsWith('ImpBrand/', $lines['about']['Route']);

        ImpSuite::setProviders(['brand' => null]);
        $lines = array_column($this->kitAs(0)->checklist($this->K, 0)['Lines'], null, 'Key');
        $this->assertArrayNotHasKey('Route', $lines['about']);
        $this->assertArrayNotHasKey('Route', $lines['mark']);
    }

    public function testIsLiveWithNoActorAndTheBrandPageOff(): void
    {
        $this->completeChecklist($this->K);                                      // public_on stays 0
        $this->assertTrue((new ImpPressKit())->isLive($this->K, 0));             // actor 0
        $this->assertSame(['press'], array_column((new ImpPressKit())->profileLinks($this->K, 0, 0), 'Key'));
    }

    // -----------------------------------------------------------------------
    // Profile links
    // -----------------------------------------------------------------------

    public function testProfileLinks(): void
    {
        $kit = new ImpPressKit();
        $this->assertSame([], $kit->profileLinks($this->K, 0, $this->memberK));

        // A live players document at the kingdom: Downloads for a signed-in viewer.
        // The link shows only where the downloads page would list something:
        // the item needs its file, and a park sees it only when it is shown below and not hidden there.
        $doc = $this->pressItem($this->K, 0, ['type' => 'document', 'audience' => 'players', 'status' => 'live', 'current_version' => 1]);
        $this->assertSame([], $kit->profileLinks($this->K, 0, $this->memberK), 'No file yet.');
        $this->pressVersion($doc, []);
        $this->assertSame(['downloads'], array_column($kit->profileLinks($this->K, 0, $this->memberK), 'Key'));
        $this->assertDownloadsLinkMatchesPage(false);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_press_item SET show_below = 1 WHERE imp_press_item_id = {$doc}");
        $this->assertDownloadsLinkMatchesPage(true);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'imp_press_hide (kingdom_id, park_id, imp_press_item_id, hidden_by, hidden_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute([$this->K, $this->Y, $doc, $this->yOfficer]);
        $this->assertDownloadsLinkMatchesPage(false);
        $this->assertSame([], $kit->profileLinks($this->K, 0, 0), 'Signed out: no Downloads link.');

        $this->completeChecklist($this->K);
        $links = $kit->profileLinks($this->K, 0, $this->memberK);
        $this->assertSame(['press', 'downloads'], array_column($links, 'Key'));
        $this->assertSame(['Key' => 'press', 'Label' => 'Press', 'Icon' => 'fa-newspaper', 'Route' => 'ImpPress/kit/k' . $this->K], $links[0]);
        $this->assertSame(['Key' => 'downloads', 'Label' => 'Downloads', 'Icon' => 'fa-download', 'Route' => 'ImpPress/downloads/k' . $this->K], $links[1]);

        // A team item, a draft, or an expired item makes no Downloads link.
        // show_until is a site-local calendar day (ImpPressText::sqlLive): yesterday on PHP's clock.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET show_until = ? WHERE kingdom_id = ?')
            ->execute([date('Y-m-d', strtotime('-1 day')), $this->K]);
        $this->assertSame(['press'], array_column($kit->profileLinks($this->K, 0, $this->memberK), 'Key'));

        $this->impDisable($this->K);
        $this->assertSame([], $kit->profileLinks($this->K, 0, $this->memberK));
    }

    // -----------------------------------------------------------------------
    // Quota
    // -----------------------------------------------------------------------

    public function testQuotaIsAdminOnlyAndIgnoresDeletedVersions(): void
    {
        $this->assertSame(3, $this->kitAs($this->kOfficer)->setQuota($this->K, 0, 524288000)['Status']);
        $this->assertSame(1, $this->kitAs($this->admin)->setQuota($this->K, 0, 1048575)['Status']);
        $this->assertSame(1, $this->kitAs($this->admin)->setQuota($this->K, 0, 10737418241)['Status']);
        $this->assertNull($this->kitRow($this->K, 0));
        $r = $this->kitAs($this->admin)->setQuota($this->K, 0, 524288000);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(524288000, $this->kitAs($this->kOfficer)->get($this->K, 0)['QuotaBytes']);
        $this->assertSame(1, $this->auditCount('Imp::pressQuota'));

        $kit = new ImpPressKit();
        $a = $this->pressItem($this->K, 0, ['status' => 'live']);
        $this->pressVersion($a, ['bytes' => 1000]);
        $this->pressVersion($a, ['bytes' => 2000]);
        $this->pressVersion($a, ['bytes' => 4000, 'deleted_by' => $this->kOfficer, 'deleted_at' => date('Y-m-d H:i:s')]);
        $gone = $this->pressItem($this->K, 0, ['status' => 'deleted']);
        $this->pressVersion($gone, ['bytes' => 8000]);
        $park = $this->pressItem($this->K, $this->Y, ['status' => 'draft']);
        $this->pressVersion($park, ['bytes' => 16000]);
        $this->assertSame(3000, $kit->usedBytes($this->K, 0));
        $this->assertSame(16000, $kit->usedBytes($this->K, $this->Y));
        $this->assertSame(3000, $this->kitAs($this->kOfficer)->get($this->K, 0)['UsedBytes']);
    }

    // -----------------------------------------------------------------------
    // ImpPressBrand
    // -----------------------------------------------------------------------

    public function testAssetsShapeUsageAndAccent(): void
    {
        $this->brandSet($this->K, 0, [
            'about_short' => 'We are a kingdom of Amtgard.',
            'palette_json' => [['key' => 'c1', 'name' => 'Purple', 'hex' => '#5e2d79', 'role' => 'primary']],
            'rules_json' => [
                ['kind' => 'do', 'text' => 'Use the full name once.'],
                ['kind' => 'dont', 'text' => 'Never stretch the logo.'],
                ['kind' => 'dont', 'text' => 'SECRET INTERNAL RULE', 'internal' => true],
            ],
        ]);
        $id = $this->uploadMark($this->K, 0, 'Device', 0, ['clear_space' => 'medium', 'min_px' => 96, 'min_in' => 1.0]);
        $this->uploadMark($this->K, 0, 'Hidden device', 1);

        $a = (new ImpPressBrand())->assets($this->K, 0);
        $own = array_values(array_filter($a['Logos'], fn (array $l) => $l['From'] === 'k' . $this->K));
        $this->assertSame(['mark-' . $id], array_column($own, 'Key'));
        $this->assertSame('Device', $own[0]['Name']);
        $this->assertSame([['Key' => 'full', 'Label' => 'Full color', 'Ext' => 'png', 'W' => 32, 'H' => 24]], $own[0]['Variants']);
        $this->assertSame('#5e2d79', $a['Accent']);
        $this->assertSame('We are a kingdom of Amtgard.', $a['AboutShort']);
        $this->assertTrue($a['HasOwnMark']);
        // Updated is the brand row's DB date: compare on the database's own clock, not PHP's.
        $this->assertSame((string) $this->pdo->query('SELECT CURDATE()')->fetchColumn(), $a['Updated']);
        $this->assertSame('', $a['BrandPublicRoute']);
        $this->assertContains('Do: Use the full name once.', $a['Usage']);
        $this->assertContains("Don't: Never stretch the logo.", $a['Usage']);
        $this->assertContains("Device: keep 20% of the mark's height clear on every side.", $a['Usage']);
        $this->assertContains('Device: smallest size 1 in in print, 96 px on screen.', $a['Usage']);
        $this->assertStringNotContainsString('SECRET', (string) json_encode($a));
        $this->assertStringNotContainsString('Hidden device', (string) json_encode($a));

        $this->brandSet($this->K, 0, ['public_on' => 1]);
        $this->assertSame('ImpBrand/public/k' . $this->K, (new ImpPressBrand())->assets($this->K, 0)['BrandPublicRoute']);

        // IMP off: no Brand view, empty logos.
        $this->impDisable($this->K);
        $off = (new ImpPressBrand())->assets($this->K, 0);
        $this->assertSame([], $off['Logos']);
        $this->assertNull((new ImpPressBrand())->brandForKit($this->K, 0));
    }

    public function testAncestorLogoIsHeraldryUnlessTheAncestorIsPublic(): void
    {
        $this->orkHeraldry('kingdom', $this->K);
        $kLogo = $this->uploadMark($this->K, 0, 'Kingdom logo');
        $this->brandSet($this->K, 0, ['primary_kind' => 'mark', 'primary_mark_id' => $kLogo]);
        $kTok = 'k' . $this->K;

        // Kingdom page off and kingdom press page not live: its ORK heraldry, full colour only.
        $a = (new ImpPressBrand())->assets($this->K, $this->Y);
        $this->assertSame(['orkh-' . $kTok], $this->logoKeysFrom($a, $kTok));
        $this->assertSame(['orkh-a'], $this->logoKeysFrom($a, 'a'), 'Amtgard contributes its phoenix.');

        // The kingdom's brand page goes on: its uploaded primary mark instead.
        $this->brandSet($this->K, 0, ['public_on' => 1]);
        $a = (new ImpPressBrand())->assets($this->K, $this->Y);
        $this->assertSame(['mark-' . $kLogo], $this->logoKeysFrom($a, $kTok));

        // Brand page off again, but the kingdom's press page is live: still the uploaded mark.
        $this->brandSet($this->K, 0, ['public_on' => 0, 'about_short' => 'A kingdom.']);
        $this->pressKitRow($this->K, 0, ['contact_name' => 'C', 'contact_email' => 'c@example.org', 'contact_confirmed_at' => date('Y-m-d H:i:s')]);
        $this->assertTrue((new ImpPressKit())->isLive($this->K, 0));
        $a = (new ImpPressBrand())->assets($this->K, $this->Y);
        $this->assertSame(['mark-' . $kLogo], $this->logoKeysFrom($a, $kTok));
    }

    public function testVariantServesOnlyMarksInAssets(): void
    {
        $id = $this->uploadMark($this->K, 0, 'Device');
        $secret = $this->uploadMark($this->K, 0, 'Secret', 1);
        $pb = new ImpPressBrand();
        $this->assertNull($pb->variant($this->K, 0, 'internal-mark', 'full'));
        $this->assertNull($pb->variant($this->K, 0, 'mark-' . $secret, 'full'));
        $this->assertNull($pb->variant($this->K, 0, 'mark-' . $id, 'dark'), 'No dark file was uploaded.');
        $v = $pb->variant($this->K, 0, 'mark-' . $id, 'full');
        $this->assertNotNull($v);
        $this->assertFileExists($v['Path']);
        $this->assertSame('png', $v['Ext']);
        $this->assertStringEndsWith('-device-full-color.png', $v['Name']);

        // Ancestor's upload is not served to the park while the kingdom is not public; Amtgard's phoenix is.
        $this->assertNull($pb->variant($this->K, $this->Y, 'mark-' . $id, 'full'));
        $ph = $pb->variant($this->K, $this->Y, 'orkh-a', 'full');
        $this->assertNotNull($ph);
        $this->assertFileExists($ph['Path']);

        $this->impDisable($this->K);
        $this->assertNull((new ImpPressBrand())->variant($this->K, 0, 'mark-' . $id, 'full'));
    }

    public function testBrandForKitServesOnlyPressLogoUrlsAndNothingInternal(): void
    {
        $this->brandSet($this->K, 0, [
            'about_short' => 'We are a kingdom of Amtgard.',
            'voice_note' => 'SECRET VOICE NOTE', 'voice_internal' => 1,
            'rules_json' => [['kind' => 'dont', 'text' => 'SECRET INTERNAL RULE', 'internal' => true]],
        ]);
        $this->brandSet($this->K, 0, ['updated_by' => $this->kOfficer]);
        $this->uploadMark($this->K, 0, 'Device');
        $this->uploadMark($this->K, 0, 'SECRET MARK NAME', 1);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_brand_log (kingdom_id, park_id, actor_id, element, summary, before_json, after_json, created_at) VALUES (?, 0, ?, 'about', 'x', '{}', '{}', NOW())")
            ->execute([$this->K, $this->kOfficer]);

        $b = (new ImpPressBrand())->brandForKit($this->K, 0);
        $this->assertIsArray($b);
        $this->assertNotEmpty($b['marks']);
        $primaries = 0;
        foreach ($b['marks'] as $m) {
            $primaries += $m['primary'] ? 1 : 0;
            foreach ($m['versions'] as $v => $f) {
                if ($f === null) {
                    continue;
                }
                foreach (['url', 'master', 'thumb'] as $field) {
                    $this->assertStringStartsWith('ImpPress/logo/k' . $this->K . '.', $f[$field], "{$m['name']} {$v} {$field}");
                }
                $this->assertStringEndsWith('.' . $v, $f['url']);
            }
        }
        $this->assertSame(1, $primaries);
        $json = (string) json_encode($b);
        foreach (['ImpBrand/file/', 'SECRET MARK NAME', 'SECRET INTERNAL RULE', 'SECRET VOICE NOTE', 'impPkKO'] as $no) {
            $this->assertStringNotContainsString($no, $json, $no);
        }
        // Every rewritten URL names a logo variant() serves.
        $pb = new ImpPressBrand();
        foreach ($b['marks'] as $m) {
            $f = $m['versions']['full'];
            [, $key, $variant] = explode('.', substr($f['url'], strlen('ImpPress/logo/')));
            $this->assertNotNull($pb->variant($this->K, 0, $key, $variant), $f['url']);
        }
    }
    // -----------------------------------------------------------------------
    // Officer change (syncOfficers)
    // -----------------------------------------------------------------------

    public function testSyncOfficersFlagsOnlyARealChange(): void
    {
        $kit = $this->kitAs(0);
        $this->seat($this->K, 0, 'Monarch', $this->kOfficer);
        $this->seat($this->K, 0, 'Prime Minister', $this->memberK);

        // No kit row: nothing to flag, and no row is made.
        $this->assertFalse($kit->syncOfficers($this->K, 0));
        $this->assertNull($this->kitRow($this->K, 0), 'syncOfficers never creates a kit row.');

        // First call with a row stores the signature without flagging.
        $this->pressKitRow($this->K, 0);
        $this->assertFalse($kit->syncOfficers($this->K, 0));
        $row = $this->kitRow($this->K, 0);
        $this->assertSame('m' . $this->kOfficer . '-p' . $this->memberK, $row['officer_sig']);
        $this->assertNull($row['officer_changed_at']);

        // Unchanged: a no-op.
        $this->assertFalse($kit->syncOfficers($this->K, 0));
        $this->assertNull($this->kitRow($this->K, 0)['officer_changed_at']);

        // A changed PM flags and stamps officer_changed_at.
        $this->seat($this->K, 0, 'Prime Minister', $this->admin);
        $this->assertTrue($kit->syncOfficers($this->K, 0));
        $row = $this->kitRow($this->K, 0);
        $this->assertSame('m' . $this->kOfficer . '-p' . $this->admin, $row['officer_sig']);
        $this->assertNotNull($row['officer_changed_at']);
        $this->assertFalse($kit->syncOfficers($this->K, 0), 'The change is recorded once.');

        // Other roles do not count.
        $this->seat($this->K, 0, 'Champion', $this->yOfficer);
        $this->assertFalse($kit->syncOfficers($this->K, 0));

        // An emptied seat is a change too.
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . "officer WHERE kingdom_id = ? AND park_id = 0 AND role = 'Monarch'")->execute([$this->K]);
        $this->assertTrue($kit->syncOfficers($this->K, 0));
        $this->assertSame('m0-p' . $this->admin, $this->kitRow($this->K, 0)['officer_sig']);
    }

    public function testSyncOfficersReadsTheParksOwnSeatsAndAmtgardIsFalse(): void
    {
        $this->seat($this->K, 0, 'Monarch', $this->kOfficer);
        $this->seat($this->K, $this->Y, 'Monarch', $this->yOfficer);
        $this->pressKitRow($this->K, $this->Y);
        $kit = $this->kitAs(0);
        $this->assertFalse($kit->syncOfficers($this->K, $this->Y));
        $this->assertSame('m' . $this->yOfficer . '-p0', $this->kitRow($this->K, $this->Y)['officer_sig']);

        // A kingdom change leaves the park alone.
        $this->seat($this->K, 0, 'Monarch', $this->admin);
        $this->assertFalse($kit->syncOfficers($this->K, $this->Y));

        $this->assertFalse($kit->syncOfficers(0, 0));
    }

    // -----------------------------------------------------------------------
    // Hiding inherited items
    // -----------------------------------------------------------------------

    public function testHideOnlyAncestorsItemsAndOnlyManagers(): void
    {
        $memberY = $this->player('impPkMY', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $memberY);
        $sibling = $this->park($this->K, 'impPkS');
        $kItem = $this->pressItem($this->K, 0, ['status' => 'live', 'audience' => 'public', 'show_below' => 1, 'created_by' => $this->kOfficer]);
        $aItem = $this->pressItem(0, 0, ['status' => 'live', 'audience' => 'public', 'show_below' => 1, 'created_by' => $this->kOfficer]);
        $yItem = $this->pressItem($this->K, $this->Y, ['status' => 'live', 'created_by' => $this->yOfficer]);
        $sItem = $this->pressItem($this->K, $sibling, ['status' => 'live', 'created_by' => $this->yOfficer]);

        // Members cannot hide.
        $this->assertSame(3, $this->kitAs($memberY)->hide($this->K, $this->Y, $kItem, true)['Status']);
        $this->assertSame(0, $this->hideRows($this->K, $this->Y));

        $officer = $this->kitAs($this->yOfficer);
        $own = $officer->hide($this->K, $this->Y, $yItem, true);
        $this->assertSame([1, 'You can only hide items that come from above.'], [$own['Status'], $own['Error']]);
        $this->assertSame(1, $officer->hide($this->K, $this->Y, $sItem, true)['Status'], 'A sibling park is not above.');
        $this->assertSame(1, $officer->hide($this->K, $this->Y, 999999999, true)['Status']);
        $this->assertSame(1, $this->kitAs($this->kOfficer)->hide($this->K, 0, $kItem, true)['Status'], 'A kingdom cannot hide its own item.');

        $r = $officer->hide($this->K, $this->Y, $kItem, true);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertTrue($r['Hidden']);
        $this->assertSame(0, $officer->hide($this->K, $this->Y, $kItem, true)['Status'], 'Hiding twice is harmless.');
        $this->assertSame(0, $officer->hide($this->K, $this->Y, $aItem, true)['Status'], 'Amtgard is above a park too.');
        $ids = $officer->hiddenIds($this->K, $this->Y);
        sort($ids);
        $want = [$kItem, $aItem];
        sort($want);
        $this->assertSame($want, $ids);
        $this->assertSame([], $this->kitAs(0)->hiddenIds($this->K, 0), 'A park hiding an item hides it for that park only.');
        $this->assertSame(2, $this->auditCount('Imp::pressHide'), 'A repeat hide that changes nothing writes no audit row.');

        $u = $officer->hide($this->K, $this->Y, $kItem, false);
        $this->assertSame([0, false], [$u['Status'], $u['Hidden']]);
        $this->assertSame([$aItem], $this->kitAs(0)->hiddenIds($this->K, $this->Y));

        // The kingdom officer can hide an Amtgard item at the kingdom.
        $this->assertSame(0, $this->kitAs($this->kOfficer)->hide($this->K, 0, $aItem, true)['Status']);
        $this->assertSame([$aItem], $this->kitAs(0)->hiddenIds($this->K, 0));
    }

    // -----------------------------------------------------------------------
    // Event press kit (eventPrefill)
    // -----------------------------------------------------------------------

    public function testEventPrefillTakesTheNearestUpcomingOccurrenceOfOwnEvent(): void
    {
        $soon = date('Y-m-d 10:00:00', strtotime('+10 days'));
        $later = date('Y-m-d 10:00:00', strtotime('+40 days'));
        $past = date('Y-m-d 10:00:00', strtotime('-20 days'));
        $e = $this->event($this->K, $this->Y, 'Spring Fling', [$later, $past, $soon], 'published', ['city' => 'Springfield', 'province' => 'OR', 'address' => '1 Park Rd']);

        $r = $this->kitAs($this->memberK)->eventPrefill($this->K, 0, $e);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $ev = $r['Event'];
        $this->assertSame(['EventId', 'DetailId', 'Name', 'Start', 'End', 'City', 'Province', 'Address', 'Place'], array_keys($ev));
        $this->assertSame($e, $ev['EventId']);
        $this->assertSame('Spring Fling', $ev['Name']);
        $this->assertSame($soon, $ev['Start']);
        $this->assertSame(['Springfield', 'OR', '1 Park Rd'], [$ev['City'], $ev['Province'], $ev['Address']]);
        $parkName = (string) $this->pdo->query('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->Y)->fetchColumn();
        $this->assertSame($parkName, $ev['Place'], 'The host park names the place.');

        // The park's own team sees it too.
        $this->assertSame(0, $this->kitAs($this->yOfficer)->eventPrefill($this->K, $this->Y, $e)['Status']);

        // Only past occurrences: the most recent one.
        $old = date('Y-m-d 09:00:00', strtotime('-5 days'));
        $p = $this->event($this->K, 0, 'Coronation', [$past, $old], 'published', ['city' => 'Salem', 'province' => 'OR']);
        $pr = $this->kitAs($this->memberK)->eventPrefill($this->K, 0, $p);
        $this->assertSame(0, $pr['Status'], (string) $pr['Error']);
        $this->assertSame($old, $pr['Event']['Start']);
        $this->assertSame('Salem, OR', $pr['Event']['Place'], 'No host park: City, Province.');
    }

    public function testEventPrefillRefusesAnotherKingdomsEvent(): void
    {
        $k2 = $this->kingdom('impPkK2');
        $soon = date('Y-m-d 10:00:00', strtotime('+10 days'));
        $other = $this->event($k2, 0, 'Elsewhere', [$soon]);
        $draft = $this->event($this->K, 0, 'Not yet', [$soon], 'draft');
        $kOnly = $this->event($this->K, 0, 'Kingdom only', [$soon]);
        $none = $this->event($this->K, 0, 'No dates', []);
        $kit = $this->kitAs($this->kOfficer);

        $r = $kit->eventPrefill($this->K, 0, $other);
        $this->assertSame([1, "That event isn't on this calendar."], [$r['Status'], $r['Error']]);
        $this->assertSame(1, $kit->eventPrefill($this->K, 0, $draft)['Status'], 'Unpublished events are not offered.');
        $this->assertSame(1, $kit->eventPrefill($this->K, 0, $none)['Status']);
        $this->assertSame(1, $kit->eventPrefill($this->K, 0, 0)['Status']);
        $this->assertSame(1, $this->kitAs($this->yOfficer)->eventPrefill($this->K, $this->Y, $kOnly)['Status'], "A kingdom's event is not a park's.");
        $this->assertSame(0, $kit->eventPrefill($this->K, 0, $kOnly)['Status']);

        // Someone with no role at the scope is refused before any lookup.
        $stranger = $this->player('impPkX', $this->Y, $this->K);
        $this->assertSame(3, $this->kitAs($stranger)->eventPrefill($this->K, 0, $kOnly)['Status']);
    }

    /** The park's Downloads link and its downloads page agree. */
    private function assertDownloadsLinkMatchesPage(bool $shown): void
    {
        $keys = array_column((new ImpPressKit())->profileLinks($this->K, $this->Y, $this->yOfficer), 'Key');
        $this->assertSame($shown ? ['downloads'] : [], $keys);
        $this->assertCount($shown ? 1 : 0, (new ImpPressPublic())->downloads($this->yOfficer, $this->K, $this->Y)['Items']);
    }
}
