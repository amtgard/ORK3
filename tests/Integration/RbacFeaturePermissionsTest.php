<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The survey, Legend, Scrollery and account recovery permissions: each opens its feature
 * for someone holding only a role, at that role's scope, and nothing wider.
 */
final class RbacFeaturePermissionsTest extends TestCase
{
    private const MARKER = 'zzfeatperm';
    private const KINGDOM = 101911;
    private const OTHER_KINGDOM = 101912;
    private const PARK = 101913;
    private const OTHER_PARK = 101914;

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
        foreach ([self::KINGDOM => self::PARK, self::OTHER_KINGDOM => self::OTHER_PARK] as $kid => $pid) {
            $this->pdo->exec("INSERT INTO ork_kingdom (kingdom_id, name, abbreviation, parent_kingdom_id, active)
                              VALUES ($kid, '" . self::MARKER . "_$kid', 'ZZF', 0, 'Active')");
            $this->pdo->exec(
                "INSERT INTO ork_park (park_id, kingdom_id, name, abbreviation, url, address, city, province, postal_code,
                                       google_geocode, latitude, longitude, location, map_url, description, directions)
                 VALUES ($pid, $kid, '" . self::MARKER . "_park$pid', 'ZZF', '', '', '', '', '', '', 0, 0, '', '', '', '')"
            );
        }
        Legend::clearMemo();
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
        $kids = self::KINGDOM . ',' . self::OTHER_KINGDOM;
        $this->pdo->exec("DELETE r FROM ork_survey_response r JOIN ork_survey s USING (survey_id) WHERE s.title LIKE '" . self::MARKER . "%'");
        $this->pdo->exec("DELETE FROM ork_survey WHERE title LIKE '" . self::MARKER . "%'");
        foreach (['officer', 'park', 'kingdom'] as $t) {
            $this->pdo->exec("DELETE FROM ork_$t WHERE kingdom_id IN ($kids)");
        }
    }

    private function holder(string $key, array $scope): int
    {
        static $n = 0;
        $id = $this->rbac->seedUnprivilegedPlayer('holder' . ++$n);
        $type = isset($scope['kingdom_id']) ? 'kingdom' : (isset($scope['park_id']) ? 'park' : 'global');
        $this->rbac->assignRole($id, $this->rbac->seedRoleWith($key, $type), $scope);

        return $id;
    }

    /** @return array<string, mixed> a raw ork_survey row */
    private function survey(string $scopeType, int $scopeId, string $status = 'open'): array
    {
        $this->pdo->prepare('INSERT INTO ork_survey (scope_type, scope_id, title, status, created_by, created_at, updated_at, slug)
                             VALUES (?, ?, ?, ?, 1, NOW(), NOW(), ?)')
            ->execute([$scopeType, $scopeId, self::MARKER . " $scopeType $status", $status, bin2hex(random_bytes(5))]);

        return (new Survey())->getRow((int) $this->pdo->lastInsertId());
    }

    public function testKingdomSurveyManagerRunsTheKingdomAndItsParks(): void
    {
        $uid = $this->holder('kingdom.survey.manage', ['kingdom_id' => self::KINGDOM]);
        $s = new Survey();
        self::assertTrue($s->canCreate($uid, 'kingdom', self::KINGDOM));
        self::assertTrue($s->canCreate($uid, 'park', self::PARK));
        self::assertFalse($s->canCreate($uid, 'kingdom', self::OTHER_KINGDOM));
        self::assertFalse($s->canCreate($uid, 'park', self::OTHER_PARK));
        self::assertFalse($s->canCreate($uid, 'ork', 0));
        $scopes = array_map(fn ($x) => $x['scope_type'] . $x['scope_id'], $s->manageableScopes($uid));
        self::assertSame(['kingdom' . self::KINGDOM, 'park' . self::PARK], $scopes);
    }

    public function testParkSurveyManagerIsOfferedTheParksTheRoleReaches(): void
    {
        $s = new Survey();
        foreach ([['park_id' => self::PARK], ['kingdom_id' => self::KINGDOM]] as $scope) {
            $uid = $this->holder('park.survey.manage', $scope);
            self::assertSame([self::PARK], array_column($s->manageableScopes($uid), 'scope_id'));
            self::assertFalse($s->canCreate($uid, 'kingdom', self::KINGDOM));
        }
    }

    public function testAmtgardSurveyManagerRunsOnlyAmtgardWideSurveys(): void
    {
        $uid = $this->holder('global.survey.manage', []);
        $s = new Survey();
        self::assertSame(['ork'], array_column($s->manageableScopes($uid), 'scope_type'));
        self::assertFalse($s->canCreate($uid, 'kingdom', self::KINGDOM));
        $mine = $this->survey('ork', 0, 'draft');
        $theirs = $this->survey('kingdom', self::KINGDOM);
        $ids = array_map('intval', array_column($s->listManageable($uid), 'survey_id'));
        self::assertContains((int) $mine['survey_id'], $ids);
        self::assertNotContains((int) $theirs['survey_id'], $ids);
    }

    public function testResultsOnlyViewerGetsChartsAndNothingElse(): void
    {
        $uid = $this->holder('kingdom.survey.results.view', ['kingdom_id' => self::KINGDOM]);
        $s = new Survey();
        $open = $this->survey('kingdom', self::KINGDOM);
        $draft = $this->survey('kingdom', self::KINGDOM, 'draft');
        $park = $this->survey('park', self::PARK);
        $foreign = $this->survey('kingdom', self::OTHER_KINGDOM);

        foreach ([$open, $park] as $row) {
            self::assertFalse($s->canManage($uid, $row));
            self::assertSame('shared', $s->resultsAccess($uid, $row, null)['level']);
            self::assertTrue($s->resultsAccess($uid, $row, null)['lens']['shared']);
        }
        // Still open and shared only after close: new responses show in steps of
        // MIN_CELL, so a reload never singles out the newest one.
        $lens = $s->resultsAccess($uid, $open, null)['lens'];
        $sid = (int) $open['survey_id'];
        for ($i = 1; $i <= SurveyReport::MIN_CELL + 1; $i++) {
            $this->pdo->exec("INSERT INTO ork_survey_response (survey_id, consent, submitted_at) VALUES ($sid, 'anonymous', NOW())");
            $seen = (new SurveyReport())->sharedResults($sid, [], $lens)['summary']['responses'];
            self::assertSame($i < SurveyReport::MIN_CELL ? 0 : SurveyReport::MIN_CELL, (int) $seen, "after $i responses");
        }
        self::assertNull($s->resultsAccess($uid, $foreign, null));
        self::assertNull($s->resultsAccess($uid, $draft, null));
        self::assertSame([], $s->manageableScopes($uid));

        $list = $s->listForScope($uid, 'kingdom', self::KINGDOM)['Rows'];
        $ids = array_map('intval', array_column($list['kingdom'], 'survey_id'));
        self::assertSame([(int) $open['survey_id']], $ids, 'a draft is not listed');
        self::assertNotContains((int) $draft['survey_id'], $ids);
        self::assertSame('shared', $list['kingdom'][0]['Access']);
        self::assertTrue($list['kingdom'][0]['CanResults']);
        self::assertNull($list['kingdom'][0]['CreditGrantor'], 'credits are not a results viewer\'s to switch');
    }

    public function testLegendManagerWorksInTheirKingdomButNotOverOfficers(): void
    {
        $uid = $this->holder('kingdom.legend.manage', ['kingdom_id' => self::KINGDOM]);
        $player = $this->rbac->seedUnprivilegedPlayer('player', self::PARK);
        [$foreign] = $this->rbac->seedPlayer('foreign', false, 0, self::OTHER_KINGDOM);
        self::assertTrue(Legend::mayManage($uid, $player));
        self::assertFalse(Legend::mayManage($uid, $foreign));
        self::assertFalse(Legend::mayManage($this->holder('kingdom.legend.manage', ['park_id' => self::PARK]), $player));

        self::assertFalse(Legend::holdsRoleBeyond($uid, $player));
        $this->rbac->grantLegacyAuthorization($player, ['park_id' => self::PARK]);
        self::assertTrue(Legend::holdsRoleBeyond($uid, $player), 'converting would strip an office they cannot vacate');
    }

    public function testScrollIssuerIssuesAtTheirScopeAndIsOfferedTheDoor(): void
    {
        $uid = $this->holder('park.scroll.issue', ['park_id' => self::PARK]);
        self::assertTrue(Scroll::MayIssueFor($uid, 'park', self::PARK));
        self::assertFalse(Scroll::MayIssueFor($uid, 'park', self::OTHER_PARK));
        self::assertFalse(Scroll::MayIssueFor($uid, 'kingdom', self::KINGDOM));
        $award = ['MundaneId' => 1, 'ParkId' => self::PARK, 'KingdomId' => self::KINGDOM, 'Revoked' => 0];
        self::assertTrue(Scroll::PrintPermission($award, $uid)['Allowed']);
        self::assertFalse(Scroll::PrintPermission(['ParkId' => self::OTHER_PARK] + $award, $uid)['Allowed']);
        $doors = array_map(fn ($x) => $x['Type'] . $x['Id'], (new ScrollQuery())->IssuableScopes($uid));
        self::assertSame(['park' . self::PARK], $doors);
    }

    public function testRecoveryIssuerCannotTakeOverAnAccountWithAuthority(): void
    {
        $uid = $this->holder('player.recovery.issue', ['park_id' => self::PARK]);
        $player = $this->rbac->seedUnprivilegedPlayer('locked', self::PARK);
        $elsewhere = $this->rbac->seedUnprivilegedPlayer('elsewhere', self::OTHER_PARK);
        self::assertTrue(AccountRecovery::mayIssue($uid, $player));
        self::assertFalse(AccountRecovery::mayIssue($uid, $elsewhere));

        $officer = $this->rbac->seedUnprivilegedPlayer('officer', self::PARK);
        $this->rbac->assignRole($officer, $this->rbac->seedRoleWith('park.officer.set'), ['park_id' => self::PARK]);
        self::assertFalse(AccountRecovery::mayIssue($uid, $officer), 'a role holder');

        $seated = $this->rbac->seedUnprivilegedPlayer('seated', self::PARK);
        $this->pdo->exec('INSERT INTO ork_officer (kingdom_id, park_id, mundane_id, role, system, authorization_id, modified)
                          VALUES (' . self::KINGDOM . ', ' . self::PARK . ", $seated, 'regent', 0, 0, NOW())");
        self::assertFalse(AccountRecovery::mayIssue($uid, $seated), 'a seated officer');
    }

    public function testAnInstallationRoleHoldersAccountNeedsAnOrkAdmin(): void
    {
        $officer = $this->rbac->seedUnprivilegedPlayer('parkofficer', self::PARK);
        $this->rbac->grantLegacyAuthorization($officer, ['park_id' => self::PARK]);
        $operator = $this->rbac->seedUnprivilegedPlayer('operator', self::PARK);
        self::assertTrue(AccountRecovery::mayIssue($officer, $operator));
        $this->rbac->assignRole($operator, $this->rbac->seedRoleWith('global.health.view', 'global'), []);
        self::assertFalse(AccountRecovery::mayIssue($officer, $operator));
    }

    public function testDefaultRolesHoldTheNewPermissions(): void
    {
        $rows = $this->pdo->query("SELECT p.`key`, GROUP_CONCAT(r.name ORDER BY r.name) AS roles
             FROM ork_permission p JOIN ork_role_permission rp USING (permission_id) JOIN ork_role r USING (role_id)
             WHERE r.kingdom_id = 0 AND r.is_system = 1
               AND (p.`key` LIKE '%.survey.%' OR p.`key` LIKE '%.scroll.issue' OR p.`key` IN ('kingdom.legend.manage', 'player.recovery.issue'))
             GROUP BY p.`key` ORDER BY p.`key`")->fetchAll(PDO::FETCH_KEY_PAIR);
        $crown = 'monarch,prime_minister,regent';
        self::assertSame([
            'global.survey.manage' => 'ork_admin',
            'kingdom.legend.manage' => $crown,
            'kingdom.scroll.issue' => 'award_manager,' . $crown,
            'kingdom.survey.manage' => $crown,
            'kingdom.survey.results.view' => $crown,
            'park.scroll.issue' => 'award_manager,' . $crown,
            'park.survey.manage' => $crown,
            'park.survey.results.view' => $crown,
            'player.recovery.issue' => $crown,
        ], $rows);
    }
}
