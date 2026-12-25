<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';

/**
 * The IMP suite shell's DB-backed parts: the one pending count, Needs you,
 * shell marks, team review, page() and the brand unwrap, plus the Model_Imp
 * suite facade. Org tree: kingdom K with park Y. Provider modules are faked
 * through ImpSuite::setProviders(); every real provider is forced "not
 * shipped" so a module built later cannot change these numbers.
 */
final class ImpSuiteTest extends TestCase
{
    use ImpOrgFixture;

    private int $K = 0;

    private int $Y = 0;

    /** Kingdom officer of K. */
    private int $kOfficer = 0;

    /** Park officer of Y. */
    private int $yOfficer = 0;

    /** Member at [K,Y]. */
    private int $memberY = 0;

    /** Member at [K,0]: uploads and reports the K photos. */
    private int $memberK = 0;

    /** A player with no IMP role anywhere (and no office: a "former officer" as a grantor). */
    private int $stranger = 0;

    private string $marker = '';

    /** @var list<string> */
    private array $tmp = [];

    private const NOT_SHIPPED = ['planner' => null, 'print' => null, 'press' => null, 'brand' => null];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        ImpSuite::setProviders(self::NOT_SHIPPED);

        $this->K = $this->kingdom('impSuK');
        $this->Y = $this->park($this->K, 'impSuY');

