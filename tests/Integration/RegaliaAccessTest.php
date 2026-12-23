<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Regalia Preferences access gate (spec §6): who may read a player's
 * profile, through which row, and who may manage picked makers and kingdom
 * regalia coordinators. Every row of the access table has a grant and a
 * refusal here.
 */
final class RegaliaAccessTest extends TestCase
{
    /** addCoordinator's answer for an appointee whose row grants straight away. */
    private const APPOINTED = ['Status' => 0, 'Active' => true, 'Inactive' => ''];

    private RegaliaFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = RegaliaFixture::create();
        $this->park = $this->fixture->firstParkId();
        $this->kingdom = $this->fixture->kingdomIdForPark($this->park);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function player(string $suffix = 'wearer', int $park = 0): int
    {
        $id = $this->fixture->addPlayer($park ?: $this->park, $suffix)['mundane_id'];
        $this->setStanding($id, 0, 0);

        return $id;
    }

    private function setStanding(int $mundaneId, int $penaltyBox, int $suspended): void
    {
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET penalty_box = ?, suspended = ? WHERE mundane_id = ?')
            ->execute([$penaltyBox, $suspended, $mundaneId]);
    }

    private function move(int $mundaneId, int $parkId, int $kingdomId): void
    {
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET park_id = ?, kingdom_id = ? WHERE mundane_id = ?')
            ->execute([$parkId, $kingdomId, $mundaneId]);
    }

    private function otherPark(): int
    {
        $park = $this->fixture->parkOutsideKingdom($this->kingdom);
        if ($park <= 0) {
            $this->markTestSkipped('No park outside the first kingdom.');
        }

        return $park;
    }

    /** @return array{principality: int, parent: int, park: int, parentPark: int} */
    private function principality(): array
    {
        $row = $this->fixture->pdo()->query(
            'SELECT k.kingdom_id, k.parent_kingdom_id, p.park_id,
                    (SELECT MIN(pp.park_id) FROM ' . DB_PREFIX . "park pp WHERE pp.kingdom_id = k.parent_kingdom_id AND pp.active = 'Active') AS parent_park
             FROM " . DB_PREFIX . 'kingdom k JOIN ' . DB_PREFIX . "park p ON p.kingdom_id = k.kingdom_id AND p.active = 'Active'
             WHERE k.parent_kingdom_id > 0 ORDER BY k.kingdom_id, p.park_id LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int) $row['parent_park'] <= 0) {
            $this->markTestSkipped('No principality with active parks in the test database.');
        }

        return [
            'principality' => (int) $row['kingdom_id'],
            'parent' => (int) $row['parent_kingdom_id'],
            'park' => (int) $row['park_id'],
            'parentPark' => (int) $row['parent_park'],
        ];
    }

    private function coordinatorRow(int $kingdomId, int $mundaneId): void
    {
        $this->fixture->pdo()->prepare('INSERT INTO ' . DB_PREFIX . 'regalia_coordinator (kingdom_id, mundane_id, appointed_by) VALUES (?, ?, 0)')
            ->execute([$kingdomId, $mundaneId]);
    }

    private function assertFull(array $access, string $via, bool $canAssign): void
    {
        $this->assertSame('full', $access['Level']);
        $this->assertSame($via, $access['Via']);
        $this->assertFalse($access['CanEdit']);
        $this->assertSame($canAssign, $access['CanAssign']);
        $this->assertSame(array_keys(RegaliaCatalog::PIECES), $access['Pieces']);
    }

    private function assertNone(int $viewer, int $playerId): void
    {
        $access = Regalia::access($viewer, $playerId);
        $this->assertSame('none', $access['Level']);
        $this->assertSame([], $access['Pieces']);
        $this->assertFalse($access['CanEdit']);
        $this->assertFalse($access['CanAssign']);
        $this->assertSame(3, Regalia::view($viewer, $playerId)['Status']);
    }

