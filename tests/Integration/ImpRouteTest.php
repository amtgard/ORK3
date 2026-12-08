<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'controller/controller.Imp.php';
require_once DIR_UI . 'controller/controller.ImpAjax.php';

/** Thrown by the Ajax probe instead of printing and exiting. */
final class ImpRouteJsonOut extends RuntimeException
{
    public array $payload;

    public function __construct(array $payload)
    {
        parent::__construct('jsonOut');
        $this->payload = $payload;
    }
}

/** Controller_ImpAjax whose answer is thrown, so an action can be called in a test. */
final class ImpRouteAjaxProbe extends Controller_ImpAjax
{
    protected function jsonOut(array $data): void
    {
        throw new ImpRouteJsonOut($data);
    }
}

/**
 * Every existing IMP URL keeps its template and gate on the suite shell (M6),
 * the new home route, the handoff context on the studio, the Team page's
 * park-move finish, and the Ajax actions the shell adds. Controllers are
 * built without their constructor (it needs a full request); the model is a
 * Model_Imp acting as the fixture user. Real providers are forced "not
 * shipped" so a module built later cannot change these answers.
 */
final class ImpRouteTest extends TestCase
{
    use ImpOrgFixture;

    private const NOT_SHIPPED = ['planner' => null, 'print' => null, 'press' => null, 'brand' => null];

    private int $K = 0;

    private int $Y = 0;

    /** A kingdom IMP is not turned on for, with its own officer. */
    private int $K2 = 0;

    private int $kOfficer = 0;

    private int $yOfficer = 0;

    private int $k2Officer = 0;

    private int $memberY = 0;

    private int $admin = 0;

    private array $getBackup = [];

    private array $postBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $this->postBackup = $_POST;
        $_GET = [];
        $_POST = [];
        ImpSuite::setProviders(self::NOT_SHIPPED);

        $this->K = $this->kingdom('impRtK');
        $this->Y = $this->park($this->K, 'impRtY');
        $this->K2 = $this->kingdom('impRtK2');

