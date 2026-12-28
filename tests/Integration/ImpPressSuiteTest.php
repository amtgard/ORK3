<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpPress.php';
require_once DIR_UI . 'controller/controller.ImpPress.php';

/**
 * Press Kit's go-live (Task 58): ImpPress declares SUITE_MODULE and
 * SUITE_PAGES, so Press Kit is shipped through the real class lookup (no
 * provider seam for 'press' here). Its sub-nav is Kit and Downloads; the
 * editor is the hidden 'edit' page, reachable through ImpSuite::route() but
 * never listed. A member's "make this public" request reaches the one
 * pending count through the provider's suitePendingCount.
 *
 * Org tree: kingdom K (IMP on) with park Y. kOfficer manages K, memberK is an
 * IMP member at K, memberY an IMP member at Y.
 */
final class ImpPressSuiteTest extends TestCase
{
    use ImpPressFixture;

    /** The modules built in other tasks are forced off so they cannot change the nav. */
    private const OTHERS_OFF = ['planner' => null, 'print' => null, 'brand' => null];

    private int $K = 0;

    private int $Y = 0;

    private int $kOfficer = 0;

    private int $memberK = 0;

    private int $memberY = 0;

    private int $prevAccessActor = 0;

    private int $prevPressActor = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        ImpSuite::setProviders(self::OTHERS_OFF);