    public function testOwnerSeesAndEdits(): void
    {
        $me = $this->player();
        $this->assertSame(0, Regalia::save($me, $me, ['Silhouette' => 'full', 'Fields' => ['sash_loop' => '60', 'general_notes' => 'hi']])['Status']);

        $access = Regalia::access($me, $me);
        $this->assertSame('owner', $access['Level']);
        $this->assertTrue($access['CanEdit']);
        $this->assertFalse($access['CanAssign']);
        $this->assertSame(array_keys(RegaliaCatalog::PIECES), $access['Pieces']);

        $view = Regalia::view($me, $me);
        $this->assertSame(0, $view['Status']);
        $this->assertSame('owner', $view['Access']['Level']);
        $this->assertSame($me, $view['Player']['MundaneId']);
        $this->assertNotSame('', $view['Player']['Persona']);
        $this->assertSame('full', $view['Silhouette']);
        $this->assertSame('in', $view['Unit']);
        $this->assertSame(['sash_loop', 'general_notes'], array_keys($view['Values']));
    }

    /** Somebody who had a job is told it ended; anyone else is told nothing of jobs. */
    public function testAFormerJobHolderIsToldTheJobIsNoLongerShared(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $stranger = $this->player('stranger');
        $officer = $this->fixture->addParkOfficer($this->park);
        $plain = 'You do not have access to this regalia profile.';
        $ended = 'This job is no longer shared with you. Ask the officer who sent it if you still need it.';
        $job = Regalia::assign($officer, $me, $maker, 'belt')['AssignmentId'];
        $this->assertSame(0, Regalia::view($maker, $me)['Status']);

        $this->assertSame(0, Regalia::remove($officer, $job)['Status']);

        $this->assertSame(['Status' => 3, 'Error' => $ended], Regalia::view($maker, $me));
        $this->assertSame(['Status' => 3, 'Error' => $plain], Regalia::view($stranger, $me));
        $this->assertSame(['Status' => 3, 'Error' => $plain], Regalia::view(0, $me));
    }

    public function testStrangerSeesNothing(): void
    {
        $me = $this->player();
        Regalia::save($me, $me, ['Fields' => ['sash_loop' => '60']]);
        $stranger = $this->player('stranger');

        $this->assertNone($stranger, $me);
        $view = Regalia::view($stranger, $me);
        $this->assertArrayNotHasKey('Values', $view);
        $this->assertNone(0, $me);
        $this->assertNone($stranger, 999999999);
    }

    /**
     * The player profile asks the gate on every view, so a viewer with no tie
     * to the player must be answered without a write. Only a viewer holding an
     * open assignment runs the court backstop's UPDATE.
     */
    public function testUnrelatedViewerIsAnsweredWithoutAWrite(): void
    {
        $me = $this->player();
        $stranger = $this->player('stranger');

        $before = $this->sessionUpdates();
        $this->assertSame('none', Regalia::access($stranger, $me)['Level']);
        $this->assertSame('none', Regalia::access($stranger, $me)['Level']);
        $this->assertSame($before, $this->sessionUpdates(), 'no UPDATE for a stranger');
    }

    /** UPDATE statements run so far on the connection the domain uses. */
    private function sessionUpdates(): int
    {
        global $DB;
        $DB->Clear();
        // A joined UPDATE counts as Com_update_multi.
        $rs = $DB->DataSet("SHOW SESSION STATUS WHERE Variable_name IN ('Com_update', 'Com_update_multi')");
        $this->assertTrue((bool) $rs);
        $n = 0;
        while ($rs->Next()) {
            $n += (int) $rs->CurrentFieldSet()['Value'];
        }
        return $n;
    }

    public function testParkAndKingdomOfficersAndAdminSeeEverythingReadOnly(): void
    {
        $me = $this->player();
        Regalia::save($me, $me, ['Fields' => ['sash_loop' => '60']]);

        $parkOfficer = $this->fixture->addParkOfficer($this->park);
        $kingdomOfficer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $admin = $this->fixture->addOrkAdmin($this->park);
        foreach ([$parkOfficer, $kingdomOfficer, $admin] as $uid) {
            $this->setStanding($uid, 0, 0);
            $this->assertTrue(Regalia::isOfficerFor($uid, $me));
            $this->assertFull(Regalia::access($uid, $me), 'officer', true);
            $view = Regalia::view($uid, $me);
            $this->assertSame(0, $view['Status']);
            $this->assertSame(['sash_loop'], array_keys($view['Values']));
        }
    }

    public function testKingdomOfficerCoversParklessPlayer(): void
    {
        $me = $this->player();
        $this->move($me, 0, $this->kingdom);
        $kingdomOfficer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $parkOfficer = $this->fixture->addParkOfficer($this->park);

        $this->assertFull(Regalia::access($kingdomOfficer, $me), 'officer', true);
        $this->assertNone($parkOfficer, $me);
    }