        $this->kOfficer = $this->player('impRtKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->yOfficer = $this->player('impRtYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->k2Officer = $this->player('impRtK2O', $this->Y, $this->K);
        $this->officer($this->k2Officer, AUTH_KINGDOM, $this->K2, AUTH_CREATE);
        $this->memberY = $this->player('impRtMY', $this->Y, $this->K);
        $this->admin = $this->player('impRtAdm', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);

        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                                   VALUES (?, ?, ?, 'member', 0, NOW())");
        $st->execute([$this->K, $this->Y, $this->memberY]);
        $this->impEnable($this->K);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $_POST = $this->postBackup;
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [0]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function modelAs(int $uid): Model_Imp
    {
        $m = new Model_Imp();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function controllerAs(int $uid, array $get = []): Controller_Imp
    {
        $_GET = $get;
        $c = (new ReflectionClass(Controller_Imp::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->modelAs($uid);
        $c->data = [];
        return $c;
    }

    private function ajaxAs(int $uid, array $post = []): ImpRouteAjaxProbe
    {
        $_POST = $post;
        $c = (new ReflectionClass(ImpRouteAjaxProbe::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->modelAs($uid);
        $c->data = [];
        return $c;
    }

    /** The action's JSON answer. */
    private function answer(ImpRouteAjaxProbe $c, string $action): array
    {
        try {
            $c->$action();
        } catch (ImpRouteJsonOut $e) {
            return $e->payload;
        }
        $this->fail($action . ' answered nothing.');
    }

    private function call(object $c, string $method, ...$args)
    {
        return (new ReflectionMethod($c, $method))->invoke($c, ...$args);
    }

    private function shellPair(Controller_Imp $c): array
    {
        return [$c->data['ImpShell']['Module']['key'], $c->data['ImpShell']['Page']];
    }

    /** A provider whose park hooks answer as given, counting the calls. */
    private function parkProvider(int $rows, bool $moved): object
    {
        return new class ($rows, $moved) {
            public int $calls = 0;

            public function __construct(private int $rows, private bool $moved)
            {
            }

            public function suiteParkRows(int $p, int $k): int
            {
                $this->calls++;
                return $this->rows;
            }

            public function suiteParkTransferred(int $p, int $k): bool
            {
                return $this->moved;
            }
        };
    }

    // -----------------------------------------------------------------------
    // Every existing URL keeps its template and gate
    // -----------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\DataProvider('memberRoutes')]
    public function testEveryExistingUrlKeepsItsTemplateAndGate(string $action, array $get, string $tpl, ?array $modulePage): void
    {
        $c = $this->controllerAs($this->memberY, $get);
        $c->$action('p' . $this->Y);
        $this->assertStringEndsWith($tpl, (string) $c->template, (string) ($c->data['Error'] ?? ''));
        if ($modulePage) {
            $this->assertSame($modulePage, $this->shellPair($c));
        }
    }

    public static function memberRoutes(): array
    {
        return [
            ['index',  [],                 'Imp_index.tpl',  ['library', 'browse']],
            ['index',  ['photo' => 1],     'Imp_index.tpl',  ['library', 'browse']],
            ['index',  ['reports' => 1],   'Imp_index.tpl',  ['library', 'reports']],
            ['upload', [],                 'Imp_upload.tpl', ['library', 'upload']],
            ['studio', [],                 'Imp_studio.tpl', ['image', 'studio']],
            ['home',   [],                 'Imp_home.tpl',   ['home', 'home']],
            ['queues', [],                 'Imp_denied.tpl', null],
            ['access', [],                 'Imp_denied.tpl', null],
        ];
    }

    public function testTheGateSetsTheShellData(): void
    {
        $c = $this->controllerAs($this->memberY);
        $c->index('p' . $this->Y);
        foreach (['ImpScope', 'ImpRole', 'ImpIsAdmin', 'ImpShell', 'ImpScopes', 'ImpPending', 'ImpBrand', 'page_title'] as $key) {
            $this->assertArrayHasKey($key, $c->data, $key);
        }
        $this->assertArrayHasKey('ImpContext', $c->data);
        $this->assertNull($c->data['ImpContext']);
        $this->assertNull($c->data['ImpBrand'], 'Brand is not shipped');
        $this->assertSame('member', $c->data['ImpRole']);
        $this->assertSame($c->data['ImpShell']['Scopes'], $c->data['ImpScopes']);
        $this->assertSame($c->data['ImpShell']['Pending'], $c->data['ImpPending']);
        $this->assertSame($c->data['ImpShell']['PageTitle'], $c->data['page_title']);
        $this->assertSame((int) $this->Y, (int) $c->data['ImpScope']['park_id']);
    }

    public function testManagerOpensQueuesAndAccessAndOnlyAnAdminOpensTags(): void
    {
        $c = $this->controllerAs($this->yOfficer);
        $c->queues('p' . $this->Y);
        $this->assertStringEndsWith('Imp_queues.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertSame(['team', 'approvals'], $this->shellPair($c));
        $this->assertIsArray($c->data['OtherApprovals']);
        $this->assertSame(['Shares', 'Takedowns', 'Modules', 'Total'], array_keys($c->data['ImpPending']));

        $c = $this->controllerAs($this->yOfficer);
        $c->access('p' . $this->Y);
        $this->assertStringEndsWith('Imp_access.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertSame(['team', 'team'], $this->shellPair($c));
        $this->assertIsArray($c->data['TeamReview']);
        $this->assertArrayHasKey('Due', $c->data['TeamReview']);

        foreach ([$this->memberY, $this->yOfficer] as $uid) {
            $c = $this->controllerAs($uid);
            $c->tags();
            $this->assertStringEndsWith('Imp_denied.tpl', (string) $c->template);
        }
        $c = $this->controllerAs($this->admin);
        $c->tags();
        $this->assertStringEndsWith('Imp_tags.tpl', (string) $c->template);
        $this->assertSame(['team', 'tags'], $this->shellPair($c));
        $this->assertSame($c->data['ImpShell']['Scopes'], $c->data['ImpScopes']);
        $this->assertSame($c->data['ImpShell']['Pending'], $c->data['ImpPending']);
        $this->assertSame('manager', $c->data['ImpRole']);
        $this->assertTrue($c->data['ImpIsAdmin']);
    }

    public function testOtherApprovalsLeaveOutSharesAndTakedowns(): void
    {
        $this->providersWith(['press' => new class () {
            public function suitePendingItems(int $k, int $p, int $limit): array
            {
                return [['Id' => 7, 'What' => 'Kit item', 'Who' => 'Someone', 'Since' => '2026-12-01 10:00:00', 'Route' => 'ImpPress/index/p1']];
            }

            public function suitePendingCount(int $k, int $p): int
            {
                return 1;
            }
        }]);
        $c = $this->controllerAs($this->yOfficer);
        $c->queues('p' . $this->Y);
        $this->assertSame(['press'], array_column($c->data['OtherApprovals'], 'Kind'));
    }

    private function providersWith(array $map): void
    {
        ImpSuite::setProviders($map + self::NOT_SHIPPED);
    }

    public function testADisabledScopeRefusesWithTheMarketingWording(): void
    {
        $c = $this->controllerAs($this->k2Officer);
        $c->index('k' . $this->K2);
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $c->template);
        $this->assertStringContainsString('Marketing tools are not turned on for', $c->data['Error']);
    }

    public function testStudioWithAPlanParameterSetsTheContext(): void
    {
        // Task 10 fills ImpSuite::context() in this same wave, so the assertion must hold with the stub and with the real code.
        $c = $this->controllerAs($this->memberY, ['plan' => 5]);
        $c->studio('p' . $this->Y);
        $this->assertStringEndsWith('Imp_studio.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertSame(
            $this->modelAs($this->memberY)->suite_context($this->K, $this->Y, 'image', ['plan' => 5, 'photo' => 0]),
            $c->data['ImpContext']
        );
    }

    public function testStudioTakesASafeSizeKeyOnly(): void
    {
        $c = $this->controllerAs($this->memberY, ['size' => 'ig_square']);
        $c->studio('p' . $this->Y);
        $this->assertSame('ig_square', $c->data['SizeKey']);

        $c = $this->controllerAs($this->memberY, ['size' => '<script>']);
        $c->studio('p' . $this->Y);
        $this->assertSame('', $c->data['SizeKey']);
    }

    public function testImpPageHelpersAreNotRoutes(): void
    {
        foreach (['impBoot', 'impGate', 'impLanding', 'impContext', 'impDeny', 'impUid'] as $m) {
            $this->assertTrue((new ReflectionMethod(Controller_Imp::class, $m))->isProtected(), $m);
        }
        foreach (['jsonOut', 'requireLogin', 'requireCsrf', 'requireScope', 'fail', 'ok', 'intPost', 'strPost', 'boolPost', 'jsonPost', 'stringList', 'intList'] as $m) {
            $this->assertTrue((new ReflectionMethod(Controller_ImpAjax::class, $m))->isProtected(), $m);
        }
    }

    public function testTeamPageFinishesAParkMoveForAManager(): void
    {
        $stuck = $this->parkProvider(1, false);
        $this->providersWith(['print' => $stuck]);
        $c = $this->controllerAs($this->yOfficer);
        $c->access('p' . $this->Y);
        $this->assertStringEndsWith('Imp_access.tpl', (string) $c->template);
        $this->assertIsArray($c->data['ParkMove']);
        $this->assertNotSame('', $c->data['ParkMove']['Error']);
        $this->assertGreaterThan(0, $stuck->calls);

        // Nothing left to move.
        $done = $this->parkProvider(0, true);
        $this->providersWith(['print' => $done]);
        $c = $this->controllerAs($this->yOfficer);
        $c->access('p' . $this->Y);
        $this->assertArrayHasKey('ParkMove', $c->data);
        $this->assertNull($c->data['ParkMove']);

        // A member never triggers it.
        $spy = $this->parkProvider(1, false);
        $this->providersWith(['print' => $spy]);
        $c = $this->controllerAs($this->memberY);
        $c->access('p' . $this->Y);
        $this->assertSame(0, $spy->calls);
        $this->assertArrayNotHasKey('ParkMove', $c->data);

        // A kingdom scope never calls it.
        $c = $this->controllerAs($this->kOfficer);
        $c->access('k' . $this->K);
        $this->assertStringEndsWith('Imp_access.tpl', (string) $c->template);
        $this->assertSame(0, $spy->calls);
        $this->assertNull($c->data['ParkMove']);
    }

    public function testGateRefusesAnUnshippedModule(): void
    {
        ImpSuite::setProviders(['print' => null] + self::NOT_SHIPPED);
        $c = $this->controllerAs($this->memberY);
        $scope = $this->call($c, 'impGate', 'ImpPrint/index', 'p' . $this->Y, 'print');
        $this->assertNull($scope);
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $c->template);
        $this->assertSame("That page isn't available.", $c->data['Error']);
        $this->assertArrayNotHasKey('ImpShell', $c->data);
    }

    public function testImpGateDoesNotSetTheTemplate(): void
    {
        $c = $this->controllerAs($this->memberY);
        $scope = $this->call($c, 'impGate', 'Imp/index', 'p' . $this->Y, 'library', 'browse');
        $this->assertIsArray($scope);
        $this->assertNull($c->template);
        $this->assertSame(['library', 'browse'], $this->shellPair($c));
    }

    public function testHomeTakesTheHub(): void
    {
        $c = $this->controllerAs($this->yOfficer);
        $c->home('p' . $this->Y);
        $this->assertStringEndsWith('Imp_home.tpl', (string) $c->template);
        $this->assertSame($this->modelAs($this->yOfficer)->suite_hub($this->K, $this->Y), $c->data['Hub']);
    }

    // -----------------------------------------------------------------------
    // Ajax
    // -----------------------------------------------------------------------

    public function testHelpAnswersTheOldGuideForDocImpAndFallsBackForAMissingFile(): void
    {
        require_once DIR_SYSTEM . 'lib/Parsedown.php';
        $pd = new Parsedown();
        $pd->setSafeMode(true);
        $pd->setBreaksEnabled(false);
        $old = $pd->text((string) file_get_contents(DIR_BASENAME . 'docs/imp-guide.md'));

        $r = $this->answer($this->ajaxAs($this->memberY, ['Doc' => 'imp']), 'help');
        $this->assertSame(0, $r['status']);
        $this->assertSame($old, $r['html']);
        $this->assertSame('imp', $r['key']);
        $this->assertSame('How Marketing works', $r['title']);
        $this->assertTrue($r['release']);

        $missing = null;
        foreach (ImpSuite::HELP_FILES as $key => $file) {
            if (!is_readable(DIR_BASENAME . 'docs/' . $file)) {
                $missing = $key;
                break;
            }
        }
        if ($missing === null) {
            $this->markTestIncomplete('Every help guide exists; the missing-file fallback is covered by ImpSuitePureTest.');
        }
        $r = $this->answer($this->ajaxAs($this->memberY, ['Doc' => $missing]), 'help');
        $this->assertSame(0, $r['status']);
        $this->assertSame('imp', $r['key']);
        $this->assertSame($old, $r['html']);
    }

    public function testHelpRefusesAnUnknownTopic(): void
    {
        $r = $this->answer($this->ajaxAs($this->memberY, ['Doc' => '../../config']), 'help');
        $this->assertSame(['status' => 1, 'error' => 'Unknown help topic.'], $r);
    }

    public function testHubDismissTakesOnlyKnownMarks(): void
    {
        $r = $this->answer($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y, 'what' => 'bogus']), 'hubdismiss');
        $this->assertSame(1, $r['status']);

        $r = $this->answer($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y, 'what' => 'reports']), 'hubdismiss');
        $this->assertSame(['status' => 0], $r);

        $r = $this->answer($this->ajaxAs($this->memberY, ['scope' => 'k' . $this->K2, 'what' => 'reports']), 'hubdismiss');
        $this->assertSame(3, $r['status']);
    }

    public function testTeamReviewedIsForManagers(): void
    {
        $r = $this->answer($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y]), 'teamreviewed');
        $this->assertSame(3, $r['status']);

        $r = $this->answer($this->ajaxAs($this->yOfficer, ['scope' => 'p' . $this->Y]), 'teamreviewed');
        $this->assertSame(['status' => 0], $r);
    }

    public function testHubMarkPostedWithoutAPlannerIsStatus1(): void
    {
        $r = $this->answer($this->ajaxAs($this->memberY, ['scope' => 'p' . $this->Y, 'item_id' => '5']), 'hubmarkposted');
        $this->assertSame(1, $r['status']);
    }

    public function testMyReportsMarksTheOutcomesSeen(): void
    {
        $r = $this->answer($this->ajaxAs($this->memberY), 'myreports');
        $this->assertSame(0, $r['status']);
        $this->assertArrayHasKey('reports', $r);
        $n = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_user_mark WHERE mark = 'reports_seen' AND mundane_id = " . $this->memberY)->fetchColumn();
        $this->assertSame(1, $n);
    }

    public function testAjaxNeedsALogin(): void
    {
        $r = $this->answer($this->ajaxAs(0, ['scope' => 'p' . $this->Y]), 'teamreviewed');
        $this->assertSame(['status' => 5, 'error' => 'Not logged in.'], $r);
    }
}
