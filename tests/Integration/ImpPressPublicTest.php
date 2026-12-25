<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpPressPublic (presskit-design 4.3, 4.7, 4.8, 5.8; spec 5.6, 7.10): what
 * the press and players may read and download. The public kit, text items,
 * file, photo and logo bytes, and download counts without personal data.
 * Own items only: inheritance and scheduling arrive in Task 79.
 *
 * Org tree: kingdom K with park Y, and kingdom K2. kOfficer manages K,
 * memberK is an IMP member at K (and uploads the library photo), sideways is
 * an IMP member at K2, stranger is a signed-in player with no IMP role, admin
 * is an ORK admin. Every test builds the class with new ImpPressPublic()
 * (actor 0) and leaves the brand page off unless it says otherwise.
 */
final class ImpPressPublicTest extends TestCase
{
    use ImpBrandFixture;
    use ImpPressFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $K2 = 0;

    private int $kOfficer = 0;

    private int $memberK = 0;

    private int $sideways = 0;

    private int $stranger = 0;

    private int $admin = 0;

    private string $internalMarkName = 'SECRET INTERNAL MARK';

    private string $internalRuleText = 'SECRET INTERNAL RULE';

    private string $voiceNote = 'SECRET VOICE NOTE';

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');

        $this->K = $this->kingdom('impPbKing');
        $this->Y = $this->park($this->K, 'impPbPark');
        $this->K2 = $this->kingdom('impPbOther');
        $this->kOfficer = $this->player('impPbKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('impPbMem', $this->Y, $this->K);
        $this->pressMember($this->K, 0, $this->memberK);
        $this->sideways = $this->player('impPbSide', $this->Y, $this->K);
        $this->pressMember($this->K2, 0, $this->sideways);
        $this->stranger = $this->player('impPbStr', $this->Y, $this->K);
        $this->admin = $this->player('impPbAdm', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $this->pressCleanup();
        $this->impBrandCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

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

    private function disableImp(int $k): void
    {
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ?')->execute([$k]);
    }

    /** The site's local date: ImpPress's clock()['today'] is PHP-local, not the DB's (UTC) CURDATE(). */
    private function today(): string
    {
        return date('Y-m-d');
    }

    private function daysFromToday(int $n): string
    {
        return date('Y-m-d', strtotime(($n < 0 ? '' : '+') . $n . ' days'));
    }

    /** The database's date: download counts are bucketed by CURDATE(). */
    private function dbToday(): string
    {
        return (string) $this->scalar('SELECT CURDATE()');
    }

    /** A non-internal uploaded mark with a stored full-colour file. */
    private function uploadMark(int $k, int $p, string $name, int $internal = 0): int
    {
        return $this->brandMark($k, $p, ['name' => $name, 'internal' => $internal], [
            ['version' => 'full', 'ext' => 'png', 'width' => 32, 'height' => 24, 'transparent' => 1, 'src' => $this->tinyPng(true)],
        ]);
    }

    /** Contact confirmed, About written, a mark of its own; the brand page stays off. */
    private function makeKitLive(int $k, int $p = 0): void
    {
        $this->pressKitRow($k, $p, [
            'contact_name' => 'Kingdom Communications', 'contact_email' => 'press@example.org',
            'contact_confirmed_by' => $this->kOfficer, 'contact_confirmed_at' => date('Y-m-d H:i:s'),
        ]);
        $this->brandSet($k, $p, [
            'about_one' => 'A kingdom of Amtgard.', 'about_short' => 'We are a kingdom of Amtgard.',
            'about_long' => 'We are a kingdom of Amtgard, and we fight with foam.',
        ]);
        $this->uploadMark($k, $p, 'Device');
    }

    /** A live document uploaded by the officer at $audience; returns the item id. */
    private function fileItem(string $audience, string $title = 'Park list'): int
    {
        $r = $this->pressAs($this->kOfficer)->createFile($this->K, 0, [
            'Title' => $title, 'Summary' => 'Where we play.', 'Audience' => $audience, 'Attest' => true,
        ], $this->pressPdf(), 'kit.pdf');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $this->assertSame($audience, (string) $r['Audience']);
        return (int) $r['ItemId'];
    }

    /** A credit-required library photo by memberK, credited "Jo Smith", Press Use granted, published public. */
    private function publicPhotoItem(int &$photo = 0): int
    {
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_photo SET photographer_credit = ? WHERE imp_photo_id = ?')
            ->execute(['Jo Smith', $photo]);
        $this->assertSame(0, (int) $this->consentAs($this->memberK)->set($photo, true)['Status']);
        $r = $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'Shield wall at Spring War.', 'public');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $this->assertSame('public', (string) $r['Audience']);
        return (int) $r['ItemId'];
    }

    private function hidePhoto(int $photo): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = ?")->execute([$photo]);
    }

