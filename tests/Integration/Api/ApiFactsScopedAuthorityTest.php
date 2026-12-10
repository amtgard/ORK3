<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ApiFacts::scoped_authority (W-00.2, U-P3-2): Authorization::HasAuthority without the global-admin short-circuit.
 * For every caller who is not a global admin it must give exactly HasAuthority's answer, over every scope type, role,
 * cascade (park -> kingdom, principality -> parent, event -> kingdom/park/owner) and refusal; for a global admin it
 * must give the answer of the same person without the global grant.
 */
final class ApiFactsScopedAuthorityTest extends TestCase
{
    use ApiReleasesConnections;

    private PDO $pdo;
    private ApiFactsFixture $fx;
    private ApiFacts $facts;
    /** @var array<string,int> */
    private array $ids = [];
    /** @var array<string,int> */
    private array $who = [];
    /** @var array<string,int> the all-zero (global) admin authorization row of each admin caller */
    private array $globalRows = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->facts = new ApiFacts();
        $tag = bin2hex(random_bytes(2));
        $k = fn (string $n, int $parent = 0) => $this->fx->insert('kingdom', ['name' => "SA$n$tag", 'abbreviation' => 'SA', 'parent_kingdom_id' => $parent, 'active' => 'Active']);
        $this->ids['kA'] = $k('A');
        $this->ids['kP'] = $k('P', $this->ids['kA']);
        $this->ids['kPP'] = $k('PP', $this->ids['kP']);
        $this->ids['kB'] = $k('B');
        // A corrupt parent cycle: C -> D -> C.
        $this->ids['kC'] = $k('C');
        $this->ids['kD'] = $k('D', $this->ids['kC']);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'kingdom SET parent_kingdom_id = ? WHERE kingdom_id = ?')->execute([$this->ids['kD'], $this->ids['kC']]);
        $park = fn (int $kid, string $n) => $this->fx->insert('park', ['kingdom_id' => $kid, 'name' => "SApark$n$tag", 'abbreviation' => 'SP', 'active' => 'Active']);
        $this->ids['pA'] = $park($this->ids['kA'], 'A');
        $this->ids['pA2'] = $park($this->ids['kA'], 'A2');
        $this->ids['pP'] = $park($this->ids['kP'], 'P');
        $this->ids['pPP'] = $park($this->ids['kPP'], 'PP');
        $this->ids['pB'] = $park($this->ids['kB'], 'B');
        $this->ids['pC'] = $park($this->ids['kC'], 'C');
        $pl = fn () => $this->fx->player(['kingdom_id' => $this->ids['kA'], 'park_id' => $this->ids['pA']]);
        foreach (['owner', 'parkEdit', 'parkCreate', 'parkAdminScoped', 'kingdomEdit', 'kingdomCreate', 'princCreate', 'eventEdit',
            'unitCreate', 'unitEdit', 'none', 'boxed', 'cycleEdit', 'admin', 'adminPark', 'adminScopedOnly'] as $name) {
            $this->who[$name] = $pl();
        }
        $this->fx->updatePlayer($this->who['boxed'], ['penalty_box' => 1]);
        $this->ids['eA'] = $this->fx->insert('event', ['kingdom_id' => $this->ids['kA'], 'park_id' => $this->ids['pA'], 'unit_id' => 0, 'mundane_id' => $this->who['owner'], 'name' => 'SA event']);
        $this->ids['eB'] = $this->fx->insert('event', ['kingdom_id' => $this->ids['kB'], 'park_id' => 0, 'unit_id' => 0, 'mundane_id' => $this->who['owner'], 'name' => 'SA event B']);
        $this->ids['eK'] = $this->fx->insert('event', ['kingdom_id' => $this->ids['kP'], 'park_id' => 0, 'unit_id' => 0, 'mundane_id' => 0, 'name' => 'SA event P']);
        $this->ids['u'] = $this->fx->insert('unit', ['type' => 'Company', 'name' => 'SA unit']);
        $this->ids['u2'] = $this->fx->insert('unit', ['type' => 'Company', 'name' => 'SA unit 2']);
        $g = fn (string $who, array $scope, string $role) => $this->fx->insert('authorization', array_merge(
            ['mundane_id' => $this->who[$who], 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role],
            $scope
        ));
        $g('parkEdit', ['park_id' => $this->ids['pA']], 'edit');
        $g('parkCreate', ['park_id' => $this->ids['pA']], 'create');
        $g('parkAdminScoped', ['park_id' => $this->ids['pP']], 'admin');
        $g('kingdomEdit', ['kingdom_id' => $this->ids['kA']], 'edit');
        $g('kingdomCreate', ['kingdom_id' => $this->ids['kA']], 'create');
        $g('princCreate', ['kingdom_id' => $this->ids['kP']], 'create');
        $g('eventEdit', ['event_id' => $this->ids['eA']], 'edit');
        $g('unitCreate', ['unit_id' => $this->ids['u']], 'create');
        $g('unitEdit', ['unit_id' => $this->ids['u']], 'edit');
        $g('boxed', ['kingdom_id' => $this->ids['kA']], 'create');
        $g('cycleEdit', ['kingdom_id' => $this->ids['kD']], 'edit');
        $this->globalRows['admin'] = $g('admin', [], 'admin');
        $this->globalRows['adminPark'] = $g('adminPark', [], 'admin');
        $g('adminPark', ['park_id' => $this->ids['pA']], 'edit');
        // A scoped admin row only (kingdom B): not a global admin.
        $g('adminScopedOnly', ['kingdom_id' => $this->ids['kB']], 'admin');
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
    }

    /** @return list<array{string,int}> every [type, id] the matrix asks about, plus unknown and invalid ids */
    private function targets(): array
    {
        $t = [];
        foreach (['pA', 'pA2', 'pP', 'pPP', 'pB', 'pC'] as $p) {
            $t[] = ['Park', $this->ids[$p]];
        }
        foreach (['kA', 'kP', 'kPP', 'kB', 'kC', 'kD'] as $k) {
            $t[] = ['Kingdom', $this->ids[$k]];
        }
        foreach (['eA', 'eB', 'eK'] as $e) {
            $t[] = ['Event', $this->ids[$e]];
        }
        $t[] = ['Unit', $this->ids['u']];
        $t[] = ['Unit', $this->ids['u2']];
        foreach (['Park', 'Kingdom', 'Event', 'Unit'] as $type) {
            $t[] = [$type, 2147000000];
            $t[] = [$type, 0];
        }
        $t[] = ['park', $this->ids['pA']]; // HasAuthority is case-sensitive on the type
        $t[] = ['Bogus', $this->ids['pA']];
        return $t;
    }

    public function testMatchesHasAuthorityForEveryCallerWhoIsNotAGlobalAdmin(): void
    {
        $auth = new Authorization();
        $checked = 0;
        foreach ($this->who as $name => $actor) {
            if (in_array($name, ['admin', 'adminPark'], true)) {
                continue;
            }
            foreach ($this->targets() as [$type, $id]) {
                foreach (['edit', 'create', 'admin'] as $role) {
                    $want = (bool) $auth->HasAuthority($actor, $type, $id, $role);
                    $this->assertSame($want, $this->facts->scoped_authority($actor, $type, $id, $role), "$name $type $id $role");
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(500, $checked);
    }

    public function testTheMatrixIsNotTriviallyFalse(): void
    {
        $f = $this->facts;
        $this->assertTrue($f->scoped_authority($this->who['parkEdit'], 'Park', $this->ids['pA'], 'edit'));
        $this->assertFalse($f->scoped_authority($this->who['parkEdit'], 'Park', $this->ids['pA'], 'create'), 'edit is not create');
        $this->assertTrue($f->scoped_authority($this->who['parkCreate'], 'Park', $this->ids['pA'], 'admin'), 'a create row answers every role');
        $this->assertTrue($f->scoped_authority($this->who['kingdomEdit'], 'Park', $this->ids['pA2'], 'edit'), 'park -> kingdom');
        $this->assertTrue($f->scoped_authority($this->who['kingdomCreate'], 'Park', $this->ids['pPP'], 'edit'), 'park -> principality -> principality -> kingdom');
        $this->assertFalse($f->scoped_authority($this->who['princCreate'], 'Kingdom', $this->ids['kA'], 'edit'), 'never upward');
        $this->assertTrue($f->scoped_authority($this->who['owner'], 'Event', $this->ids['eA'], 'edit'), 'event owner');
        $this->assertTrue($f->scoped_authority($this->who['parkEdit'], 'Event', $this->ids['eA'], 'edit'), 'event -> park');
        $this->assertTrue($f->scoped_authority($this->who['princCreate'], 'Event', $this->ids['eK'], 'create'), 'event -> kingdom');
        $this->assertTrue($f->scoped_authority($this->who['unitEdit'], 'Unit', $this->ids['u'], 'edit'));
        $this->assertFalse($f->scoped_authority($this->who['kingdomCreate'], 'Unit', $this->ids['u'], 'edit'), 'a unit has no parent cascade');
        $this->assertTrue($f->scoped_authority($this->who['parkAdminScoped'], 'Park', $this->ids['pP'], 'edit'), 'a scoped admin row is real authority');
        $this->assertFalse($f->scoped_authority($this->who['boxed'], 'Kingdom', $this->ids['kA'], 'edit'), 'penalty box');
        $this->assertTrue($f->scoped_authority($this->who['cycleEdit'], 'Kingdom', $this->ids['kC'], 'edit'), 'C -> D');
        $this->assertFalse($f->scoped_authority($this->who['none'], 'Kingdom', $this->ids['kC'], 'edit'), 'a cycle terminates');
        $this->assertFalse($f->scoped_authority($this->who['adminScopedOnly'], 'admin', 0, 'edit'));
    }

    public function testAGlobalAdminKeepsOnlyTheirScopedGrants(): void
    {
        $auth = new Authorization();
        $f = $this->facts;
        foreach (['admin', 'adminPark'] as $name) {
            $a = $this->who[$name];
            $this->assertTrue((bool) $auth->HasAuthority($a, 'Park', $this->ids['pB'], 'edit'), 'HasAuthority passes a global admin everywhere');
            $this->assertFalse($f->scoped_authority($a, 'Park', $this->ids['pB'], 'edit'), "$name: no grant on park B");
            $this->assertFalse($f->scoped_authority($a, 'Kingdom', $this->ids['kA'], 'edit'), $name);
            $this->assertFalse($f->scoped_authority($a, 'admin', 0, 'edit'), "$name: the global grant itself is masked");
            $this->assertFalse($f->scoped_authority($a, 'Unit', $this->ids['u'], 'edit'), $name);
        }
        $this->assertTrue($f->scoped_authority($this->who['adminPark'], 'Park', $this->ids['pA'], 'edit'), 'the real park grant stays');
        $this->assertTrue($f->scoped_authority($this->who['adminPark'], 'Event', $this->ids['eA'], 'edit'), 'and cascades to the park\'s event');
        $this->assertFalse($f->scoped_authority($this->who['adminPark'], 'Park', $this->ids['pA'], 'create'));
        $this->assertFalse($f->scoped_authority($this->who['adminPark'], 'Park', $this->ids['pA2'], 'edit'), 'a park grant does not climb to the kingdom');
    }

    /**
     * Fix round 2: for each global admin, scoped_authority must equal HasAuthority for the same person once their
     * all-zero admin row is gone, over the whole matrix (the global grant is the only difference).
     */
    public function testForAnAdminItMatchesHasAuthorityWithoutTheirGlobalRow(): void
    {
        $auth = new Authorization();
        $checked = 0;
        foreach (['admin', 'adminPark'] as $name) {
            $actor = $this->who[$name];
            $scoped = [];
            foreach ($this->targets() as [$type, $id]) {
                foreach (['edit', 'create', 'admin'] as $role) {
                    $scoped["$type $id $role"] = $this->facts->scoped_authority($actor, $type, $id, $role);
                }
            }
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'authorization WHERE authorization_id = ?')->execute([$this->globalRows[$name]]);
            $this->assertFalse((bool) $auth->HasAuthority($actor, 'admin', 0, 'edit'), "$name is no longer a global admin");
            foreach ($this->targets() as [$type, $id]) {
                foreach (['edit', 'create', 'admin'] as $role) {
                    $this->assertSame((bool) $auth->HasAuthority($actor, $type, $id, $role), $scoped["$type $id $role"], "$name $type $id $role");
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(100, $checked);
    }

    public function testNeverMemoisesAGrantChangeWithinTheRequest(): void
    {
        $a = $this->who['none'];
        $this->assertFalse($this->facts->scoped_authority($a, 'Park', $this->ids['pB'], 'edit'));
        $this->fx->insert('authorization', ['mundane_id' => $a, 'park_id' => $this->ids['pB'], 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $this->assertTrue($this->facts->scoped_authority($a, 'Park', $this->ids['pB'], 'edit'), 'a grant written by this request is seen by its read-back');
    }

    public function testUnknownOrInvalidActor(): void
    {
        $this->assertFalse($this->facts->scoped_authority(0, 'Park', $this->ids['pA'], 'edit'));
        $this->assertFalse($this->facts->scoped_authority(-3, 'Park', $this->ids['pA'], 'edit'));
        $this->assertFalse($this->facts->scoped_authority(2147000000, 'Park', $this->ids['pA'], 'edit'));
    }
}
