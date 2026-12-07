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

        $this->assertSame(0, $this->access->revoke($this->k, 0, $this->nobody)['Status']);
        $this->assertSame([], $this->access->members($this->k, 0));
        $this->assertNull($this->access->roleFor($this->nobody, $this->k, 0));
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
        $this->assertSame(0, $this->access->grant($this->pr, $this->x, $this->nobody)['Status']);
        $this->assertSame(0, $this->access->setEnabled($this->pr, true)['Status']);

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

    private function impGrantMember(int $k, int $p, int $uid): void
    {
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, \'member\', 0, NOW())');
        $st->execute([$k, $p, $uid]);
    }
}
