<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Press Kit clocks and links (IMP suite final review, group G01):
 *
 * - A scheduled release's publish_at is a wall-clock time in the browser's
 *   zone, stored in UTC and compared with UTC_TIMESTAMP() (PHP runs in the
 *   site's zone, the database in UTC). show_until is a site-local calendar
 *   day.
 * - A release started from an event stores its link (event_calendardetail_id)
 *   when the event is one the scope may use, and publish then defaults Show
 *   until to the event's end + 30 days.
 * - attention() does not count an expired live item as due or blocked.
 * - The editor keeps an officer's audience a member may not choose.
 *
 * Org tree: kingdom K with park Y, and kingdom K2. kOfficer manages K,
 * memberK is an IMP member at K.
 */
final class ImpPressScheduleTest extends TestCase
{
    use ImpPressFixture;
    use ImpTplRender;

    private int $K = 0;

    private int $Y = 0;

    private int $K2 = 0;

    private int $kOfficer = 0;

    private int $memberK = 0;

    private string $prevZone = '';

    /** ork_event rows this test wrote (their calendar details go with them). @var list<int> */
    private array $eventRows = [];

    protected function setUp(): void
    {
        $this->prevZone = date_default_timezone_get();
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');

        $this->K = $this->kingdom('impScK');
        $this->Y = $this->park($this->K, 'impScY');
        $this->K2 = $this->kingdom('impScK2');
        $this->kOfficer = $this->player('impScKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('impScM', $this->Y, $this->K);
        $this->pressMember($this->K, 0, $this->memberK);
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->prevZone !== '' ? $this->prevZone : 'America/Chicago');
        if (isset($this->pdo)) {
            foreach ($this->eventRows as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . (int) $id);
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $id);
            }
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
        }
        $this->pressCleanup();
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

    /** @return array<string, mixed> */
    private function itemRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_press_item WHERE imp_press_item_id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($r, "item {$id}");
        return $r;
    }

    private function draftRelease(int $k, string $headline, array $more = []): int
    {
        $r = $this->pressAs($this->kOfficer)->saveText($k, 0, 0, 'release', $more + [
            'Body' => ['headline' => $headline, 'date' => date('Y-m-d'), 'body' => 'It happens in May.', 'city' => 'Austin'],
            'Summary' => 'A release.',
        ]);
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        return (int) $r['ItemId'];
    }

    /** $local ('Y-m-d H:i') read in $zone, as 'Y-m-d H:i:s' UTC. */
    private static function utc(string $local, string $zone): string
    {
        return DateTimeImmutable::createFromFormat('!Y-m-d H:i', $local, new DateTimeZone($zone))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Now + $hours on $zone's wall clock, as 'Y-m-d H:i'. */
    private static function ahead(string $zone, int $hours): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($zone)))->modify(($hours >= 0 ? '+' : '') . $hours . ' hours')->format('Y-m-d H:i');
    }

    /** Whether ImpPressText::sqlLive() counts the item live right now. */
    private function sqlLiveNow(int $id): bool
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_press_item i WHERE i.imp_press_item_id = ' . $id
            . ' AND ' . ImpPressText::sqlLive('i')) === 1;
    }

    /** An event at [k,p] with one calendar detail ending at $end; returns [eventId, detailId]. */
    private function event(int $k, int $p, string $name, string $start, string $end, string $status = 'published'): array
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, ?, ?)')
            ->execute([$k, $p, $name, $status]);
        $eventId = (int) $this->pdo->lastInsertId();
        $this->eventRows[] = $eventId;
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_calendardetail
             (event_id, at_park_id, current, price, event_start, event_end, description, url, url_name, address, province,
              postal_code, city, country, map_url, map_url_name, google_geocode, location, latitude, longitude)
             VALUES (?, 0, 1, 0, ?, ?, \'\', \'\', \'\', \'\', \'\', \'\', \'\', \'\', \'\', \'\', \'\', \'\', 0, 0)'
        )->execute([$eventId, $start, $end]);
        return [$eventId, (int) $this->pdo->lastInsertId()];
    }

    // -----------------------------------------------------------------------
    // Scheduling: local wall-clock in, UTC stored
    // -----------------------------------------------------------------------

    public function testATimeTwoHoursAheadInChicagoStaysScheduledAndIsStoredInUtc(): void
    {
        $id = $this->draftRelease($this->K, 'Spring War');
        $local = self::ahead('America/Chicago', 2);
        $r = $this->pressAs($this->kOfficer)->publish($id, 'public', $local, 'America/Chicago');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $this->assertSame('scheduled', $r['Item']['State'], 'Two hours ahead in Chicago is still in the future.');

        $stored = (string) $this->itemRow($id)['publish_at'];
        $this->assertSame(self::utc($local, 'America/Chicago'), $stored, 'publish_at is the UTC conversion.');
        $this->assertSame($stored, $r['Item']['PublishAtUtc']);
        $siteLocal = (new DateTimeImmutable($stored, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        $this->assertSame($siteLocal, $r['Item']['PublishAt'], 'PublishAt is shown in the site zone.');

        $this->assertFalse($this->sqlLiveNow($id), 'Not live before its time.');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET publish_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE imp_press_item_id = ?')->execute([$id]);
        $this->assertTrue($this->sqlLiveNow($id), 'Live once its UTC time has passed.');
        $this->assertSame('live', $this->pressAs($this->kOfficer)->get($id, $this->K, 0)['State']);
    }

    public function testTheZoneMayRideAfterTheTimeAndAnUnknownZoneIsTheSitesZone(): void
    {
        $tokyo = $this->draftRelease($this->K, 'Tokyo time');
        $local = self::ahead('Asia/Tokyo', 3);
        $r = $this->pressAs($this->kOfficer)->publish($tokyo, 'public', $local . ' Asia/Tokyo');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $this->assertSame('scheduled', $r['Item']['State']);
        $this->assertSame(self::utc($local, 'Asia/Tokyo'), (string) $this->itemRow($tokyo)['publish_at'], 'The controller form: time, then zone.');

        $site = date_default_timezone_get();
        $bogus = $this->draftRelease($this->K, 'Bogus zone');
        $local2 = self::ahead($site, 5);
        $r2 = $this->pressAs($this->kOfficer)->publish($bogus, 'public', $local2, 'Not/AZone');
        $this->assertSame(0, (int) $r2['Status'], (string) $r2['Error']);
        $this->assertSame(self::utc($local2, $site), (string) $this->itemRow($bogus)['publish_at'], 'An unknown zone falls back to the site zone.');

        $none = $this->draftRelease($this->K, 'No zone');
        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->publish($none, 'public', $local2)['Status']);
        $this->assertSame(self::utc($local2, $site), (string) $this->itemRow($none)['publish_at'], 'No zone: the site zone.');

        $past = $this->draftRelease($this->K, 'Past in Chicago');
        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->publish($past, 'public', self::ahead('America/Chicago', -1), 'America/Chicago')['Status']);
        $this->assertNull($this->itemRow($past)['publish_at'], 'An hour ago in Chicago publishes now.');

        $bad = $this->draftRelease($this->K, 'Bad time');
        $this->assertSame(1, (int) $this->pressAs($this->kOfficer)->publish($bad, 'public', '2026-02-30 10:00', 'America/Chicago')['Status']);
    }

    public function testThePlannerChipShowsTheSiteLocalDayAndTime(): void
    {
        $site = date_default_timezone_get();
        $id = $this->draftRelease($this->K, 'Chip time');
        $local = self::ahead('UTC', 30);
        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->publish($id, 'public', $local, 'UTC')['Status']);
        $siteAt = (new DateTimeImmutable($local . ':00', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($site));

        $from = $siteAt->modify('-1 day')->format('Y-m-d');
        $to = $siteAt->modify('+1 day')->format('Y-m-d');
        $chips = array_values(array_filter(
            $this->pressAs($this->kOfficer)->suiteCalendarEntries($this->K, 0, $from, $to),
            static fn (array $c): bool => $c['Kind'] === 'scheduled'
        ));
        $this->assertCount(1, $chips);
        $this->assertSame($siteAt->format('Y-m-d'), $chips[0]['Date']);
        $this->assertSame($siteAt->format('H:i'), $chips[0]['Time']);

        // A range that ends the site-local day before is empty, even when the UTC day matches.
        $before = $siteAt->modify('-1 day')->format('Y-m-d');
        $none = array_filter(
            $this->pressAs($this->kOfficer)->suiteCalendarEntries($this->K, 0, $before, $before),
            static fn (array $c): bool => $c['Kind'] === 'scheduled'
        );
        $this->assertSame([], array_values($none));
    }

    public function testShowUntilIsTheSiteLocalDay(): void
    {
        $id = $this->draftRelease($this->K, 'Show until today');
        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->publish($id, 'public')['Status']);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET show_until = ? WHERE imp_press_item_id = ?')->execute([date('Y-m-d'), $id]);
        $this->assertTrue($this->sqlLiveNow($id), 'show_until = the site-local today is still live.');
        $this->assertSame('live', $this->pressAs($this->kOfficer)->get($id, $this->K, 0)['State'], 'PHP state agrees with sqlLive().');

        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET show_until = ? WHERE imp_press_item_id = ?')->execute([date('Y-m-d', strtotime('-1 day')), $id]);
        $this->assertFalse($this->sqlLiveNow($id));
        $this->assertSame('expired', $this->pressAs($this->kOfficer)->get($id, $this->K, 0)['State']);

        $this->assertStringContainsString("show_until >= '2026-12-07'", ImpPressText::sqlLive('i', '2026-12-07'));
        $this->assertStringContainsString("show_until >= '" . date('Y-m-d') . "'", ImpPressText::sqlLive('i', "x' OR 1=1"), 'Not a date: today.');
        $this->assertStringContainsString('UTC_TIMESTAMP()', ImpPressText::sqlLive('i'));
    }

    // -----------------------------------------------------------------------
    // attention(): expired items are not due or blocked
    // -----------------------------------------------------------------------

    public function testAnExpiredLiveItemIsNotDueOrBlocked(): void
    {
        $press = $this->pressAs($this->kOfficer);
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $lastWeek = date('Y-m-d', strtotime('-7 days'));

        // Live and expired, review overdue: not due. Its photo hidden: not blocked.
        $photo = $this->pressPhoto($this->K, 0, $this->memberK);
        $expired = $this->pressItem($this->K, 0, ['type' => 'photo', 'audience' => 'team', 'status' => 'live', 'imp_photo_id' => $photo,
            'body' => '{"caption":"Shield wall"}', 'show_until' => $yesterday, 'review_by' => $lastWeek]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = ?")->execute([$photo]);
        $a = $press->attention($this->K, 0);
        $this->assertSame([0, 0], [$a['ReviewDue'], $a['Blocked']], 'An expired live item is not counted.');

        // The same item with no end date counts on both.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'imp_press_item SET show_until = NULL WHERE imp_press_item_id = ?')->execute([$expired]);
        $a = $press->attention($this->K, 0);
        $this->assertSame([1, 1], [$a['ReviewDue'], $a['Blocked']]);

        // A draft past its show_until is still the team's work: due.
        $this->pressItem($this->K, 0, ['type' => 'statement', 'audience' => 'team', 'status' => 'draft', 'title' => 'Old draft', 'summary' => 'x',
            'show_until' => $yesterday, 'review_by' => $lastWeek]);
        $this->assertSame(2, $press->attention($this->K, 0)['ReviewDue']);
    }

    // -----------------------------------------------------------------------
    // A release started from an event keeps its link
    // -----------------------------------------------------------------------

    public function testSaveTextWithAnEventDetailStoresTheLinkAndPublishDefaultsShowUntilToTheEventEnd(): void
    {
        $end = date('Y-m-d', strtotime('+10 days'));
        [$eventId, $detail] = $this->event($this->K, 0, 'Spring War', date('Y-m-d', strtotime('+8 days')) . ' 09:00:00', $end . ' 17:00:00');

        $id = $this->draftRelease($this->K, 'Spring War comes to town', ['EventId' => $eventId, 'EventDetailId' => $detail]);
        $this->assertSame($detail, (int) $this->itemRow($id)['event_calendardetail_id'], 'The link is stored.');
        $this->assertSame($detail, $this->pressAs($this->kOfficer)->get($id, $this->K, 0)['EventDetailId']);

        $r = $this->pressAs($this->kOfficer)->publish($id, 'public');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $this->assertSame(date('Y-m-d', strtotime($end . ' +30 days')), $r['Item']['ShowUntil'], 'Show until = the event end + 30 days.');
    }

    public function testAnEventTheScopeMayNotUseIsNotLinked(): void
    {
        $start = date('Y-m-d', strtotime('+8 days')) . ' 09:00:00';
        $end = date('Y-m-d', strtotime('+9 days')) . ' 17:00:00';
        [, $otherKingdom] = $this->event($this->K2, 0, 'Elsewhere', $start, $end);
        [, $draftEvent] = $this->event($this->K, 0, 'Not yet', $start, $end, 'draft');
        [$ownEvent] = $this->event($this->K, 0, 'Ours', $start, $end);
        [, $ownDetail] = $this->event($this->K, 0, 'Also ours', $start, $end);

        foreach (['another kingdom' => [0, $otherKingdom], 'an unpublished event' => [0, $draftEvent], 'a detail of another event' => [$ownEvent, $ownDetail]] as $why => [$e, $d]) {
            $r = $this->pressAs($this->kOfficer)->saveText($this->K, 0, 0, 'release', [
                'Body' => ['headline' => 'News ' . $why, 'date' => date('Y-m-d'), 'body' => 'x'], 'Summary' => 'A release.',
                'EventId' => $e, 'EventDetailId' => $d,
            ]);
            $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
            $this->assertSame(0, (int) $this->itemRow((int) $r['ItemId'])['event_calendardetail_id'], $why);
            $this->assertStringContainsString("isn't linked to the event", implode(' ', $r['Warnings']), $why);
        }

        // A statement never takes an event link; an update never changes it.
        $st = $this->pressAs($this->kOfficer)->saveText($this->K, 0, 0, 'statement', [
            'Title' => 'A statement', 'Summary' => 'x', 'Body' => ['body' => 'We said a thing.'], 'EventDetailId' => $ownDetail,
        ]);
        $this->assertSame(0, (int) $this->itemRow((int) $st['ItemId'])['event_calendardetail_id']);
        $own = $this->draftRelease($this->K, 'Linked later?');
        $this->pressAs($this->kOfficer)->saveText($this->K, 0, $own, 'release', [
            'Body' => ['headline' => 'Linked later?', 'date' => date('Y-m-d'), 'body' => 'x'], 'Summary' => 'A release.', 'EventDetailId' => $ownDetail,
        ]);
        $this->assertSame(0, (int) $this->itemRow($own)['event_calendardetail_id']);
    }

    // -----------------------------------------------------------------------
    // A member never narrows an officer's audience
    // -----------------------------------------------------------------------

    public function testAMemberSavesButCannotRepublishAnOfficersPlayersStatement(): void
    {
        $st = $this->pressAs($this->kOfficer)->saveText($this->K, 0, 0, 'statement', [
            'Title' => 'On the weather', 'Summary' => 'We are fine.', 'Body' => ['body' => 'We are fine.'],
        ]);
        $id = (int) $st['ItemId'];
        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->publish($id, 'players')['Status']);

        $save = $this->pressAs($this->memberK)->saveText($this->K, 0, $id, 'statement', [
            'Title' => 'On the weather', 'Summary' => 'We are fine.', 'Body' => ['body' => 'We are still fine.'],
        ]);
        $this->assertSame(0, (int) $save['Status'], 'A member may save a draft.');
        $this->assertSame(3, (int) $this->pressAs($this->memberK)->publish($id, 'players')['Status'], 'Publishing it at Players is an officer\'s call.');
        $this->assertSame('players', (string) $this->itemRow($id)['audience'], 'The stored audience stays.');

        $item = $this->pressAs($this->memberK)->get($id, $this->K, 0);
        $html = $this->impRender('ImpPress_edit.tpl', $this->editData($item));
        $this->assertStringContainsString('data-audience-fixed="players"', $html);
        $this->assertStringContainsString('(set by an officer)', $html);
        $this->assertStringNotContainsString('name="audience"', $html, 'No radios to narrow it.');
        $this->assertStringNotContainsString('data-act="publish"', $html, 'Save draft only.');
        $this->assertStringContainsString('data-act="save"', $html);
    }

    public function testTheEditorShowsAScheduledTimeInTheSiteZone(): void
    {
        $id = $this->draftRelease($this->K, 'Shown in the site zone');
        $local = self::ahead('UTC', 50);
        $this->assertSame(0, (int) $this->pressAs($this->kOfficer)->publish($id, 'public', $local, 'UTC')['Status']);
        $item = $this->pressAs($this->kOfficer)->get($id, $this->K, 0);
        $html = $this->impRender('ImpPress_edit.tpl', $this->editData($item, 'manager'));
        $siteAt = (new DateTimeImmutable($local . ':00', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $this->assertStringContainsString('Scheduled to go live ' . $siteAt->format('F j, Y \a\t g:i A T'), $html);
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m));
        $cfg = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($local, $cfg['tools']['publishAtUtc'], 'The picker gets the UTC time to show in the browser zone.');
        $this->assertSame($siteAt->format('Y-m-d H:i'), $cfg['tools']['publishAt']);
    }

    /** The data Controller_ImpPress::edit hands the template for $item, as kingdom K's $role. */
    private function editData(array $item, string $role = 'member'): array
    {
        $token = 'k' . $this->K;
        return [
            'ImpScope' => ['kingdom_id' => $this->K, 'park_id' => 0, 'token' => $token, 'name' => 'Kingdom of the Wetlands', 'enabled' => true],
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpShell' => [
                'Module' => ['key' => 'press', 'label' => 'Press Kit', 'title' => 'Press Kit & Downloads', 'icon' => 'fa-newspaper'],
                'Page' => 'kit', 'PageTitle' => 'Press Kit & Downloads · Marketing', 'Nav' => [], 'Subnav' => [],
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'imp', 'HelpTitle' => 'How Marketing works', 'HelpRelease' => true,
                'ShowRule' => true, 'Urls' => ['press' => 'ImpPress/index/' . $token],
            ],
            'ImpScopes' => [],
            'ImpPending' => null,
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
            'Item' => $item,
            'Type' => (string) $item['Type'],
            'IsNew' => false,
            'Date' => '',
            'Plan' => 0,
            'IsManager' => $role === 'manager',
            'PressUseVersion' => 'press-1.0',
        ];
    }
}
