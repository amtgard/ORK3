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
    use ImpBrandFixture;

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
        $this->impBrandCleanup();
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

    public function testHubCarriesEveryKey(): void
    {
        $h = $this->suiteAs($this->memberY)->hub($this->K, $this->Y);
        $this->assertSame(0, $h['Status'], (string) $h['Error']);
        foreach (['Status', 'Error', 'Today', 'Role', 'Week', 'ComingUp', 'Unplanned', 'NeedsYou', 'ReportNews', 'Actions',
                  'Brand', 'Checklist', 'TeamReview', 'FromAbove', 'Recent'] as $key) {
            $this->assertArrayHasKey($key, $h);
        }
        $this->assertSame(date('Y-m-d'), $h['Today']);
        $this->assertSame('member', $h['Role']);
        // Nothing shipped: no Planner, Brand or providers, so those blocks are empty.
        $this->assertSame([], $h['Unplanned']);
        $this->assertNull($h['Brand']);
        $this->assertNull($h['TeamReview']);
        $this->assertNull($h['FromAbove']);
        $this->assertSame([], $h['Recent']);
        $this->assertSame(['photos'], array_column($h['Checklist']['Steps'], 'Key'));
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

    // -----------------------------------------------------------------------
    // hub(): second-wave blocks
    // -----------------------------------------------------------------------

    private function onePalette(): array
    {
        return [['key' => 'c1', 'name' => 'Hub Purple', 'hex' => '#5e2d79', 'role' => 'primary']];
    }

    /**
     * A fake Planner for the second-wave blocks. $planned: event ids it
     * reports planned; $shared: suiteSharedDown rows; $recent: suiteRecent
     * rows; $throw: method names that throw.
     */
    private function fakeWavePlanner(array $planned = [], array $shared = [], array $recent = [], array $throw = []): object
    {
        return new class ($planned, $shared, $recent, $throw) {
            public array $calls = [];

            public function __construct(private array $planned, private array $shared, private array $recent, private array $throw)
            {
            }

            public function setActor(int $u): void
            {
            }

            private function maybeThrow(string $m): void
            {
                if (in_array($m, $this->throw, true)) {
                    throw new RuntimeException($m . ' down');
                }
            }

            public function suitePlannedEventIds(int $k, int $p, array $eventIds): array
            {
                $this->maybeThrow('suitePlannedEventIds');
                $this->calls[] = ['suitePlannedEventIds', $k, $p, $eventIds];
                return array_values(array_intersect($eventIds, $this->planned));
            }

            public function suiteSharedDown(int $k, int $p, string $from, string $to, int $limit): array
            {
                $this->maybeThrow('suiteSharedDown');
                $this->calls[] = ['suiteSharedDown', $k, $p, $from, $to, $limit];
                return $this->shared;
            }

            public function suiteRecent(int $k, int $p, int $limit): array
            {
                $this->maybeThrow('suiteRecent');
                $this->calls[] = ['suiteRecent', $k, $p, $limit];
                return $this->recent;
            }
        };
    }

    private function fakeRecent(array $rows, bool $throws = false): object
    {
        return new class ($rows, $throws) {
            public function __construct(private array $rows, private bool $throws)
            {
            }

            public function setActor(int $u): void
            {
            }

            public function suiteRecent(int $k, int $p, int $limit): array
            {
                if ($this->throws) {
                    throw new RuntimeException('recent down');
                }
                return $this->rows;
            }
        };
    }

    public function testBrandCardIsSetupForManagersUntilTheScopeSavesSomething(): void
    {
        $this->providers(['brand' => new ImpBrand()]);
        $setup = $this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['Brand'];
        $this->assertSame('setup', $setup['State']);
        $this->assertSame('ImpBrand/index/p' . $this->Y, $setup['Route']);
        $this->assertNull($this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Brand']);

        // The kingdom's own palette is not the park's: the park still has nothing saved.
        $this->brandSet($this->K, 0, ['palette_json' => [['key' => 'c1', 'name' => 'Kingdom Red', 'hex' => '#aa0000', 'role' => 'primary']]]);
        $this->providers(['brand' => new ImpBrand()]);
        $this->assertSame('setup', $this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['Brand']['State']);

        $this->brandSet($this->K, $this->Y, ['palette_json' => $this->onePalette(), 'title_font' => 'cinzel']);
        $this->providers(['brand' => new ImpBrand()]);   // ImpBrand memoises per instance; a request is one instance
        $b = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Brand'];
        $this->assertSame('ready', $b['State']);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $b['Swatches'][0]['Hex']);
        $this->assertSame(['Hex' => '#5e2d79', 'Name' => 'Hub Purple'], $b['Swatches'][0]);
        $this->assertSame('Cinzel', $b['Fonts']['Title']);
        $this->assertSame('Open Sans', $b['Fonts']['Body']);
        $this->assertSame('ImpBrand/index/p' . $this->Y, $b['Route']);
        $this->assertTrue($b['Logo'] === null || (is_string($b['Logo']['Url']) && $b['Logo']['Url'] !== ''));

        // Brand not shipped: no card for anyone.
        $this->providers([]);
        $this->assertNull($this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['Brand']);
    }

    public function testBrandCardSwatchesStopAtSixAndSkipBadHex(): void
    {
        $palette = [];
        for ($i = 1; $i <= 8; $i++) {
            $palette[] = ['key' => 'c' . $i, 'name' => 'C' . $i, 'hex' => sprintf('#%02x0000', $i * 20), 'role' => $i === 1 ? 'primary' : 'accent'];
        }
        $brand = new class ($palette) {
            public const SUITE_PAGES = ['main' => ['label' => 'Brand', 'icon' => 'fa-palette', 'route' => 'ImpBrand/index']];

            public function __construct(private array $palette)
            {
            }

            public function setActor(int $u): void
            {
            }

            public function resolve(int $k, int $p, string $aud): array
            {
                $pal = array_map(static fn ($c) => $c + ['from' => 'p' . $p], $this->palette);
                $pal[1]['hex'] = 'red';
                return ['Status' => 0, 'Error' => '', 'Brand' => [
                    'own' => ['any' => true],
                    'palette' => $pal,
                    'fonts' => ['title' => ['label' => 'Cinzel', 'from' => 'default'], 'body' => ['label' => 'Open Sans', 'from' => 'default']],
                    'marks' => [['name' => 'Our shield', 'linked' => false, 'from' => 'p' . $p,
                                 'versions' => ['full' => ['url' => '/orkui/index.php?Route=ImpBrand/file/9.display']]]],
                ]];
            }
        };
        $this->providers(['brand' => $brand]);
        $b = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Brand'];
        $this->assertCount(6, $b['Swatches']);
        $this->assertNotContains('red', array_column($b['Swatches'], 'Hex'));
        $this->assertSame(['Url' => '/orkui/index.php?Route=ImpBrand/file/9.display', 'Name' => 'Our shield'], $b['Logo']);
    }

    public function testChecklistStepsPerRoleAndDismissalIsPerPerson(): void
    {
        // Members never see team or brand; photos counts the scope's active photos.
        $this->providers(['brand' => new ImpBrand()]);
        $c = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Checklist'];
        $this->assertSame(['photos'], array_column($c['Steps'], 'Key'));
        $this->assertSame('0 of 10', $c['Steps'][0]['Detail']);
        $this->assertSame('Upload your first 10 photos', $c['Steps'][0]['Label']);
        $this->assertSame('Imp/upload/p' . $this->Y, $c['Steps'][0]['Route']);
        for ($i = 0; $i < 4; $i++) {
            $this->photoAt($this->K, $this->Y, $this->memberY);
        }
        $hidden = $this->photoAt($this->K, $this->Y, $this->memberY);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = " . $hidden);
        $this->assertSame('4 of 10', $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Checklist']['Steps'][0]['Detail']);

        // A manager sees team (done: Y has a member), brand (not yet) and photos.
        $m = $this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['Checklist'];
        $this->assertSame(['team', 'brand', 'photos'], array_column($m['Steps'], 'Key'));
        $this->assertSame(['Add your social media volunteer', 'Set your colors and logo', 'Upload your first 10 photos'], array_column($m['Steps'], 'Label'));
        $this->assertSame([true, false, false], array_column($m['Steps'], 'Done'));
        $this->assertSame('Imp/access/p' . $this->Y, $m['Steps'][0]['Route']);
        $this->assertSame('ImpBrand/index/p' . $this->Y, $m['Steps'][1]['Route']);
        $this->assertSame([1, 3], [$m['DoneCount'], $m['Total']]);

        $this->brandSet($this->K, $this->Y, ['palette_json' => $this->onePalette()]);
        $this->providers(['brand' => new ImpBrand()]);
        $this->assertTrue($this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['Checklist']['Steps'][1]['Done']);

        // Without Brand shipped there is no brand step.
        $this->providers([]);
        $this->assertSame(['team', 'photos'], array_column($this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['Checklist']['Steps'], 'Key'));

        // A scope with no members: team is not done.
        $z = $this->park($this->K, 'impHubZ');
        $zOfficer = $this->player('impHubZO', $z, $this->K);
        $this->officer($zOfficer, AUTH_PARK, $z, AUTH_CREATE);
        $this->assertFalse($this->suiteAs($zOfficer)->hub($this->K, $z)['Checklist']['Steps'][0]['Done']);

        // Dismissal hides it for that person only.
        $this->assertSame(0, $this->suiteAs($this->memberY)->dismiss($this->K, $this->Y, 'checklist')['Status']);
        $this->assertNull($this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Checklist']);
        $this->assertIsArray($this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['Checklist']);
    }

    public function testChecklistIsNullWhenEveryVisibleStepIsDone(): void
    {
        for ($i = 0; $i < ImpSuite::CHECKLIST_PHOTOS; $i++) {
            $this->photoAt($this->K, $this->Y, $this->memberY);
        }
        $this->assertNull($this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Checklist']);
        // The manager's team step is done too (Y has a member), and Brand is not shipped.
        $this->assertNull($this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['Checklist']);
    }

    public function testChecklistPlanStepFollowsTheFirstUpcomingEvent(): void
    {
        $soon = $this->eventAt($this->K, $this->Y, 'T71 Hub soon ' . $this->marker, 3);
        $this->eventAt($this->K, $this->Y, 'T71 Hub later ' . $this->marker, 9);
        $this->providers(['planner' => $this->fakeWavePlanner()]);
        $steps = array_column($this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Checklist']['Steps'], null, 'Key');
        $this->assertSame(['photos', 'plan'], array_keys($steps));
        $this->assertSame("Plan your next event's posts", $steps['plan']['Label']);
        $this->assertFalse($steps['plan']['Done']);
        $this->assertSame('Imp/planner/p' . $this->Y . '&event=' . $soon, $steps['plan']['Route']);

        $this->providers(['planner' => $this->fakeWavePlanner([$soon])]);
        $steps = array_column($this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Checklist']['Steps'], null, 'Key');
        $this->assertTrue($steps['plan']['Done']);

        // No upcoming event at the scope: no plan step.
        $z = $this->park($this->K, 'impHubZ2');
        $zOfficer = $this->player('impHubZ2O', $z, $this->K);
        $this->officer($zOfficer, AUTH_PARK, $z, AUTH_CREATE);
        $this->assertNotContains('plan', array_column($this->suiteAs($zOfficer)->hub($this->K, $z)['Checklist']['Steps'], 'Key'));
    }

    public function testUnplannedIsTheThirtyDayEventsMinusPlannedOnes(): void
    {
        $a = $this->eventAt($this->K, $this->Y, 'T71 Hub a ' . $this->marker, 2);
        $b = $this->eventAt($this->K, $this->Y, 'T71 Hub b ' . $this->marker, 10);
        $this->eventAt($this->K, $this->Y, 'T71 Hub far ' . $this->marker, ImpSuite::GAP_DAYS + 5);

        // Without the Planner: nothing.
        $this->assertSame([], $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Unplanned']);

        $planner = $this->fakeWavePlanner([$b]);
        $this->providers(['planner' => $planner]);
        $u = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Unplanned'];
        $this->assertSame([$a], array_column($u, 'EventId'));
        $this->assertSame('T71 Hub a ' . $this->marker, $u[0]['Name']);
        $this->assertSame(date('Y-m-d', strtotime('+2 days')), $u[0]['Date']);
        $this->assertSame(ImpSuite::dayLabel($u[0]['Date']), $u[0]['DayLabel']);
        $this->assertStringStartsWith('T11SHARE impHubY', $u[0]['Place']);
        $this->assertSame('Imp/planner/p' . $this->Y . '&event=' . $a, $u[0]['Route']);
        $asked = array_values(array_filter($planner->calls, static fn ($c) => $c[0] === 'suitePlannedEventIds'));
        $this->assertCount(1, $asked, 'one question serves Unplanned and the checklist');
        $this->assertContains($b, $asked[0][3]);

        // A Planner without the method lists nothing ("all planned").
        $this->providers(['planner' => $this->bare()]);
        $this->assertSame([], $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Unplanned']);
    }

    public function testTeamReviewIsForManagersAndOnlyWhenDue(): void
    {
        $this->assertNull($this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['TeamReview'], 'not due');
        // A member granted by someone who does not manage Y: officers changed.
        $stale = $this->player('impHubSt', $this->Y, $this->K);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                             VALUES (?, ?, ?, 'member', ?, NOW())")->execute([$this->K, $this->Y, $stale, $this->stranger]);
        $t = $this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['TeamReview'];
        $this->assertIsArray($t);
        $this->assertArrayNotHasKey('Status', $t);
        $this->assertTrue($t['Due']);
        $this->assertSame('officers_changed', $t['Reason']);
        $this->assertSame([$stale], array_column($t['Stale'], 'mundane_id'));
        $this->assertSame('Imp/access/p' . $this->Y . '&review=1', $t['Route']);
        $this->assertNull($this->suiteAs($this->memberY)->hub($this->K, $this->Y)['TeamReview'], 'never for members');

        $this->assertSame(0, $this->suiteAs($this->yOfficer)->teamReviewed($this->K, $this->Y)['Status']);
        $this->assertNull($this->suiteAs($this->yOfficer)->hub($this->K, $this->Y)['TeamReview']);
    }

    public function testFromAboveMapsSharedDownRowsWithAHeading(): void
    {
        $today = date('Y-m-d');
        $d2 = date('Y-m-d', strtotime('+2 days'));
        $rows = [
            ['ItemId' => 41, 'Date' => $d2, 'Title' => 'Coronation post', 'Channel' => 'instagram', 'SourceName' => 'Kingdom of Test', 'Kind' => 'image'],
            ['ItemId' => 42, 'Date' => $d2, 'Title' => 'Coronation flyer', 'Channel' => 'print', 'SourceName' => 'Kingdom of Test', 'Kind' => 'print'],
            ['ItemId' => 43, 'Date' => $d2, 'Title' => 'Odd', 'Channel' => 'tiktok', 'SourceName' => '', 'Kind' => 'image'],
        ];
        $planner = $this->fakeWavePlanner([], $rows);
        $this->providers(['planner' => $planner]);
        $a = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['FromAbove'];
        $this->assertSame('From your kingdom', $a['Heading']);
        $this->assertSame([41, 42, 43], array_column($a['Items'], 'ItemId'));
        $s = 'p' . $this->Y;
        $this->assertSame([
            'ItemId' => 41, 'Date' => $d2, 'DayLabel' => ImpSuite::dayLabel($d2), 'Title' => 'Coronation post',
            'Channel' => 'instagram', 'ChannelIcon' => 'fab fa-instagram', 'SourceName' => 'Kingdom of Test',
            'Route' => 'Imp/studio/' . $s . '&plan=41',
        ], $a['Items'][0]);
        $this->assertSame('Imp/studio/' . $s . '&plan=42', $a['Items'][1]['Route'], 'Print Studio not shipped');
        $this->assertSame(['other', 'fas fa-bullhorn'], [$a['Items'][2]['Channel'], $a['Items'][2]['ChannelIcon']]);
        $call = array_values(array_filter($planner->calls, static fn ($c) => $c[0] === 'suiteSharedDown'))[0];
        $this->assertSame(['suiteSharedDown', $this->K, $this->Y, $today, date('Y-m-d', strtotime('+6 days')), 10], $call);

        // With Print Studio, a print row opens Print Studio.
        $this->providers(['planner' => $planner, 'print' => $this->bare()]);
        $a = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['FromAbove'];
        $this->assertSame('Imp/print/' . $s . '&plan=42', $a['Items'][1]['Route']);

        // A kingdom hears from its parent rung by name.
        $this->assertSame('From Amtgard', $this->suiteAs($this->memberK)->hub($this->K, 0)['FromAbove']['Heading']);

        // No rows: no block.
        $this->providers(['planner' => $this->fakeWavePlanner()]);
        $this->assertNull($this->suiteAs($this->memberY)->hub($this->K, $this->Y)['FromAbove']);
    }

    public function testRecentMergesProvidersNewestFirstAtMostSixWithoutPlanItems(): void
    {
        $at = static fn (int $min): string => date('Y-m-d H:i:s', strtotime('-' . $min . ' minutes'));
        $s = 'p' . $this->Y;
        $press = [];
        $print = [];
        for ($i = 0; $i < 4; $i++) {
            $press[] = ['Title' => 'News ' . $i, 'UpdatedAt' => $at(10 * $i), 'Route' => 'ImpPress/edit/' . $s . '&id=' . $i];
            $print[] = ['Title' => 'Flyer ' . $i, 'UpdatedAt' => $at(10 * $i + 5), 'Route' => 'ImpPrint/design/' . $s . '&id=' . $i];
        }
        $print[] = ['Title' => 'No route', 'UpdatedAt' => $at(1), 'Route' => ''];
        // A plan item is work to do, not something made: it has its own block.
        $plan = [['Title' => 'Plan 0', 'UpdatedAt' => $at(0), 'Route' => 'ImpPlan/index/' . $s . '&item=1']];
        $this->providers(['planner' => $this->fakeWavePlanner([], [], $plan), 'print' => $this->fakeRecent($print), 'press' => $this->fakeRecent($press)]);
        $r = $this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Recent'];
        $this->assertCount(6, $r);
        $this->assertSame(['News 0', 'Flyer 0', 'News 1', 'Flyer 1', 'News 2', 'Flyer 2'], array_column($r, 'Title'));
        $this->assertSame(['press', 'print'], array_slice(array_column($r, 'Module'), 0, 2));
        $this->assertSame(['fas fa-newspaper', 'fas fa-print'], array_slice(array_column($r, 'Icon'), 0, 2));
        $this->assertSame(ImpSuite::dayLabel(substr($press[0]['UpdatedAt'], 0, 10)), $r[0]['DayLabel']);
        $this->assertSame($press[0]['UpdatedAt'], $r[0]['UpdatedAt']);
        $this->assertSame($press[0]['Route'], $r[0]['Route']);
    }

    public function testAThrowingProviderLeavesItsBlockEmpty(): void
    {
        $this->eventAt($this->K, $this->Y, 'T71 Hub throw ' . $this->marker, 2);
        $this->providers([
            'planner' => $this->fakeWavePlanner(
                [],
                [['ItemId' => 1, 'Date' => date('Y-m-d'), 'Title' => 'x']],
                [],
                ['suitePlannedEventIds', 'suiteSharedDown', 'suiteRecent']
            ),
            'print' => $this->fakeRecent([], true),
        ]);
        $h = $this->suiteAs($this->yOfficer)->hub($this->K, $this->Y);
        $this->assertSame(0, $h['Status']);
        $this->assertSame([], $h['Recent']);
        $this->assertSame([], $h['Unplanned']);
        $this->assertNull($h['FromAbove']);
        $this->assertNotContains('plan', array_column($h['Checklist']['Steps'], 'Key'));

        // One provider failing leaves the others' rows.
        $this->providers([
            'planner' => $this->fakeWavePlanner([], [], [], ['suiteRecent']),
            'print' => $this->fakeRecent([['Title' => 'Flyer', 'UpdatedAt' => date('Y-m-d H:i:s'), 'Route' => 'ImpPrint/design/p' . $this->Y . '&id=1']]),
        ]);
        $this->assertSame(['Flyer'], array_column($this->suiteAs($this->memberY)->hub($this->K, $this->Y)['Recent'], 'Title'));
    }
}
