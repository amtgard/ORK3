<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP access: scope ladder, manager/member roles, the per-kingdom enable flag
 * and memberships. Org tree: kingdom K, principality P (parent K), park X in
 * P, park Y in K.
 */
final class ImpAccessTest extends TestCase
{
    use ImpOrgFixture;

    private ImpAccess $access;

    private int $k = 0;

    private int $pr = 0;

    private int $x = 0;

    private int $y = 0;

    /** Officer of park Y with a member grant at [K,0]. */
    private int $u = 0;

    /** Kingdom officer of K. */
    private int $kOfficer = 0;

    /** No authority anywhere. */
    private int $nobody = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->access = new ImpAccess();

        $this->k = $this->kingdom('impK');
        $this->pr = $this->kingdom('impP', $this->k);
        $this->x = $this->park($this->pr, 'impX');
        $this->y = $this->park($this->k, 'impY');

        $this->u = $this->player('impU', $this->y, $this->k);
        $this->officer($this->u, AUTH_PARK, $this->y, AUTH_CREATE);
        $this->kOfficer = $this->player('impKO', $this->y, $this->k);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $this->nobody = $this->player('impN', $this->y, $this->k);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ([$this->u, $this->kOfficer, $this->nobody] as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND entity_id = " . (int) $id);
            }
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::setEnabled' AND entity_id IN (" . (int) $this->k . ',' . (int) $this->pr . ')');
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    public function test_ancestors_climb_park_principality_kingdom_amtgard(): void
    {
        $this->assertSame(
            [[$this->pr, $this->x], [$this->pr, 0], [$this->k, 0], [0, 0]],
            $this->access->ancestors($this->pr, $this->x)
        );
        $this->assertSame([[$this->k, $this->y], [$this->k, 0], [0, 0]], $this->access->ancestors($this->k, $this->y));
        $this->assertSame([[0, 0]], $this->access->ancestors(0, 0));
    }

    public function test_parent_rung(): void
    {
        $this->assertSame([$this->pr, 0], $this->access->parentRung($this->pr, $this->x));
        $this->assertSame([$this->k, 0], $this->access->parentRung($this->pr, 0));
        $this->assertSame([0, 0], $this->access->parentRung($this->k, 0));
        $this->assertNull($this->access->parentRung(0, 0));
    }

    public function test_resolve_scope(): void
    {
        $park = $this->access->resolveScope('p' . $this->x);
        $this->assertSame($this->pr, $park['kingdom_id']);
        $this->assertSame($this->x, $park['park_id']);
        $this->assertSame('p' . $this->x, $park['token']);
        $this->assertStringContainsString('impX', $park['name']);

        $kingdom = $this->access->resolveScope('k' . $this->k);
        $this->assertSame(['kingdom_id' => $this->k, 'park_id' => 0], array_intersect_key($kingdom, ['kingdom_id' => 1, 'park_id' => 1]));

        $this->assertSame(['kingdom_id' => 0, 'park_id' => 0, 'name' => 'Amtgard', 'token' => 'a'], $this->access->resolveScope('a'));
        $this->assertNull($this->access->resolveScope('p999999999'));
        $this->assertNull($this->access->resolveScope('k999999999'));
        $this->assertNull($this->access->resolveScope('zz'));
    }

    public function test_officer_is_manager_member_is_not(): void
    {
        $this->impGrantMember($this->k, 0, $this->u);

        $this->assertSame('manager', $this->access->roleFor($this->u, $this->k, $this->y));
        $this->assertSame('member', $this->access->roleFor($this->u, $this->k, 0));
        $this->assertFalse($this->access->isManager($this->u, $this->k, 0));
        $this->assertNull($this->access->roleFor($this->nobody, $this->k, 0));

        $this->impEnable($this->k);
        $byToken = [];
        foreach ($this->access->myScopes($this->u) as $s) {
            $byToken[$s['token']] = $s['role'];
        }
        $this->assertSame('manager', $byToken['p' . $this->y] ?? null);
        $this->assertSame('member', $byToken['k' . $this->k] ?? null);
    }

    public function test_disabled_kingdom_hides_scopes(): void
    {
        $this->impGrantMember($this->k, 0, $this->u);
        $kTree = static fn (array $scopes, array $ks): array => array_values(array_filter(
            $scopes,
            static fn (array $s): bool => in_array($s['kingdom_id'], $ks, true)
        ));
        $this->assertSame([], $kTree($this->access->myScopes($this->u), [$this->k, $this->pr]));

        // Control: the same user does see the K tree once K is enabled.
        $this->impEnable($this->k);
        $this->assertCount(2, $kTree($this->access->myScopes($this->u), [$this->k, $this->pr]));
    }

    public function test_is_enabled_park_uses_kingdom_principality_uses_own(): void
    {
        $this->assertFalse($this->access->isEnabled($this->k, $this->y));
        $this->impEnable($this->k);
        $this->assertTrue($this->access->isEnabled($this->k, 0));
        $this->assertTrue($this->access->isEnabled($this->k, $this->y));
        $this->assertFalse($this->access->isEnabled($this->pr, 0), 'principality uses its own row');
        $this->assertFalse($this->access->isEnabled($this->pr, $this->x));
    }

    public function test_set_enabled_requires_kingdom_manager(): void
    {
        $this->access->setActor($this->u);
        $this->assertSame(3, $this->access->setEnabled($this->k, true)['Status']);

        $this->access->setActor($this->kOfficer);
        $this->assertSame(0, $this->access->setEnabled($this->k, true)['Status']);
        $this->assertTrue($this->access->isEnabled($this->k, 0));
        $this->assertSame(0, $this->access->setEnabled($this->k, false)['Status']);
        $this->assertFalse($this->access->isEnabled($this->k, 0));
    }

    /**
     * The enable switch: managers of [k,0] (and so ORK admins) may toggle IMP
     * for that kingdom or principality even while it is off. Park scopes never
     * toggle; parks follow their kingdom.
     */
    public function test_can_toggle_is_kingdom_level_managers_only(): void
    {
        $this->assertFalse($this->access->isEnabled($this->k, 0), 'precondition: K is off');
        $this->assertTrue($this->access->canToggle($this->kOfficer, $this->k, 0));
        $this->assertTrue($this->access->canToggle($this->kOfficer, $this->pr, 0), 'kingdom officer manages its principality');
        $this->assertFalse($this->access->canToggle($this->kOfficer, $this->k, $this->y), 'park scope');
        $this->assertFalse($this->access->canToggle($this->u, $this->k, 0), 'park officer of Y');
        $this->assertFalse($this->access->canToggle($this->u, $this->k, $this->y), 'park scope, park officer');
        $this->assertFalse($this->access->canToggle($this->nobody, $this->k, 0));
        $this->assertFalse($this->access->canToggle(0, $this->k, 0));
        $this->assertFalse($this->access->canToggle($this->kOfficer, 0, 0), 'Amtgard: ORK admins only');
    }

    public function test_grant_requires_manager(): void
    {
        $this->access->setActor($this->nobody);
        $r = $this->access->grant($this->k, 0, $this->u);
        $this->assertSame(3, $r['Status']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_member WHERE mundane_id = ' . $this->u));
    }

    public function test_grant_members_revoke(): void
    {
        $this->access->setActor($this->kOfficer);
        // A disabled scope takes no membership changes, except from an ORK admin.
        $this->assertSame(3, $this->access->grant($this->k, 0, $this->nobody)['Status'], 'IMP is off for K');
        $this->assertSame([], $this->access->members($this->k, 0), 'no members yet (the toggler may look)');
        $this->impEnable($this->k);
        $this->assertSame(0, $this->access->grant($this->k, 0, $this->nobody)['Status']);
        $this->assertSame(0, $this->access->grant($this->k, 0, $this->nobody)['Status'], 'regrant is idempotent');

        $members = $this->access->members($this->k, 0);
        $this->assertCount(1, $members);
        $this->assertSame($this->nobody, (int) $members[0]['mundane_id']);
        $this->assertSame('T11SHARE impN', $members[0]['persona']);
        $this->assertSame('T11SHARE impKO', $members[0]['granted_by_persona']);
        $this->assertNotEmpty($members[0]['granted_at']);
        $this->assertSame('member', $this->access->roleFor($this->nobody, $this->k, 0));

        $this->assertSame(1, $this->access->grant($this->k, 0, 999999999)['Status'], 'unknown player');

        $this->assertSame(1, (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::grant' AND entity_id = " . $this->nobody
            . ' AND by_whom_id = ' . $this->kOfficer
        ), 'one audited grant');

        // Members are for managers: a plain member reads nothing.
        $this->access->setActor($this->nobody);
        $this->assertSame([], $this->access->members($this->k, 0));
        $this->access->setActor($this->kOfficer);

        $this->assertSame(0, $this->access->revoke($this->k, 0, $this->nobody)['Status']);
        $this->assertSame([], $this->access->members($this->k, 0));
        $this->assertNull($this->access->roleFor($this->nobody, $this->k, 0));
    }

    public function test_admin_changes_members_of_a_disabled_scope(): void
    {
        $admin = $this->player('impAdm', $this->y, $this->k);
        $this->officer($admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->access->setActor($admin);
        $this->assertSame(0, $this->access->grant($this->k, 0, $this->nobody)['Status']);
        $this->assertCount(1, $this->access->members($this->k, 0));
        $this->assertSame(0, $this->access->revoke($this->k, 0, $this->nobody)['Status']);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id = " . $admin);
    }

    /**
     * The one scope gate both controllers use (DR21): role, enable switch, the
     * disabled-scope exceptions and manager-only needs.
     */
    public function test_check_scope_gate(): void
    {
        $this->impEnable($this->k);
        $d = $this->kingdom('impD');
        $dPark = $this->park($d, 'impDP');
        $this->impEnable($d);
        $member = $this->nobody;
        $this->impGrantMember($this->k, 0, $member);
        $admin = $this->player('impAdm2', $this->y, $this->k);
        $this->officer($admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $st = fn (int $uid, string $token, string $need): int => (int) $this->access->checkScope($uid, $token, $need)['Status'];

        // Unknown token or need: 1.
        $this->assertSame(1, $st($this->kOfficer, 'x9', 'view'));
        $this->assertSame(1, $st($this->kOfficer, '', 'view'));
        $this->assertSame(1, $st($this->kOfficer, 'k999999999', 'view'));
        $this->assertSame(1, $st($this->kOfficer, 'k' . $this->k, 'everything'));

        // Own scope: allowed, with the scope, role and flags.
        $ok = $this->access->checkScope($this->kOfficer, 'k' . $this->k, ImpAccess::NEED_MANAGE);
        $this->assertSame(0, $ok['Status']);
        $this->assertSame(['manager', true, false], [$ok['Role'], $ok['Enabled'], $ok['IsAdmin']]);
        $this->assertSame([$this->k, 0, 'k' . $this->k, true, 'manager'], [
            $ok['Scope']['kingdom_id'], $ok['Scope']['park_id'], $ok['Scope']['token'], $ok['Scope']['enabled'], $ok['Scope']['role'],
        ]);
        $this->assertSame(0, $st($this->kOfficer, 'p' . $this->y, 'view'), 'a kingdom officer reaches its parks');

        // Another kingdom, or its park: 3.
        $this->assertSame(3, $st($this->kOfficer, 'k' . $d, 'view'));
        $this->assertSame(3, $st($this->kOfficer, 'p' . $dPark, 'view'));
        $this->assertSame(3, $st($this->u, 'k' . $d, 'view'));
        $this->assertSame(3, $st($this->nobody, 'a', 'view'), 'Amtgard: no role');

        // A park in a disabled kingdom-level scope: 3 for every use by its officer.
        $pOfficer = $this->player('impPO2', $this->x, $this->pr);
        $this->officer($pOfficer, AUTH_PARK, $this->x, AUTH_CREATE);
        foreach (self::NEEDS as $need) {
            $this->assertSame(3, $st($pOfficer, 'p' . $this->x, $need), "park officer, disabled principality, {$need}");
        }

        // A member on a manager action: 3; viewing: 0.
        $this->assertSame(0, $st($member, 'k' . $this->k, 'view'));
        foreach (['manage', 'access-page', 'membership', 'toggle'] as $need) {
            $this->assertSame(3, $st($member, 'k' . $this->k, $need), "member, {$need}");
        }

        // The disabled principality P: its toggler (the K officer) opens only the access page and the switch.
        $this->assertSame(3, $st($this->kOfficer, 'k' . $this->pr, 'view'));
        $this->assertSame(3, $st($this->kOfficer, 'k' . $this->pr, 'manage'));
        $this->assertSame(3, $st($this->kOfficer, 'k' . $this->pr, 'membership'));
        $this->assertSame(0, $st($this->kOfficer, 'k' . $this->pr, 'access-page'));
        $this->assertSame(0, $st($this->kOfficer, 'k' . $this->pr, 'toggle'));
        // ...and nothing at its parks, where there is no switch.
        $this->assertSame(3, $st($this->kOfficer, 'p' . $this->x, 'access-page'));

        // An ORK admin: members, access page and switch of a disabled scope, but not its library.
        $this->assertSame(3, $st($admin, 'k' . $this->pr, 'view'));
        $this->assertSame(3, $st($admin, 'k' . $this->pr, 'manage'));
        $this->assertSame(0, $st($admin, 'k' . $this->pr, 'membership'));
        $this->assertSame(0, $st($admin, 'p' . $this->x, 'membership'));
        $this->assertSame(1, $st($admin, 'k' . $this->pr, 'members'), 'the old need name is gone');
        $this->assertSame(0, $st($admin, 'k' . $this->pr, 'access-page'));
        $this->assertSame(0, $st($admin, 'k' . $this->pr, 'toggle'));
        $this->assertTrue($this->access->checkScope($admin, 'k' . $d, 'view')['IsAdmin']);

        $this->assertSame(1, (int) $this->access->checkScopeAt($this->kOfficer, $this->pr, $this->y, 'view')['Status'], 'park Y is not in P');
        $this->assertSame(0, (int) $this->access->checkScopeAt($this->kOfficer, $this->k, $this->y, 'view')['Status']);
    }

    private const NEEDS = ['view', 'manage', 'access-page', 'membership', 'toggle'];

    /** The gate refusals name the suite ("Marketing tools"), with the same status codes. */
    public function test_gate_texts_say_marketing_tools(): void
    {
        $err = fn (int $uid, string $token, string $need): array => array_intersect_key(
            $this->access->checkScope($uid, $token, $need),
            ['Status' => 1, 'Error' => 1]
        );
        $kName = (string) $this->access->resolveScope('k' . $this->k)['name'];
        $this->assertSame(['Status' => 1, 'Error' => "That group's Marketing tools could not be found."], $err($this->kOfficer, 'k999999999', 'view'));
        $this->assertSame(
            ['Status' => 1, 'Error' => "That group's Marketing tools could not be found."],
            array_intersect_key($this->access->checkScopeAt($this->kOfficer, $this->pr, $this->y, 'view'), ['Status' => 1, 'Error' => 1])
        );
        $this->assertSame(['Status' => 3, 'Error' => 'You do not have access to the Marketing tools for ' . $kName . '.'], $err($this->nobody, 'k' . $this->k, 'view'));
        $this->assertSame(['Status' => 3, 'Error' => 'Marketing tools are not turned on for ' . $kName . '.'], $err($this->kOfficer, 'k' . $this->k, 'view'));

        $this->access->setActor($this->kOfficer);
        $this->assertSame(['Status' => 3, 'Error' => 'Marketing tools are not turned on here.'], $this->access->grant($this->k, 0, $this->nobody));
        $this->assertSame(['Status' => 3, 'Error' => 'Marketing tools are not turned on here.'], $this->access->revoke($this->k, 0, $this->nobody));
    }

    /** Park transfer (DR15): photos, members and open reports follow the park to its new kingdom. */
    public function test_park_transfer_carries_imp_rows(): void
    {
        $d = $this->kingdom('impTrD');
        $this->impEnable($this->k);
        $this->impEnable($d);
        $this->impGrantMember($this->k, $this->y, $this->nobody);
        $photo = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_photo
            (owner_kingdom_id, owner_park_id, uploader_id, title, description, release_version, credit_required,
             photographer_is_uploader, photographer_credit, attested_at, width, height, file_key, status, created_at, updated_at)
            VALUES (?, ?, ?, 'Transfer', '', 'amr-1.0', 0, 0, 'Lens', NOW(), 10, 10, ?, 'active', NOW(), NOW())");
        $photo->execute([$this->k, $this->y, $this->u, substr(md5(random_bytes(8)), 0, 32)]);
        $photoId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_takedown (imp_photo_id, kind, reason, details, filed_by, filed_at, status)
            VALUES (?, 'request', 'inappropriate', '', ?, NOW(), 'open')")->execute([$photoId, $this->nobody]);
        $dOfficer = $this->player('impTrDO', 0, $d);
        $this->officer($dOfficer, AUTH_KINGDOM, $d, AUTH_CREATE);

        // The real transfer path: Park::TransferPark moves the park, then calls the IMP hook.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "park SET kingdom_id = {$d} WHERE park_id = {$this->y}");
        $this->access->setActor($dOfficer);
        $r = $this->access->onParkTransferred($this->y, $d);
        $this->assertSame([0, 1, 1], [$r['Status'], $r['Photos'], $r['Members']]);

        $this->assertSame((string) $d, (string) $this->scalar('SELECT owner_kingdom_id FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ' . $photoId));
        $this->assertSame('member', $this->access->roleFor($this->nobody, $d, $this->y), 'the member keeps access at the moved park');
        $photos = new ImpPhoto();
        $photos->setActor($this->nobody);
        $this->assertContains($photoId, array_column($photos->search($d, $this->y, [])['Photos'], 'PhotoId'), 'library still shows it');
        $td = new ImpTakedown();
        $td->setActor($dOfficer);
        $this->assertCount(
            1,
            array_filter($td->queue($d, $this->y)['Takedowns'], static fn (array $t): bool => $t['PhotoId'] === $photoId),
            "the open report reaches the new kingdom's park queue"
        );
        $this->assertSame(1, (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::parkTransferred' AND entity_id = " . $this->y
        ));
        $again = $this->access->onParkTransferred($this->y, $d);
        $this->assertSame([0, 0, 0], [$again['Status'], $again['Photos'], $again['Members']], 'idempotent');

        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::parkTransferred' AND entity_id = " . $this->y);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_takedown WHERE imp_photo_id = {$photoId}");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_photo WHERE imp_photo_id = {$photoId}");
    }

    public function test_bind_accepts_plain_and_colon_prefixed_keys(): void
    {
        $probe = new class () {
            use ImpDb;

            public function __construct()
            {
                global $DB;
                $this->db = $DB;
            }

            public function probe(string $sql, array $bind): ?array
            {
                return $this->row($sql, $bind);
            }
        };
        $sql = 'SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid';
        $this->assertSame('T11SHARE impU', $probe->probe($sql, ['mid' => $this->u])['persona'] ?? null);
        $this->assertSame('T11SHARE impU', $probe->probe($sql, [':mid' => $this->u])['persona'] ?? null);
    }

    public function test_kingdom_officer_manages_principality_and_its_parks(): void
    {
        // HasAuthority(AUTH_KINGDOM) walks parent_kingdom_id, and AUTH_PARK
        // climbs to the park's kingdom, so a K officer manages P and P's parks.
        $this->assertTrue($this->access->isManager($this->kOfficer, $this->pr, 0));
        $this->assertTrue($this->access->isManager($this->kOfficer, $this->pr, $this->x));
        $this->assertSame('manager', $this->access->roleFor($this->kOfficer, $this->pr, $this->x));

        // ...and may act there.
        $this->access->setActor($this->kOfficer);
        $this->assertSame(0, $this->access->setEnabled($this->pr, true)['Status']);
        $this->assertSame(0, $this->access->grant($this->pr, $this->x, $this->nobody)['Status']);

        // The reverse does not hold: a principality officer does not manage K.
        $pOfficer = $this->player('impPO', $this->x, $this->pr);
        $this->officer($pOfficer, AUTH_KINGDOM, $this->pr, AUTH_CREATE);
        $this->assertTrue($this->access->isManager($pOfficer, $this->pr, $this->x));
        $this->assertFalse($this->access->isManager($pOfficer, $this->k, 0));
        $this->assertFalse($this->access->isManager($pOfficer, $this->k, $this->y));
    }

    public function test_revoke_requires_manager(): void
    {
        $this->impGrantMember($this->k, 0, $this->u);
        $this->access->setActor($this->nobody);
        $this->assertSame(3, $this->access->revoke($this->k, 0, $this->u)['Status']);
        $this->assertSame(1, (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_member WHERE kingdom_id = ' . $this->k . ' AND park_id = 0 AND mundane_id = ' . $this->u
        ));
    }

    /**
     * DR15 through the real entry points: Park::TransferPark and a kingdom
     * change in Park::SetParkDetails both carry the park's IMP rows along, in
     * one go, rejecting pending shares whose target left the park's ladder.
     */
    public function test_transfer_park_moves_imp_rows_and_drops_off_ladder_shares(): void
    {
        [$admin, $token, $d, $photoId] = $this->transferSetup('impTrA');
        $share = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_share (imp_photo_id, target_kingdom_id, status, requested_by, requested_at)
            VALUES (?, ?, 'pending', ?, NOW())");
        $share->execute([$photoId, $this->k, $this->u]);
        $toK = (int) $this->pdo->lastInsertId();
        $share->execute([$photoId, 0, $this->u]);
        $toAmtgard = (int) $this->pdo->lastInsertId();

        Ork3::$Lib->impaccess->setActor($this->kOfficer);
        $r = Ork3::$Lib->park->TransferPark(['Token' => $token, 'ParkId' => $this->y, 'KingdomId' => $d]);
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        $this->assertSame($this->kOfficer, Ork3::$Lib->impaccess->actor(), 'the shared IMP actor is restored');
        $this->assertSame((string) $d, (string) $this->scalar('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->y));
        $this->assertSame((string) $d, (string) $this->scalar('SELECT owner_kingdom_id FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ' . $photoId));
        $this->assertSame('member', $this->access->roleFor($this->nobody, $d, $this->y));
        $row = fn (int $id): array => array_map('strval', $this->pdo->query('SELECT status, reason, decided_by FROM ' . DB_PREFIX . "imp_share WHERE imp_share_id = {$id}")->fetch(PDO::FETCH_ASSOC));
        $this->assertSame(['status' => 'rejected', 'reason' => 'Park moved', 'decided_by' => (string) $admin], $row($toK), 'K is off the new ladder');
        $this->assertSame('pending', $row($toAmtgard)['status'], 'Amtgard is still on it');

        // The Park audit row carries the IMP result.
        $post = (string) $this->scalar('SELECT post_state FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Park::TransferPark' AND entity_id = {$this->y} ORDER BY danger_audit_id DESC LIMIT 1");
        $this->assertStringContainsString('"imp"', $post);
        $this->assertStringContainsString('"Shares":1', $post);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::parkTransferred' AND entity_id = {$this->y}"));

        $this->transferCleanup($admin, $photoId);
    }

    public function test_set_park_details_kingdom_change_moves_imp_rows(): void
    {
        [$admin, $token, $d, $photoId] = $this->transferSetup('impSpA');
        $r = Ork3::$Lib->park->SetParkDetails([
            'Token' => $token, 'ParkId' => $this->y, 'KingdomId' => $d,
            'Name' => '', 'Abbreviation' => '', 'Active' => '', 'Heraldry' => '',
        ]);
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        $this->assertSame((string) $d, (string) $this->scalar('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->y));
        $this->assertSame((string) $d, (string) $this->scalar('SELECT owner_kingdom_id FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ' . $photoId));
        $this->assertSame((string) $d, (string) $this->scalar('SELECT kingdom_id FROM ' . DB_PREFIX . 'imp_member WHERE park_id = ' . $this->y . ' AND mundane_id = ' . $this->nobody));
        $post = (string) $this->scalar('SELECT post_state FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Park::SetParkDetails' AND entity_id = {$this->y} ORDER BY danger_audit_id DESC LIMIT 1");
        $this->assertStringContainsString('"imp"', $post);

        // Saving again with the same kingdom moves nothing more.
        $again = Ork3::$Lib->park->SetParkDetails([
            'Token' => $token, 'ParkId' => $this->y, 'KingdomId' => $d,
            'Name' => '', 'Abbreviation' => '', 'Active' => '', 'Heraldry' => '',
        ]);
        $this->assertSame(0, (int) $again['Status']);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::parkTransferred' AND entity_id = {$this->y}"));

        $this->transferCleanup($admin, $photoId);
    }

    /** @return array{0:int, 1:string, 2:int, 3:int} admin, session token, target kingdom D, a photo owned by park Y */
    private function transferSetup(string $suffix): array
    {
        $admin = $this->player($suffix, $this->y, $this->k);
        $this->officer($admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $token = md5($suffix . bin2hex(random_bytes(8)));
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires)
            VALUES (?, ?, NOW(), NOW(), NOW() + INTERVAL 1 HOUR)')->execute([$admin, $token]);
        $d = $this->kingdom($suffix . 'D');
        $this->impEnable($this->k);
        $this->impEnable($d);
        $this->impGrantMember($this->k, $this->y, $this->nobody);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_photo
            (owner_kingdom_id, owner_park_id, uploader_id, title, description, release_version, credit_required,
             photographer_is_uploader, photographer_credit, attested_at, width, height, file_key, status, created_at, updated_at)
            VALUES (?, ?, ?, 'Transfer', '', 'amr-1.0', 0, 0, 'Lens', NOW(), 10, 10, ?, 'active', NOW(), NOW())")
            ->execute([$this->k, $this->y, $this->u, md5(random_bytes(8))]);
        return [$admin, $token, $d, (int) $this->pdo->lastInsertId()];
    }

    private function transferCleanup(int $admin, int $photoId): void
    {
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $admin);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE (method_call LIKE 'Park::%' OR method_call LIKE 'Imp::%') AND (by_whom_id = {$admin} OR entity_id = {$this->y})");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_share WHERE imp_photo_id = {$photoId}");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_photo WHERE imp_photo_id = {$photoId}");
    }

    private function impGrantMember(int $k, int $p, int $uid): void
    {
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, \'member\', 0, NOW())');
        $st->execute([$k, $p, $uid]);
    }
}