        $this->kOfficer = $this->player('impSuKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->yOfficer = $this->player('impSuYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('impSuMY', $this->Y, $this->K);
        $this->memberK = $this->player('impSuMK', $this->Y, $this->K);
        $this->stranger = $this->player('impSuS', $this->Y, $this->K);
        $this->grant($this->K, $this->Y, $this->memberY, 0);
        $this->grant($this->K, 0, $this->memberK, 0);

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

    private function modelAs(int $uid): Model_Imp
    {
        $m = new Model_Imp();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    /** Fake providers on top of "every real provider not shipped". */
    private function providers(array $map): void
    {
        ImpSuite::setProviders($map + self::NOT_SHIPPED);
    }

    private function grant(int $k, int $p, int $uid, int $by, string $at = ''): void
    {
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                                   VALUES (?, ?, ?, 'member', ?, " . ($at === '' ? 'NOW()' : '?') . ')');
        $st->execute($at === '' ? [$k, $p, $uid, $by] : [$k, $p, $uid, $by, $at]);
    }

    private function jpeg(): string
    {
        $gd = imagecreatetruecolor(24, 16);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 60, 90, 140));
        $f = tempnam(sys_get_temp_dir(), 'impsu');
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
            'Title' => $title !== '' ? $title : 'Suite ' . $this->marker,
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

    private function shareUp(int $actor, int $photoId): int
    {
        $s = new ImpShare();
        $s->setActor($actor);
        $r = $s->request($photoId);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['ShareId'];
    }

    private function scope(int $k, int $p): array
    {
        $a = new ImpAccess();
        $s = $a->resolveScope(ImpAccess::scopeToken($k, $p));
        $this->assertNotNull($s);
        return $s + ['enabled' => $a->isEnabled($k, $p)];
    }

    private function pressCounting(int $n): object
    {
        return new class ($n) {
            private int $a = 0;

            public function __construct(private int $n)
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

            public function suitePendingCount(int $k, int $p): int
            {
                return $this->n;
            }
        };
    }

    // -----------------------------------------------------------------------
    // pendingCounts
    // -----------------------------------------------------------------------

    public function testPendingCountsAddAFakeProviderAndAreZeroForMembers(): void
    {
        ImpSuite::setProviders(['press' => new class () {
            public function setActor(int $u): void
            {
            }

            public function suitePendingCount(int $k, int $p): int
            {
                return 2;
            }
        }] + self::NOT_SHIPPED);
        $c = $this->suiteAs($this->kOfficer)->pendingCounts($this->K, 0);
        $this->assertSame(['press' => 2], $c['Modules']);
        $this->assertSame($c['Shares'] + $c['Takedowns'] + 2, $c['Total']);
        $this->assertSame(0, $this->suiteAs($this->memberY)->pendingCounts($this->K, $this->Y)['Total']);
    }

    public function testPendingCountsEqualTheShareAndTakedownCounts(): void
    {
        $shared = $this->photoAt($this->K, $this->Y, $this->memberY);
        $this->shareUp($this->memberY, $shared);
        $reported = $this->photoAt($this->K, 0, $this->memberK);
        $this->report($this->memberK, $reported, 'inappropriate');

        $c = $this->suiteAs($this->kOfficer)->pendingCounts($this->K, 0);
        $this->assertSame(1, $c['Shares']);
        $this->assertSame(1, $c['Takedowns']);
        $this->assertSame([], $c['Modules']);
        $this->assertSame(2, $c['Total']);

        // A zero provider count is left out of Modules.
        $this->providers(['press' => $this->pressCounting(0)]);
        $this->assertSame([], $this->suiteAs($this->kOfficer)->pendingCounts($this->K, 0)['Modules']);

        // A park scope never counts shares; a member of it counts nothing.
        $this->assertSame(0, $this->suiteAs($this->yOfficer)->pendingCounts($this->K, $this->Y)['Shares']);
        $zero = $this->suiteAs($this->memberK)->pendingCounts($this->K, 0);
        $this->assertSame(['Shares' => 0, 'Takedowns' => 0, 'Donations' => 0, 'Modules' => [], 'Total' => 0], $zero);
        $this->assertSame(0, $this->suiteAs($this->stranger)->pendingCounts($this->K, 0)['Total']);
    }

    public function testAThrowingProviderCountsAsNothing(): void
    {
        $this->providers(['press' => new class () {
            public function setActor(int $u): void
            {
            }

            public function suitePendingCount(int $k, int $p): int
            {
                throw new RuntimeException('boom');
            }

            public function suitePendingItems(int $k, int $p, int $limit): array
            {
                throw new RuntimeException('boom');
            }
        }]);
        $s = $this->suiteAs($this->kOfficer);
        $c = $s->pendingCounts($this->K, 0);
        $this->assertSame([], $c['Modules']);
        $this->assertSame(0, $c['Total']);
        $n = $s->needsYou($this->K, 0);
        $this->assertSame(0, $n['Status']);
        $this->assertSame([], $n['Items']);
    }

    public function testAskLeavesTheProvidersActorAsItFoundIt(): void
    {
        $p = new class () {
            private int $a = 77;

            public function setActor(int $u): void
            {
                $this->a = $u;
            }

            public function actor(): int
            {
                return $this->a;
            }

            public function suitePendingCount(int $k, int $p): int
            {
                return 1;
            }
        };
        ImpSuite::setProviders(['press' => $p] + self::NOT_SHIPPED);
        $this->suiteAs($this->kOfficer)->pendingCounts($this->K, 0);
        $this->assertSame(77, $p->actor());
    }

    // -----------------------------------------------------------------------
    // needsYou
    // -----------------------------------------------------------------------

    public function testNeedsYouTotalEqualsPendingTotalAndUrgentSortsFirst(): void
    {
        $older = $this->photoAt($this->K, 0, $this->memberK, 'Older ' . $this->marker);
        $oldId = $this->report($this->memberK, $older, 'inappropriate');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'imp_takedown SET filed_at = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE imp_takedown_id = ' . $oldId);
        $hidden = $this->photoAt($this->K, 0, $this->memberK, 'Minor ' . $this->marker);
        $minorId = $this->report($this->memberK, $hidden, 'minor');
        $shared = $this->photoAt($this->K, $this->Y, $this->memberY, 'Shared ' . $this->marker);
        $shareId = $this->shareUp($this->memberY, $shared);

        $s = $this->suiteAs($this->kOfficer);
        $n = $s->needsYou($this->K, 0);
        $this->assertSame(0, $n['Status']);
        $this->assertSame($s->pendingCounts($this->K, 0)['Total'], $n['Total']);
        $this->assertSame(3, $n['Total']);
        $this->assertSame(0, $n['More']);
        $this->assertSame($n['Total'], $n['Counts']['Total']);

        $first = $n['Items'][0];
        $this->assertSame('takedown', $first['Kind']);
        $this->assertSame($minorId, $first['Id']);
        $this->assertTrue($first['Urgent']);
        $this->assertSame('Hiding this photo everywhere', $first['UrgentLabel']);
        $this->assertSame('Someone in it is under 18', $first['Why']);
        $this->assertSame('Takedown report: “Minor ' . $this->marker . '”', $first['What']);
        $this->assertSame('Imp/queues/k' . $this->K . '&report=' . $minorId, $first['Route']);
        $this->assertNotSame('', $first['Who']);

        // Then oldest first: the two-day-old report, then the share.
        $this->assertSame($oldId, $n['Items'][1]['Id']);
        $this->assertFalse($n['Items'][1]['Urgent']);
        $this->assertSame('', $n['Items'][1]['UrgentLabel']);
        $this->assertSame('2 days', $n['Items'][1]['Waited']);
        $share = $n['Items'][2];
        $this->assertSame('share', $share['Kind']);
        $this->assertSame($shareId, $share['Id']);
        $this->assertStringStartsWith('Share request: “Shared ' . $this->marker . '” from ', $share['What']);
        $this->assertSame('Imp/queues/k' . $this->K . '&share=' . $shareId, $share['Route']);

        $limited = $s->needsYou($this->K, 0, 1);
        $this->assertCount(1, $limited['Items']);
        $this->assertSame(2, $limited['More']);
    }

    public function testNeedsYouHidesAReporterTheViewerMayNotSee(): void
    {
        $own = $this->photoAt($this->K, 0, $this->kOfficer);
        $this->report($this->memberK, $own, 'inappropriate');
        $n = $this->suiteAs($this->kOfficer)->needsYou($this->K, 0);
        $this->assertSame('', $n['Items'][0]['Who']);
    }

    public function testNeedsYouIsRefusedToMembersAndStrangers(): void
    {
        $this->assertSame(3, $this->suiteAs($this->memberK)->needsYou($this->K, 0)['Status']);
        $this->assertSame(3, $this->suiteAs($this->stranger)->needsYou($this->K, 0)['Status']);
        $this->assertSame(3, $this->modelAs($this->memberY)->suite_needs_you($this->K, $this->Y)['Status']);
    }

    public function testProviderItemsPassThroughWithKindForced(): void
    {
        $this->providers(['press' => new class () {
            public function setActor(int $u): void
            {
            }

            public function suitePendingCount(int $k, int $p): int
            {
                return 1;
            }

            public function suitePendingItems(int $k, int $p, int $limit): array
            {
                return [
                    ['Id' => '9', 'Kind' => 'evil', 'What' => 'Press release awaiting publish', 'Since' => '2026-01-01 10:00:00',
                     'Route' => 'ImpPress/edit/k1&item=9'],
                    'not a row',
                ];
            }
        }]);
        $n = $this->suiteAs($this->kOfficer)->needsYou($this->K, 0);
        $this->assertSame(1, $n['Total']);
        $this->assertCount(1, $n['Items']);
        $row = $n['Items'][0];
        $this->assertSame('press', $row['Kind']);
        $this->assertSame(9, $row['Id']);
        $this->assertSame('Press release awaiting publish', $row['What']);
        $this->assertSame('', $row['Who']);
        $this->assertSame('', $row['Why']);
        $this->assertFalse($row['Urgent']);
        $this->assertStringEndsWith('days', $row['Waited']);
        $this->assertSame('ImpPress/edit/k1&item=9', $row['Route']);
    }

    // -----------------------------------------------------------------------
    // Marks
    // -----------------------------------------------------------------------

    public function testUserMarksRecordTheTimeAndRefuseUnknownMarks(): void
    {
        $s = $this->suiteAs($this->memberK);
        $this->assertSame('', $s->userMarkAt('reports_seen'));
        $this->assertSame(0, $s->setUserMark('reports_seen')['Status']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $s->userMarkAt('reports_seen'));
        $this->assertSame(0, $s->setUserMark('reports_seen')['Status'], 'a second mark updates the row');
        $this->assertSame(1, $s->setUserMark('nonsense')['Status']);
        $this->assertSame(1, $this->suiteAs(0)->setUserMark('reports_seen')['Status']);
        $this->assertSame('', $this->suiteAs($this->memberY)->userMarkAt('reports_seen'));
    }

    public function testDismissChecklistIsForThatPersonOnly(): void
    {
        $s = $this->suiteAs($this->kOfficer);
        $this->assertFalse($s->hasScopeMark($this->K, 0, 'checklist_dismissed'));
        $this->assertSame(0, $s->dismiss($this->K, 0, 'checklist')['Status']);
        $this->assertTrue($s->hasScopeMark($this->K, 0, 'checklist_dismissed'));
        $this->assertSame(0, $s->dismiss($this->K, 0, 'checklist')['Status'], 'dismissing twice is fine');
        $this->assertFalse($this->suiteAs($this->memberK)->hasScopeMark($this->K, 0, 'checklist_dismissed'));

        $this->assertSame(0, $this->suiteAs($this->memberK)->dismiss($this->K, 0, 'checklist')['Status'], 'members may dismiss');
        $this->assertSame(3, $this->suiteAs($this->stranger)->dismiss($this->K, 0, 'checklist')['Status']);
        $this->assertSame(1, $s->dismiss($this->K, 0, 'nonsense')['Status']);
        $this->assertSame(1, $s->setScopeMark($this->K, 0, 'nonsense')['Status']);

        $this->assertSame(0, $s->dismiss($this->K, 0, 'reports')['Status']);
        $this->assertNotSame('', $s->userMarkAt('reports_seen'));
    }

    public function testScopeMarksNeedTheScopeOn(): void
    {
        $other = $this->kingdom('impSuOff');
        $o = $this->player('impSuOffO', $this->Y, $other);
        $this->officer($o, AUTH_KINGDOM, $other, AUTH_CREATE);
        $this->assertSame(3, $this->suiteAs($o)->dismiss($other, 0, 'checklist')['Status']);
    }

    public function testTeamReviewedNeedsAManager(): void
    {
        $this->assertSame(3, $this->suiteAs($this->memberK)->setScopeMark($this->K, 0, 'team_reviewed')['Status']);
        $this->assertSame(3, $this->suiteAs($this->memberK)->teamReview($this->K, 0)['Status']);
        $this->assertSame(3, $this->suiteAs($this->memberK)->teamReviewed($this->K, 0)['Status']);
    }

    // -----------------------------------------------------------------------
    // Team review
    // -----------------------------------------------------------------------

    public function testTeamReviewIsDueWhenAGrantorNoLongerManages(): void
    {
        $s = $this->suiteAs($this->kOfficer);
        // memberK was granted by nobody (0): never stale. Not due yet: granted today.
        $r = $s->teamReview($this->K, 0);
        $this->assertSame(0, $r['Status']);
        $this->assertFalse($r['Due']);
        $this->assertSame('', $r['Reason']);
        $this->assertSame([], $r['Stale']);
        $this->assertSame(1, $r['Members']);
        $this->assertSame('Imp/access/k' . $this->K . '&review=1', $r['Route']);

        $a = $this->player('impSuA', $this->Y, $this->K);
        $this->grant($this->K, 0, $a, $this->stranger);
        $r = $s->teamReview($this->K, 0);
        $this->assertTrue($r['Due']);
        $this->assertSame('officers_changed', $r['Reason']);
        $this->assertSame([$a], array_column($r['Stale'], 'mundane_id'));
        $this->assertSame(['mundane_id', 'persona', 'granted_by_persona', 'granted_at'], array_keys($r['Stale'][0]));

        $done = $s->teamReviewed($this->K, 0);
        $this->assertSame(0, $done['Status']);
        $this->assertFalse($s->teamReview($this->K, 0)['Due']);
        // Any manager's review counts for the scope.
        $this->assertFalse($this->suiteAs($this->kOfficer)->teamReview($this->K, 0)['Due']);

        $b = $this->player('impSuB', $this->Y, $this->K);
        $this->grant($this->K, 0, $b, $this->stranger);
        $r = $s->teamReview($this->K, 0);
        $this->assertTrue($r['Due']);
        $this->assertSame('officers_changed', $r['Reason']);
        $this->assertCount(2, $r['Stale']);
    }

    public function testTeamReviewIsDueAfterSixMonths(): void
    {
        $s = $this->suiteAs($this->yOfficer);
        $this->grant($this->K, $this->Y, $this->player('impSuC', $this->Y, $this->K), $this->yOfficer);
        $this->assertFalse($s->teamReview($this->K, $this->Y)['Due']);

        // Never reviewed, oldest grant 181 days ago.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'imp_member SET granted_at = DATE_SUB(NOW(), INTERVAL 181 DAY)
                           WHERE kingdom_id = ' . $this->K . ' AND park_id = ' . $this->Y . ' AND mundane_id = ' . $this->memberY);
        $r = $s->teamReview($this->K, $this->Y);
        $this->assertTrue($r['Due']);
        $this->assertSame('six_months', $r['Reason']);

        // Reviewed 181 days ago: still due. Reviewed now: not due.
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_scope_mark (kingdom_id, park_id, mundane_id, mark, detail, marked_at)
                                   VALUES (?, ?, ?, 'team_reviewed', '', DATE_SUB(NOW(), INTERVAL 181 DAY))");
        $st->execute([$this->K, $this->Y, $this->yOfficer]);
        $this->assertSame('six_months', $s->teamReview($this->K, $this->Y)['Reason']);
        $this->assertSame(0, $s->teamReviewed($this->K, $this->Y)['Status']);
        $this->assertFalse($s->teamReview($this->K, $this->Y)['Due']);
    }

    // -----------------------------------------------------------------------
    // page()
    // -----------------------------------------------------------------------

    public function testPageAlwaysListsTheScopeInViewAndCountsOnlyManagerScopes(): void
    {
        // The kingdom officer is also a plain member of another kingdom (a kingdom
        // officer manages every park of K, so a member scope has to be elsewhere).
        $k2 = $this->kingdom('impSuK2');
        $this->impEnable($k2);
        $this->grant($k2, 0, $this->kOfficer, 0);
        $reported = $this->photoAt($this->K, 0, $this->memberK);
        $this->report($this->memberK, $reported, 'inappropriate');

        $pg = $this->suiteAs($this->kOfficer)->page($this->scope($this->K, 0), 'manager', false, 'library', 'browse');
        foreach (['Module', 'Page', 'PageTitle', 'Nav', 'Subnav', 'Scopes', 'Pending', 'HelpDoc', 'HelpTitle', 'HelpRelease', 'ShowRule', 'Urls'] as $key) {
            $this->assertArrayHasKey($key, $pg);
        }
        $this->assertSame('library', $pg['Module']['key']);
        $this->assertSame('browse', $pg['Page']);
        $this->assertSame('Photos · Marketing', $pg['PageTitle']);
        $this->assertTrue($pg['ShowRule']);
        $this->assertSame(1, $pg['Pending']['Total']);
        $byToken = array_column($pg['Scopes'], null, 'token');
        $this->assertTrue($byToken['k' . $this->K]['current']);
        $this->assertSame(1, $byToken['k' . $this->K]['waiting']);
        $this->assertSame('Imp/index/k' . $this->K, $byToken['k' . $this->K]['route']);
        $this->assertSame(-1, $byToken['k' . $k2]['waiting'], 'a member scope is not counted');
        $this->assertSame('member', $byToken['k' . $k2]['role']);
        $this->assertFalse($byToken['k' . $k2]['current']);
        $this->assertSame('Imp/index/k' . $k2, $byToken['k' . $k2]['route']);
        $this->assertSame(array_column($pg['Nav'], 'route', 'key'), $pg['Urls']);
        $this->assertArrayHasKey('team', $pg['Urls']);
        $team = array_column($pg['Nav'], null, 'key')['team'];
        $this->assertSame(1, $team['count']);

        // A member: no Pending, no team, the scope in view counted -1.
        $pm = $this->suiteAs($this->memberY)->page($this->scope($this->K, $this->Y), 'member', false, 'image', '');
        $this->assertNull($pm['Pending']);
        $this->assertArrayNotHasKey('team', $pm['Urls']);
        $this->assertSame('studio', $pm['Page']);
        $this->assertSame(-1, array_column($pm['Scopes'], null, 'token')['p' . $this->Y]['waiting']);

        // The scope in view is listed even when it is not one of the viewer's scopes (an admin by URL).
        $ps = $this->suiteAs($this->stranger)->page($this->scope($this->K, 0), 'manager', true, 'nonsense', '');
        $this->assertSame('home', $ps['Module']['key']);
        $tokens = array_column($ps['Scopes'], 'token');
        $this->assertContains('k' . $this->K, $tokens);
        $current = array_values(array_filter($ps['Scopes'], static fn (array $s): bool => $s['current']));
        $this->assertCount(1, $current);
    }

    public function testPageCountsThePlannerNavItem(): void
    {
        $this->providers(['planner' => new class () {
            public function setActor(int $u): void
            {
            }

            public function suiteNavCount(int $k, int $p): int
            {
                return 4;
            }
        }]);
        $pg = $this->suiteAs($this->memberK)->page($this->scope($this->K, 0), 'member', false, 'home', 'home');
        $nav = array_column($pg['Nav'], null, 'key');
        $this->assertSame(4, $nav['planner']['count']);
        $this->assertArrayHasKey('planner', $pg['Urls']);
    }

    // -----------------------------------------------------------------------
    // brand()
    // -----------------------------------------------------------------------

    public function testBrandUnwrapsTheEnvelope(): void
    {
        $brand = new class () {
            public int $status = 0;

            public array $args = [];

            public function setActor(int $u): void
            {
            }

            public function resolve(int $k, int $p, string $audience): array
            {
                $this->args = [$k, $p, $audience];
                return ['Status' => $this->status, 'Error' => '', 'Brand' => ['v' => 1]];
            }
        };
        $this->providers(['brand' => $brand]);
        $this->assertSame(['v' => 1], $this->suiteAs($this->memberK)->brand($this->K, 0));
        $this->assertSame([$this->K, 0, 'member'], $brand->args);
        $brand->status = 3;
        $this->assertNull($this->suiteAs($this->memberK)->brand($this->K, 0));
        $this->providers([]);
        $this->assertNull($this->modelAs($this->memberK)->suite_brand($this->K, 0));
    }

    // -----------------------------------------------------------------------
    // Model_Imp facade
    // -----------------------------------------------------------------------

    public function testQueueCountsKeepsItsThreeKeys(): void
    {
        $q = $this->modelAs($this->kOfficer)->queue_counts($this->K, 0);
        foreach (['Shares', 'Takedowns', 'Total'] as $key) {
            $this->assertArrayHasKey($key, $q);
        }
        $this->assertArrayHasKey('Modules', $q);

        $this->providers(['press' => $this->pressCounting(3)]);
        $q = $this->modelAs($this->kOfficer)->queue_counts($this->K, 0);
        $this->assertSame(3, $q['Total']);
        $this->assertSame(0, $this->modelAs($this->memberK)->queue_counts($this->K, 0)['Total']);
    }

    public function testModelSuiteFacadeDelegates(): void
    {
        $m = $this->modelAs($this->memberY);
        $this->assertTrue($m->suite_shipped('library'));
        $this->assertFalse($m->suite_shipped('press'));
        $this->assertSame('Imp/studio/p12&plan=5', $m->suite_route('image', 'p12', ['plan' => 5]));
        $this->assertSame('Imp/home/p' . $this->Y, $m->suite_landing_route($this->memberY));
        $this->assertSame('Imp/studio/p' . $this->Y, $m->suite_module_route('image', $this->memberY));
        $this->assertNull($m->suite_module_route('team', $this->memberY), 'a member reaches no team page');
        $this->assertNull($m->suite_module_route('press', $this->memberY));
        $this->assertNull($m->suite_landing_route($this->stranger));
        $this->assertSame(0, $m->suite_reports_seen()['Status']);
        $this->assertNotSame('', $this->suiteAs($this->memberY)->userMarkAt('reports_seen'));
        $this->assertSame(0, $m->suite_dismiss($this->K, $this->Y, 'checklist')['Status']);
        $this->assertSame(3, $m->suite_team_review($this->K, $this->Y)['Status']);
        $this->assertSame(3, $m->suite_team_reviewed($this->K, $this->Y)['Status']);
        $this->assertStringEndsWith('index.php?Route=Imp/release', $m->suite_public_url('Imp/release'));
        $this->assertSame([], $m->suite_profile_links($this->K, $this->Y, $this->memberY));
        $this->assertIsArray($m->suite_event_actions(0));
        $this->assertNull($m->suite_context($this->K, $this->Y, 'image', []));
        $this->assertIsArray($m->suite_hub($this->K, $this->Y));
        $this->assertIsArray($m->suite_mark_posted($this->K, $this->Y, 1));

        $pg = $m->suite_page($this->scope($this->K, $this->Y), 'member', false, 'library', 'browse');
        $this->assertSame('library', $pg['Module']['key']);

        $mo = $this->modelAs($this->kOfficer);
        $this->assertSame('Imp/queues/k' . $this->K, $mo->suite_module_route('team', $this->kOfficer));
        $this->assertSame(0, $mo->suite_team_review($this->K, 0)['Status']);

        $doc = $m->suite_help_doc('imp');
        if ($doc !== null) {
            $this->assertSame('How Marketing works', $doc['title']);
        }
        $this->assertNull($m->suite_help_doc('nonsense'));
    }
}