    public function testParentKingdomOfficerCoversPrincipalityPlayer(): void
    {
        $p = $this->principality();
        $me = $this->player('prince', $p['park']);
        $parentOfficer = $this->fixture->addKingdomOfficer($p['parent'], $p['parentPark']);

        $this->assertFull(Regalia::access($parentOfficer, $me), 'officer', true);
    }

    public function testOfficerOfAnotherParkInTheSameKingdomSeesNothing(): void
    {
        $me = $this->player();
        $park = (int) $this->fixture->pdo()->query(
            'SELECT MIN(park_id) FROM ' . DB_PREFIX . 'park WHERE kingdom_id = ' . $this->kingdom . " AND active = 'Active' AND park_id <> " . $this->park
        )->fetchColumn();
        if ($park <= 0) {
            $this->markTestSkipped('No second park in the first kingdom.');
        }
        $officer = $this->fixture->addParkOfficer($park);
        $this->setStanding($officer, 0, 0);

        $this->assertNone($officer, $me);
        $this->assertFalse(Regalia::isOfficerFor($officer, $me));
    }

    public function testParentKingdomOfficerManagesAPrincipalitysCoordinators(): void
    {
        $p = $this->principality();
        $parentOfficer = $this->fixture->addKingdomOfficer($p['parent'], $p['parentPark']);
        $this->setStanding($parentOfficer, 0, 0);
        $prince = $this->player('prince', $p['park']);

        $this->assertTrue(Regalia::canManageCoordinators($parentOfficer, $p['principality']));
        $this->assertSame(self::APPOINTED, Regalia::addCoordinator($parentOfficer, $p['principality'], $prince));
        $this->assertContains($prince, array_column(Regalia::coordinators($parentOfficer, $p['principality']), 'MundaneId'));
        $this->assertSame(['Status' => 0], Regalia::removeCoordinator($parentOfficer, $p['principality'], $prince));
        $this->assertSame(0, $this->fixture->count('regalia_coordinator', 'kingdom_id = ' . $p['principality'] . ' AND mundane_id = ' . $prince));
    }

    public function testOfficerOfAnotherKingdomSeesNothing(): void
    {
        $me = $this->player();
        $other = $this->otherPark();
        $officer = $this->fixture->addKingdomOfficer($this->fixture->kingdomIdForPark($other), $other);

        $this->assertFalse(Regalia::isOfficerFor($officer, $me));
        $this->assertNone($officer, $me);
    }

    public function testOfficerViewingSelfIsOwnerWithoutAssign(): void
    {
        $officer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $this->setStanding($officer, 0, 0);

        $access = Regalia::access($officer, $officer);
        $this->assertSame('owner', $access['Level']);
        $this->assertTrue($access['CanEdit']);
        $this->assertFalse($access['CanAssign']);
    }

    public function testKingdomCoordinatorSeesEverythingIncludingPrincipalities(): void
    {
        $p = $this->principality();
        $coordinator = $this->player('coord', $p['parentPark']);
        $this->coordinatorRow($p['parent'], $coordinator);

        $parentPlayer = $this->player('parentplayer', $p['parentPark']);
        $princePlayer = $this->player('princeplayer', $p['park']);

        $this->assertTrue(Regalia::isCoordinatorFor($coordinator, $parentPlayer));
        $this->assertFull(Regalia::access($coordinator, $parentPlayer), 'coordinator', true);
        $this->assertTrue(Regalia::isCoordinatorFor($coordinator, $princePlayer));
        $this->assertFull(Regalia::access($coordinator, $princePlayer), 'coordinator', true);
    }

    public function testPrincipalityCoordinatorDoesNotCoverParentKingdom(): void
    {
        $p = $this->principality();
        $coordinator = $this->player('pcoord', $p['park']);
        $this->coordinatorRow($p['principality'], $coordinator);

        $princePlayer = $this->player('princeplayer', $p['park']);
        $parentPlayer = $this->player('parentplayer', $p['parentPark']);

        $this->assertFull(Regalia::access($coordinator, $princePlayer), 'coordinator', true);
        $this->assertFalse(Regalia::isCoordinatorFor($coordinator, $parentPlayer));
        $this->assertNone($coordinator, $parentPlayer);
    }

