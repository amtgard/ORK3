<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W01WriteFixture.php';

/**
 * Wave 3B fix (W-09 review ruling) of the canonical `ApiDataPlayerModeration::authority_covered`, through the strict
 * caller `PUT /players/{id}/credentials`. A unit grant counts as covered when the actor holds unit-officer authority
 * over that unit (`Authorization::HasUnitOfficerAuthority`), so a unit grant planted on a player (create a unit, add
 * them, hand them ownership) no longer locks the player's own park officer out of their credentials. Uses W-01's
 * fixture read-only, for its credential-row cleanup.
 */
final class PlayerAuthorityCoverTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read', 'players:write', 'players:sensitive', 'account']];
    private const NEW = 'Cover-canary-pw-5e1a';

    private W01WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W01WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    /** A unit whose active roster is the given players, and a unit grant on `$holder`. */
    private function unitWith(array $members, int $holder): int
    {
        $unit = $this->w->fx->insert('unit', ['name' => 'Cover unit ' . bin2hex(random_bytes(3)), 'type' => 'Company', 'description' => '', 'history' => '', 'url' => '']);
        foreach ($members as $m) {
            $this->w->fx->insert('unit_mundane', ['unit_id' => $unit, 'mundane_id' => $m, 'role' => 'member', 'title' => '', 'active' => 'Active']);
        }
        $this->w->grant($holder, ['unit_id' => $unit], 'create');
        return $unit;
    }

    private function reset(int $player, int $actor): \Ork\Api\Kernel\Response
    {
        return $this->call('PUT', '/v2/players/' . $player . '/credentials', ['key' => self::KEY, 'actor' => $actor, 'body' => ['password' => self::NEW]]);
    }

    public function testAParkOfficerResetsAPlayerCarryingAPlantedUnitGrant(): void
    {
        // the victim is homed in the officer's park and on the unit's roster: the officer has unit-officer authority
        $victim = $this->w->officerHomedInPark([]);
        $this->w->setPassword($victim, 'Old-cover-pw-77aa');
        $this->unitWith([$victim], $victim);
        $r = $this->reset($victim, $this->w->officer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->w->trackCredential($victim, self::NEW);
        $this->assertTrue((new ApiDataAccount())->verify_password($victim, self::NEW));
    }

    public function testAParkOfficerOfAnUnrelatedParkIsStillRefusedForAUnitLeader(): void
    {
        // the leader is homed in the officer's park, but the unit's roster sits in another kingdom's park
        $leader = $this->w->officerHomedInPark([]);
        $this->w->setPassword($leader, 'Old-cover-pw-88bb');
        $farMember = $this->w->player(['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark]);
        $this->unitWith([$farMember], $leader);
        $this->assertProblem($this->reset($leader, $this->w->officer), 403, 'forbidden');
        $this->assertTrue((new ApiDataAccount())->verify_password($leader, 'Old-cover-pw-88bb'), 'unchanged');
        // the far park's officer covers the unit but is not the leader's officer: the route policy refuses
        $this->assertProblem($this->reset($leader, $this->w->farOfficer), 403, 'forbidden');
    }

    public function testTheHelperDirectly(): void
    {
        $m = new ApiDataPlayerModeration();
        $victim = $this->w->officerHomedInPark([]);
        $this->unitWith([$victim], $victim);
        $this->assertTrue($m->authority_covered($this->w->officer, $victim, true), 'unit-officer authority covers the grant');
        $leader = $this->w->officerHomedInPark([]);
        $farMember = $this->w->player(['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark]);
        $this->unitWith([$farMember], $leader);
        $this->assertFalse($m->authority_covered($this->w->officer, $leader, true));
        $this->assertTrue($m->authority_covered($this->w->officer, $leader, false), 'the lenient set never counts unit grants');
    }
}
