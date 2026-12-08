<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Marketing home page aggregate (ImpSuite::hub(), first-wave keys), the
 * handoff context chip (context()) and Mark posted (markPosted()). Org tree:
 * kingdom K with park Y. Provider modules are faked through
 * ImpSuite::setProviders(); every real provider is pinned "not shipped" unless
 * a test hands in a fake.
 */
final class ImpSuiteHubTest extends TestCase
{
    use ImpOrgFixture;

    private int $K = 0;

    private int $Y = 0;

    /** Park officer of Y. */
    private int $yOfficer = 0;

    /** Kingdom officer of K. */
    private int $kOfficer = 0;

    /** Member at [K,Y]. */
    private int $memberY = 0;

    /** Member at [K,0]. */
    private int $memberK = 0;

    /** No IMP role anywhere. */
    private int $stranger = 0;

    private int $eventId = 0;

    /** @var list<int> */
    private array $events = [];

    /** @var list<string> */
    private array $tmp = [];

    private string $marker = '';

    private const NOT_SHIPPED = ['planner' => null, 'print' => null, 'press' => null, 'brand' => null];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        ImpSuite::setProviders(self::NOT_SHIPPED);

        $this->K = $this->kingdom('impHubK');
        $this->Y = $this->park($this->K, 'impHubY');
        $this->kOfficer = $this->player('impHubKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->yOfficer = $this->player('impHubYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('impHubMY', $this->Y, $this->K);
        $this->memberK = $this->player('impHubMK', $this->Y, $this->K);
        $this->stranger = $this->player('impHubS', $this->Y, $this->K);
        $this->grant($this->K, $this->Y, $this->memberY);
        $this->grant($this->K, 0, $this->memberK);
        $this->impEnable($this->K);
        $this->marker = substr(md5(random_bytes(8)), 0, 10);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [0]));
            $keys = $this->pdo->query('SELECT file_key FROM ' . DB_PREFIX . "imp_photo WHERE uploader_id IN ({$m})")->fetchAll(PDO::FETCH_COLUMN);
            $media = new ImpMedia();
            foreach ($keys as $key) {
                $media->delete((string) $key);
            }
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
            foreach ($this->events as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . (int) $id);
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $id);
            }
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function suiteAs(int $uid): ImpSuite
    {
        $s = new ImpSuite();
        $s->setActor($uid);
        return $s;
    }

    private function providers(array $map): void
    {
        ImpSuite::setProviders($map + self::NOT_SHIPPED);
    }

    private function grant(int $k, int $p, int $uid): void
    {
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                                   VALUES (?, ?, ?, 'member', 0, NOW())");
        $st->execute([$k, $p, $uid]);
    }

    /** A published event hosted by [k, p] with one occurrence $days from today. */
    private function eventAt(int $k, int $p, string $name, int $days): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, ?, 'published')")
            ->execute([$k, $p, $name]);
        $id = (int) $this->pdo->lastInsertId();
        $this->events[] = $id;
        $start = date('Y-m-d', strtotime('+' . $days . ' days')) . ' 10:00:00';
        $end = date('Y-m-d', strtotime('+' . $days . ' days')) . ' 18:00:00';
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "event_calendardetail
             (event_id, at_park_id, current, price, event_start, event_end, description, url, url_name, address, province,
              postal_code, city, country, map_url, map_url_name, google_geocode, location, latitude, longitude, event_type)
             VALUES (?, ?, 1, 0, ?, ?, '', '', '', '', 'Texas', '', 'Austin', '', '', '', '', '', 0, 0, '')"
        )->execute([$id, $p > 0 ? $p : null, $start, $end]);
        return $id;
    }

    private function jpeg(): string
    {
        $gd = imagecreatetruecolor(24, 16);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 60, 90, 140));
        $f = tempnam(sys_get_temp_dir(), 'imphub');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->tmp[] = $f;
        return $f;
    }

    private function photoAt(int $k, int $p, int $uploader, string $title = ''): int
    {
        $photos = new ImpPhoto();
        $photos->setActor($uploader);
        $r = $photos->create($k, $p, [
            'Title' => $title !== '' ? $title : 'Hub ' . $this->marker,
            'Description' => '',
            'CreditRequired' => false,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Lens of ' . $this->marker,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $this->jpeg(), 'image/jpeg');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['PhotoId'];
    }

    private function report(int $actor, int $photoId, string $reason): int
    {
        $t = new ImpTakedown();
        $t->setActor($actor);
        $r = $t->request($photoId, $reason, 'details ' . $this->marker);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['TakedownId'];
    }

    /** One provider week row; $over merges over the defaults. */
    private function weekRow(int $id, string $date, string $next, array $over = []): array
    {
        $s = 'p' . $this->Y;
        return $over + [
            'ItemId' => $id, 'Date' => $date, 'Time' => '18:00', 'Channel' => 'instagram', 'ChannelLabel' => 'Instagram',
            'Title' => 'Item ' . $id, 'OwnerPersona' => 'Sir Owner', 'Status' => 'draft', 'StatusLabel' => 'Draft',
            'Next' => $next, 'MarkPosted' => false, 'EventId' => 77, 'PhotoId' => 0, 'SizeKey' => 'ig_square',
            'OpenRoute' => 'ImpPlan/index/' . $s . '&item=' . $id,
            'KitRoute' => 'ImpPlan/item/' . $s . '&id=' . $id . '&kit=1',
        ];
    }

    /**
     * A fake Planner. $nexts become one Week row per day from today; $overdue
     * are provider Overdue rows; $contexts maps item id => suiteContext answer.
     */
    private function fakePlanner(array $nexts = [], array $overdue = [], array $contexts = [], ?array $marked = null, bool $throws = false): object
    {
        $week = [];
        foreach (array_values($nexts) as $i => $next) {
            $week[] = $this->weekRow(100 + $i, date('Y-m-d', strtotime('+' . $i . ' days')), $next);
        }
        return new class ($week, $overdue, $contexts, $marked, $throws) {
            public array $calls = [];

            private int $a = 0;

            public function __construct(private array $week, private array $overdue, private array $contexts, private ?array $marked, private bool $throws)
            {
            }

            public function setActor(int $u): void
            {
                $this->a = $u;
            }

            public function actor(): int
            {
                return $this->a;
            }

            public function suiteWeek(int $k, int $p, string $today, int $days): array
            {
                if ($this->throws) {
                    throw new RuntimeException('planner down');
                }
                $this->calls[] = ['suiteWeek', $k, $p, $today, $days];
                return ['Overdue' => $this->overdue, 'Week' => $this->week];
            }

            public function suiteContext(int $itemId, int $k, int $p): ?array
            {
                return $this->contexts[$itemId] ?? null;
            }

            public function suiteMarkPosted(int $itemId, int $k, int $p): array
            {
                $this->calls[] = ['suiteMarkPosted', $itemId, $k, $p, $this->a];
                return $this->marked ?? ['Status' => 0, 'Error' => '', 'StatusLabel' => 'Posted'];
            }
        };
    }

    private function fakePressWithAHiddenEditPage(): object
    {
        return new class () {
            public const SUITE_PAGES = [
                'kit'  => ['label' => 'Press kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index'],
                'edit' => ['label' => 'Edit', 'icon' => 'fa-pen', 'route' => 'ImpPress/edit', 'nav' => false],
            ];

            public function setActor(int $u): void
            {
            }
        };
    }

    private function bare(): object
    {
        return new class () {
            public function setActor(int $u): void
            {
            }
        };
    }

    // -----------------------------------------------------------------------
    // hub(): shape, refusals
    // -----------------------------------------------------------------------

    public function testHubCarriesEveryKeyWithTheSecondWaveKeysEmpty(): void
    {
        $h = $this->suiteAs($this->memberY)->hub($this->K, $this->Y);
        $this->assertSame(0, $h['Status'], (string) $h['Error']);
        foreach (['Status', 'Error', 'Today', 'Role', 'Week', 'ComingUp', 'Unplanned', 'NeedsYou', 'ReportNews', 'Actions',
                  'Brand', 'Checklist', 'TeamReview', 'FromAbove', 'Recent'] as $key) {
            $this->assertArrayHasKey($key, $h);
        }
        $this->assertSame(date('Y-m-d'), $h['Today']);
        $this->assertSame('member', $h['Role']);
        $this->assertSame([], $h['Unplanned']);
        $this->assertNull($h['Brand']);
        $this->assertNull($h['Checklist']);
        $this->assertNull($h['TeamReview']);
        $this->assertNull($h['FromAbove']);
        $this->assertSame([], $h['Recent']);
        $this->assertSame('manager', $this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['Role']);
    }

    public function testWithoutAPlannerWeekIsNullAndComingUpListsTheScopesEvents(): void
    {
        $this->eventId = $this->eventAt($this->K, $this->Y, 'T11SHARE Hub war ' . $this->marker, 3);
        ImpSuite::setProviders(['planner' => null]);
        $h = $this->suiteAs($this->memberY)->hub($this->K, $this->Y);
        $this->assertSame(0, $h['Status'], (string) $h['Error']);
        $this->assertNull($h['Week']);
        $this->assertSame('Imp/studio/p' . $this->Y . '&event=' . $this->eventId, $h['ComingUp'][0]['Route']);
        $e = $h['ComingUp'][0];
        $this->assertSame($this->eventId, $e['EventId']);
        $this->assertSame('T11SHARE Hub war ' . $this->marker, $e['Name']);
        $date = date('Y-m-d', strtotime('+3 days'));
        $this->assertSame($date, $e['Date']);
        $this->assertSame(ImpSuite::dayLabel($date), $e['DayLabel']);
        $this->assertStringStartsWith('T11SHARE impHubY', $e['Place']);
        $this->assertLessThanOrEqual(5, count($h['ComingUp']));
    }

    public function testComingUpIsCappedAtFiveAndEmptyForAmtgard(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->eventAt($this->K, $this->Y, 'T11SHARE Hub cap ' . $i . ' ' . $this->marker, $i);
        }
        $h = $this->suiteAs($this->memberY)->hub($this->K, $this->Y);
        $this->assertCount(5, $h['ComingUp']);
        $dates = array_column($h['ComingUp'], 'Date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates, 'soonest first');

        $admin = (int) $this->pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . "authorization WHERE role = 'admin' AND mundane_id > 0 LIMIT 1")->fetchColumn();
        if ($admin > 0 && (new ImpAccess())->isEnabled(0, 0)) {
            $a = $this->suiteAs($admin)->hub(0, 0);
            $this->assertSame(0, $a['Status'], (string) $a['Error']);
            $this->assertSame([], $a['ComingUp']);
        }
    }

    public function testHubIsRefusedForAStrangerAndADisabledScope(): void
    {
        $this->assertSame(3, $this->suiteAs($this->stranger)->hub($this->K, $this->Y)['Status']);
        $off = $this->kingdom('impHubOff');
        $offMember = $this->player('impHubOM', $this->Y, $off);
        $this->grant($off, 0, $offMember);
        $r = $this->suiteAs($offMember)->hub($off, 0);
        $this->assertSame(3, $r['Status']);
        $this->assertNotSame('', $r['Error']);
        $this->assertArrayNotHasKey('Week', $r);
    }

    // -----------------------------------------------------------------------
    // hub(): This week
    // -----------------------------------------------------------------------

    public function testWeekMapsEachNextToItsOneAction(): void
    {
        ImpSuite::setProviders(['planner' => $this->fakePlanner(['make_image', 'make_flyer', 'add_press', 'post_now', 'open']),
                                'print' => null, 'press' => $this->fakePressWithAHiddenEditPage(), 'brand' => null]);
        $rows = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Week']['Days'];
        $this->assertSame('Make the image', $rows[0]['Action']['Label']);
        $this->assertStringStartsWith('Imp/studio/p' . $this->Y . '&plan=', $rows[0]['Action']['Route']);
        $this->assertSame('Imp/studio/p' . $this->Y . '&plan=100&size=ig_square&event=77', $rows[0]['Action']['Route']);
        $this->assertSame('Open', $rows[1]['Action']['Label']);                    // Print Studio not shipped
        $this->assertSame($rows[1]['OpenRoute'], $rows[1]['Action']['Route']);
        $this->assertSame('Add the press letter', $rows[2]['Action']['Label']);
        $this->assertStringStartsWith('ImpPress/edit/p' . $this->Y . '&new=release&date=', $rows[2]['Action']['Route']);   // the hidden edit page, never ImpPress/index
        $this->assertStringContainsString('&plan=' . $rows[2]['Action']['ItemId'], $rows[2]['Action']['Route']);
        $this->assertStringContainsString('&date=' . $rows[2]['Date'], $rows[2]['Action']['Route']);
        $this->assertSame(['link', 'Post now'], [$rows[3]['Action']['Kind'], $rows[3]['Action']['Label']]);
        $this->assertStringEndsWith('&kit=1', $rows[3]['Action']['Route']);        // the provider's own KitRoute
        $this->assertSame('Open', $rows[4]['Action']['Label']);
        foreach ($rows as $r) {
            $this->assertNull($r['Secondary']);                                   // Mark posted is never offered outside Overdue
            $this->assertSame('link', $r['Action']['Kind']);
            $this->assertSame($r['ItemId'], $r['Action']['ItemId']);
        }
    }

    public function testWeekRowShapeAndRoutes(): void
    {
        $planner = $this->fakePlanner(['open', 'open']);
        $this->providers(['planner' => $planner]);
        $w = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Week'];
        $s = 'p' . $this->Y;
        $this->assertSame('Imp/planner/' . $s, $w['PlanRoute']);
        $this->assertSame('Imp/planner/' . $s . '&new=1', $w['NewRoute']);
        $this->assertSame([], $w['Overdue']);
        $today = date('Y-m-d');
        $this->assertSame(['suiteWeek', $this->K, $this->Y, $today, ImpSuite::WEEK_DAYS], $planner->calls[0]);
        $r = $w['Days'][0];
        foreach (['ItemId', 'Date', 'DayLabel', 'IsToday', 'Time', 'Channel', 'ChannelIcon', 'ChannelLabel', 'Title', 'Owner',
                  'Status', 'StatusLabel', 'Action', 'Secondary', 'OpenRoute'] as $key) {
            $this->assertArrayHasKey($key, $r);
        }
        $this->assertTrue($r['IsToday']);
        $this->assertFalse($w['Days'][1]['IsToday']);
        $this->assertSame(ImpSuite::dayLabel($today), $r['DayLabel']);
        $this->assertSame('Sir Owner', $r['Owner']);
        $this->assertSame('fab fa-instagram', $r['ChannelIcon']);
        $this->assertSame('18:00', $r['Time']);
    }

    public function testWeekDaysSortByDateThenTimeAndChannelsMapToIcons(): void
    {
        $d0 = date('Y-m-d');
        $d1 = date('Y-m-d', strtotime('+1 day'));
        $s = 'p' . $this->Y;
        $planner = new class ([
            $this->weekRow(3, $d1, 'open', ['Time' => '09:00', 'Channel' => 'press']),
            $this->weekRow(2, $d0, 'open', ['Time' => '20:00', 'Channel' => 'facebook']),
            $this->weekRow(1, $d0, 'open', ['Time' => '', 'Channel' => 'print']),
            $this->weekRow(4, $d1, 'open', ['Time' => '7pm', 'Channel' => 'tiktok']),
        ]) {
            public function __construct(private array $rows)
            {
            }

            public function setActor(int $u): void
            {
            }

            public function suiteWeek(int $k, int $p, string $today, int $days): array
            {
                return ['Overdue' => [], 'Week' => $this->rows];
            }
        };
        $this->providers(['planner' => $planner]);
        $days = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Week']['Days'];
        $this->assertSame([1, 2, 4, 3], array_column($days, 'ItemId'), 'date, then time ("" first; a bad time is "")');
        $this->assertSame(['fas fa-print', 'fab fa-facebook', 'fas fa-bullhorn', 'fas fa-newspaper'], array_column($days, 'ChannelIcon'));
        $this->assertSame('other', $days[2]['Channel']);
        $this->assertSame('', $days[2]['Time']);
    }

    public function testAnOverdueReadyPostOffersPostNowFirstAndMarkPostedSecond(): void
    {
        $past = date('Y-m-d', strtotime('-2 days'));
        $overdue = [
            $this->weekRow(500, $past, 'post_now', ['Status' => 'ready', 'StatusLabel' => 'Ready', 'MarkPosted' => true]),
            $this->weekRow(501, $past, 'post_now', ['Status' => 'ready', 'StatusLabel' => 'Ready', 'MarkPosted' => false]),
            $this->weekRow(502, $past, 'post_now', ['KitRoute' => '', 'MarkPosted' => true]),
        ];
        $this->providers(['planner' => $this->fakePlanner([], $overdue)]);
        $w = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Week'];
        $this->assertSame([], $w['Days']);
        $o = $w['Overdue'];
        $this->assertCount(3, $o);
        $this->assertSame(['Kind' => 'link', 'Label' => 'Post now', 'Route' => $overdue[0]['KitRoute'], 'ItemId' => 500], $o[0]['Action']);
        $this->assertSame(['Kind' => 'post', 'Label' => 'Did this go out? Mark posted', 'Route' => ''], $o[0]['Secondary']);
        $this->assertNull($o[1]['Secondary']);
        $this->assertSame('Post now', $o[1]['Action']['Label']);
        // No kit route: the row falls to Open; the record-after-posting control stays.
        $this->assertSame(['Open', $overdue[2]['OpenRoute']], [$o[2]['Action']['Label'], $o[2]['Action']['Route']]);
        $this->assertSame('Did this go out? Mark posted', $o[2]['Secondary']['Label']);
        $this->assertFalse($o[0]['IsToday']);
    }

    public function testOverdueKeepsProviderOrderAndStopsAtTen(): void
    {
        $overdue = [];
        for ($i = 0; $i < 13; $i++) {
            $overdue[] = $this->weekRow(600 + $i, date('Y-m-d', strtotime('-' . ($i + 1) . ' days')), 'open');
        }
        $this->providers(['planner' => $this->fakePlanner([], $overdue)]);
        $o = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Week']['Overdue'];
        $this->assertSame(range(600, 609), array_column($o, 'ItemId'));
    }

    public function testAThrowingPlannerGivesAnEmptyWeekNotAnException(): void
    {
        $this->eventId = $this->eventAt($this->K, $this->Y, 'T11SHARE Hub throw ' . $this->marker, 2);
        $this->providers(['planner' => $this->fakePlanner([], [], [], null, true)]);
        $h = $this->suiteAs($this->memberY)->hub($this->K, $this->Y);
        $this->assertSame(0, $h['Status']);
        $this->assertNull($h['Week']);
        $this->assertSame($this->eventId, $h['ComingUp'][0]['EventId']);
    }

    public function testWithAWeekComingUpIsEmpty(): void
    {
        $this->eventAt($this->K, $this->Y, 'T11SHARE Hub hidden ' . $this->marker, 2);
        $this->providers(['planner' => $this->fakePlanner(['open'])]);
        $this->assertSame([], $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['ComingUp']);
    }

    // -----------------------------------------------------------------------
    // hub(): quick actions, Needs you, report news
    // -----------------------------------------------------------------------

    public function testActionsListOnlyShippedModulesAtMostSixInOrder(): void
    {
        ImpSuite::setProviders(['planner' => null, 'print' => null, 'press' => null, 'brand' => null]);   // stays true after the go-live tasks
        $a = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Actions'];
        $this->assertSame(['post', 'upload'], array_column($a, 'Key'));
        $s = 'p' . $this->Y;
        $this->assertSame(['Key' => 'post', 'Label' => 'Make a post', 'Icon' => 'fa-wand-magic-sparkles', 'Route' => 'Imp/studio/' . $s], $a[0]);
        $this->assertSame(['Key' => 'upload', 'Label' => 'Upload photos', 'Icon' => 'fa-upload', 'Route' => 'Imp/upload/' . $s], $a[1]);

        ImpSuite::setProviders(['planner' => $this->bare(), 'print' => $this->bare(), 'press' => $this->bare(), 'brand' => $this->bare()]);
        $a = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Actions'];
        $this->assertLessThanOrEqual(6, count($a));
        $this->assertSame(['post', 'flyer', 'upload', 'plan', 'brand', 'press'], array_column($a, 'Key'));
        $this->assertSame(['Make a post', 'Make a flyer', 'Upload photos', 'Plan something', 'Get our logo & colors', 'Press kit'], array_column($a, 'Label'));
        $this->assertSame(['fa-wand-magic-sparkles', 'fa-print', 'fa-upload', 'fa-calendar-plus', 'fa-palette', 'fa-newspaper'], array_column($a, 'Icon'));
        $this->assertSame('Imp/planner/' . $s . '&new=1', $a[3]['Route']);
        $this->assertSame('Imp/print/' . $s, $a[1]['Route']);
    }

    public function testActionsSkipAModulesManagerOnlyLandingPageForAMember(): void
    {
        $press = new class () {
            public const SUITE_PAGES = [
                'team' => ['label' => 'Kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index', 'manager' => true],
            ];

            public function setActor(int $u): void
            {
            }
        };
        $this->providers(['press' => $press]);
        $this->assertNotContains('press', array_column($this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Actions'], 'Key'));
        $mine = array_column($this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['Actions'], 'Route', 'Key');
        $this->assertSame('ImpPress/index/p' . $this->Y, $mine['press']);
    }

    public function testAMembersHubHasNoNeedsYou(): void
    {
        $this->assertNull($this->suiteAs($this->memberY)->hub($this->K, $this->Y)['NeedsYou']);
    }

    public function testAManagersHubCarriesNeedsYou(): void
    {
        $photo = $this->photoAt($this->K, 0, $this->memberK);
        $this->report($this->memberK, $photo, 'inappropriate');
        $n = $this->suiteAs($this->kOfficer)->hub($this->K, 0)['NeedsYou'];
        $this->assertIsArray($n);
        $this->assertArrayNotHasKey('Status', $n);
        $this->assertSame(1, $n['Total']);
        $this->assertSame('takedown', $n['Items'][0]['Kind']);
        $this->assertSame($this->suiteAs($this->kOfficer)->pendingCounts($this->K, 0), $n['Counts']);
    }

    public function testReportNewsClearsAfterTheReportsSeenMark(): void
    {
        $kept = $this->photoAt($this->K, 0, $this->memberK, 'Kept ' . $this->marker);
        $old = $this->photoAt($this->K, 0, $this->memberK, 'Old ' . $this->marker);
        $open = $this->photoAt($this->K, 0, $this->memberK, 'Open ' . $this->marker);
        $tKept = $this->report($this->memberK, $kept, 'inappropriate');
        $tOld = $this->report($this->memberK, $old, 'inappropriate');
        $this->report($this->memberK, $open, 'inappropriate');
        $px = DB_PREFIX;
        $this->pdo->exec("UPDATE {$px}imp_takedown SET status = 'reinstated', decided_at = NOW(), decision_note = 'All fine' WHERE imp_takedown_id = " . $tKept);
        $this->pdo->exec("UPDATE {$px}imp_takedown SET status = 'removed', decided_at = DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE imp_takedown_id = " . $tOld);

        $news = $this->suiteAs($this->memberK)->hub($this->K, 0)['ReportNews'];
        $this->assertCount(1, $news, 'an open report and one decided over 30 days ago are not news');
        $n = $news[0];
        $this->assertSame($tKept, $n['TakedownId']);
        $this->assertSame('Kept ' . $this->marker, $n['Title']);
        $this->assertSame('reinstated', $n['Status']);
        $this->assertSame('Photo kept', $n['StatusLabel']);
        $this->assertSame('All fine', $n['Note']);
        $this->assertSame(ImpSuite::dayLabel(substr($n['DecidedAt'], 0, 10)), $n['DayLabel']);

        // A removed outcome reads "Photo removed".
        $this->pdo->exec("UPDATE {$px}imp_takedown SET status = 'removed', decided_at = NOW() WHERE imp_takedown_id = " . $tOld);
        $labels = array_column($this->suiteAs($this->memberK)->hub($this->K, 0)['ReportNews'], 'StatusLabel', 'TakedownId');
        $this->assertSame('Photo removed', $labels[$tOld]);

        // Someone else never sees these.
        $this->assertSame([], $this->suiteAs($this->kOfficer)->hub($this->K, 0)['ReportNews']);

        $this->assertSame(0, $this->suiteAs($this->memberK)->dismiss($this->K, 0, 'reports')['Status']);
        $this->pdo->exec("UPDATE {$px}imp_user_mark SET marked_at = DATE_ADD(marked_at, INTERVAL 1 SECOND) WHERE mundane_id = " . $this->memberK);
        $this->assertSame([], $this->suiteAs($this->memberK)->hub($this->K, 0)['ReportNews']);

        // A decision after the mark is news again.
        $this->pdo->exec("UPDATE {$px}imp_takedown SET decided_at = DATE_ADD(NOW(), INTERVAL 5 SECOND) WHERE imp_takedown_id = " . $tKept);
        $this->assertSame([$tKept], array_column($this->suiteAs($this->memberK)->hub($this->K, 0)['ReportNews'], 'TakedownId'));
    }

    // -----------------------------------------------------------------------
    // context()
    // -----------------------------------------------------------------------

    private function ctxRow(int $id, string $origin, string $source = ''): array
    {
        return [
            'ItemId' => $id, 'Title' => 'Instagram blast', 'Date' => '2026-12-10', 'Channel' => 'instagram', 'ChannelLabel' => 'Instagram',
            'Origin' => $origin, 'SourceName' => $source, 'EventId' => 77, 'PhotoId' => 0, 'SizeKey' => 'ig_square',
            'OpenRoute' => 'ImpPlan/index/p' . $this->Y . '&item=' . $id,
        ];
    }

    public function testContextForAnOwnPlanItemASharedItemAndAPhoto(): void
    {
        $this->providers(['planner' => $this->fakePlanner([], [], [
            5 => $this->ctxRow(5, 'own'),
            6 => $this->ctxRow(6, 'shared', 'Kingdom of Test'),
        ])]);
        $s = $this->suiteAs($this->memberY);

        $own = $s->context($this->K, $this->Y, 'image', ['plan' => 5]);
        $this->assertSame([
            'Kind' => 'plan', 'Id' => 5, 'Origin' => 'own',
            'Verb' => 'Making the image for', 'Label' => 'Instagram blast · Thu 10 Dec',
            'BackRoute' => 'ImpPlan/index/p' . $this->Y . '&item=5', 'BackLabel' => 'Back to plan',
            'Title' => 'Instagram blast', 'Date' => '2026-12-10', 'Channel' => 'instagram',
            'EventId' => 77, 'PhotoId' => 0, 'SizeKey' => 'ig_square', 'CanAttach' => true,
        ], $own);
        $this->assertSame('Making the flyer for', $s->context($this->K, $this->Y, 'print', ['plan' => 5])['Verb']);
        $this->assertSame('Adding the press letter for', $s->context($this->K, $this->Y, 'press', ['plan' => 5])['Verb']);
        $this->assertSame('Working on', $s->context($this->K, $this->Y, 'library', ['plan' => 5])['Verb']);

        $shared = $s->context($this->K, $this->Y, 'image', ['plan' => 6]);
        $this->assertSame('shared', $shared['Origin']);
        $this->assertSame('Making our version of', $shared['Verb']);
        $this->assertSame('Instagram blast · Thu 10 Dec (Kingdom of Test)', $shared['Label']);
        $this->assertSame('Imp/home/p' . $this->Y, $shared['BackRoute']);
        $this->assertSame('Back to Marketing home', $shared['BackLabel']);
        $this->assertFalse($shared['CanAttach']);

        $photo = $this->photoAt($this->K, $this->Y, $this->memberY, 'Shield wall ' . $this->marker);
        $ph = $s->context($this->K, $this->Y, 'image', ['photo' => $photo]);
        $this->assertSame('photo', $ph['Kind']);
        $this->assertSame($photo, $ph['Id']);
        $this->assertSame($photo, $ph['PhotoId']);
        $this->assertSame('Making a post with', $ph['Verb']);
        $this->assertSame('Shield wall ' . $this->marker, $ph['Label']);
        $this->assertSame('Imp/index/p' . $this->Y . '&photo=' . $photo, $ph['BackRoute']);
        $this->assertSame('Back to photo', $ph['BackLabel']);
        $this->assertFalse($ph['CanAttach']);
        $this->assertSame('Making a flyer with', $s->context($this->K, $this->Y, 'print', ['photo' => $photo])['Verb']);

        // plan wins over photo
        $this->assertSame('plan', $s->context($this->K, $this->Y, 'image', ['plan' => 5, 'photo' => $photo])['Kind']);

        // unknown ids, nothing asked, a hidden photo
        $this->assertNull($s->context($this->K, $this->Y, 'image', ['plan' => 999]));
        $this->assertNull($s->context($this->K, $this->Y, 'image', ['photo' => 999999999]));
        $this->assertNull($s->context($this->K, $this->Y, 'image', []));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = " . $photo);
        $this->assertNull($s->context($this->K, $this->Y, 'image', ['photo' => $photo]), 'a hidden photo is not placeable, even for its uploader');
    }

    public function testContextIsNullWithoutAPlannerOrOutsideTheScope(): void
    {
        $this->assertNull($this->suiteAs($this->memberY)->context($this->K, $this->Y, 'image', ['plan' => 5]));
        $this->providers(['planner' => $this->fakePlanner([], [], [5 => $this->ctxRow(5, 'own')])]);
        $this->assertNull($this->suiteAs($this->stranger)->context($this->K, $this->Y, 'image', ['plan' => 5]));
    }

    // -----------------------------------------------------------------------
    // markPosted()
    // -----------------------------------------------------------------------

    public function testMarkPostedDelegatesAndIsStatus1WithoutAPlanner(): void
    {
        $r = $this->suiteAs($this->memberY)->markPosted($this->K, $this->Y, 5);
        $this->assertSame(['Status' => 1, 'Error' => "The Planner isn't available.", 'StatusLabel' => ''], $r);

        $planner = $this->fakePlanner();
        $this->providers(['planner' => $planner]);
        $r = $this->suiteAs($this->memberY)->markPosted($this->K, $this->Y, 5);
        $this->assertSame(['Status' => 0, 'Error' => '', 'StatusLabel' => 'Posted'], $r);
        $this->assertSame(['suiteMarkPosted', 5, $this->K, $this->Y, $this->memberY], $planner->calls[0]);

        // The provider's refusal passes through.
        $refusing = $this->fakePlanner([], [], [], ['Status' => 1, 'Error' => 'This post goes to more than one place. Open it to mark each one.', 'StatusLabel' => '']);
        $this->providers(['planner' => $refusing]);
        $r = $this->suiteAs($this->memberY)->markPosted($this->K, $this->Y, 5);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('This post goes to more than one place. Open it to mark each one.', $r['Error']);
    }

    public function testMarkPostedIsRefusedOutsideTheScope(): void
    {
        $planner = $this->fakePlanner();
        $this->providers(['planner' => $planner]);
        $r = $this->suiteAs($this->stranger)->markPosted($this->K, $this->Y, 5);
        $this->assertSame(3, $r['Status']);
        $this->assertArrayHasKey('StatusLabel', $r);
        $this->assertSame([], $planner->calls);
        $this->assertSame(1, $this->suiteAs($this->memberY)->markPosted($this->K, $this->Y, 0)['Status']);
    }
}
