<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPlan.php';
require_once DIR_UI . 'model/model.ImpPrint.php';
require_once DIR_UI . 'model/model.ImpPress.php';
require_once DIR_UI . 'model/model.ImpBrand.php';
require_once DIR_UI . 'controller/controller.Imp.php';
require_once DIR_UI . 'controller/controller.ImpPlan.php';
require_once DIR_UI . 'controller/controller.ImpPrint.php';
require_once DIR_UI . 'controller/controller.ImpPress.php';
require_once DIR_UI . 'controller/controller.ImpBrand.php';

/** Thrown by the contract probes instead of a 404, a redirect or a byte stream. */
final class ImpSuiteContractExit extends RuntimeException
{
}

/** Controller_ImpPlan whose 404, redirect and streams are thrown. */
final class ImpSuiteContractPlanProbe extends Controller_ImpPlan
{
    protected function notFound(): void
    {
        throw new ImpSuiteContractExit('notFound');
    }

    protected function redirect(string $route): void
    {
        throw new ImpSuiteContractExit('redirect:' . $route);
    }

    protected function sendFile(array $headers, string $path): void
    {
        throw new ImpSuiteContractExit('sendFile');
    }

    protected function sendText(array $headers, string $body): void
    {
        throw new ImpSuiteContractExit('sendText');
    }
}

/** Controller_ImpPress whose 404 and streams are thrown. */
final class ImpSuiteContractPressProbe extends Controller_ImpPress
{
    protected function notFound(): void
    {
        throw new ImpSuiteContractExit('notFound');
    }

    protected function sendFile(array $headers, string $path): void
    {
        throw new ImpSuiteContractExit('sendFile');
    }

    protected function sendBytes(array $headers, string $bytes): void
    {
        throw new ImpSuiteContractExit('sendBytes');
    }
}

/**
 * The suite's contract with every shipped module, for real (Task 88; spec
 * §4.2, §7.1, §7.3, §7.10, §9, §11 "Contract tests", §6.3): the provider
 * methods answer in the contract shapes, no route carries UIR or a question
 * mark, a member is never handed a route that refuses them, every URL of
 * section 9 still opens what it opened, a scope with no brand gets the
 * floor, the public press page works signed out with the brand page off,
 * member text never breaks a page script, and every new table is used.
 * No setProviders() except to prove a failure path.
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z; kingdom K2 (IMP on).
 * kOfficer manages K, yOfficer manages Y, memberK is a member at K, memberY a
 * member at Y, admin is an ORK admin.
 */
final class ImpSuiteContractTest extends TestCase
{
    use ImpBrandFixture;
    use ImpPrintFixture;
    use ImpPressFixture;
    use ImpPlanFixture;
    use ImpTplRender;

    /** The 30 suite tables (ImpSuiteSchemaTest::TABLES). */
    private const TABLES = ['user_mark', 'scope_mark', 'brand', 'brand_mark', 'brand_mark_file', 'brand_log', 'design', 'design_photo',
        'press_kit', 'press_item', 'press_version', 'press_version_photo', 'press_hide', 'press_download', 'photo_press',
        'plan_setting', 'plan_channel', 'plan_campaign', 'plan_campaign_event', 'plan_item', 'plan_item_channel', 'plan_asset',
        'plan_asset_photo', 'plan_item_kit', 'plan_log', 'plan_notice', 'plan_series', 'plan_series_occurrence', 'plan_dismissal', 'plan_feed'];

    /** Every Route the suite hands out (spec §4.2: no UIR, no '?'). */
    private const ROUTE = '/^[A-Za-z]+\/[a-z]+(\/[a-z0-9.]+)?(&[a-z_]+=[^&?]*)*$/';

    private const BAD = '</script><b>X';

    private const PROBES = ['ImpPlan' => ImpSuiteContractPlanProbe::class, 'ImpPress' => ImpSuiteContractPressProbe::class];

    private int $K = 0;
    private int $K2 = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $kOfficer = 0;
    private int $yOfficer = 0;
    private int $memberK = 0;
    private int $memberY = 0;
    private int $admin = 0;

    private array $getBackup = [];
    private array $postBackup = [];

    /**
     * The Amtgard (0,0) brand rows, mark rows and mark file rows found at
     * setUp, set aside for the test and put back in tearDown (null = not taken).
     * @var array{brand: list<array>, mark: list<array>, file: list<array>}|null
     */
    private ?array $amtgardBrand = null;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->setAsideAmtgardBrand();
        $this->getBackup = $_GET;
        $this->postBackup = $_POST;
        $_GET = [];
        $_POST = [];
        ImpSuite::setProviders(null);