        $this->K = $this->kingdom('prsSuK');
        $this->Y = $this->park($this->K, 'prsSuY');
        $this->kOfficer = $this->player('prsSuKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberK = $this->player('prsSuMK', $this->Y, $this->K);
        $this->impMember($this->K, 0, $this->memberK);
        $this->memberY = $this->player('prsSuMY', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->impEnable($this->K);
        $this->prevAccessActor = Ork3::$Lib->impaccess->actor();
        $this->prevPressActor = Ork3::$Lib->imppress->actor();
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            Ork3::$Lib->impaccess->setActor($this->prevAccessActor);
            Ork3::$Lib->imppress->setActor($this->prevPressActor);
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $pk = implode(',', array_map('intval', $this->fx['park'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND (by_whom_id IN ({$m}) OR entity_id IN ({$pk}))");
        }
        $this->pressCleanup();
        $this->tearDownFixture();
    }

    private function impModelAs(int $uid): Model_Imp
    {
        $m = new Model_Imp();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function pressAs(int $uid): ImpPress
    {
        $p = new ImpPress();
        $p->setActor($uid);
        return $p;
    }

    // -----------------------------------------------------------------------

    public function testTheProviderConstants(): void
    {
        $this->assertSame('press', ImpPress::SUITE_MODULE);
        $this->assertSame([
            'kit' => ['label' => 'Press kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index'],
            'downloads' => ['label' => 'Downloads for players', 'icon' => 'fa-download', 'route' => 'ImpPress/downloads'],
            'edit' => ['label' => 'Edit', 'icon' => 'fa-pen', 'route' => 'ImpPress/edit', 'nav' => false],
        ], ImpPress::SUITE_PAGES);
    }

    public function testPressIsShippedWithKitDownloadsAndAHiddenEditPage(): void
    {
        $this->assertTrue(ImpSuite::shipped('press'));
        $this->assertContains('press', ImpSuite::shippedKeys());
        $this->assertSame('ImpPress/index/k7', ImpSuite::route('press', 'k7'));
        $this->assertSame(['kit', 'downloads', 'edit'], array_keys(ImpSuite::module('press')['pages']));
        $this->assertSame(
            'ImpPress/edit/k7&new=release&date=2026-12-10&plan=5',
            ImpSuite::route('press', 'k7', ['new' => 'release', 'date' => '2026-12-10', 'plan' => 5], 'edit')
        );
        $this->assertSame('ImpPress/downloads/p3', ImpSuite::route('press', 'p3', [], 'downloads'));

        $nav = ImpSuite::buildNav(['token' => 'k7', 'enabled' => true], 'manager', false, ImpSuite::shippedKeys(), [], 'press', 'kit');
        $this->assertSame(['kit', 'downloads'], array_column($nav['Subnav'], 'key'));      // the editor is never a sub-nav entry
        $this->assertSame([true, false], array_column($nav['Subnav'], 'current'));
        $row = $nav['Nav'][array_search('press', array_column($nav['Nav'], 'key'), true)];
        $this->assertSame(['Press', 'fa-newspaper', 'ImpPress/index/k7', true], [$row['label'], $row['icon'], $row['route'], $row['current']]);

        // A member sees it too (Press Kit has no manager-only page); turned off, it is gone.
        $member = ImpSuite::buildNav(['token' => 'p3', 'enabled' => true], 'member', false, ImpSuite::shippedKeys(), [], 'press', 'kit');
        $this->assertContains('press', array_column($member['Nav'], 'key'));
        $off = ImpSuite::buildNav(['token' => 'p3', 'enabled' => false], 'member', false, ImpSuite::shippedKeys(), [], 'press', 'kit');
        $this->assertNotContains('press', array_column($off['Nav'], 'key'));
    }

    public function testTheHiddenEditPageIsNeverAShellUrl(): void
    {
        $scope = ['kingdom_id' => $this->K, 'park_id' => 0, 'token' => 'k' . $this->K, 'name' => 'K', 'enabled' => true];
        $page = $this->impModelAs($this->kOfficer)->suite_page($scope, 'manager', false, 'press', 'kit');
        $this->assertSame('ImpPress/index/k' . $this->K, $page['Urls']['press'] ?? null);
        foreach ($page['Urls'] as $route) {
            $this->assertStringNotContainsString('ImpPress/edit', (string) $route);
        }
        // 'press' once docs/imp-press-guide.md is written (Task 90); the suite guide until then.
        $this->assertSame(ImpSuite::helpKeyFor('press'), $page['HelpDoc']);
        $this->assertSame('press', ImpSuite::MODULES['press']['help']);
        $this->assertTrue($page['ShowRule']);
    }

    public function testAwaitingPublishReachesTheOnePendingCount(): void
    {
        $id = (int) $this->pressAs($this->memberK)->saveText($this->K, 0, 0, 'release', [
            'Summary' => 'Spring War comes to town.',
            'Body' => ['headline' => 'Spring War comes to town', 'date' => date('Y-m-d'), 'body' => 'It happens in May.', 'city' => 'Austin'],
        ])['ItemId'];
        $this->assertGreaterThan(0, $id);
        $before = $this->impModelAs($this->kOfficer)->queue_counts($this->K, 0);
        $this->assertArrayNotHasKey('press', $before['Modules']);

        $this->assertSame(0, $this->pressAs($this->memberK)->requestPublic($id)['Status']);
        $c = $this->impModelAs($this->kOfficer)->queue_counts($this->K, 0);
        $this->assertSame(1, $c['Modules']['press'] ?? 0);
        $this->assertSame($before['Total'] + 1, $c['Total']);

        // A member is never counted as waiting on anything.
        $this->assertSame(0, $this->impModelAs($this->memberK)->queue_counts($this->K, 0)['Total']);
    }

    public function testTheChecklistLinksIntoTheShippedModules(): void
    {
        ImpSuite::setProviders(['planner' => null, 'print' => null]);   // Brand ships for real here
        $lines = [];
        foreach ($this->pressAs($this->kOfficer)->suiteProfileLinks($this->K, 0, 0) as $l) {
            $lines[] = $l['Key'];
        }
        $this->assertNotContains('press', $lines, 'the press page is not live yet');

        $model = new Model_ImpPress();
        $model->session = (object) ['user_id' => $this->kOfficer];
        $byKey = array_column($model->kit_checklist($this->K, 0)['Lines'], null, 'Key');
        $this->assertSame('ImpPress/index/k' . $this->K, $byKey['contact']['Route']);
        $this->assertSame('ImpBrand/index/k' . $this->K, $byKey['about']['Route']);
        $this->assertTrue($byKey['about']['ManagerOnly']);
    }

    public function testAVersionLinksToItsOwnFileRoute(): void
    {
        $press = $this->pressAs($this->kOfficer);
        $r = $press->createFile($this->K, 0, ['Title' => 'Park list', 'Summary' => 'Where we play.', 'Audience' => 'team', 'Attest' => true], $this->pressPdf(), 'kit.pdf');
        $this->assertSame(0, (int) $r['Status'], (string) $r['Error']);
        $id = (int) $r['ItemId'];
        $this->assertSame(0, (int) $press->addVersion($id, 'New park day time', true, $this->pressPdf(), 'kit2.pdf')['Status']);

        $versions = $press->get($id, $this->K, 0)['Versions'];
        $this->assertSame(['ImpPress/file/' . $id . '.v1', 'ImpPress/file/' . $id . '.v2'], array_column($versions, 'Url'));
        foreach ($versions as $v) {
            // The editor's Download link must reach the version it names (Controller_ImpPress::FILE_ARG).
            $this->assertSame(1, preg_match(Controller_ImpPress::FILE_ARG, substr((string) $v['Url'], strlen('ImpPress/file/')), $m));
            $this->assertSame((string) $v['VersionNo'], $m[2]);
        }
    }
}
