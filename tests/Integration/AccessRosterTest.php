<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Deputies and Other Officers: the one list of who has access, the one removal that takes
 * all of it away, and who at a park may hand roles out.
 */
final class AccessRosterTest extends TestCase
{
    private const MARKER = 'zzroster';
    private const KINGDOM = 101911;
    private const PARK = 101912;
    private const OTHER_PARK = 101913;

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
        $this->rbac = new RbacRoleFixture($this->pdo, self::MARKER, self::KINGDOM);
        $this->removeOrg();
        $this->pdo->exec('INSERT INTO ork_kingdom (kingdom_id, name, abbreviation, parent_kingdom_id, active)
                          VALUES (' . self::KINGDOM . ", '" . self::MARKER . "', 'ZZR', 0, 'Active')");
        foreach ([self::PARK, self::OTHER_PARK] as $park) {
            $this->pdo->exec(
                "INSERT INTO ork_park (park_id, kingdom_id, name, abbreviation, url, address, city, province, postal_code,
                                       google_geocode, latitude, longitude, location, map_url, description, directions)
                 VALUES ($park, " . self::KINGDOM . ", '" . self::MARKER . "_$park', 'ZZP', '', '', '', '', '', '', 0, 0, '', '', '', '')"
            );
        }
        foreach ([0, self::PARK, self::OTHER_PARK] as $park) {
            (new Common())->create_officers(self::KINGDOM, $park);
        }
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
        $this->pdo->exec('DELETE FROM ork_authorization WHERE park_id IN (' . self::PARK . ',' . self::OTHER_PARK . ')');
        $this->pdo->exec('DELETE rp FROM ork_role_permission rp JOIN ork_role r USING (role_id) WHERE r.kingdom_id = ' . self::KINGDOM);
        foreach (['authorization', 'officer', 'officer_history', 'officer_position', 'role', 'park', 'kingdom'] as $t) {
            $this->pdo->exec("DELETE FROM ork_$t WHERE kingdom_id = " . self::KINGDOM);
        }
    }

    private function roleId(string $name): int
    {
        return (int) $this->pdo->query("SELECT role_id FROM ork_role WHERE name = '$name' AND kingdom_id = 0")->fetchColumn();
    }

