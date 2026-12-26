<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * What happens to a role grant as offices change hands: who may hand one out by seating
 * somebody, and whether it survives a re-grant, a second office, a park transfer or a
 * player merge.
 */
final class RbacGrantLifecycleTest extends TestCase
{
    private const MARKER = 'zzgrantlife';
    private const KINGDOM_A = 101901;
    private const KINGDOM_B = 101902;
    private const PARK = 101903;

    private PDO $pdo;
    private RbacRoleFixture $rbac;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->rbac = new RbacRoleFixture($this->pdo, self::MARKER, self::KINGDOM_A);
        $this->removeOrg();
        foreach ([self::KINGDOM_A, self::KINGDOM_B] as $kid) {
            $this->pdo->exec("INSERT INTO ork_kingdom (kingdom_id, name, abbreviation, parent_kingdom_id, active)
                              VALUES ($kid, '" . self::MARKER . "_$kid', 'ZZK', 0, 'Active')");
        }
        $this->pdo->exec(
            'INSERT INTO ork_park (park_id, kingdom_id, name, abbreviation, url, address, city, province, postal_code,
                                   google_geocode, latitude, longitude, location, map_url, description, directions)
             VALUES (' . self::PARK . ', ' . self::KINGDOM_A . ", '" . self::MARKER . "_park', 'ZZP', '', '', '', '', '', '', 0, 0, '', '', '', '')"
        );
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->rbac)) {
            $this->rbac->cleanup();
            $this->removeOrg();
        }
    }

    private function removeOrg(): void
    {
        $kids = self::KINGDOM_A . ',' . self::KINGDOM_B;
        $this->pdo->exec('DELETE FROM ork_authorization WHERE park_id = ' . self::PARK);
        foreach (['authorization', 'officer', 'officer_history', 'tournament', 'park', 'kingdom'] as $t) {
            $this->pdo->exec("DELETE FROM ork_$t WHERE kingdom_id IN ($kids)");
        }
        $this->pdo->exec("DELETE FROM ork_officer_position WHERE canonical_key LIKE '" . self::MARKER . "%'");
        $this->pdo->exec('DELETE FROM ork_role WHERE kingdom_id IN (' . $kids . ')');
    }

    private function office(string $key, int $roleId, int $hasAuthRole = 0): int
    {
        $this->pdo->prepare(
            'INSERT INTO ork_officer_position
                (kingdom_id, canonical_key, title, title_alias, classification, is_pinned, is_system, rbac_role_id,
                 has_auth_role, sort_order, parent_position_id, hide_when_vacant, retired_at, created_by, created_at)
             VALUES (:k, :key, :key2, "", "crown", 0, 0, :r, :har, 100, NULL, 0, NULL, 0, NOW())'
        )->execute([':k' => self::KINGDOM_A, ':key' => self::MARKER . $key, ':key2' => $key, ':r' => $roleId, ':har' => $hasAuthRole]);

        return (int) $this->pdo->lastInsertId();
    }

    private function crownSeat(int $positionId, string $role, int $mundaneId, int $parkId = 0): void
    {
        $this->pdo->exec(
            'INSERT INTO ork_officer (kingdom_id, park_id, mundane_id, role, system, authorization_id, position_id, modified)
             VALUES (' . self::KINGDOM_A . ", $parkId, $mundaneId, '$role', 0, 0, $positionId, NOW())"
        );
    }

    /** @return array{0:int,1:string} a session holder with exactly these keys at KINGDOM_A */
    private function actorWith(array $keys, string $suffix = 'actor'): array
    {
        [$id, $token] = $this->rbac->seedPlayer($suffix, true);
        $this->rbac->assignRole($id, $this->rbac->seedRoleWith($keys, 'kingdom'), ['kingdom_id' => self::KINGDOM_A]);

        return [$id, $token];
    }

    /** @return array{0:int,1:string} */
    private function legacyActor(array $scope, string $role = 'create'): array
    {
        [$id, $token] = $this->rbac->seedPlayer('legacy' . count($scope), true);
        $this->rbac->grantLegacyAuthorization($id, $scope, $scope === [] ? 'admin' : $role);

        return [$id, $token];
    }

    /** @return list<array{source:string,expires_at:?string,kingdom_id:int}> */
    private function grants(int $mundaneId, int $roleId): array
    {
        return $this->pdo->query(
            "SELECT source, expires_at, kingdom_id FROM ork_user_role WHERE mundane_id = $mundaneId AND role_id = $roleId ORDER BY source"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    private function code($r): int
    {
        return is_array($r) ? (int) ($r['Status'] ?? 0) : 0;
    }

    public function testOfficerSetAloneCannotSeatAnOfficeThatCarriesMore(): void
    {
        [$actor, $token] = $this->actorWith(['kingdom.officer.set']);
        $friend = $this->rbac->seedUnprivilegedPlayer('friend');
        $positions = new OfficerPosition();
        $base = ['Token' => $token, 'KingdomId' => self::KINGDOM_A];

        foreach ([$actor, $friend] as $target) {
            self::assertNotSame(0, $this->code($positions->TransitionOfficer($base + ['PositionId' => 1, 'MundaneId' => $target])));
            self::assertNotSame(0, $this->code($positions->SetOccupant($base + ['PositionId' => 1, 'MundaneId' => $target])));
            self::assertNotSame(0, $this->code(Ork3::$Lib->kingdom->SetOfficer($base + ['Role' => 'Monarch', 'MundaneId' => $target])));
        }

        // Holding every permission of the office's role: others yes, oneself no.
        $office = $this->office('_clerk', $this->rbac->seedRoleWith('kingdom.officer.set', 'kingdom'));
        self::assertNotSame(0, $this->code($positions->SetOccupant($base + ['PositionId' => $office, 'MundaneId' => $actor])));
        self::assertSame(0, $this->code($positions->SetOccupant($base + ['PositionId' => $office, 'MundaneId' => $friend])));
    }

    public function testParkSetOfficerHoldsTheSameBar(): void
    {
        [$actor, $token] = $this->rbac->seedPlayer('parkactor', true, self::PARK);
        $this->rbac->assignRole($actor, $this->rbac->seedRoleWith('park.officer.set'), ['park_id' => self::PARK]);
        $r = Ork3::$Lib->park->SetOfficer(['Token' => $token, 'ParkId' => self::PARK, 'Role' => 'Monarch', 'MundaneId' => $actor]);
        self::assertSame(5, $this->code($r));
    }

    public function testSetOccupantRefusesAnOutsider(): void
    {
        [, $token] = $this->legacyActor(['kingdom_id' => self::KINGDOM_A]);
        [$outsider] = $this->rbac->seedPlayer('outsider', false, 0, self::KINGDOM_B);
        $r = (new OfficerPosition())->SetOccupant(['Token' => $token, 'KingdomId' => self::KINGDOM_A, 'PositionId' => $this->office('_a', 0), 'MundaneId' => $outsider]);
        self::assertNotSame(0, $this->code($r));
        self::assertStringContainsString('member of this kingdom', json_encode($r));
    }

    public function testRegrantingAnExpiredRoleTakesTheNewExpiry(): void
    {
        [, $token] = $this->legacyActor([]);
        $target = $this->rbac->seedUnprivilegedPlayer('target');
        $role = $this->rbac->seedRoleWith('park.attendance.manage', 'kingdom');
        $row = $this->rbac->assignRole($target, $role, ['kingdom_id' => self::KINGDOM_A]);
        $this->pdo->exec("UPDATE ork_user_role SET expires_at = '2020-01-01' WHERE user_role_id = $row");

        $r = Ork3::$Lib->rbacservice->GrantRole(['Token' => $token, 'KingdomId' => self::KINGDOM_A, 'MundaneId' => $target, 'RoleId' => $role]);
        self::assertSame(0, $this->code($r));
        self::assertNull($this->grants($target, $role)[0]['expires_at']);
        self::assertTrue(Ork3::$Lib->rbacservice->HasPermission($target, 'park.attendance.manage', 'kingdom', self::KINGDOM_A));
    }

    public function testLeavingOneOfficeKeepsARoleHeldAnotherWay(): void
    {
        [, $token] = $this->legacyActor(['kingdom_id' => self::KINGDOM_A]);
        $holder = $this->rbac->seedUnprivilegedPlayer('holder');
        $role = $this->rbac->seedRoleWith('park.attendance.manage', 'kingdom');
        $a = $this->office('_deputy', $role);
        $b = $this->office('_records', $role);
        $positions = new OfficerPosition();
        $base = ['Token' => $token, 'KingdomId' => self::KINGDOM_A, 'MundaneId' => $holder];
        foreach ([$a, $b] as $p) {
            self::assertSame(0, $this->code($positions->SetOccupant($base + ['PositionId' => $p])));
        }

        self::assertSame(0, $this->code($positions->VacateOfficer($base + ['PositionId' => $b])));
        self::assertCount(1, $this->grants($holder, $role), 'still seated in the other office');

        $this->rbac->assignRole($holder, $role, ['kingdom_id' => self::KINGDOM_A]);
        self::assertSame(0, $this->code($positions->VacateOfficer($base + ['PositionId' => $a])));
        self::assertSame(['manual'], array_column($this->grants($holder, $role), 'source'), 'the grant made by hand stays');
    }

    public function testADuplicateRoleNameIsRefusedAndTouchesNothing(): void
    {
        [, $token] = $this->legacyActor([]);
        $req = ['Token' => $token, 'KingdomId' => self::KINGDOM_A, 'Name' => 'scribe', 'DisplayName' => 'Scribe', 'ScopeType' => 'kingdom'];
        $first = Ork3::$Lib->rbacservice->CreateRole($req + ['Permissions' => ['player.edit']]);
        self::assertSame(0, $this->code($first));
        self::assertNotSame(0, $this->code(@Ork3::$Lib->rbacservice->CreateRole($req + ['Permissions' => ['kingdom.auth.manage']])));

        $edit = ['Token' => $token, 'KingdomId' => self::KINGDOM_A, 'RoleId' => $first['Detail'], 'DisplayName' => 'Renamed'];
        self::assertSame(0, $this->code(Ork3::$Lib->rbacservice->EditRole($edit)), 'no Permissions field leaves them alone');
        self::assertNotSame(0, $this->code(Ork3::$Lib->rbacservice->EditRole($edit + ['Permissions' => 'nonsense'])));
        self::assertSame(['player.edit'], $this->roleKeys((int) $first['Detail']));
        self::assertSame(0, $this->code(Ork3::$Lib->rbacservice->EditRole($edit + ['Permissions' => ['player.move']])));
        self::assertSame(['player.move'], $this->roleKeys((int) $first['Detail']));
        $this->pdo->exec('DELETE FROM ork_role_permission WHERE role_id = ' . (int) $first['Detail']);
    }

    /** @return list<string> */
    private function roleKeys(int $roleId): array
    {
        return $this->pdo->query("SELECT p.`key` FROM ork_role_permission rp JOIN ork_permission p USING (permission_id) WHERE rp.role_id = $roleId")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testASeatThatCannotMoveKeepsItsTermAndReportsFailure(): void
    {
        [, $token] = $this->legacyActor(['kingdom_id' => self::KINGDOM_A]);
        $sitting = $this->rbac->seedUnprivilegedPlayer('sitting');
        $incoming = $this->rbac->seedUnprivilegedPlayer('incoming');
        // has_auth_role with no ork_authorization row: set_officer() silently does nothing.
        $office = $this->office('_stuck', 0, 1);
        $this->crownSeat($office, self::MARKER . '_stuck', $sitting);
        $this->pdo->exec('INSERT INTO ork_officer_history (kingdom_id, park_id, mundane_id, role, position_id, display_label, start_date, is_current, created_at)
                          VALUES (' . self::KINGDOM_A . ", 0, $sitting, '" . self::MARKER . "_stuck', $office, 'Stuck', '2020-01-01', 1, NOW())");
        $positions = new OfficerPosition();
        $base = ['Token' => $token, 'KingdomId' => self::KINGDOM_A, 'PositionId' => $office];

        self::assertNotSame(0, $this->code($positions->TransitionOfficer($base + ['MundaneId' => $incoming])));
        self::assertNotSame(0, $this->code($positions->VacateOfficer($base + ['MundaneId' => $sitting])));
        self::assertSame(1, (int) $this->pdo->query("SELECT is_current FROM ork_officer_history WHERE position_id = $office")->fetchColumn());
    }

    public function testAParkTransferCarriesOfficerGrants(): void
    {
        [, $token] = $this->legacyActor([]);
        $role = $this->rbac->seedRoleWith('park.attendance.manage');
        $office = $this->office('_parkclerk', $role);
        // A shared office goes with the park; the old kingdom's own office does not.
        $this->pdo->exec('UPDATE ork_officer_position SET kingdom_id = 0 WHERE position_id = ' . $office);
        $ownRole = $this->rbac->seedRoleWith('player.edit');
        $own = $this->office('_ownclerk', $ownRole);
        $left = $this->rbac->seedUnprivilegedPlayer('left', self::PARK);
        $old = $this->rbac->seedUnprivilegedPlayer('old', self::PARK);
        self::assertSame(0, $this->code((new OfficerPosition())->SetOccupant(
            ['Token' => $token, 'KingdomId' => self::KINGDOM_A, 'ParkId' => self::PARK, 'PositionId' => $own, 'MundaneId' => $left]
        )));
        self::assertCount(1, $this->grants($left, $ownRole));
        $req = ['Token' => $token, 'KingdomId' => self::KINGDOM_A, 'ParkId' => self::PARK, 'PositionId' => $office, 'MundaneId' => $old];
        self::assertSame(0, $this->code((new OfficerPosition())->SetOccupant($req)));

        self::assertSame(0, $this->code(Ork3::$Lib->park->TransferPark(['Token' => $token, 'ParkId' => self::PARK, 'KingdomId' => self::KINGDOM_B])));
        self::assertSame(self::KINGDOM_B, (int) $this->grants($old, $role)[0]['kingdom_id']);
        self::assertSame([], $this->grants($left, $ownRole), 'the old kingdom\'s own office ended');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM ork_officer WHERE mundane_id = $left OR position_id = $own")->fetchColumn(), 'and left no vacant seat behind');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM ork_officer_history WHERE mundane_id = $left AND is_current = 1")->fetchColumn());
        Ork3::$Lib->rbacservice->sync_officer_role_by_position_id($old, 0, $office, self::KINGDOM_B, self::PARK, 0);
        self::assertCount(1, $this->grants($old, $role), 'still in the seat');
        $this->pdo->exec('UPDATE ork_officer SET mundane_id = 0 WHERE position_id = ' . $office);
        Ork3::$Lib->rbacservice->sync_officer_role_by_position_id($old, 0, $office, self::KINGDOM_B, self::PARK, 0);
        self::assertSame([], $this->grants($old, $role));
    }

    public function testAMergeKeepsTheRolesAndTheLaterExpiry(): void
    {
        [, $token] = $this->legacyActor([]);
        $from = $this->rbac->seedUnprivilegedPlayer('from', self::PARK);
        $to = $this->rbac->seedUnprivilegedPlayer('to', self::PARK);
        $moved = $this->rbac->seedRoleWith('park.attendance.manage', 'kingdom');
        $shared = $this->rbac->seedRoleWith('player.edit', 'kingdom');
        $scope = ['kingdom_id' => self::KINGDOM_A];
        $this->rbac->assignRole($from, $moved, $scope);
        $this->rbac->assignRole($from, $shared, $scope);
        $row = $this->rbac->assignRole($to, $shared, $scope);
        $this->pdo->exec("UPDATE ork_user_role SET expires_at = '2020-01-01' WHERE user_role_id = $row");

        $r = (new Player())->MergePlayer(['Token' => $token, 'FromMundaneId' => $from, 'ToMundaneId' => $to]);
        self::assertSame(0, $this->code($r), json_encode($r));
        self::assertCount(1, $this->grants($to, $moved));
        self::assertNull($this->grants($to, $shared)[0]['expires_at']);
        self::assertSame([], $this->grants($from, $moved));
        self::assertSame([], $this->grants($from, $shared));
    }

    public function testConfigAndDetailsEachNeedTheirOwnPermission(): void
    {
        [, $config] = $this->actorWith(['kingdom.config.edit'], 'config');
        [, $details] = $this->actorWith(['kingdom.details.edit'], 'details');
        $base = ['KingdomId' => self::KINGDOM_A, 'Name' => '', 'Abbreviation' => '', 'Heraldry' => ''];
        $withConfig = ['KingdomConfiguration' => [['Action' => 'none']]];
        $kingdom = Ork3::$Lib->kingdom;

        self::assertSame(0, $this->code($kingdom->SetKingdomDetails(['Token' => $config] + $withConfig + $base)));
        self::assertNotSame(0, $this->code($kingdom->SetKingdomDetails(['Token' => $config, 'Description' => 'x'] + $withConfig + $base)));
        unset($_SESSION['is_authorized_mundane_id']);
        self::assertNotSame(0, $this->code($kingdom->SetKingdomDetails(['Token' => $details] + $withConfig + $base)));
        self::assertSame(0, $this->code($kingdom->SetKingdomDetails(['Token' => $details, 'Description' => 'x'] + $base)));
    }

    public function testSuspensionIsAKingdomDecision(): void
    {
        $victim = $this->rbac->seedUnprivilegedPlayer('victim', self::PARK);
        $this->pdo->exec("UPDATE ork_mundane SET suspended = 1 WHERE mundane_id = $victim");
        [, $park] = $this->legacyActor(['park_id' => self::PARK]);
        $r = (new Player())->SetPlayerSuspension(['Token' => $park, 'MundaneId' => $victim, 'Suspended' => 0]);
        self::assertSame(5, $this->code($r));
        self::assertSame(1, (int) $this->pdo->query("SELECT suspended FROM ork_mundane WHERE mundane_id = $victim")->fetchColumn());
        unset($_SESSION['is_authorized_mundane_id']);
        [, $kingdom] = $this->actorWith(['player.suspend'], 'suspender');
        (new Player())->SetPlayerSuspension(['Token' => $kingdom, 'MundaneId' => $victim, 'Suspended' => 0]);
        self::assertSame(0, (int) $this->pdo->query("SELECT suspended FROM ork_mundane WHERE mundane_id = $victim")->fetchColumn());
    }

    public function testATournamentIsFiledUnderItsParksKingdom(): void
    {
        [, $token] = $this->legacyActor(['park_id' => self::PARK]);
        $r = (new Tournament())->CreateTournament(['Token' => $token, 'ParkId' => self::PARK, 'KingdomId' => self::KINGDOM_B, 'Name' => self::MARKER, 'Description' => '', 'When' => '2026-01-01']);
        self::assertSame(0, $this->code($r));
        self::assertSame(self::KINGDOM_A, (int) $this->pdo->query('SELECT kingdom_id FROM ork_tournament WHERE tournament_id = ' . (int) $r['Detail'])->fetchColumn());
    }

    public function testAnInstallationRoleCreatesAKingdomWithItsBooks(): void
    {
        [$id, $token] = $this->rbac->seedPlayer('global', true);
        $this->rbac->assignRole($id, $this->rbac->seedRoleWith('global.kingdom.manage', 'global'));
        $r = Ork3::$Lib->kingdom->CreateKingdom([
            'Token' => $token, 'Name' => self::MARKER . ' new', 'Abbreviation' => 'ZZN', 'ParentKingdomId' => 0, 'Heraldry' => '',
            'AttendancePeriodType' => 'month', 'AttendancePeriod' => 6, 'AttendanceWeeklyMinimum' => 1, 'AttendanceDailyMinimum' => 1,
            'AttendanceCreditMinimum' => 1, 'MonthlyCreditMaximum' => 6, 'DuesPeriodType' => 'month', 'DuesPeriod' => 6,
            'DuesAmount' => 6, 'KingdomDuesTake' => 1,
        ]);
        self::assertSame(0, $this->code($r), json_encode($r));
        $kid = (int) $r['Detail'];
        $pointers = $this->pdo->query("SELECT COUNT(*) FROM ork_configuration WHERE type = 'Kingdom' AND id = $kid AND `key` = 'AccountPointers'")->fetchColumn();
        foreach (['officer', 'officer_history', 'account', 'authorization', 'kingdomaward', 'parktitle', 'event', 'kingdom'] as $t) {
            $this->pdo->exec("DELETE FROM ork_$t WHERE kingdom_id = $kid");
        }
        $this->pdo->exec("DELETE FROM ork_configuration WHERE type = 'Kingdom' AND id = $kid");
        self::assertSame(1, (int) $pointers);
    }

    private function roleId(string $name): int
    {
        return (int) $this->pdo->query("SELECT role_id FROM ork_role WHERE name = '$name' AND kingdom_id = 0")->fetchColumn();
    }

    private function sitting(int $positionId, int $parkId = 0): int
    {
        return (int) $this->pdo->query(
            'SELECT mundane_id FROM ork_officer WHERE kingdom_id = ' . self::KINGDOM_A . " AND park_id = $parkId AND position_id = $positionId"
        )->fetchColumn();
    }

    private function legacyRows(int $mundaneId): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM ork_authorization WHERE mundane_id = $mundaneId")->fetchColumn();
    }

    public function testAssigningAnOfficeRoleSeatsThePersonAndRevokingItVacates(): void
    {
        [, $token] = $this->legacyActor([]);
        $role = $this->roleId('prime_minister');
        $rbac = Ork3::$Lib->rbacservice;
        $pm = $rbac->office_of_role($role)['PositionId'];

        foreach ([['kingdom', self::KINGDOM_A, 0], ['park', self::PARK, self::PARK]] as [$type, $scopeId, $parkId]) {
            $who = $this->rbac->seedUnprivilegedPlayer('pm' . $type, self::PARK);
            // The empty seats every real kingdom and park is created with.
            (new Common())->create_officers(self::KINGDOM_A, $parkId);
            $base = ['Token' => $token, 'KingdomId' => self::KINGDOM_A];
            $grant = $base + ['RoleId' => $role, 'MundaneId' => $who, 'ScopeType' => $type, 'ScopeId' => $scopeId];

            $r = $rbac->GrantRole($grant);
            self::assertSame(0, $this->code($r), json_encode($r));
            self::assertSame($who, $this->sitting($pm, $parkId), 'on the officer list');
            self::assertSame(['officer'], array_column($this->grants($who, $role), 'source'));
            self::assertSame(1, $this->legacyRows($who), 'the direct access that comes with the office');
            $terms = "SELECT COUNT(*) FROM ork_officer_history WHERE mundane_id = $who";
            self::assertSame(1, (int) $this->pdo->query("$terms AND is_current = 1")->fetchColumn());

            self::assertSame(0, $this->code($rbac->GrantRole($grant)), 'assigning it again is harmless');
            self::assertSame(1, (int) $this->pdo->query($terms)->fetchColumn(), 'and opens no second term');

            $row = (int) $this->pdo->query("SELECT user_role_id FROM ork_user_role WHERE mundane_id = $who AND role_id = $role")->fetchColumn();
            $r = $rbac->RevokeRole($base + ['UserRoleId' => $row]);
            self::assertSame(0, $this->code($r), json_encode($r));
            self::assertSame('', (string) $r['Detail'], 'nothing is left behind');
            self::assertSame(0, $this->sitting($pm, $parkId));
            self::assertSame([], $this->grants($who, $role));
            self::assertSame(0, $this->legacyRows($who));
            self::assertSame(0, (int) $this->pdo->query("$terms AND is_current = 1")->fetchColumn());
        }
    }

    public function testAnOccupiedOfficeChangesHandsOnlyWhenTheHolderIsNamed(): void
    {
        [, $token] = $this->legacyActor([]);
        $role = $this->roleId('champion');
        $rbac = Ork3::$Lib->rbacservice;
        $champion = $rbac->office_of_role($role)['PositionId'];
        $first = $this->rbac->seedUnprivilegedPlayer('first', self::PARK);
        $second = $this->rbac->seedUnprivilegedPlayer('second', self::PARK);
        $base = ['Token' => $token, 'KingdomId' => self::KINGDOM_A, 'RoleId' => $role];

        self::assertSame(0, $this->code($rbac->GrantRole($base + ['MundaneId' => $first])));
        self::assertNotSame(0, $this->code($rbac->GrantRole($base + ['MundaneId' => $second])));
        self::assertNotSame(0, $this->code($rbac->GrantRole($base + ['MundaneId' => $second, 'ReplaceMundaneId' => $second])));
        self::assertSame($first, $this->sitting($champion));

        self::assertSame(0, $this->code($rbac->GrantRole($base + ['MundaneId' => $second, 'ReplaceMundaneId' => $first])));
        self::assertSame($second, $this->sitting($champion));
        self::assertSame([], $this->grants($first, $role));
    }

    public function testAnOfficeRoleIsRefusedOnATimer(): void
    {
        [, $token] = $this->legacyActor([]);
        $who = $this->rbac->seedUnprivilegedPlayer('timed', self::PARK);
        $r = Ork3::$Lib->rbacservice->GrantRole([
            'Token' => $token, 'KingdomId' => self::KINGDOM_A, 'RoleId' => $this->roleId('gmr'), 'MundaneId' => $who, 'ExpiresAt' => '2099-01-01',
        ]);
        self::assertNotSame(0, $this->code($r));
        self::assertSame([], $this->grants($who, $this->roleId('gmr')));
    }

    public function testABorrowedHelperRoleDoesNotSeatAnyoneAndARemovalNamesWhatIsLeft(): void
    {
        [, $token] = $this->legacyActor([]);
        $clerk = $this->roleId('attendance_clerk');
        $office = $this->office('_scribe', $clerk);
        $who = $this->rbac->seedUnprivilegedPlayer('helper', self::PARK);
        $rbac = Ork3::$Lib->rbacservice;
        self::assertNull($rbac->office_of_role($clerk));

        $base = ['Token' => $token, 'KingdomId' => self::KINGDOM_A];
        self::assertSame(0, $this->code($rbac->GrantRole($base + ['RoleId' => $clerk, 'MundaneId' => $who])));
        self::assertSame(0, $this->sitting($office));

        $this->pdo->exec("INSERT INTO ork_authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES ($who, 0, " . self::KINGDOM_A . ", 0, 0, 'edit')");
        $authId = (int) $this->pdo->lastInsertId();
        $r = Ork3::$Lib->authorization->remove_auth_h(['AuthorizationId' => $authId]);
        self::assertStringContainsString('Attendance Clerk role', (string) $r['Detail']);

        $this->pdo->exec("INSERT INTO ork_authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES ($who, 0, " . self::KINGDOM_A . ", 0, 0, 'edit')");
        $row = (int) $this->pdo->query("SELECT user_role_id FROM ork_user_role WHERE mundane_id = $who AND role_id = $clerk")->fetchColumn();
        $r = $rbac->RevokeRole($base + ['UserRoleId' => $row]);
        self::assertSame(0, $this->code($r));
        self::assertStringContainsString('almost full access', (string) $r['Detail']);
    }

    public function testOnlyThePeopleWhoRunTheKingdomMayResetEveryWaiver(): void
    {
        $player = Ork3::$Lib->player;
        $holders = [];
        foreach (['monarch' => true, 'regent' => true, 'prime_minister' => true, 'gmr' => false] as $role => $may) {
            $holders[$role] = $this->rbac->seedUnprivilegedPlayer($role, self::PARK);
            $this->rbac->assignRole($holders[$role], $this->roleId($role), ['kingdom_id' => self::KINGDOM_A]);
            self::assertSame($may, $player->may_reset_waivers($holders[$role], 'kingdom', self::KINGDOM_A), $role);
        }
        self::assertFalse($player->may_reset_waivers($holders['gmr'], 'park', self::PARK));
        self::assertFalse($player->may_reset_waivers($holders['monarch'], 'kingdom', self::KINGDOM_B));

        [$edit] = $this->legacyActor(['kingdom_id' => self::KINGDOM_A], 'edit');
        self::assertFalse($player->may_reset_waivers($edit, 'kingdom', self::KINGDOM_A));
    }
}