    public function testCoordinatorWhoMovesToAnotherKingdomLosesAccessButKeepsTheRow(): void
    {
        $me = $this->player();
        $coordinator = $this->player('coord');
        $this->coordinatorRow($this->kingdom, $coordinator);
        $this->assertFull(Regalia::access($coordinator, $me), 'coordinator', true);

        $other = $this->otherPark();
        $this->move($coordinator, $other, $this->fixture->kingdomIdForPark($other));

        $this->assertFalse(Regalia::isCoordinatorFor($coordinator, $me));
        $this->assertNone($coordinator, $me);
        $this->assertSame(1, $this->fixture->count('regalia_coordinator', "kingdom_id = {$this->kingdom} AND mundane_id = {$coordinator}"));

        $this->move($coordinator, $this->park, $this->kingdom);
        $this->assertTrue(Regalia::isCoordinatorFor($coordinator, $me));
        $this->assertFull(Regalia::access($coordinator, $me), 'coordinator', true);
    }

    public function testKingdomCoordinatorLivingInItsPrincipalityStillCounts(): void
    {
        $p = $this->principality();
        $coordinator = $this->player('coord', $p['park']);
        $this->coordinatorRow($p['parent'], $coordinator);
        $parentPlayer = $this->player('parentplayer', $p['parentPark']);

        $this->assertTrue(Regalia::isCoordinatorFor($coordinator, $parentPlayer));
        $this->assertFull(Regalia::access($coordinator, $parentPlayer), 'coordinator', true);
    }

    public function testPickedMakerFromAnotherKingdomSeesUntilRemoved(): void
    {
        $me = $this->player();
        $maker = $this->player('maker', $this->otherPark());

        $this->assertSame(['Status' => 0], Regalia::addMaker($me, $maker));
        $this->assertFull(Regalia::access($maker, $me), 'maker', false);
        $this->assertSame(0, Regalia::view($maker, $me)['Status']);

        $this->assertSame(['Status' => 0], Regalia::removeMaker($me, $maker));
        $this->assertNone($maker, $me);
    }

    public function testPenaltyBoxedOrSuspendedViewerLosesRowAccess(): void
    {
        $me = $this->player();
        $coordinator = $this->player('coord');
        $this->coordinatorRow($this->kingdom, $coordinator);
        $maker = $this->player('maker');
        Regalia::addMaker($me, $maker);

        foreach ([[1, 0], [0, 1]] as [$penaltyBox, $suspended]) {
            foreach ([$coordinator, $maker] as $uid) {
                $this->setStanding($uid, $penaltyBox, $suspended);
                $this->assertNone($uid, $me);
                $this->setStanding($uid, 0, 0);
                $this->assertSame('full', Regalia::access($uid, $me)['Level']);
            }
        }
        $this->setStanding($coordinator, 1, 0);
        $this->assertFalse(Regalia::isCoordinatorFor($coordinator, $me));
    }

    public function testLegendIsShownToNoOne(): void
    {
        $me = $this->player();
        Regalia::save($me, $me, ['Fields' => ['sash_loop' => '60']]);
        $admin = $this->fixture->addOrkAdmin($this->park);
        $officer = $this->fixture->addParkOfficer($this->park);
        $coordinator = $this->player('coord');
        $this->coordinatorRow($this->kingdom, $coordinator);
        $maker = $this->player('maker');
        Regalia::addMaker($me, $maker);

        $this->fixture->setLegend($me, 2020);

        foreach ([$me, $admin, $officer, $coordinator, $maker] as $uid) {
            $this->assertNone($uid, $me);
        }
    }

    public function testAccessFollowsCurrentParkAndKingdom(): void
    {
        $me = $this->player();
        $parkOfficer = $this->fixture->addParkOfficer($this->park);
        $kingdomOfficer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $coordinator = $this->player('coord');
        $this->coordinatorRow($this->kingdom, $coordinator);
        foreach ([$parkOfficer, $kingdomOfficer, $coordinator] as $uid) {
            $this->assertSame('full', Regalia::access($uid, $me)['Level']);
        }

        $other = $this->otherPark();
        $this->move($me, $other, $this->fixture->kingdomIdForPark($other));

        foreach ([$parkOfficer, $kingdomOfficer, $coordinator] as $uid) {
            $this->assertNone($uid, $me);
        }
    }