    private function supportingOffice(int $roleId): int
    {
        $this->pdo->exec(
            'INSERT INTO ork_officer_position
                (kingdom_id, canonical_key, title, title_alias, classification, is_pinned, is_system, rbac_role_id,
                 has_auth_role, sort_order, parent_position_id, hide_when_vacant, retired_at, created_by, created_at)
             VALUES (' . self::KINGDOM . ", '" . self::MARKER . "_scribe', 'Scribe', '', 'supporting', 0, 0, $roleId, 0, 100, NULL, 0, NULL, 0, NOW())"
        );

        return (int) $this->pdo->lastInsertId();
    }

    private function direct(int $who, int $kingdomId, int $parkId, string $role): void
    {
        $this->pdo->exec("INSERT INTO ork_authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES ($who, $parkId, $kingdomId, 0, 0, '$role')");
    }

    /** @return array{0:int,1:string} */
    private function admin(): array
    {
        [$id, $token] = $this->rbac->seedPlayer('admin', true);
        $this->rbac->grantLegacyAuthorization($id, [], 'admin');

        return [$id, $token];
    }

    /** @return list<string> what the list shows for one person at one place */
    private function shown(string $type, int $id, int $who): array
    {
        $labels = [];
        foreach (Ork3::$Lib->rbacservice->access_roster($type, $id)['People'] as $person) {
            if ($person['MundaneId'] === $who) {
                foreach ($person['Items'] as $item) {
                    $labels[] = $person['ScopeType'] . ':' . $item['Kind'] . ':' . $item['Label'];
                }
            }
        }

        return $labels;
    }

    private function crownHolder(string $type, int $id, int $positionId): int
    {
        foreach (Ork3::$Lib->rbacservice->access_roster($type, $id)['Crown'] as $seat) {
            if ($seat['PositionId'] === $positionId) {
                return $seat['MundaneId'];
            }
        }
        self::fail('the office is missing from the list');
    }

    private function code($r): int
    {
        return (int) ($r['Status'] ?? 1);
    }

    public function testAnOfficeAndTheAccessItBringsAreOneLine(): void
    {
        [, $token] = $this->admin();
        $rbac = Ork3::$Lib->rbacservice;
        $pm = $this->roleId('prime_minister');
        $seat = $rbac->office_of_role($pm)['PositionId'];
        self::assertSame(0, $this->crownHolder('kingdom', self::KINGDOM, $seat), 'an empty office is listed as empty');

        $who = $this->rbac->seedUnprivilegedPlayer('pm', self::PARK);
        foreach (['kingdom' => self::KINGDOM, 'park' => self::PARK] as $type => $id) {
            $r = $rbac->GrantRole(['Token' => $token, 'KingdomId' => self::KINGDOM, 'RoleId' => $pm, 'MundaneId' => $who, 'ScopeType' => $type, 'ScopeId' => $id]);
            self::assertSame(0, $this->code($r), json_encode($r));
            self::assertSame($who, $this->crownHolder($type, $id, $seat));
            self::assertSame([], $this->shown($type, $id, $who), 'the role and direct access are part of the office');
        }
        self::assertSame([$who], array_column($rbac->access_roster('kingdom', self::KINGDOM)['ParkOfficers'], 'MundaneId'));
        self::assertCount(5, $rbac->access_roster('kingdom', self::KINGDOM)['Crown']);
        $this->pdo->exec('DELETE FROM ork_officer WHERE mundane_id = 0 AND kingdom_id = ' . self::KINGDOM);
        self::assertCount(5, $rbac->access_roster('kingdom', self::KINGDOM)['Crown'], 'vacant even with no seat on file');
    }

    public function testEveryKindOfAccessIsListedWhereItApplies(): void
    {
        $who = $this->rbac->seedUnprivilegedPlayer('many', self::PARK);
        $clerk = $this->roleId('attendance_clerk');
        $this->rbac->assignRole($who, $clerk, ['kingdom_id' => self::KINGDOM]);
        $this->rbac->assignRole($who, $clerk, ['park_id' => self::PARK]);
        $this->rbac->assignRole($who, $this->roleId('monarch'), ['park_id' => self::OTHER_PARK]);
        $this->direct($who, 0, self::PARK, 'edit');
        $this->direct($who, self::KINGDOM, 0, 'create');

        self::assertEqualsCanonicalizing([
            'kingdom:role:Attendance Clerk', 'kingdom:direct:Full access',
            'park:role:Attendance Clerk', 'park:direct:Player records', 'park:role:Monarch',
        ], $this->shown('kingdom', self::KINGDOM, $who));
        self::assertEqualsCanonicalizing(['park:role:Attendance Clerk', 'park:direct:Player records'], $this->shown('park', self::PARK, $who));
        self::assertSame(['park:role:Monarch'], $this->shown('park', self::OTHER_PARK, $who), 'a Crown role without the office is not hidden');
    }

    public function testOneRemovalTakesEverythingThereExceptACrownOffice(): void
    {
        [, $token] = $this->admin();
        $rbac = Ork3::$Lib->rbacservice;
        $clerk = $this->roleId('attendance_clerk');
        $champion = $this->roleId('champion');
        $who = $this->rbac->seedUnprivilegedPlayer('busy', self::PARK);
        $office = $this->supportingOffice($clerk);
        $base = ['Token' => $token, 'KingdomId' => self::KINGDOM, 'MundaneId' => $who];
        self::assertSame(0, $this->code((new OfficerPosition())->SetOccupant($base + ['PositionId' => $office])));
        self::assertSame(0, $this->code($rbac->GrantRole($base + ['RoleId' => $champion])));
        $this->rbac->assignRole($who, $clerk, ['kingdom_id' => self::KINGDOM]);
        $this->rbac->assignRole($who, $this->roleId('treasurer'), ['kingdom_id' => self::KINGDOM]);
        $this->rbac->assignRole($who, $clerk, ['park_id' => self::PARK]);
        $this->direct($who, self::KINGDOM, 0, 'edit');
        self::assertContains('kingdom:office:Scribe', $this->shown('kingdom', self::KINGDOM, $who));

        $r = $rbac->RemoveAccess(['Token' => $token, 'MundaneId' => $who, 'ScopeType' => 'kingdom', 'ScopeId' => self::KINGDOM]);
        self::assertSame(0, $this->code($r), json_encode($r));
        self::assertSame(['park:role:Attendance Clerk'], $this->shown('kingdom', self::KINGDOM, $who), 'the park is a different place');
        $seat = $rbac->office_of_role($champion)['PositionId'];
        self::assertSame($who, $this->crownHolder('kingdom', self::KINGDOM, $seat));

        $r = $rbac->RemoveAccess(['Token' => $token, 'MundaneId' => $who, 'ScopeType' => 'kingdom', 'ScopeId' => self::KINGDOM, 'PositionId' => $seat]);
        self::assertSame(0, $this->code($r), json_encode($r));
        self::assertSame(0, $this->crownHolder('kingdom', self::KINGDOM, $seat));
    }

    public function testAParkOfficerHandsOutOnlyWhatTheyHoldAndOnlyAtTheirPark(): void
    {
        [$actor, $token] = $this->rbac->seedPlayer('sheriff', true, self::PARK);
        $this->rbac->assignRole($actor, $this->rbac->seedRoleWith(['park.auth.manage', 'park.attendance.manage']), ['park_id' => self::PARK]);
        $may = $this->rbac->seedRoleWith('park.attendance.manage');
        $beyond = $this->rbac->seedRoleWith('park.officer.set');
        $friend = $this->rbac->seedUnprivilegedPlayer('friend', self::PARK);
        $rbac = Ork3::$Lib->rbacservice;
        $grant = fn (int $role, string $type, int $id): int => $this->code($rbac->GrantRole([
            'Token' => $token, 'KingdomId' => self::KINGDOM, 'RoleId' => $role, 'MundaneId' => $friend, 'ScopeType' => $type, 'ScopeId' => $id,
        ]));

        self::assertSame(0, $grant($may, 'park', self::PARK));
        self::assertNotSame(0, $grant($beyond, 'park', self::PARK), 'more than they hold');
        self::assertNotSame(0, $grant($this->roleId('monarch'), 'park', self::PARK), 'an office');
        self::assertNotSame(0, $grant($may, 'park', self::OTHER_PARK), 'another park');
        self::assertNotSame(0, $grant($may, 'kingdom', self::KINGDOM), 'the whole kingdom');

        foreach (['park_id' => self::OTHER_PARK, 'kingdom_id' => self::KINGDOM] as $column => $id) {
            $this->rbac->assignRole($friend, $may, [$column => $id]);
        }
        foreach ([['park', self::OTHER_PARK], ['kingdom', self::KINGDOM], ['global', 0]] as [$type, $id]) {
            self::assertNotSame(0, $this->code($rbac->RemoveAccess(['Token' => $token, 'MundaneId' => $friend, 'ScopeType' => $type, 'ScopeId' => $id])));
        }
        self::assertCount(3, $this->shown('kingdom', self::KINGDOM, $friend));
        self::assertSame(0, $this->code($rbac->RemoveAccess(['Token' => $token, 'MundaneId' => $friend, 'ScopeType' => 'park', 'ScopeId' => self::PARK])));
        self::assertCount(2, $this->shown('kingdom', self::KINGDOM, $friend));
        self::assertEqualsCanonicalizing(['park.auth.manage', 'park.attendance.manage'], $rbac->grantable_keys($actor, 'park', self::PARK));
        self::assertSame([], $rbac->grantable_keys($actor, 'kingdom', self::KINGDOM));
    }

    public function testARemovalThatIsRefusedSaysSo(): void
    {
        // Manages access at the park, but may not vacate an office.
        [$actor, $token] = $this->rbac->seedPlayer('partial', true, self::PARK);
        $this->rbac->assignRole($actor, $this->rbac->seedRoleWith(['park.auth.manage']), ['park_id' => self::PARK]);
        $who = $this->rbac->seedUnprivilegedPlayer('scribe', self::PARK);
        $this->pdo->exec('INSERT INTO ork_officer (kingdom_id, park_id, mundane_id, role, system, authorization_id, position_id, modified)
                          VALUES (' . self::KINGDOM . ', ' . self::PARK . ", $who, 'scribe', 0, 0, " . $this->supportingOffice(0) . ', NOW())');

        $r = Ork3::$Lib->rbacservice->RemoveAccess(['Token' => $token, 'MundaneId' => $who, 'ScopeType' => 'park', 'ScopeId' => self::PARK]);
        self::assertNotSame(0, $this->code($r));
        self::assertSame(['park:office:Scribe'], $this->shown('park', self::PARK, $who));
    }

    public function testARoleNeedsOnlyATitle(): void
    {
        [, $token] = $this->admin();
        $create = ['Token' => $token, 'KingdomId' => self::KINGDOM, 'DisplayName' => 'Feast-o-crat!', 'ScopeType' => 'kingdom', 'Permissions' => ['player.edit']];
        foreach (['feast_o_crat', 'feast_o_crat_2'] as $expected) {
            $r = Ork3::$Lib->rbacservice->CreateRole($create);
            self::assertSame(0, $this->code($r), json_encode($r));
            self::assertSame($expected, $this->pdo->query('SELECT name FROM ork_role WHERE role_id = ' . (int) $r['Detail'])->fetchColumn());
        }
    }
}
