<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpPrint as a suite provider: suiteRecent() for the hub's "Recently made",
 * and the park-transfer pair suiteParkRows() / suiteParkTransferred() run
 * through ImpAccess::onParkTransferred(). Print Studio is live (Task 44:
 * SUITE_MODULE and SUITE_PAGES on ImpPrint); testPrintIsShipped checks the
 * real class lookup, the other cases pin the provider with
 * ImpSuite::setProviders() as before.
 * Org: kingdom K with parks Y and Z, kingdom K2 (both IMP on).
 */
final class ImpPrintSuiteTest extends TestCase
{
    use ImpPrintFixture;

    private int $K = 0;

    private int $K2 = 0;

    private int $Y = 0;

    private int $Z = 0;

    private int $memberY = 0;

    private int $yOfficer = 0;

    private int $stranger = 0;

    private int $admin = 0;

    private int $prevAccessActor = 0;

    private int $prevPrintActor = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('prSK');
        $this->K2 = $this->kingdom('prSK2');
        $this->Y = $this->park($this->K, 'prSY');
        $this->Z = $this->park($this->K, 'prSZ');
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
        $this->memberY = $this->player('prSM', $this->Y, $this->K);
        $this->printMember($this->K, $this->Y, $this->memberY);
        $this->yOfficer = $this->player('prSO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->stranger = $this->player('prSS', $this->Y, $this->K);
        $this->admin = $this->player('prSA', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->prevAccessActor = Ork3::$Lib->impaccess->actor();
        $this->prevPrintActor = Ork3::$Lib->impprint->actor();
        ImpSuite::setProviders(['print' => Ork3::$Lib->impprint]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            Ork3::$Lib->impaccess->setActor($this->prevAccessActor);
            Ork3::$Lib->impprint->setActor($this->prevPrintActor);
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $pk = implode(',', array_map('intval', $this->fx['park'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND (by_whom_id IN ({$m}) OR entity_id IN ({$pk}))");
        }
        $this->printCleanup();
        $this->tearDownFixture();
    }

    private function printAs(int $uid): ImpPrint
    {
        $p = new ImpPrint();
        $p->setActor($uid);
        return $p;
    }

    public function testTheSeamShipsPrint(): void
    {
        $this->assertTrue(ImpSuite::shipped('print'));
    }

    public function testPrintIsShipped(): void
    {
        ImpSuite::setProviders(null);   // the real class lookup, not the seam
        $this->assertTrue(ImpSuite::shipped('print'));
        $this->assertSame('ImpPrint/index/p1&event=5', ImpSuite::route('print', 'p1', ['event' => 5]));
        $this->assertSame('print', ImpPrint::SUITE_MODULE);
        $this->assertSame([
            'make' => ['label' => 'Make', 'icon' => 'fa-print', 'route' => 'ImpPrint/index'],
            'designs' => ['label' => 'Designs', 'icon' => 'fa-folder-open', 'route' => 'ImpPrint/designs'],
        ], ImpPrint::SUITE_PAGES);
        $this->assertSame('Make', ImpSuite::module('print')['pages']['make']['label']);
    }

    public function testSuiteRecentListsOnlyTheActorsDesignsInTheScope(): void
    {
        $old = $this->printDesign($this->K, $this->Y, $this->memberY, ['name' => 'Old', 'updated_at' => '2026-01-01 10:00:00']);
        $new = $this->printDesign($this->K, $this->Y, $this->memberY, ['name' => 'New', 'updated_at' => '2026-02-01 10:00:00']);
        $this->printDesign($this->K, $this->Y, $this->yOfficer, ['name' => 'Someone else']);
        $this->printDesign($this->K, $this->Z, $this->memberY, ['name' => 'Other park']);
        $this->printDesign($this->K, 0, $this->memberY, ['name' => 'Kingdom level']);
        $this->printDesign($this->K, $this->Y, $this->memberY, ['name' => 'Deleted', 'status' => 'deleted']);
        $this->printDesign($this->K, $this->Y, $this->memberY, ['name' => 'Image', 'module' => 'image']);

        $rows = $this->printAs($this->memberY)->suiteRecent($this->K, $this->Y, 10);
        $this->assertSame([
            ['Title' => 'New', 'UpdatedAt' => '2026-02-01 10:00:00', 'Route' => 'ImpPrint/index/p' . $this->Y . '&design=' . $new],
            ['Title' => 'Old', 'UpdatedAt' => '2026-01-01 10:00:00', 'Route' => 'ImpPrint/index/p' . $this->Y . '&design=' . $old],
        ], $rows);
        $this->assertCount(1, $this->printAs($this->memberY)->suiteRecent($this->K, $this->Y, 1));
    }

    public function testSuiteRecentAtKingdomLevelUsesTheKingdomToken(): void
    {
        $this->officer($this->yOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $id = $this->printDesign($this->K, 0, $this->yOfficer, ['name' => 'Kingdom flyer']);
        $this->printDesign($this->K, $this->Y, $this->yOfficer, ['name' => 'Park flyer']);
        $rows = $this->printAs($this->yOfficer)->suiteRecent($this->K, 0, 10);
        $this->assertSame(['Kingdom flyer'], array_column($rows, 'Title'));
        $this->assertSame('ImpPrint/index/k' . $this->K . '&design=' . $id, $rows[0]['Route']);
    }

    public function testSuiteRecentIsEmptyWithoutARole(): void
    {
        $this->printDesign($this->K, $this->Y, $this->stranger, ['name' => 'Orphan']);
        $this->assertSame([], $this->printAs($this->stranger)->suiteRecent($this->K, $this->Y, 10));
    }

    public function testSuiteParkRowsCountsTheParksDesignsUnderAnotherKingdom(): void
    {
        $this->printDesign($this->K, $this->Y, $this->memberY);
        $this->printDesign($this->K, $this->Y, $this->yOfficer);
        $this->printDesign($this->K, $this->Z, $this->memberY);
        $print = $this->printAs($this->admin);
        $this->assertSame(2, $print->suiteParkRows($this->Y, $this->K2));
        $this->assertSame(0, $print->suiteParkRows($this->Y, $this->K));
        $this->assertSame(0, $print->suiteParkRows(0, $this->K2));
    }

    public function testDesignsFollowAParkThroughTheSharedHook(): void
    {
        $a = $this->printDesign($this->K, $this->Y, $this->memberY);
        $b = $this->printDesign($this->K, $this->Y, $this->memberY, ['status' => 'deleted']);
        $z = $this->printDesign($this->K, $this->Z, $this->memberY);
        $this->assertSame(1, count($this->printAs($this->memberY)->suiteRecent($this->K, $this->Y, 10)));

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "park SET kingdom_id = {$this->K2} WHERE park_id = {$this->Y}");
        Ork3::$Lib->impaccess->setActor($this->admin);
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $r['Status'], $r['Error']);

        $kOf = fn (int $id): int => (int) $this->scalar('SELECT kingdom_id FROM ' . DB_PREFIX . 'imp_design WHERE imp_design_id = ' . $id);
        $this->assertSame($this->K2, $kOf($a));
        $this->assertSame($this->K2, $kOf($b));
        $this->assertSame($this->K, $kOf($z));
        $this->assertSame(0, Ork3::$Lib->impprint->suiteParkRows($this->Y, $this->K2));
        // The park's designs are still listed, now under the new kingdom.
        $this->assertSame(1, count($this->printAs($this->memberY)->suiteRecent($this->K2, $this->Y, 10)));
    }

    public function testSuiteParkTransferredRefusesBadIds(): void
    {
        $this->assertFalse($this->printAs($this->admin)->suiteParkTransferred(0, $this->K2));
        $this->assertFalse($this->printAs($this->admin)->suiteParkTransferred($this->Y, 0));
        $this->assertTrue($this->printAs($this->admin)->suiteParkTransferred($this->Y, $this->K2), 'nothing to move is success');
    }
}