    public function testMakerListRefusesSelfLegendsAndUnknownAndIsIdempotent(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $legend = $this->player('legendmaker');
        $this->fixture->setLegend($legend, 2020);

        $this->assertSame(1, Regalia::addMaker($me, $me)['Status']);
        $this->assertSame(1, Regalia::addMaker($me, $legend)['Status']);
        $this->assertSame(1, Regalia::addMaker($me, 999999999)['Status']);
        $this->assertSame(1, Regalia::addMaker($me, 0)['Status']);
        $this->assertSame(3, Regalia::addMaker(0, $maker)['Status']);
        $this->assertSame(0, $this->fixture->count('regalia_maker', 'mundane_id = ' . $me));

        $this->assertSame(['Status' => 0], Regalia::addMaker($me, $maker));
        $this->assertSame(['Status' => 0], Regalia::addMaker($me, $maker));
        $this->assertSame(1, $this->fixture->count('regalia_maker', 'mundane_id = ' . $me));

        $makers = Regalia::makers($me);
        $this->assertCount(1, $makers);
        $this->assertSame($maker, $makers[0]['MundaneId']);
        $this->assertNotSame('', $makers[0]['Persona']);

        $this->assertSame(['Status' => 0], Regalia::removeMaker($me, $maker));
        $this->assertSame(['Status' => 0], Regalia::removeMaker($me, $maker));
        $this->assertSame([], Regalia::makers($me));
    }

    public function testLegendOwnerCannotPickMakers(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $this->fixture->setLegend($me, 2020);

        $this->assertSame(3, Regalia::addMaker($me, $maker)['Status']);
        $this->assertSame(0, $this->fixture->count('regalia_maker', 'mundane_id = ' . $me));
    }

    public function testKingdomOfficerManagesCoordinators(): void
    {
        $p = $this->principality();
        $officer = $this->fixture->addKingdomOfficer($p['parent'], $p['parentPark']);
        $this->setStanding($officer, 0, 0);
        $local = $this->player('local', $p['parentPark']);
        $prince = $this->player('prince', $p['park']);

        $this->assertTrue(Regalia::canManageCoordinators($officer, $p['parent']));
        $this->assertSame(self::APPOINTED, Regalia::addCoordinator($officer, $p['parent'], $local));
        $this->assertSame(self::APPOINTED, Regalia::addCoordinator($officer, $p['parent'], $prince));
        $this->assertSame(self::APPOINTED, Regalia::addCoordinator($officer, $p['parent'], $prince));
        $this->assertSame(2, $this->fixture->count('regalia_coordinator', 'kingdom_id = ' . $p['parent'] . " AND mundane_id IN ({$local}, {$prince})"));
        $this->assertSame($officer, (int) $this->fixture->value('regalia_coordinator', 'appointed_by', 'mundane_id = ' . $local));

        $listed = array_column(Regalia::coordinators($officer, $p['parent']), 'MundaneId');
        $this->assertContains($local, $listed);
        $this->assertContains($prince, $listed);

        $this->assertSame(['Status' => 0], Regalia::removeCoordinator($officer, $p['parent'], $local));
        $this->assertNotContains($local, array_column(Regalia::coordinators($officer, $p['parent']), 'MundaneId'));
    }

    /** The kingdom's list keeps rows that grant nothing now, flagged so the panel can say so. */
    public function testCoordinatorListFlagsRowsThatNoLongerGrant(): void
    {
        $here = $this->player('here');
        $moved = $this->player('moved');
        $suspended = $this->player('suspended');
        $legend = $this->player('legend');
        foreach ([$here, $moved, $suspended, $legend] as $id) {
            $this->coordinatorRow($this->kingdom, $id);
        }
        $other = $this->otherPark();
        $this->move($moved, $other, $this->fixture->kingdomIdForPark($other));
        $this->setStanding($suspended, 0, 1);
        $this->fixture->setLegend($legend, 2020);
        $officer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $this->setStanding($officer, 0, 0);

        $rows = [];
        foreach (Regalia::coordinators($officer, $this->kingdom) as $row) {
            $rows[$row['MundaneId']] = $row;
        }
        $this->assertSame(['MundaneId', 'Persona', 'Active', 'Inactive'], array_keys($rows[$here]));
        $this->assertTrue($rows[$here]['Active']);
        $this->assertSame('', $rows[$here]['Inactive']);
        $this->assertFalse($rows[$moved]['Active']);
        $this->assertSame('moved', $rows[$moved]['Inactive']);
        $this->assertFalse($rows[$suspended]['Active']);
        $this->assertSame('standing', $rows[$suspended]['Inactive']);
        $this->assertFalse($rows[$legend]['Active']);
        $this->assertSame('legend', $rows[$legend]['Inactive']);

        // The flag says what access() does.
        $me = $this->player();
        $this->assertSame('coordinator', Regalia::access($here, $me)['Via']);
        $this->assertNone($moved, $me);
        $this->assertNone($suspended, $me);
        $this->assertNone($legend, $me);
        $this->assertFalse(Regalia::isCoordinatorFor($legend, $me));
    }