        $this->K = $this->kingdom('sCoK');
        $this->K2 = $this->kingdom('sCoK2');
        $this->Y = $this->park($this->K, 'sCoY');
        $this->Z = $this->park($this->K, 'sCoZ');
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
        $this->kOfficer = $this->player('sCoKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->yOfficer = $this->player('sCoYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberK = $this->player('sCoMK', $this->Y, $this->K);
        $this->pressMember($this->K, 0, $this->memberK);
        $this->memberY = $this->player('sCoMY', $this->Y, $this->K);
        $this->pressMember($this->K, $this->Y, $this->memberY);
        $this->admin = $this->player('sCoAdm', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $_POST = $this->postBackup;
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $pk = implode(',', array_map('intval', $this->fx['park'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND (by_whom_id IN ({$m}) OR entity_id IN ({$pk}))");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_plan_campaign WHERE park_id IN ({$pk})");
        }
        // The Press Kit first: its cleanup reads the photo rows to delete their files.
        $this->pressCleanup();
        $this->impBrandCleanup();
        $this->printCleanup();
        $this->planCleanup();
        $this->restoreAmtgardBrand();
        if (isset($this->pdo)) {
            $this->tearDownFixture();
        }
    }

    /** Take any Amtgard (0,0) brand, its marks and their file rows out of ork_test for the test; tearDown puts them back. */
    private function setAsideAmtgardBrand(): void
    {
        $p = DB_PREFIX;
        $all = fn (string $sql): array => $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $marks = $all("SELECT * FROM {$p}imp_brand_mark WHERE kingdom_id = 0 AND park_id = 0");
        $ids = implode(',', array_map(static fn (array $r): int => (int) $r['imp_brand_mark_id'], $marks) ?: [-1]);
        $this->amtgardBrand = [
            'brand' => $all("SELECT * FROM {$p}imp_brand WHERE kingdom_id = 0 AND park_id = 0"),
            'mark' => $marks,
            'file' => $all("SELECT * FROM {$p}imp_brand_mark_file WHERE imp_brand_mark_id IN ({$ids})"),
        ];
        $this->clearAmtgardBrand();
    }

    private function restoreAmtgardBrand(): void
    {
        if ($this->amtgardBrand === null || !isset($this->pdo)) {
            return;
        }
        // Whatever the test left at Amtgard goes; what was there before comes back exactly.
        $this->clearAmtgardBrand();
        foreach (['brand' => 'imp_brand', 'mark' => 'imp_brand_mark', 'file' => 'imp_brand_mark_file'] as $key => $table) {
            foreach ($this->amtgardBrand[$key] as $row) {
                $cols = array_keys($row);
                $this->pdo->prepare(
                    'INSERT INTO ' . DB_PREFIX . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')'
                )->execute(array_values($row));
            }
        }
        $this->amtgardBrand = null;
    }

    private function clearAmtgardBrand(): void
    {
        $p = DB_PREFIX;
        $this->pdo->exec(
            "DELETE f FROM {$p}imp_brand_mark_file f
               JOIN {$p}imp_brand_mark m ON m.imp_brand_mark_id = f.imp_brand_mark_id
              WHERE m.kingdom_id = 0 AND m.park_id = 0"
        );
        $this->pdo->exec("DELETE FROM {$p}imp_brand_mark WHERE kingdom_id = 0 AND park_id = 0");
        $this->pdo->exec("DELETE FROM {$p}imp_brand WHERE kingdom_id = 0 AND park_id = 0");
    }

    // -----------------------------------------------------------------------
    // Provider shapes
    // -----------------------------------------------------------------------

    public function testEveryShippedProviderAnswersInTheContractShapes(): void
    {
        $this->seedKingdomWork();
        $answered = ['pending' => [], 'recent' => [], 'links' => []];
        foreach (['planner' => 'impplan', 'print' => 'impprint', 'press' => 'imppress', 'brand' => 'impbrand'] as $key => $lib) {
            $this->assertTrue(ImpSuite::shipped($key), $key);
            $p = Ork3::$Lib->$lib;
            $prev = $p->actor();
            $p->setActor($this->kOfficer);
            try {
                $this->assertIsInt($p->suiteParkRows($this->Y, $this->K2), $key);
                $this->assertIsBool($this->inTransaction(fn () => $p->suiteParkTransferred($this->Y, $this->K2)), $key);
                if (method_exists($p, 'suitePendingCount')) {
                    $this->assertIsInt($p->suitePendingCount($this->K, 0), $key);
                }
                if (method_exists($p, 'suitePendingItems')) {
                    foreach ($p->suitePendingItems($this->K, 0, 5) as $r) {
                        $this->assertSame(['Id', 'What', 'Who', 'Since', 'Urgent', 'UrgentLabel', 'Route'], array_keys($r), $key);
                        $answered['pending'][] = $key;
                    }
                }
                if (method_exists($p, 'suiteRecent')) {
                    foreach ($p->suiteRecent($this->K, 0, 5) as $r) {
                        $this->assertSame(['Title', 'UpdatedAt', 'Route'], array_keys($r), $key);
                        $answered['recent'][] = $key;
                    }
                }
                if (method_exists($p, 'suiteProfileLinks')) {
                    foreach ($p->suiteProfileLinks($this->K, 0, 0) as $r) {
                        $this->assertSame(['Key', 'Label', 'Icon', 'Route'], array_keys($r), $key);
                        $answered['links'][] = $key;
                    }
                }
            } finally {
                $p->setActor($prev);
            }
        }
        // The seeds reach every implementer, so no loop above ran empty.
        $this->assertEqualsCanonicalizing(['planner', 'press'], array_values(array_unique($answered['pending'])));
        $this->assertEqualsCanonicalizing(['planner', 'print'], array_values(array_unique($answered['recent'])));
        $this->assertEqualsCanonicalizing(['press', 'brand'], array_values(array_unique($answered['links'])));
    }

    public function testNoRouteStringCarriesUirOrAQuestionMark(): void
    {
        $this->seedKingdomWork();
        $this->seedParkWork();
        [$eventId] = $this->planEvent($this->K, $this->Y, 'Contract war', $this->inDays(10), $this->inDays(11));

        $routes = [];
        $collect = function ($value, string $where) use (&$routes): void {
            foreach ($this->routesIn($value) as $r) {
                $routes[] = [$where, $r];
            }
        };
        $collect($this->suiteAs($this->yOfficer)->hub($this->K, $this->Y), 'hub Y');
        $collect($this->suiteAs($this->kOfficer)->hub($this->K, 0), 'hub K');
        $collect($this->suiteAs($this->memberY)->hub($this->K, $this->Y), 'hub Y member');
        $collect($this->suiteAs($this->yOfficer)->needsYou($this->K, $this->Y), 'needsYou Y');
        $collect($this->suiteAs($this->kOfficer)->needsYou($this->K, 0), 'needsYou K');
        $collect($this->suiteAs($this->yOfficer)->eventActions($eventId), 'eventActions');
        $collect((new ImpSuite())->profileLinks($this->K, 0, $this->memberK), 'profileLinks K');
        $collect((new ImpSuite())->profileLinks($this->K, $this->Y, $this->memberY), 'profileLinks Y');
        foreach (ImpSuite::shippedKeys() as $key) {
            $m = ImpSuite::module($key);
            foreach (array_keys($m['pages']) as $page) {
                $collect(ImpSuite::route($key, 'p' . $this->Y, ['plan' => 5, 'event' => 6], (string) $page), 'route ' . $key . '/' . $page);
                $collect(ImpSuite::switchRoute($key, (string) $page, ['token' => 'k' . $this->K, 'role' => 'member', 'enabled' => true]), 'switch ' . $key);
            }
            $collect($this->suiteAs($this->yOfficer)->page(['kingdom_id' => $this->K, 'park_id' => $this->Y, 'enabled' => true], 'manager', false, $key, ''), 'page ' . $key);
        }

        // Every provider's suite* answers, as the manager of each scope.
        $today = date('Y-m-d');
        $plan = $this->providerAs('impplan', $this->yOfficer);
        $item = (int) $this->firstItemAt($this->K, $this->Y);
        $collect($plan->suiteWeek($this->K, $this->Y, $today, ImpSuite::WEEK_DAYS), 'suiteWeek');
        $collect($plan->suiteContext($item, $this->K, $this->Y), 'suiteContext');
        $collect($plan->suiteSharedDown($this->K, $this->Y, $today, $this->inDays(30), 20), 'suiteSharedDown');
        foreach ([[$this->kOfficer, $this->K, 0], [$this->yOfficer, $this->K, $this->Y]] as [$uid, $k, $p]) {
            foreach (['impplan', 'impprint', 'imppress', 'impbrand'] as $lib) {
                $o = $this->providerAs($lib, $uid);
                foreach (['suitePendingItems', 'suiteRecent'] as $method) {
                    if (method_exists($o, $method)) {
                        $collect($o->$method($k, $p, 20), $lib . '::' . $method);
                    }
                }
                if (method_exists($o, 'suiteProfileLinks')) {
                    $collect($o->suiteProfileLinks($k, $p, $uid), $lib . '::suiteProfileLinks');
                }
                if (method_exists($o, 'suiteCalendarEntries')) {
                    $collect($o->suiteCalendarEntries($k, $p, $today, $this->inDays(60)), $lib . '::suiteCalendarEntries');
                }
            }
        }

        $this->assertGreaterThan(40, count($routes), 'the seeds reach every block');
        foreach ($routes as [$where, $route]) {
            $this->assertStringNotContainsString(UIR, $route, $where);
            $this->assertStringNotContainsString('?', $route, $where);
            $this->assertMatchesRegularExpression(self::ROUTE, $route, $where);
        }
    }

    public function testAMemberNeverReceivesARouteThatRefusesThem(): void
    {
        $this->seedParkWork();
        $token = 'p' . $this->Y;

        $queue = [];
        $hub = $this->dispatch($this->memberY, 'Imp/home/' . $token);
        $this->assertStringEndsWith('Imp_home.tpl', (string) $hub->template, (string) ($hub->data['Error'] ?? ''));
        foreach ($hub->data['Hub']['Actions'] as $a) {
            $queue[] = ['hub action ' . $a['Key'], $a['Route']];
        }
        $week = array_merge($hub->data['Hub']['Week']['Overdue'], $hub->data['Hub']['Week']['Days']);
        $this->assertNotEmpty($week, 'the member has work this week');
        foreach ($week as $row) {
            $queue[] = ['week action ' . $row['Action']['Label'], $row['Action']['Route']];
            $queue[] = ['week open', $row['OpenRoute']];
        }
        foreach ((new ImpSuite())->profileLinks($this->K, $this->Y, $this->memberY) as $link) {
            $queue[] = ['profile link ' . $link['Key'], $link['Route']];
        }
        $this->assertContains('profile link press', array_column($queue, 0));
        $this->assertContains('profile link brand', array_column($queue, 0));
        $queue = array_merge($queue, $this->shellRoutes($hub, 'home'));

        // Follow every route, and every Nav and Subnav route each page hands out.
        $seen = [];
        while ($queue !== []) {
            [$where, $route] = array_shift($queue);
            if ($route === '' || isset($seen[$route])) {
                continue;
            }
            $seen[$route] = true;
            $c = $this->dispatch($this->memberY, $route);
            $this->assertStringNotContainsString('notFound', (string) ($c->data['__exit'] ?? ''), $where . ': ' . $route);
            $this->assertIsString($c->template, $where . ': ' . $route . ' renders a page');
            $this->assertStringEndsNotWith('Imp_denied.tpl', (string) $c->template, $where . ': ' . $route . ' refused the member: ' . (string) ($c->data['Error'] ?? ''));
            $this->assertNotTrue($c->data['BrandUnavailable'] ?? false, $where . ': ' . $route);
            if (isset($c->data['ImpShell'])) {
                $queue = array_merge($queue, $this->shellRoutes($c, $route));
            }
        }
        foreach (['Imp/studio/', 'ImpPlan/index/', 'ImpPlan/campaigns/', 'ImpPlan/mine/', 'ImpPrint/index/', 'ImpPrint/designs/',
            'ImpPress/index/', 'ImpPress/downloads/', 'ImpBrand/index/', 'Imp/index/', 'Imp/upload/', 'ImpPress/kit/', 'ImpBrand/public/'] as $prefix) {
            $this->assertNotEmpty(array_filter(array_keys($seen), static fn (string $r): bool => str_starts_with($r, $prefix . $token)), $prefix . ' was reached');
        }
        foreach (array_keys($seen) as $route) {
            $this->assertStringStartsNotWith('ImpPlan/channels/', $route, 'a manager-only page is never handed to a member');
            $this->assertStringStartsNotWith('Imp/queues/', $route);
            $this->assertStringStartsNotWith('Imp/access/', $route);
        }
    }

    public function testEveryUrlOfSpecSection9StillOpensWhatItOpened(): void
    {
        $token = 'p' . $this->Y;
        $member = [
            ['Imp/index/' . $token, 'Imp_index.tpl', ['library', 'browse']],
            ['Imp/index/' . $token . '&photo=1', 'Imp_index.tpl', ['library', 'browse']],
            ['Imp/index/' . $token . '&reports=1', 'Imp_index.tpl', ['library', 'reports']],
            ['Imp/upload/' . $token, 'Imp_upload.tpl', ['library', 'upload']],
            ['Imp/studio/' . $token, 'Imp_studio.tpl', ['image', 'studio']],
            ['Imp/studio/' . $token . '&event=1', 'Imp_studio.tpl', ['image', 'studio']],
            ['Imp/home/' . $token, 'Imp_home.tpl', ['home', 'home']],
            ['Imp/queues/' . $token, 'Imp_denied.tpl', null],
            ['Imp/access/' . $token, 'Imp_denied.tpl', null],
            ['Imp/tags', 'Imp_denied.tpl', null],
        ];
        foreach ($member as [$route, $tpl, $pair]) {
            $c = $this->dispatch($this->memberY, $route);
            $this->assertStringEndsWith($tpl, (string) $c->template, 'member ' . $route . ': ' . (string) ($c->data['Error'] ?? ''));
            if ($pair !== null) {
                $this->assertSame($pair, [$c->data['ImpShell']['Module']['key'], $c->data['ImpShell']['Page']], $route);
                $this->assertSame('member', $c->data['ImpRole']);
            }
        }
        $manager = [
            ['Imp/index/' . $token, 'Imp_index.tpl', ['library', 'browse']],
            ['Imp/index/' . $token . '&reports=1', 'Imp_index.tpl', ['library', 'reports']],
            ['Imp/upload/' . $token, 'Imp_upload.tpl', ['library', 'upload']],
            ['Imp/studio/' . $token, 'Imp_studio.tpl', ['image', 'studio']],
            ['Imp/home/' . $token, 'Imp_home.tpl', ['home', 'home']],
            ['Imp/queues/' . $token, 'Imp_queues.tpl', ['team', 'approvals']],
            ['Imp/access/' . $token, 'Imp_access.tpl', ['team', 'team']],
        ];
        foreach ($manager as [$route, $tpl, $pair]) {
            $c = $this->dispatch($this->yOfficer, $route);
            $this->assertStringEndsWith($tpl, (string) $c->template, 'manager ' . $route . ': ' . (string) ($c->data['Error'] ?? ''));
            $this->assertSame($pair, [$c->data['ImpShell']['Module']['key'], $c->data['ImpShell']['Page']], $route);
            $this->assertSame('manager', $c->data['ImpRole']);
        }
        // The queue counts keep their keys; the modules' count is an addition.
        $c = $this->dispatch($this->yOfficer, 'Imp/queues/' . $token);
        $this->assertSame(['Shares', 'Takedowns', 'Donations', 'Modules', 'Total'], array_keys($c->data['ImpPending']));

        foreach ([['Imp/tags', $this->admin, 'Imp_tags.tpl'], ['Imp/release', 0, 'Imp_release.tpl']] as [$route, $uid, $tpl]) {
            $c = $this->dispatch($uid, $route);
            $this->assertStringEndsWith($tpl, (string) $c->template, $route);
        }
        $this->assertSame('Imp/studio/' . $token, ImpSuite::switchRoute('image', 'studio', ['token' => $token, 'role' => 'member', 'enabled' => true]));
        $this->assertSame('Imp/index/' . $token, ImpSuite::route('library', $token));
    }

    // -----------------------------------------------------------------------
    // Brand floor, the public press page
    // -----------------------------------------------------------------------

    public function testNoBrandAnywhereGivesTheFloor(): void
    {
        // setUp set any Amtgard brand aside, so the floor is what shows.
        $r = $this->providerAs('impbrand', $this->memberY)->resolve($this->K, $this->Y, 'member');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $b = $r['Brand'];
        $this->assertSame('#14285a', $b['palette'][0]['hex']);
        $this->assertSame('default', $b['palette'][0]['from']);
        $this->assertSame('#14285a', $b['fill']['c1']);
        $this->assertSame('Open Sans', $b['fonts']['title']['label']);
        $this->assertSame('Open Sans', $b['fonts']['body']['label']);
        $this->assertSame('orkh-a', $b['marks'][0]['id'], 'the phoenix');
        $this->assertFalse($b['own']['any'] ?? false);

        // Image Studio's page data is today's: the pre-suite ImpConfig keys, badge included, on the phoenix.
        $c = $this->dispatch($this->memberY, 'Imp/studio/p' . $this->Y);
        $this->assertStringEndsWith('Imp_studio.tpl', (string) $c->template);
        $html = $this->impRender('Imp_studio.tpl', $c->data);
        $cfg = $this->config($html);
        foreach (['uir', 'csrf', 'scope', 'scopeName', 'photo', 'badge', 'wordmark', 'phoenix', 'events', 'eventId', 'fontsUrl', 'uploadUrl', 'studioUrl'] as $key) {
            $this->assertArrayHasKey($key, $cfg, 'ImpConfig.' . $key);
        }
        $this->assertSame($cfg['phoenix'], $cfg['badge'], 'no heraldry: the badge chain ends on the phoenix');
        $this->assertSame('p' . $this->Y, $cfg['scope']);
    }

    public function testThePublicPressPageWorksSignedOutWithTheBrandPageOff(): void
    {
        $this->makeKitLive($this->K);
        $this->brandSet($this->K, 0, [
            'public_on' => 0,
            'voice_note' => 'SECRET VOICE NOTE', 'voice_internal' => 1,
            'rules_json' => [['kind' => 'dont', 'text' => 'SECRET INTERNAL RULE', 'internal' => true]],
        ]);
        $this->uploadMark($this->K, 0, 'SECRET INTERNAL MARK', 1);

        $c = $this->dispatch(0, 'ImpPress/kit/k' . $this->K);
        $this->assertArrayNotHasKey('__exit', $c->data, 'the page is not a 404');
        $this->assertStringEndsWith('ImpPress_kit.tpl', (string) $c->template);
        $html = $this->impRender('ImpPress_kit.tpl', $c->data);
        $this->assertStringContainsString('We are a kingdom of Amtgard.', $html, 'About');
        $this->assertStringContainsString('ImpPress/logo/k' . $this->K, $html, 'a logo');
        $this->assertStringNotContainsString('ImpBrand/file/', $html);
        foreach (['SECRET INTERNAL MARK', 'SECRET INTERNAL RULE', 'SECRET VOICE NOTE'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
        foreach ($this->fixturePersonas() as $persona) {
            $this->assertStringNotContainsString($persona, $html, 'no persona');
        }
        $kit = (string) json_encode($c->data['Kit']);
        $this->assertStringNotContainsString('ImpBrand/file/', $kit);
        $this->assertStringNotContainsString('SECRET', $kit);
    }

    // -----------------------------------------------------------------------
    // Script safety
    // -----------------------------------------------------------------------

    public function testNoPageScriptCanBeBrokenByMemberText(): void
    {
        $token = 'p' . $this->Y;
        $item = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => self::BAD, 'plan_date' => date('Y-m-d')]);
        $campaign = $this->campaignRow($this->K, $this->Y, self::BAD);
        $this->printDesign($this->K, $this->Y, $this->memberY, ['name' => self::BAD]);
        $press = $this->pressItem($this->K, $this->Y, ['title' => self::BAD, 'type' => 'document', 'status' => 'live', 'audience' => 'team']);

        $pages = [
            ['Imp/home/' . $token, 'Imp_home.tpl', $this->memberY],
            ['ImpPlan/item/' . $token . '&id=' . $item, 'ImpPlan_item.tpl', $this->memberY],
            ['ImpPlan/index/' . $token, 'ImpPlan_index.tpl', $this->memberY],
            ['ImpPlan/campaign/' . $token . '&id=' . $campaign, 'ImpPlan_campaign.tpl', $this->yOfficer],
            ['ImpPrint/designs/' . $token, 'ImpPrint_designs.tpl', $this->memberY],
            ['ImpPress/index/' . $token, 'ImpPress_index.tpl', $this->memberY],
            ['ImpPress/edit/' . $token . '&item=' . $press, 'ImpPress_edit.tpl', $this->memberY],
        ];
        foreach ($pages as [$route, $tpl, $uid]) {
            $c = $this->dispatch($uid, $route);
            $this->assertStringEndsWith($tpl, (string) $c->template, $route . ': ' . (string) ($c->data['Error'] ?? ''));
            $html = $this->impRender($tpl, $c->data);
            $this->assertStringNotContainsString(self::BAD, $html, $route . ' prints member text raw');
            $this->assertIsArray($this->config($html), $route);
        }
        // The text did reach the pages that show it (as data, escaped).
        $c = $this->dispatch($this->memberY, 'ImpPlan/item/' . $token . '&id=' . $item);
        $this->assertStringContainsString(self::BAD, (string) json_encode($this->config($this->impRender('ImpPlan_item.tpl', $c->data)), JSON_UNESCAPED_SLASHES));
    }

    // -----------------------------------------------------------------------
    // Data must be useful and used
    // -----------------------------------------------------------------------

    public function testEveryNewTableIsUsedByALibClass(): void
    {
        $this->assertCount(30, self::TABLES);
        $src = '';
        foreach (array_merge(glob(DIR_SYSTEM . 'lib/ork3/class.Imp*.php') ?: [], glob(DIR_SYSTEM . 'lib/ork3/imp_*.php') ?: []) as $f) {
            $src .= (string) file_get_contents($f) . "\n";
        }
        $this->assertNotSame('', $src);
        $unused = [];
        foreach (self::TABLES as $t) {
            if (preg_match('/imp_' . preg_quote($t, '/') . '(?![a-z_])/', $src) !== 1) {
                $unused[] = 'ork_imp_' . $t;
            }
        }
        $this->assertSame([], $unused, 'tables no lib class reads or writes');
    }

    // -----------------------------------------------------------------------
    // Seeds
    // -----------------------------------------------------------------------

    /**
     * Work at the kingdom: a plan item waiting for an OK, a Press Kit item
     * waiting to be made public, a design and a plan item the kingdom
     * officer touched last, a live press page and a listed brand page.
     */
    private function seedKingdomWork(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->planItem($this->K, 0, $this->memberK, [
            'title' => 'Needs an OK', 'status' => 'awaiting_ok', 'ok_requested_by' => $this->memberK, 'plan_date' => $this->inDays(5),
        ]);
        $this->planItem($this->K, 0, $this->kOfficer, ['title' => 'Officer post', 'plan_date' => $this->inDays(3)]);
        $this->pressItem($this->K, 0, [
            'title' => 'Make me public', 'status' => 'draft', 'public_requested' => 1, 'requested_by' => $this->memberK, 'requested_at' => $now,
        ]);
        $this->printDesign($this->K, 0, $this->kOfficer, ['name' => 'Kingdom flyer']);
        $this->makeKitLive($this->K);
        $this->brandSet($this->K, 0, ['public_on' => 1, 'public_listed' => 1]);
    }

    /**
     * Work at the park: a social post for memberY this week (make the
     * image), a print item and a press item, a design, a live press page and
     * a listed brand page.
     */
    private function seedParkWork(): void
    {
        $chan = $this->planChannel($this->K, $this->Y, 'instagram', 'Instagram @sco');
        $items = new ImpPlanItem();
        $items->setActor($this->memberY);
        foreach ([
            ['Type' => 'social', 'Title' => 'Park blast', 'Date' => $this->inDays(2), 'ChannelIds' => [$chan]],
            ['Type' => 'print', 'Title' => 'Park flyers', 'Date' => $this->inDays(3), 'Details' => ['format' => 'letter', 'quantity' => 10]],
            ['Type' => 'press', 'Title' => 'Park pitch', 'Date' => $this->inDays(4), 'Details' => ['outlet' => 'Gazette']],
        ] as $in) {
            $r = $items->create($this->K, $this->Y, $in);
            $this->assertSame(0, $r['Status'], (string) $r['Error']);
        }
        $this->printDesign($this->K, $this->Y, $this->memberY, ['name' => 'Park flyer']);
        $this->makeKitLive($this->K, $this->Y);
        $this->brandSet($this->K, $this->Y, ['public_on' => 1, 'public_listed' => 1]);
    }

    /** Contact confirmed, About written, a mark of its own (the press checklist); the brand page stays off. */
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

    private function uploadMark(int $k, int $p, string $name, int $internal = 0): int
    {
        return $this->brandMark($k, $p, ['name' => $name, 'internal' => $internal], [
            ['version' => 'full', 'ext' => 'png', 'width' => 32, 'height' => 24, 'transparent' => 1, 'src' => $this->tinyPng(true)],
        ]);
    }

    private function campaignRow(int $k, int $p, string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_plan_campaign (kingdom_id, park_id, name, start_date, end_date, retro_note, created_by, created_at, updated_at)
                             VALUES (?, ?, ?, ?, ?, '', ?, ?, ?)")
            ->execute([$k, $p, $name, date('Y-m-d'), $this->inDays(30), $this->yOfficer, $now, $now]);
        return (int) $this->pdo->lastInsertId();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** Run $fn inside a transaction that is always rolled back. */
    private function inTransaction(callable $fn)
    {
        global $DB;
        $DB->BeginTrans();
        try {
            return $fn();
        } finally {
            $DB->RollbackTrans();
        }
    }

    /** Every string under a key named Route or ending in Route, anywhere in $value; a bare string is one route. */
    private function routesIn($value): array
    {
        if (is_string($value)) {
            return $value === '' ? [] : [$value];
        }
        $out = [];
        if (!is_array($value)) {
            return $out;
        }
        foreach ($value as $key => $v) {
            if (is_string($key) && preg_match('/(^r|R)oute$/', $key) === 1 && is_string($v)) {
                if ($v !== '') {
                    $out[] = $v;
                }
            } elseif (is_array($v)) {
                $out = array_merge($out, $this->routesIn($v));
            }
        }
        return $out;
    }

    /** The Nav and Subnav routes a page's shell hands out. @return list<array{0:string, 1:string}> */
    private function shellRoutes(object $c, string $from): array
    {
        $out = [];
        foreach (['Nav', 'Subnav'] as $list) {
            foreach ($c->data['ImpShell'][$list] ?? [] as $row) {
                $out[] = [$from . ' ' . $list . ' ' . $row['key'], (string) $row['route']];
            }
        }
        return $out;
    }

    /**
     * Dispatch 'Controller/action/arg&name=value' as $uid the way the router
     * would: the controller built without its constructor, every IMP model
     * acting as $uid, the query string in $_GET. A probe's 404, redirect or
     * stream lands in data['__exit'].
     */
    private function dispatch(int $uid, string $route): object
    {
        $path = $route;
        $query = '';
        if (($amp = strpos($route, '&')) !== false) {
            $path = substr($route, 0, $amp);
            $query = substr($route, $amp + 1);
        }
        parse_str($query, $get);
        $parts = explode('/', $path, 3);
        $controller = $parts[0];
        $action = $parts[1] ?? 'index';
        $arg = $parts[2] ?? null;
        $class = self::PROBES[$controller] ?? 'Controller_' . $controller;
        $this->assertTrue(class_exists($class), $class);
        $c = $this->pageAs($class, $uid, $get);
        try {
            $c->$action($arg);
        } catch (ImpSuiteContractExit $e) {
            $c->data['__exit'] = $e->getMessage();
        }
        return $c;
    }

    private function pageAs(string $class, int $uid, array $get): object
    {
        $_GET = $get;
        $c = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        foreach (['Imp', 'ImpPlan', 'ImpPrint', 'ImpPress', 'ImpBrand'] as $name) {
            $model = 'Model_' . $name;
            $m = new $model();
            $m->session = (object) ['user_id' => $uid];
            $c->$name = $m;
        }
        $c->data = ['ImpCsrf' => 'csrf-token-x'];
        return $c;
    }

    /** window.ImpConfig, decoded; fails when it is missing or not valid JSON. */
    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m), 'window.ImpConfig is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    private function providerAs(string $lib, int $uid): object
    {
        $class = get_class(Ork3::$Lib->$lib);
        $o = new $class();
        $o->setActor($uid);
        return $o;
    }

    private function suiteAs(int $uid): ImpSuite
    {
        $s = new ImpSuite();
        $s->setActor($uid);
        return $s;
    }

    private function firstItemAt(int $k, int $p): int
    {
        return (int) $this->pdo->query('SELECT MIN(imp_plan_item_id) FROM ' . DB_PREFIX . "imp_plan_item WHERE kingdom_id = {$k} AND park_id = {$p}")->fetchColumn();
    }

    private function inDays(int $n): string
    {
        return date('Y-m-d', strtotime('+' . $n . ' days'));
    }

    /** @return list<string> */
    private function fixturePersonas(): array
    {
        $ids = implode(',', array_map('intval', $this->fx['mundane']));
        return $this->pdo->query('SELECT persona FROM ' . DB_PREFIX . "mundane WHERE mundane_id IN ({$ids})")->fetchAll(PDO::FETCH_COLUMN);
    }
}
