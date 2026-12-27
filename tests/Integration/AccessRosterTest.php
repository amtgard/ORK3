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
        $this->pdo = ork3_test_pdo();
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
            'park:role:Attendance Clerk', 'park:direct:Almost full access', 'park:role:Monarch',
        ], $this->shown('kingdom', self::KINGDOM, $who));
        self::assertEqualsCanonicalizing(['park:role:Attendance Clerk', 'park:direct:Almost full access'], $this->shown('park', self::PARK, $who));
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

    /** A person whose only standing is one direct grant. @return array{0:int,1:string} */
    private function directActor(string $suffix, int $kingdom, int $park, string $level): array
    {
        [$id, $token] = $this->rbac->seedPlayer($suffix, true, self::PARK);
        $this->direct($id, $kingdom, $park, $level);
        return [$id, $token];
    }

    public function testDirectFullAccessCountsAsHoldingWhatItCanDo(): void
    {
        $rbac = Ork3::$Lib->rbacservice;
        $friend = $this->rbac->seedUnprivilegedPlayer('friend', self::PARK);
        $clerk = $this->roleId('attendance_clerk');
        $grant = ['KingdomId' => self::KINGDOM, 'RoleId' => $clerk, 'MundaneId' => $friend, 'ScopeType' => 'park', 'ScopeId' => self::PARK];

        [$edit, $token] = $this->directActor('edit', self::KINGDOM, 0, 'edit');
        self::assertSame([], $rbac->grantable_keys($edit, 'kingdom', self::KINGDOM));
        self::assertNotSame(0, $this->code($rbac->GrantRole(['Token' => $token] + $grant)));
        unset($_SESSION['is_authorized_mundane_id']);

        [$full, $token] = $this->directActor('full', self::KINGDOM, 0, 'create');
        self::assertContains('park.attendance.manage', $rbac->grantable_keys($full, 'kingdom', self::KINGDOM));
        self::assertNotContains('global.player.ban', $rbac->grantable_keys($full, 'kingdom', self::KINGDOM));
        $r = $rbac->GrantRole(['Token' => $token] + $grant);
        self::assertSame(0, $this->code($r), json_encode($r));
        $r = $rbac->CreateRole(['Token' => $token, 'KingdomId' => self::KINGDOM, 'DisplayName' => 'Autocrat', 'Permissions' => ['event.edit']]);
        self::assertSame(0, $this->code($r), json_encode($r));
        self::assertNotSame(0, $this->code($rbac->CreateRole(['Token' => $token, 'KingdomId' => self::KINGDOM, 'DisplayName' => 'Too much', 'Permissions' => ['global.player.ban']])));
    }

    public function testManagingAccessIsEnoughToGiveAndRemoveRoles(): void
    {
        $rbac = Ork3::$Lib->rbacservice;
        [$actor, $token] = $this->rbac->seedPlayer('keeper', true, self::PARK);
        $this->rbac->assignRole($actor, $this->rbac->seedRoleWith(['kingdom.auth.manage'], 'kingdom'), ['kingdom_id' => self::KINGDOM]);
        $who = $this->rbac->seedUnprivilegedPlayer('helper', self::PARK);
        $this->rbac->assignRole($who, $this->roleId('attendance_clerk'), ['kingdom_id' => self::KINGDOM]);
        $this->direct($who, self::KINGDOM, 0, 'edit');

        self::assertTrue($rbac->may_assign_roles($actor, 'kingdom', self::KINGDOM, self::KINGDOM));
        self::assertSame(['role' => true, 'office' => false, 'direct' => true], $rbac->removable_kinds($actor, 'kingdom', self::KINGDOM, self::KINGDOM));
        $r = $rbac->RemoveAccess(['Token' => $token, 'MundaneId' => $who, 'ScopeType' => 'kingdom', 'ScopeId' => self::KINGDOM]);
        self::assertSame(0, $this->code($r), json_encode($r));
        self::assertSame([], $this->shown('kingdom', self::KINGDOM, $who));
    }

    public function testASeatInAnotherKingdomsOfficeIsListedAndCanBeRemoved(): void
    {
        [, $token] = $this->admin();
        $rbac = Ork3::$Lib->rbacservice;
        $clerk = $this->roleId('attendance_clerk');
        $office = $this->supportingOffice($clerk);
        $who = $this->rbac->seedUnprivilegedPlayer('left', self::PARK);
        self::assertSame(0, $this->code((new OfficerPosition())->SetOccupant([
            'Token' => $token, 'KingdomId' => self::KINGDOM, 'ParkId' => self::PARK, 'PositionId' => $office, 'MundaneId' => $who,
        ])));
        $this->pdo->exec('UPDATE ork_officer_position SET kingdom_id = 999983 WHERE position_id = ' . $office);
        try {
            foreach (['park' => self::PARK, 'kingdom' => self::KINGDOM] as $type => $id) {
                self::assertSame(['park:office:Scribe'], $this->shown($type, $id, $who));
            }
            $r = $rbac->RemoveAccess(['Token' => $token, 'MundaneId' => $who, 'ScopeType' => 'park', 'ScopeId' => self::PARK]);
            self::assertSame(0, $this->code($r), json_encode($r));
            self::assertSame([], $this->shown('park', self::PARK, $who));
            self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM ork_user_role WHERE mundane_id = $who")->fetchColumn());
        } finally {
            $this->pdo->exec('UPDATE ork_officer_position SET kingdom_id = ' . self::KINGDOM . ' WHERE position_id = ' . $office);
        }
    }

    public function testEditAccessCannotTakeAnOfficeOrAnAccountThatGivesMore(): void
    {
        $rbac = Ork3::$Lib->rbacservice;
        $seat = $rbac->office_of_role($this->roleId('prime_minister'))['PositionId'];
        [$edit, $token] = $this->directActor('edit', self::KINGDOM, 0, 'edit');
        $r = (new OfficerPosition())->TransitionOfficer(['Token' => $token, 'KingdomId' => self::KINGDOM, 'PositionId' => $seat, 'MundaneId' => $edit]);
        self::assertNotSame(0, $this->code($r));
        self::assertSame(0, $this->crownHolder('kingdom', self::KINGDOM, $seat));
        unset($_SESSION['is_authorized_mundane_id']);

        // A kingdom officer who plays at the park, and someone who only has that park.
        $gmr = $this->rbac->seedUnprivilegedPlayer('gmr', self::PARK);
        $this->rbac->assignRole($gmr, $this->roleId('gmr'), ['kingdom_id' => self::KINGDOM]);
        $member = $this->rbac->seedUnprivilegedPlayer('member', self::PARK);
        foreach (['edit', 'create'] as $level) {
            unset($_SESSION['is_authorized_mundane_id']);
            [$park, $token] = $this->directActor('park' . $level, 0, self::PARK, $level);
            self::assertTrue(AccountRecovery::mayIssue($park, $member));
            self::assertFalse(AccountRecovery::mayIssue($park, $gmr));
            $r = (new Player())->MergePlayer(['Token' => $token, 'FromMundaneId' => $gmr, 'ToMundaneId' => $park]);
            self::assertSame(5, $this->code($r), json_encode($r));
        }
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM ork_mundane WHERE mundane_id = $gmr")->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM ork_user_role WHERE mundane_id = $gmr")->fetchColumn());
        // Nor may someone who can only edit at the park take its own full-access holder's account.
        $sheriff = $this->rbac->seedUnprivilegedPlayer('sheriff', self::PARK);
        $this->direct($sheriff, 0, self::PARK, 'create');
        self::assertFalse(AccountRecovery::mayIssue($this->directActor('low', 0, self::PARK, 'edit')[0], $sheriff));
        // With nothing beyond them, the merge still works.
        $r = (new Player())->MergePlayer(['Token' => $token, 'FromMundaneId' => $member, 'ToMundaneId' => $park]);
        self::assertSame(0, $this->code($r), json_encode($r));
    }

    public function testMergeAndRecoveryAlsoRespectEventsAndUnitsButNotExpiredRoles(): void
    {
        [$park, $token] = $this->directActor('parkfull', 0, self::PARK, 'create');
        $clerk = $this->roleId('attendance_clerk');
        $member = $this->rbac->seedUnprivilegedPlayer('runner', self::PARK);
        $row = $this->rbac->assignRole($member, $clerk, ['kingdom_id' => self::KINGDOM]);
        self::assertFalse(AccountRecovery::mayIssue($park, $member));
        $this->pdo->exec("UPDATE ork_user_role SET expires_at = '2020-01-01' WHERE user_role_id = $row");
        self::assertTrue(AccountRecovery::mayIssue($park, $member), 'an expired role gives nothing away');

        $event = 101914;
        $unit = 101915;
        $clean = static fn (PDO $pdo) => $pdo->exec("DELETE FROM ork_event WHERE event_id = $event") . $pdo->exec("DELETE FROM ork_unit WHERE unit_id = $unit") . $pdo->exec("DELETE FROM ork_unit_mundane WHERE unit_id = $unit");
        $clean($this->pdo);
        try {
            $this->pdo->exec("INSERT INTO ork_event (event_id, kingdom_id, park_id, mundane_id, name) VALUES ($event, " . self::KINGDOM . ', 0, 0, "zzroster")');
            $this->pdo->exec("INSERT INTO ork_unit (unit_id, name) VALUES ($unit, 'zzroster')");
            $refused = function (string $why) use ($park, $token, $member): void {
                self::assertFalse(AccountRecovery::mayIssue($park, $member), $why);
                $r = (new Player())->MergePlayer(['Token' => $token, 'FromMundaneId' => $member, 'ToMundaneId' => $park]);
                self::assertSame(5, $this->code($r), $why . json_encode($r));
                self::assertStringContainsString('cannot give out', $r['Error']);
            };
            // A unit whose members play at the officer's park is theirs to look after.
            $this->pdo->exec("INSERT INTO ork_unit_mundane (unit_id, mundane_id, role, active) VALUES ($unit, $member, 'member', 'Active')");
            $grant = $this->rbac->grantLegacyAuthorization($member, ['unit_id' => $unit], 'create');
            self::assertTrue(AccountRecovery::mayIssue($park, $member));
            $this->pdo->exec("DELETE FROM ork_unit_mundane WHERE unit_id = $unit");
            $this->pdo->exec("DELETE FROM ork_authorization WHERE authorization_id = $grant");
            foreach (['event_id' => $event, 'unit_id' => $unit] as $column => $id) {
                $grant = $this->rbac->grantLegacyAuthorization($member, [$column => $id], 'create');
                $refused($column);
                $this->pdo->exec("UPDATE ork_authorization SET $column = 999999983 WHERE authorization_id = $grant");
                self::assertTrue(AccountRecovery::mayIssue($park, $member), 'a grant on something deleted blocks nobody');
            }
            $this->pdo->exec("UPDATE ork_event SET mundane_id = $member WHERE event_id = $event");
            $refused('the owner of a kingdom event');
            // An event of the officer's own park is theirs to hand over.
            $this->pdo->exec("UPDATE ork_event SET kingdom_id = 0, park_id = " . self::PARK . " WHERE event_id = $event");
            self::assertTrue(AccountRecovery::mayIssue($park, $member));
        } finally {
            $clean($this->pdo);
        }
    }

    /** @return int UpdatePlayer's status for $by changing $fields of $who */
    private function edit(int $by, int $who, array $fields): int
    {
        $token = (string) $this->pdo->query("SELECT token FROM ork_mundane WHERE mundane_id = $by")->fetchColumn();
        unset($_SESSION['is_authorized_mundane_id']);
        return $this->code((new Player())->UpdatePlayer($fields + [
            'Token' => $token, 'MundaneId' => $who, 'UserName' => null, 'Email' => null, 'Password' => null, 'Active' => null,
        ]));
    }

    private function passwordOf(int $who): string
    {
        return (string) $this->pdo->query("SELECT password_salt FROM ork_mundane WHERE mundane_id = $who")->fetchColumn();
    }

    public function testAPasswordCanOnlyBeSetBySomeoneWithAtLeastThePlayersAccess(): void
    {
        $actor = function (string $name, int $kingdomId, int $parkId): int {
            return $this->directActor($name, $kingdomId, $parkId, 'create')[0];
        };
        $park = $actor('pwpark', 0, self::PARK);
        $kingdom = $actor('pwking', self::KINGDOM, 0);
        [$admin] = $this->admin();
        [$member] = $this->rbac->seedPlayer('pwmember', true, self::PARK);
        $sheriff = $this->rbac->seedUnprivilegedPlayer('pwsheriff', self::PARK);
        $this->direct($sheriff, 0, self::PARK, 'create');
        [$crown] = $this->rbac->seedPlayer('pwcrown', true, self::PARK);
        $this->rbac->assignRole($crown, $this->roleId('monarch'), ['kingdom_id' => self::KINGDOM]);
        $ork = $this->rbac->seedUnprivilegedPlayer('pwork', self::PARK);
        $this->direct($ork, 0, 0, 'admin');

        $allowed = [
            [$park, $member, true], [$park, $sheriff, true], [$park, $crown, false], [$park, $ork, false],
            [$kingdom, $sheriff, true], [$kingdom, $crown, true], [$kingdom, $ork, false],
            [$admin, $crown, true], [$admin, $ork, true],
            [$member, $member, true], [$crown, $crown, true],
        ];
        foreach ($allowed as $i => [$by, $who, $ok]) {
            $before = $this->passwordOf($who);
            self::assertSame($ok ? 0 : 5, $this->edit($by, $who, ['Password' => 'zzroster-pw-' . $i]), "password case $i");
            self::assertSame($ok, $before !== $this->passwordOf($who), "stored password, case $i");
        }

        // The username and email are ways in as well, but resending them unchanged is not a change.
        $row = $this->pdo->query("SELECT username, email FROM ork_mundane WHERE mundane_id = $crown")->fetch(PDO::FETCH_ASSOC);
        self::assertSame(5, $this->edit($park, $crown, ['UserName' => 'zzrostertaken']));
        self::assertSame(5, $this->edit($park, $crown, ['Email' => 'zzroster@example.com']));
        self::assertSame(0, $this->edit($park, $crown, ['UserName' => $row['username'], 'Email' => $row['email'], 'Persona' => 'zzroster Renamed']));
        self::assertSame(
            ['username' => $row['username'], 'email' => $row['email'], 'persona' => 'zzroster Renamed'],
            $this->pdo->query("SELECT username, email, persona FROM ork_mundane WHERE mundane_id = $crown")->fetch(PDO::FETCH_ASSOC)
        );
    }

    public function testASecondCrownOfficeIsNoticed(): void
    {
        [, $token] = $this->admin();
        $rbac = Ork3::$Lib->rbacservice;
        $who = $this->rbac->seedUnprivilegedPlayer('two', self::PARK);
        self::assertSame(0, $this->code($rbac->GrantRole(['Token' => $token, 'KingdomId' => self::KINGDOM, 'RoleId' => $this->roleId('monarch'), 'MundaneId' => $who, 'ScopeType' => 'kingdom', 'ScopeId' => self::KINGDOM])));
        $pm = $rbac->office_of_role($this->roleId('prime_minister'));
        self::assertTrue($pm['Crown']);
        self::assertSame(['Monarch'], $rbac->other_crown_offices($who, $pm['PositionId'], 'kingdom', self::KINGDOM));
        self::assertSame([], $rbac->other_crown_offices($who, $pm['PositionId'], 'park', self::PARK));
        self::assertSame([], $rbac->other_crown_offices($who, $rbac->office_of_role($this->roleId('monarch'))['PositionId'], 'kingdom', self::KINGDOM));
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