    public function testParkOfficerCannotAddCoordinator(): void
    {
        $parkOfficer = $this->fixture->addParkOfficer($this->park);
        $appointee = $this->player('appointee');

        $this->assertFalse(Regalia::canManageCoordinators($parkOfficer, $this->kingdom));
        $this->assertSame(3, Regalia::addCoordinator($parkOfficer, $this->kingdom, $appointee)['Status']);
        $this->assertSame(0, $this->fixture->count('regalia_coordinator', 'mundane_id = ' . $appointee));

        $this->coordinatorRow($this->kingdom, $appointee);
        $this->assertNull(Regalia::coordinators($parkOfficer, $this->kingdom));
        $this->assertNull(Regalia::coordinators(0, $this->kingdom), 'logged out');
        $this->assertSame(3, Regalia::removeCoordinator($parkOfficer, $this->kingdom, $appointee)['Status']);
        $this->assertSame(1, $this->fixture->count('regalia_coordinator', 'mundane_id = ' . $appointee));
    }

    public function testOutsideKingdomAppointeeIsRefused(): void
    {
        $officer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $this->setStanding($officer, 0, 0);
        $outsider = $this->player('outsider', $this->otherPark());
        $legend = $this->player('legend');
        $this->fixture->setLegend($legend, 2020);

        $this->assertSame(1, Regalia::addCoordinator($officer, $this->kingdom, $outsider)['Status']);
        $this->assertSame(1, Regalia::addCoordinator($officer, $this->kingdom, $legend)['Status']);
        $this->assertSame(1, Regalia::addCoordinator($officer, $this->kingdom, 999999999)['Status']);
        $this->assertSame(0, $this->fixture->count('regalia_coordinator', "mundane_id IN ({$outsider}, {$legend})"));
    }

    public function testPrincipalityAppointeeCannotCoordinateParentFromPrincipalityOfficer(): void
    {
        $p = $this->principality();
        $princeOfficer = $this->fixture->addKingdomOfficer($p['principality'], $p['park']);
        $this->setStanding($princeOfficer, 0, 0);
        $parentPlayer = $this->player('parentplayer', $p['parentPark']);
        $princePlayer = $this->player('princeplayer', $p['park']);

        $this->assertFalse(Regalia::canManageCoordinators($princeOfficer, $p['parent']));
        $this->assertSame(1, Regalia::addCoordinator($princeOfficer, $p['principality'], $parentPlayer)['Status']);
        $this->assertSame(self::APPOINTED, Regalia::addCoordinator($princeOfficer, $p['principality'], $princePlayer));
    }

    public function testAnAppointmentWhoseStandingCannotBeReadIsStillReportedAsMade(): void
    {
        $officer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $this->setStanding($officer, 0, 0);
        $appointee = $this->player('appointee');
        // Every read of the coordinator list fails; the appointment itself does not.
        $failing = new class (DB_HOSTNAME, DB_DATABASE, DB_USERNAME, DB_PASSWORD) extends YapoMysql {
            public function DataSet($sql)
            {
                if (str_contains($sql, 'regalia_coordinator c')) {
                    throw new RuntimeException('read failed');
                }

                return parent::DataSet($sql);
            }
        };
        $db = $GLOBALS['DB'];
        $GLOBALS['DB'] = $failing;
        $errorLog = ini_set('error_log', '/dev/null');
        try {
            $result = Regalia::addCoordinator($officer, $this->kingdom, $appointee);
        } finally {
            $GLOBALS['DB'] = $db;
            ini_set('error_log', (string) $errorLog);
        }

        // Added, and its standing is unknown rather than guessed.
        $this->assertSame(['Status' => 0], $result);
        $this->assertSame(1, $this->fixture->count('regalia_coordinator', 'kingdom_id = ' . $this->kingdom . ' AND mundane_id = ' . $appointee));
    }
}