    /** A text item inserted live at audience public with $body. */
    private function textItem(string $type, array $body, array $cols = []): int
    {
        return $this->pressItem($this->K, 0, $cols + [
            'type' => $type, 'title' => 'Text ' . $type, 'summary' => 'Summary of ' . $type, 'audience' => 'public',
            'status' => 'live', 'body' => json_encode($body), 'published_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<string, list<string>> */
    private function iptc(string $jpeg): array
    {
        $info = [];
        getimagesizefromstring($jpeg, $info);
        $this->assertArrayHasKey('APP13', $info, 'The JPEG carries an IPTC block.');
        $parsed = iptcparse($info['APP13']);
        $this->assertIsArray($parsed);
        return $parsed;
    }

    /** @return list<string> */
    private function fixturePersonas(): array
    {
        $ids = implode(',', array_map('intval', $this->fx['mundane']));
        return $this->pdo->query('SELECT persona FROM ' . DB_PREFIX . "mundane WHERE mundane_id IN ({$ids})")->fetchAll(PDO::FETCH_COLUMN);
    }

    private function downloadRows(int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT version_no, day, viewer, n FROM ' . DB_PREFIX . 'imp_press_download WHERE imp_press_item_id = ? ORDER BY viewer');
        $st->execute([$itemId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // -----------------------------------------------------------------------
    // kit()
    // -----------------------------------------------------------------------

    public function testKitIsNullUntilTheChecklistIsCompleteAndWhileImpIsOff(): void
    {
        $pub = new ImpPressPublic();
        $this->assertNull($pub->kit($this->K, 0));
        $this->makeKitLive($this->K);
        $this->assertIsArray($pub->kit($this->K, 0));
        $this->disableImp($this->K);
        $this->assertNull($pub->kit($this->K, 0));
        $this->assertNull($pub->kit(999999, 0));
    }

    public function testKitWithNoActorAndTheBrandPageOffCarriesAboutAndOwnMarksOnly(): void
    {
        $this->makeKitLive($this->K);
        $this->brandSet($this->K, 0, [
            'voice_note' => $this->voiceNote, 'voice_internal' => 1,
            'rules_json' => [['kind' => 'dont', 'text' => $this->internalRuleText, 'internal' => true]],
        ]);
        $this->uploadMark($this->K, 0, $this->internalMarkName, 1);

        $kit = (new ImpPressPublic())->kit($this->K, 0);
        $this->assertIsArray($kit);
        $this->assertNotEmpty($kit['About']);
        $this->assertNotEmpty($kit['Logos']);
        $this->assertSame('We are a kingdom of Amtgard.', $kit['About'][0]['short']);
        $this->assertSame('k' . $this->K, $kit['About'][0]['from'], 'Own About first.');
        $this->assertSame(['one', 'short', 'long', 'from'], array_keys($kit['About'][0]));
        $json = (string) json_encode($kit);
        foreach ([$this->internalMarkName, $this->internalRuleText, $this->voiceNote] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertStringNotContainsString('ImpBrand/file/', $json);
        $this->assertIsArray($kit['Brand']);
        $this->assertNotEmpty($kit['Brand']['marks']);
        foreach ($kit['Brand']['marks'] as $m) {
            foreach ($m['versions'] as $v) {
                if ($v !== null) {
                    $this->assertStringStartsWith('ImpPress/logo/', $v['url']);
                }
            }
        }
        $this->assertSame('', $kit['BrandPublicRoute'], 'The brand page is off.');
        $this->assertSame(['Name' => 'Kingdom Communications', 'Email' => 'press@example.org', 'Phone' => '', 'Reply' => ''], $kit['Contact']);
        $this->assertSame('k' . $this->K, $kit['Scope']['token']);
        $this->assertStringContainsString('Press kit', $kit['Og']['title']);
        $this->assertSame('A kingdom of Amtgard.', $kit['Og']['description']);
        $this->assertStringContainsString('ImpPress/kit/k' . $this->K, $kit['Og']['url']);
        $this->assertSame(['factsheet', 'photos', 'documents', 'graphics'], array_keys($kit['Sections']));
        $this->assertArrayHasKey('Updated', $kit['BrandItem']);
    }

    public function testKitListsOwnPublicLiveUnblockedItemsOnly(): void
    {
        $this->makeKitLive($this->K);
        $doc = $this->fileItem('public', 'Park list');
        $this->fileItem('players', 'Players only list');
        $this->fileItem('team', 'Team only list');
        $photo = 0;
        $photoItem = $this->publicPhotoItem($photo);
        $fact = $this->textItem('factsheet', ['body' => "First fact.\n\nSecond fact.", 'facts' => null]);
        $this->textItem('statement', ['body' => 'A draft statement.'], ['status' => 'draft']);
        $this->pressItem($this->K2, 0, ['type' => 'release', 'title' => 'Elsewhere', 'audience' => 'public', 'status' => 'live',
            'body' => json_encode(['headline' => 'Elsewhere', 'date' => $this->today(), 'body' => 'x'])]);

        $kit = (new ImpPressPublic())->kit($this->K, 0);
        $this->assertIsArray($kit);
        $docs = $kit['Sections']['documents'];
        $this->assertSame([$doc], array_column($docs, 'ItemId'));
        $this->assertSame('ImpPress/file/' . $doc, $docs[0]['Url']);
        $this->assertSame('pdf', $docs[0]['Ext']);
        $this->assertSame('', $docs[0]['From']);
        $this->assertSame([], $kit['Sections']['graphics']);
        $this->assertSame([], $kit['News'], 'The draft statement and the other kingdom\'s release are not news here.');

        $photos = $kit['Sections']['photos'];
        $this->assertCount(1, $photos);
        $this->assertSame($photoItem, $photos[0]['ItemId']);
        $this->assertSame('Photo: Jo Smith', $photos[0]['CreditLine']);
        $this->assertTrue($photos[0]['CreditRequired']);
        $this->assertSame('ImpPress/photo/' . $photoItem . '.hires', $photos[0]['Hires']['Url']);
        $this->assertSame(24, $photos[0]['Hires']['W']);
        $this->assertStringContainsString('ImpPress/logo/', $kit['Og']['image'], 'A link card can not print a required credit, so it shows the logo.');
        $this->assertSame([32, 24], [$kit['Og']['image:width'], $kit['Og']['image:height']]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_photo SET credit_required = 0 WHERE imp_photo_id = ?')->execute([$photo]);
        $free = (new ImpPressPublic())->kit($this->K, 0)['Og'];
        $this->assertStringContainsString('ImpPress/photo/' . $photoItem . '.web', $free['image']);
        $this->assertSame('summary_large_image', $free['card']);

        $this->assertSame($fact, $kit['Sections']['factsheet']['ItemId']);
        $this->assertSame(['First fact.', 'Second fact.'], $kit['Sections']['factsheet']['Paragraphs']);

        $this->hidePhoto($photo);
        $this->assertSame([], (new ImpPressPublic())->kit($this->K, 0)['Sections']['photos'], 'A hidden photo leaves the page at once.');
    }

    public function testVisitListsAParksDaysAndTheAccountsBrandHolds(): void
    {
        $this->makeKitLive($this->K, $this->Y);
        $this->impEnable($this->K, $this->Y);
        $this->brandSet($this->K, $this->Y, ['website' => 'https://www.example.org/']);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "park SET city = 'Austin', province = 'TX', address = '' WHERE park_id = ?")->execute([$this->Y]);
        $ins = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "parkday (park_id, recurrence, week_of_month, week_day, month_day, time, purpose, online, address, city, province, postal_code, google_geocode, latitude, longitude, location, map_url, location_url, week_interval)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', '', 0, 0, '', '', '', ?)");
        $ins->execute([$this->Y, 'every-x-weeks', 0, 'Friday', 0, '19:00:00', 'arts-day', 1, '', '', '', 2]);
        $ins->execute([$this->Y, 'weekly', 0, 'Sunday', 0, '13:00:00', 'park-day', 0, '', '', '', 0]);

        $visit = (new ImpPressPublic())->kit($this->K, $this->Y)['Visit'];
        $this->assertSame(['Every Sunday at 1:00 PM', 'Every other Friday at 7:00 PM'], array_column($visit['Days'], 'When'));
        $this->assertSame(['Austin, TX', ''], array_column($visit['Days'], 'Place'), 'An online day has no place.');
        $this->assertStringContainsString('query=Austin%2C%20TX', $visit['Days'][0]['MapUrl']);
        $this->assertSame(['Website', 'ORK'], array_column($visit['Links'], 'Label'));
        $this->assertSame('example.org', $visit['Links'][0]['Text']);

        $this->makeKitLive($this->K);
        $this->assertSame([], (new ImpPressPublic())->kit($this->K, 0)['Visit']['Days'], 'A kingdom has no park day of its own.');
    }

    public function testParkDayWhen(): void
    {
        $say = static fn (array $d): string => ImpPressPublic::parkDayWhen($d + ['week_day' => 'Saturday', 'time' => '12:30:00']);
        $this->assertSame('Every Saturday at 12:30 PM', $say(['recurrence' => 'weekly']));
        $this->assertSame('The 2nd Saturday of every month at 12:30 PM', $say(['recurrence' => 'week-of-month', 'week_of_month' => 2]));
        $this->assertSame('The 11th of every month at 12:30 PM', $say(['recurrence' => 'monthly', 'month_day' => 11]));
        $this->assertSame('Every 3 weeks on Saturday', $say(['recurrence' => 'every-x-weeks', 'week_interval' => 3, 'time' => '00:00:00']));
        $this->assertSame('', $say(['recurrence' => 'weekly', 'week_day' => 'None']));
    }

    public function testNewsMergesReleasesAndStatementsNewestFirst(): void
    {
        $this->makeKitLive($this->K);
        $release = $this->textItem('release', ['headline' => 'Spring War', 'date' => $this->daysFromToday(-2), 'body' => 'It happens in May.'], [
            'title' => 'Spring War', 'published_at' => date('Y-m-d H:i:s', time() - 3 * 86400),
        ]);
        $statement = $this->textItem('statement', ['body' => 'We stand together.'], ['title' => 'A statement']);
        $kit = (new ImpPressPublic())->kit($this->K, 0);
        $this->assertSame([$statement, $release], array_column($kit['News'], 'ItemId'));
        $this->assertSame(['statement', 'release'], array_column($kit['News'], 'Type'));
        $this->assertSame($this->daysFromToday(-2), $kit['News'][1]['Date'], 'A release is dated by its dateline.');
        $this->assertSame('ImpPress/read/' . $statement, $kit['News'][0]['Url']);
    }

    public function testNoPersonalDataInTheKit(): void
    {
        $this->makeKitLive($this->K);
        $this->fileItem('public');
        $this->publicPhotoItem();
        $this->textItem('statement', ['body' => 'We stand together.']);
        $pub = new ImpPressPublic();
        $json = (string) json_encode($pub->kit($this->K, 0));
        $this->assertNotSame('null', $json);
        foreach ($this->fixturePersonas() as $name) {
            $this->assertStringNotContainsString((string) $name, $json);
        }
        $this->assertStringNotContainsString('@example.test', $json, 'No player email.');
    }

    // -----------------------------------------------------------------------
    // Photos
    // -----------------------------------------------------------------------

    public function testAPressPhotoLeavesThePublicPageAtOnce(): void
    {
        $pub = new ImpPressPublic();
        $photo = 0;
        $item = $this->publicPhotoItem($photo);
        $this->assertNotNull($pub->photoFor(0, $item, 'web'));
        $this->consentAs($this->memberK)->set($photo, false);
        $this->assertNull($pub->photoFor(0, $item, 'web'));
        $this->assertNotNull($pub->photoFor($this->kOfficer, $item, 'web'), 'The team still sees a photo whose consent was withdrawn.');
        $this->consentAs($this->memberK)->set($photo, true);
        $this->hidePhoto($photo);
        $this->assertNull($pub->photoFor(0, $item, 'hires'));
        $this->assertNull($pub->photoFor($this->kOfficer, $item, 'hires'), 'Bytes are refused to everyone while the photo is not active.');
        $this->assertNull($pub->photoFor($this->admin, $item, 'thumb'));
    }

    public function testACreditTravelsInTheNameAndTheIptcFields(): void
    {
        $pub = new ImpPressPublic();
        $item = $this->publicPhotoItem();
        $f = $pub->photoFor(0, $item, 'hires');
        $this->assertNotNull($f);
        $this->assertStringContainsString('-photo-by-jo-smith-hires.jpg', $f['Name']);
        $this->assertFalse($f['Inline']);
        $this->assertSame('image/jpeg', $f['Mime']);
        $iptc = $this->iptc($f['Bytes']);
        $this->assertSame('Photo: Jo Smith', $iptc['2#110'][0]);
        $this->assertSame('Jo Smith', $iptc['2#080'][0]);
        $this->assertStringContainsString('credit required', $iptc['2#116'][0]);
        $this->assertSame('Shield wall at Spring War.', $iptc['2#120'][0]);

        $web = $pub->photoFor(0, $item, 'web');
        $this->assertNotNull($web);
        $this->assertStringContainsString('-photo-by-jo-smith-web.jpg', $web['Name']);
        $this->assertSame('Photo: Jo Smith', $this->iptc($web['Bytes'])['2#110'][0]);

        $thumb = $pub->photoFor(0, $item, 'thumb');
        $this->assertNotNull($thumb);
        $this->assertTrue($thumb['Inline']);
        $this->assertNull($pub->photoFor(0, $item, 'huge'));
    }

    public function testATeamPhotoIsForTheTeamOnly(): void
    {
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $item = (int) $this->pressAs($this->kOfficer)->addPhoto($this->K, 0, $photo, 'A caption.', 'team')['ItemId'];
        $pub = new ImpPressPublic();
        $this->assertNull($pub->photoFor(0, $item, 'web'));
        $this->assertNull($pub->photoFor($this->stranger, $item, 'web'));
        $this->assertNull($pub->photoFor($this->sideways, $item, 'web'));
        $this->assertNotNull($pub->photoFor($this->memberK, $item, 'web'));
        $this->assertNotNull($pub->photoFor($this->admin, $item, 'web'));
    }

    // -----------------------------------------------------------------------
    // Files
    // -----------------------------------------------------------------------

    public function testFileForMatrix(): void
    {
        $pub = new ImpPressPublic();
        $items = ['public' => $this->fileItem('public'), 'players' => $this->fileItem('players'), 'team' => $this->fileItem('team')];
        foreach ($items as $id) {
            $r = $this->pressAs($this->kOfficer)->addVersion($id, 'New park day time', true, $this->pressPdf(), 'kit.pdf');
            $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        }
        $viewers = [
            'out' => 0, 'stranger' => $this->stranger, 'sideways' => $this->sideways,
            'member' => $this->memberK, 'manager' => $this->kOfficer, 'admin' => $this->admin,
        ];
        $expectCurrent = [
            'public' => ['out' => true, 'stranger' => true, 'sideways' => true, 'member' => true, 'manager' => true, 'admin' => true],
            'players' => ['out' => false, 'stranger' => true, 'sideways' => true, 'member' => true, 'manager' => true, 'admin' => true],
            'team' => ['out' => false, 'stranger' => false, 'sideways' => false, 'member' => true, 'manager' => true, 'admin' => true],
        ];
        $teamOnly = ['out' => false, 'stranger' => false, 'sideways' => false, 'member' => true, 'manager' => true, 'admin' => true];
        foreach ($items as $aud => $id) {
            foreach ($viewers as $who => $uid) {
                $cur = $pub->fileFor($uid, $id);
                $this->assertSame($expectCurrent[$aud][$who], $cur !== null, "{$aud} item, current version, {$who}");
                $this->assertSame($expectCurrent[$aud][$who], $pub->fileFor($uid, $id, 2) !== null, "{$aud} item, version 2 by number, {$who}");
                $this->assertSame($teamOnly[$who], $pub->fileFor($uid, $id, 1) !== null, "{$aud} item, old version, {$who}");
            }
        }
        $f = $pub->fileFor(0, $items['public']);
        $this->assertSame(2, $f['VersionNo']);
        $this->assertSame('pdf', $f['Kind']);
        $this->assertFileExists($f['Path']);
        $this->assertGreaterThan(0, $f['Bytes']);
        $this->assertMatchesRegularExpression('/-park-list-v2\.pdf$/', $f['Name']);
        $this->assertNull($pub->fileFor($this->admin, $items['public'], 3), 'No such version.');

        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->deleteVersion($items['team'], 1)['Status']);
        $this->assertNull($pub->fileFor($this->admin, $items['team'], 1), 'A deleted version is gone for everyone.');
        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->delete($items['players'])['Status']);
        $this->assertNull($pub->fileFor($this->admin, $items['players']), 'A deleted item is gone for everyone.');
    }

    public function testAPublicFileLinkOutlivesThePressPageButNotImpBeingOff(): void
    {
        $pub = new ImpPressPublic();
        $doc = $this->fileItem('public');
        $this->assertNull($pub->kit($this->K, 0), 'No contact: no press page.');
        $this->assertNotNull($pub->fileFor(0, $doc));
        $this->disableImp($this->K);
        $this->assertNull($pub->fileFor(0, $doc));
        $this->assertNull($pub->fileFor($this->stranger, $doc));
    }

    public function testAnItemWithItsShowUntilClearedIsServed(): void
    {
        $pub = new ImpPressPublic();
        $doc = $this->fileItem('public');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET show_until = ? WHERE imp_press_item_id = ?')
            ->execute([$this->daysFromToday(-1), $doc]);
        $this->assertNull($pub->fileFor(0, $doc), 'Expired.');
        $r = $this->pressAs($this->kOfficer)->setMeta($doc, ['ShowUntil' => '']);
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $this->assertNotNull($pub->fileFor(0, $doc));
    }

    public function testDownloadsAndTheirCount(): void
    {
        $pub = new ImpPressPublic();
        $public = $this->fileItem('public', 'Public list');
        $players = $this->fileItem('players', 'Players list');
        $this->fileItem('team', 'Team list');
        $this->publicPhotoItem();
        $this->textItem('statement', ['body' => 'Words.']);

        $this->assertSame(2, $pub->downloadsCount($this->K, 0));
        $r = $pub->downloads($this->stranger, $this->K, 0);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertEqualsCanonicalizing([$public, $players], array_column($r['Items'], 'ItemId'));
        $this->assertSame('k' . $this->K, $r['Scope']['token']);
        $this->assertSame(3, $pub->downloads(0, $this->K, 0)['Status'], 'Signed-in players only.');
        $this->assertSame(1, $pub->downloads($this->stranger, 999999, 0)['Status']);
        $this->disableImp($this->K);
        $this->assertSame(1, $pub->downloads($this->stranger, $this->K, 0)['Status']);
        $this->assertSame(0, $pub->downloadsCount($this->K, 0));
    }

    public function testCountDownloadSkipsBotsEmptyAgentsAndThumbs(): void
    {
        $pub = new ImpPressPublic();
        $doc = $this->fileItem('public');
        $pub->countDownload($doc, 1, false, 'Mozilla/5.0');
        $pub->countDownload($doc, 1, false, 'Mozilla/5.0');
        $pub->countDownload($doc, 1, true, 'Mozilla/5.0 (Macintosh)');
        $pub->countDownload($doc, 1, false, 'Googlebot/2.1');
        $pub->countDownload($doc, 1, false, 'facebookexternalhit/1.1');
        $pub->countDownload($doc, 1, false, '');
        $rows = $this->downloadRows($doc);
        $this->assertSame([
            ['version_no' => 1, 'day' => $this->dbToday(), 'viewer' => 'public', 'n' => 2],
            ['version_no' => 1, 'day' => $this->dbToday(), 'viewer' => 'signed', 'n' => 1],
        ], array_map(static fn ($r) => ['version_no' => (int) $r['version_no'], 'day' => $r['day'], 'viewer' => $r['viewer'], 'n' => (int) $r['n']], $rows));

        $photoItem = $this->publicPhotoItem();
        $this->assertNotNull($pub->photoFor(0, $photoItem, 'thumb'));
        $this->assertSame([], $this->downloadRows($photoItem), 'Reading a photo never counts by itself.');
        $pub->countDownload(0, 0, false, 'Mozilla/5.0');   // never throws
        $this->assertSame(1, preg_match(ImpPressPublic::BOT_UA, 'python-requests/2.31'));
        $this->assertSame(['thumb', 'web', 'hires'], ImpPressPublic::PHOTO_VARIANTS);
    }

    // -----------------------------------------------------------------------
    // Scheduled releases (S-SHOULD-1)
    // -----------------------------------------------------------------------

    private function kitAs(int $uid): ImpPressKit
    {
        $k = new ImpPressKit();
        $k->setActor($uid);
        return $k;
    }

    private function draftRelease(int $k, int $p, string $headline): int
    {
        $r = $this->pressAs($this->kOfficer)->saveText($k, $p, 0, 'release', [
            'Body' => ['headline' => $headline, 'date' => $this->today(), 'body' => 'It happens in May.'],
            'Summary' => 'A release.',
        ]);
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        return (int) $r['ItemId'];
    }

    private function publishAt(int $itemId): string
    {
        return (string) $this->scalar('SELECT COALESCE(publish_at, \'\') FROM ' . DB_PREFIX . 'imp_press_item WHERE imp_press_item_id = ' . $itemId);
    }

    public function testAScheduledReleaseAppearsOnlyAfterItsTime(): void
    {
        $this->makeKitLive($this->K);
        $release = $this->draftRelease($this->K, 0, 'Spring War');
        // publish_at is stored in UTC: give the time in UTC so it is stored as given.
        $at = (string) $this->scalar('SELECT DATE_FORMAT(UTC_TIMESTAMP() + INTERVAL 2 DAY, \'%Y-%m-%d %H:%i:00\')');
        $r = $this->pressAs($this->kOfficer)->publish($release, 'public', $at, 'UTC');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $this->assertSame('scheduled', $r['Item']['State']);
        $this->assertSame($at, $this->publishAt($release));

        $pub = new ImpPressPublic();
        $this->assertNotContains($release, array_column($pub->kit($this->K, 0)['News'], 'ItemId'));
        $this->assertNull($pub->item(0, $release), 'Not readable before its time.');

        $chips = $this->pressAs($this->kOfficer)->suiteCalendarEntries($this->K, 0, $this->today(), $this->daysFromToday(7));
        $scheduled = array_values(array_filter($chips, static fn ($c) => $c['Kind'] === 'scheduled'));
        $this->assertCount(1, $scheduled);
        // The chip shows the site's local time.
        $local = (new DateTime($at, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $this->assertSame($local->format('Y-m-d'), $scheduled[0]['Date']);
        $this->assertSame($local->format('H:i'), $scheduled[0]['Time']);

        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET publish_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE imp_press_item_id = ?')->execute([$release]);
        $this->assertContains($release, array_column((new ImpPressPublic())->kit($this->K, 0)['News'], 'ItemId'));
        $this->assertNotNull((new ImpPressPublic())->item(0, $release));
    }

    public function testPublishAtIsForManagersReleasesAndStatementsAndTheFutureOnly(): void
    {
        $future = (string) $this->scalar('SELECT DATE_FORMAT(NOW() + INTERVAL 1 DAY, \'%Y-%m-%d %H:%i\')');
        $past = (string) $this->scalar('SELECT DATE_FORMAT(NOW() - INTERVAL 1 DAY, \'%Y-%m-%d %H:%i\')');

        $byMember = $this->draftRelease($this->K, 0, 'Member release');
        $this->assertSame(0, (int) $this->pressAs($this->memberK)->publish($byMember, 'players', $future)['Status']);
        $this->assertSame('', $this->publishAt($byMember), 'A member publishes now.');

        $pastRelease = $this->draftRelease($this->K, 0, 'Past release');
        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->publish($pastRelease, 'public', $past)['Status']);
        $this->assertSame('', $this->publishAt($pastRelease), 'A past time publishes now.');

        $doc = $this->fileItem('team');
        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->publish($doc, 'public', $future)['Status']);
        $this->assertSame('', $this->publishAt($doc), 'Only releases and statements are scheduled.');

        $bad = $this->draftRelease($this->K, 0, 'Bad time');
        $this->assertSame(1, (int) $this->pressAs($this->kOfficer)->publish($bad, 'public', 'next tuesday')['Status']);
    }

    // -----------------------------------------------------------------------
    // Inherited items (S-SHOULD-5)
    // -----------------------------------------------------------------------

    public function testKingdomItemWithShowBelowAppearsOnTheParkPageUntilTheParkHidesIt(): void
    {
        $this->makeKitLive($this->K, $this->Y);
        $below = $this->fileItem('public', 'Kingdom handbook');
        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->setMeta($below, ['ShowBelow' => true])['Status']);
        $notBelow = $this->fileItem('public', 'Kingdom only');
        $teamBelow = $this->fileItem('team', 'Kingdom team');
        $this->pressAs($this->kOfficer)->setMeta($teamBelow, ['ShowBelow' => true]);
        $release = $this->textItem('release', ['headline' => 'Kingdom news', 'date' => $this->today(), 'body' => 'x'], ['title' => 'Kingdom news', 'show_below' => 1]);

        $kit = (new ImpPressPublic())->kit($this->K, $this->Y);
        $this->assertIsArray($kit);
        $docs = array_column($kit['Sections']['documents'], null, 'ItemId');
        $this->assertArrayHasKey($below, $docs);
        $this->assertNotSame('', $docs[$below]['From'], 'Labelled with the kingdom it comes from.');
        $this->assertArrayNotHasKey($notBelow, $docs, 'A kingdom item without show below stays on the kingdom page.');
        $this->assertArrayNotHasKey($teamBelow, $docs, 'Only public items reach the public page.');
        $news = array_column($kit['News'], null, 'ItemId');
        $this->assertArrayHasKey($release, $news);
        $this->assertNotSame('', $news[$release]['From']);

        // The park's players see the kingdom's handbook in their downloads too.
        $dl = (new ImpPressPublic())->downloads($this->stranger, $this->K, $this->Y);
        $this->assertContains($below, array_column($dl['Items'], 'ItemId'));
        $this->assertNotContains($notBelow, array_column($dl['Items'], 'ItemId'));

        // The park's team sees it in its Inherited list, and can hide it.
        $list = $this->pressAs($this->kOfficer)->teamList($this->K, $this->Y);
        $this->assertSame(0, (int) $list['Status'], (string) $list['Error']);
        $inherited = array_column($list['Inherited'], null, 'ItemId');
        $this->assertArrayHasKey($below, $inherited);
        $this->assertArrayHasKey($notBelow, $inherited, 'The team sees every live item from above.');
        $this->assertTrue($inherited[$below]['Inherited']);
        $this->assertTrue($inherited[$below]['CanHideHere']);
        $this->assertFalse($inherited[$notBelow]['CanHideHere']);
        $this->assertFalse($inherited[$below]['CanEdit']);
        $this->assertFalse($inherited[$below]['HiddenHere']);

        $this->assertSame(0, (int) $this->kitAs($this->kOfficer)->hide($this->K, $this->Y, $below, true)['Status']);
        $kit = (new ImpPressPublic())->kit($this->K, $this->Y);
        $this->assertNotContains($below, array_column($kit['Sections']['documents'], 'ItemId'));
        $this->assertNotContains($below, array_column((new ImpPressPublic())->downloads($this->stranger, $this->K, $this->Y)['Items'], 'ItemId'));
        $this->assertTrue(array_column($this->pressAs($this->kOfficer)->teamList($this->K, $this->Y)['Inherited'], null, 'ItemId')[$below]['HiddenHere']);
        $this->assertNull($kit['Parent'], 'The kingdom page is not live yet.');
        $this->makeKitLive($this->K);
        $this->assertContains($below, array_column((new ImpPressPublic())->kit($this->K, 0)['Sections']['documents'], 'ItemId'), 'Still on the kingdom page.');
        $this->assertSame('ImpPress/kit/k' . $this->K, (new ImpPressPublic())->kit($this->K, $this->Y)['Parent']['Url']);
    }

    public function testInheritedItemsAreTheLiveOnesFromAbove(): void
    {
        $this->pressMember($this->K, $this->Y, $this->stranger);
        $live = $this->fileItem('players', 'Live from above');
        $draft = $this->pressItem($this->K, 0, ['type' => 'statement', 'title' => 'Draft from above', 'status' => 'draft']);
        $list = $this->pressAs($this->stranger)->teamList($this->K, $this->Y);
        $ids = array_column($list['Inherited'], 'ItemId');
        $this->assertContains($live, $ids);
        $this->assertNotContains($draft, $ids);
        $this->assertNotContains($live, array_column($list['Items'], 'ItemId'));
    }

    // -----------------------------------------------------------------------
    // item(), logoFor(), takedownContact()
    // -----------------------------------------------------------------------

    public function testItemHonoursTheAudienceAndPreviewIsTeamOnly(): void
    {
        $pub = new ImpPressPublic();
        $publicRelease = $this->textItem('release', ['headline' => 'Spring War', 'city' => 'Austin', 'date' => $this->today(), 'body' => "It happens in May.\n\nBring water."], ['title' => 'Spring War']);
        $playersStatement = $this->textItem('statement', ['body' => 'For players.'], ['audience' => 'players']);
        $teamStatement = $this->textItem('statement', ['body' => 'For the team.'], ['audience' => 'team']);
        $draft = $this->textItem('statement', [], ['status' => 'draft', 'draft_body' => json_encode(['body' => 'Not yet.'])]);
        $doc = $this->fileItem('public');

        $r = $pub->item(0, $publicRelease);
        $this->assertNotNull($r);
        $this->assertSame(['It happens in May.', 'Bring water.'], $r['Paragraphs']);
        $this->assertFalse($r['IsTeam']);
        $this->assertArrayNotHasKey('Email', $r);
        $this->assertStringEndsWith('###', $r['Plain']);
        $this->assertSame('', $r['KitUrl'], 'The press page is not live.');

        $this->assertNull($pub->item(0, $playersStatement));
        $this->assertNotNull($pub->item($this->stranger, $playersStatement));
        $this->assertNull($pub->item($this->stranger, $teamStatement));
        $this->assertNull($pub->item($this->sideways, $teamStatement));
        $team = $pub->item($this->memberK, $teamStatement);
        $this->assertNotNull($team);
        $this->assertTrue($team['IsTeam']);
        $this->assertArrayHasKey('Email', $team);

        $this->assertNull($pub->item($this->stranger, $draft, true));
        $this->assertNull($pub->item(0, $publicRelease, true), 'Preview is team-only.');
        $prev = $pub->item($this->memberK, $draft, true);
        $this->assertNotNull($prev);
        $this->assertSame(['Not yet.'], $prev['Paragraphs']);
        $this->assertNull($pub->item($this->admin, $doc), 'Only text items have a read page.');

        $this->makeKitLive($this->K);
        $this->assertStringContainsString('ImpPress/kit/k' . $this->K, $pub->item(0, $publicRelease)['KitUrl']);
        $this->disableImp($this->K);
        $this->assertNull($pub->item(0, $publicRelease));
    }

    public function testLogoForNeedsALivePageOrARole(): void
    {
        $pub = new ImpPressPublic();
        $mark = $this->uploadMark($this->K, 0, 'Device');
        $key = 'mark-' . $mark;
        $this->assertNull($pub->logoFor(0, $this->K, 0, $key, 'full'), 'Not live, no role.');
        $this->assertNull($pub->logoFor($this->stranger, $this->K, 0, $key, 'full'));
        $this->assertNull($pub->logoFor($this->sideways, $this->K, 0, $key, 'full'));
        $m = $pub->logoFor($this->memberK, $this->K, 0, $key, 'full');
        $this->assertNotNull($m);
        $this->assertFileExists($m['Path']);
        $this->assertSame('image/png', $m['Mime']);
        $this->assertStringEndsWith('.png', $m['Name']);

        $this->makeKitLive($this->K);
        $this->assertNotNull($pub->logoFor(0, $this->K, 0, $key, 'full'));
        $this->assertNull($pub->logoFor(0, $this->K, 0, $key, 'dark'), 'No such variant.');
        $this->assertNull($pub->logoFor(0, $this->K, 0, '../etc', 'full'));
        $this->disableImp($this->K);
        $this->assertNull($pub->logoFor($this->memberK, $this->K, 0, $key, 'full'));
    }

    public function testTakedownContactNeedsAValidEmail(): void
    {
        $expect = defined('IMP_TAKEDOWN_CONTACT') && filter_var((string) IMP_TAKEDOWN_CONTACT, FILTER_VALIDATE_EMAIL) !== false
            ? (string) IMP_TAKEDOWN_CONTACT : '';
        $this->assertSame($expect, ImpPressPublic::takedownContact());
    }

    public function testAStaleDraftSaveIsRefusedUntilItIsSentKnowingly(): void
    {
        $id = $this->draftRelease($this->K, 0, 'Spring War');
        $press = $this->pressAs($this->kOfficer);
        $save = fn (string $headline, string $rev): array => $press->saveText($this->K, 0, $id, 'release', [
            'Body' => ['headline' => $headline, 'date' => $this->today(), 'body' => 'It happens in May.'], 'Summary' => 'A release.', 'Rev' => $rev,
        ]);
        $rev = (string) $press->get($id, $this->K, 0)['Rev'];
        $theirs = $save('Theirs', $rev);
        $this->assertSame(0, (int) $theirs['Status'], (string) $theirs['Error']);
        $mine = $save('Mine', $rev);
        $this->assertSame([1, true, $theirs['Rev']], [(int) $mine['Status'], $mine['Conflict'] ?? false, $mine['Rev'] ?? '']);
        $this->assertSame('Theirs', $press->get($id, $this->K, 0)['DraftBody']['headline']);
        $this->assertSame(0, (int) $save('Mine', (string) $mine['Rev'])['Status']);
        $this->assertSame('Mine', $press->get($id, $this->K, 0)['DraftBody']['headline']);
    }
}
