<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/PlayerModerationWriteFixture.php';

/**
 * W-02.1: PUT /players/{id}/active, /restriction, /suspension, /ban through the real kernel. Counts and reads are
 * scoped to fixture ids (the sandbox database is shared with parallel worktrees).
 */
final class PlayerModerationWriteTest extends ApiTestCase
{
    private PlayerModerationWriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new PlayerModerationWriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function key(string ...$scopes): array
    {
        return ['key_type' => 'secret', 'scopes' => $scopes === [] ? ['players:write'] : $scopes];
    }

    private function put(string $what, int $player, array $body, ?int $actor, ?array $key = null): \Ork\Api\Kernel\Response
    {
        return $this->call('PUT', "/v2/players/$player/$what", ['key' => $key ?? $this->key(), 'body' => $body] + ($actor !== null ? ['actor' => $actor] : []));
    }

    private function adminKey(bool $adminWrite = true): array
    {
        return ['key_type' => 'secret', 'scopes' => $adminWrite ? ['players:write', 'admin:write'] : ['players:write'], 'owner_mundane_id' => $this->w->admin];
    }

    // -- boundary ------------------------------------------------------------------------------------------------

    public function testBoundaries(): void
    {
        $t = ['player_id' => $this->w->target];
        $this->assertBoundary('setPlayerActive', $t, ['active' => true]);
        $this->assertBoundary('setPlayerRestriction', $t, ['restricted' => false]);
        $this->assertBoundary('setPlayerSuspension', $t, ['suspended' => false]);
        $this->assertBoundary('setPlayerBan', $t, ['banned' => false]);
    }

    public function testInvalidBodiesAre422(): void
    {
        foreach ([['active', ['active' => 'yes']], ['active', []], ['restriction', ['restricted' => 1]], ['ban', []],
            ['suspension', ['suspended' => true, 'suspended_until' => '2027-13-40']], ['suspension', ['suspended' => true, 'reason' => str_repeat('x', 101)]]] as [$what, $body]) {
            $r = $this->put($what, $this->w->target, $body, $this->w->kingdomEdit, $what === 'ban' ? $this->adminKey() : null);
            $this->assertProblem($r, 422, 'validation_failed');
        }
    }

    // -- active --------------------------------------------------------------------------------------------------

    public function testKingdomOfficerRetiresAndReactivates(): void
    {
        $r = $this->put('active', $this->w->target, ['active' => false], $this->w->kingdomEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['active' => false], $this->json($r)['data']);
        $this->assertMatchesSchema($r, 'PlayerActiveState');
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'active'));

        $r = $this->put('active', $this->w->target, ['active' => true], $this->w->parkCreate);
        $this->assertSame(['active' => true], $this->json($r)['data'] ?? null, (string) $r->body);
        $this->assertSame(1, (int) $this->w->column($this->w->target, 'active'));
    }

    public function testActiveNeedsWhatTheDomainNeeds(): void
    {
        // the policy admits a park edit officer; the domain wants park create or kingdom edit (P3-20)
        $this->assertProblem($this->put('active', $this->w->target, ['active' => false], $this->w->parkEdit), 403, 'forbidden');
        $this->assertSame(1, (int) $this->w->column($this->w->target, 'active'));
    }

    public function testActiveRefusesStrangersForeignOfficersAndLegends(): void
    {
        $this->assertProblem($this->put('active', $this->w->target, ['active' => false], $this->w->stranger), 403, 'forbidden');
        $this->assertProblem($this->put('active', $this->w->target, ['active' => false], $this->w->foreign), 403, 'forbidden');
        $this->assertSame(1, (int) $this->w->column($this->w->target, 'active'), 'no change after a refusal');

        $legend = $this->w->player($this->w->kA, $this->w->parkA, ['is_legend' => 1, 'active' => 0]);
        $this->assertProblem($this->put('active', $legend, ['active' => true], $this->w->kingdomEdit), 403, 'forbidden');
        $this->assertSame(0, (int) $this->w->column($legend, 'active'));

        $this->assertProblem($this->put('active', 2147000000, ['active' => false], $this->w->kingdomEdit), 404, 'not_found');
    }

    public function testAdminNeedsAdminWrite(): void
    {
        $r = $this->put('active', $this->w->target, ['active' => false], $this->w->admin, ['key_type' => 'publishable', 'scopes' => ['players:write'], 'owner_mundane_id' => $this->w->admin]);
        $this->assertProblem($r, 403, 'insufficient_scope');
        $this->assertSame(1, (int) $this->w->column($this->w->target, 'active'));
        $r = $this->put('active', $this->w->target, ['active' => false], $this->w->admin, $this->adminKey());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'active'));
    }

    // -- restriction ---------------------------------------------------------------------------------------------

    public function testParkOfficerSetsTheRestriction(): void
    {
        $r = $this->put('restriction', $this->w->target, ['restricted' => true], $this->w->parkEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['restricted' => true], $this->json($r)['data']);
        $this->assertMatchesSchema($r, 'PlayerRestrictionState');
        $this->assertSame(1, (int) $this->w->column($this->w->target, 'restricted'));

        $r = $this->put('restriction', $this->w->target, ['restricted' => false], $this->w->parkEdit);
        $this->assertSame(['restricted' => false], $this->json($r)['data'] ?? null);
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'restricted'));
    }

    public function testRestrictionRefusals(): void
    {
        $this->assertProblem($this->put('restriction', $this->w->target, ['restricted' => true], $this->w->foreign), 403, 'forbidden');
        $this->assertProblem($this->put('restriction', $this->w->target, ['restricted' => true], $this->w->stranger), 403, 'forbidden');
        $this->assertProblem($this->put('restriction', $this->w->target, ['restricted' => true], $this->w->park2Create), 403, 'forbidden');
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'restricted'));
    }

    // -- suspension ----------------------------------------------------------------------------------------------

    public function testKingdomOfficerSuspendsAndTheActorIsRecorded(): void
    {
        $until = $this->dbDate(30);
        $r = $this->put('suspension', $this->w->target, ['suspended' => true, 'suspended_until' => $until, 'reason' => 'Conduct', 'propagates' => false], $this->w->kingdomEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerSuspensionState');
        $data = $this->json($r)['data'];
        $this->assertTrue($data['suspended']);
        $this->assertSame($until, $data['suspended_until']);
        $this->assertSame('Conduct', $data['suspension_reason']);
        $this->assertFalse($data['propagates']);
        $this->assertSame($this->dbDate(), $data['suspended_at'], 'today by the database clock');
        $this->assertSame($this->w->kingdomEdit, (int) $this->w->column($this->w->target, 'suspended_by_id'));
        $this->assertNotEmpty($this->w->dangerAudit('Player', $this->w->target, 'Player::SetPlayerSuspension'));

        // a second officer edits it: the original officer and start stay
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET suspended_at = ? WHERE mundane_id = ?')->execute([$this->dbDate(-3), $this->w->target]);
        $second = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($second, ['kingdom_id' => $this->w->kA], 'create');
        $r = $this->put('suspension', $this->w->target, ['suspended' => true, 'reason' => 'Extended'], $second);
        $this->assertSame(200, $r->status, (string) $r->body);
        $data = $this->json($r)['data'];
        $this->assertSame($this->dbDate(-3), $data['suspended_at']);
        $this->assertNull($data['suspended_until'], 'indefinite when no end is sent');
        $this->assertFalse($data['propagates'], 'an edit that omits it keeps the standing scope');
        $this->assertSame($this->w->kingdomEdit, (int) $this->w->column($this->w->target, 'suspended_by_id'));

        // lifted
        $r = $this->put('suspension', $this->w->target, ['suspended' => false], $this->w->kingdomEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['suspended' => false, 'suspended_until' => null, 'suspended_at' => null, 'suspension_reason' => null, 'propagates' => null], $this->json($r)['data']);
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'suspended'));
        $this->assertNull($this->w->column($this->w->target, 'suspended_by_id'));
    }

    public function testAnExpiredSuspensionIsReplacedInTheNewOfficersName(): void
    {
        $old = $this->w->player($this->w->kA, $this->w->parkA);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET suspended = 1, suspended_by_id = ?, suspended_at = ?, suspended_until = ? WHERE mundane_id = ?')
            ->execute([$old, $this->dbDate(-60), $this->dbDate(-2), $this->w->target]);
        $r = $this->put('suspension', $this->w->target, ['suspended' => true, 'reason' => 'New'], $this->w->kingdomEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->dbDate(), $this->json($r)['data']['suspended_at'], 'a new suspension starts today');
        $this->assertSame($this->w->kingdomEdit, (int) $this->w->column($this->w->target, 'suspended_by_id'), 'and names the new officer');
    }

    public function testAnEditWithoutPropagatesKeepsTheStandingScope(): void
    {
        $this->put('suspension', $this->w->target, ['suspended' => true, 'propagates' => false], $this->w->kingdomEdit);
        $r = $this->put('suspension', $this->w->target, ['suspended' => true, 'suspended_until' => $this->dbDate(10)], $this->w->kingdomEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertFalse($this->json($r)['data']['propagates']);
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'suspension_propagates'));
    }

    // -- target authority (orchestrator ruling) ------------------------------------------------------------------

    public function testAGlobalAdminTargetNeedsAnAdmin(): void
    {
        $adm = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($adm, [], 'admin');
        $this->assertProblem($this->put('suspension', $adm, ['suspended' => true], $this->w->kingdomEdit), 403, 'forbidden');
        $this->assertProblem($this->put('restriction', $adm, ['restricted' => true], $this->w->parkEdit), 403, 'forbidden');
        $this->assertProblem($this->put('active', $adm, ['active' => false], $this->w->kingdomEdit), 403, 'forbidden');
        $this->assertSame(0, (int) $this->w->column($adm, 'suspended'));
        $this->assertSame(0, (int) $this->w->column($adm, 'restricted'));
        $this->assertSame(1, (int) $this->w->column($adm, 'active'));

        $r = $this->put('suspension', $adm, ['suspended' => true], $this->w->admin, $this->adminKey());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(1, (int) $this->w->column($adm, 'suspended'));
    }

    public function testATargetWithAuthorityBeyondTheActorIsRefused(): void
    {
        // parkCreate holds park A create: a park edit officer and a kingdom edit officer do not cover it
        $this->assertProblem($this->put('restriction', $this->w->parkCreate, ['restricted' => true], $this->w->parkEdit), 403, 'forbidden');
        $this->assertProblem($this->put('suspension', $this->w->parkCreate, ['suspended' => true], $this->w->kingdomEdit), 403, 'forbidden');
        $this->assertSame(0, (int) $this->w->column($this->w->parkCreate, 'restricted'));
        $this->assertSame(0, (int) $this->w->column($this->w->parkCreate, 'suspended'));
        // a kingdom create officer covers it
        $kc = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($kc, ['kingdom_id' => $this->w->kA], 'create');
        $this->assertSame(200, $this->put('suspension', $this->w->parkCreate, ['suspended' => true], $kc)->status);

        // officer seats with no grant row count too: a Monarch seat needs create, a GMR seat edit
        $monarch = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->fx->insert('officer', ['kingdom_id' => $this->w->kA, 'park_id' => 0, 'mundane_id' => $monarch, 'role' => 'Monarch', 'system' => 0, 'authorization_id' => 0]);
        $this->assertProblem($this->put('suspension', $monarch, ['suspended' => true], $this->w->kingdomEdit), 403, 'forbidden');
        $this->assertSame(200, $this->put('suspension', $monarch, ['suspended' => true], $kc)->status);
        $gmr = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->fx->insert('officer', ['kingdom_id' => $this->w->kA, 'park_id' => 0, 'mundane_id' => $gmr, 'role' => 'GMR', 'system' => 0, 'authorization_id' => 0]);
        $this->assertSame(200, $this->put('suspension', $gmr, ['suspended' => true], $this->w->kingdomEdit)->status);
        // a GMR seat of ANOTHER kingdom: for moderation, the player's home Monarch (kingdom A create) covers it
        // (wave 3B fix, W-08 review I-1); a kingdom A edit officer does not; the strict set keeps ruling 7
        $foreignGmr = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->fx->insert('officer', ['kingdom_id' => $this->w->kB, 'park_id' => 0, 'mundane_id' => $foreignGmr, 'role' => 'GMR', 'system' => 0, 'authorization_id' => 0]);
        $this->assertProblem($this->put('suspension', $foreignGmr, ['suspended' => true], $this->w->kingdomEdit), 403, 'forbidden');
        $this->assertFalse((new ApiDataPlayerModeration())->authority_covered($kc, $foreignGmr, true), 'strict: kingdom B power is not handed over');
        $this->assertSame(200, $this->put('suspension', $foreignGmr, ['suspended' => true], $kc)->status);
    }

    private function kingdomCreate(): int
    {
        $kc = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($kc, ['kingdom_id' => $this->w->kA], 'create');
        return $kc;
    }

    public function testUnitGrantsAreNotCounted(): void
    {
        // a household or company leader stays moderatable by their own Monarch (ruling 1)
        $leader = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($leader, ['unit_id' => 2147000123], 'create');
        $kc = $this->kingdomCreate();
        $this->assertSame(200, $this->put('suspension', $leader, ['suspended' => true], $kc)->status);
        $this->assertSame(200, $this->put('restriction', $leader, ['restricted' => true], $this->w->parkCreate)->status);
    }

    public function testEventGrantsAreNotCounted(): void
    {
        // staff of an event in another kingdom (ruling 2)
        $event = $this->w->fx->insert('event', ['kingdom_id' => $this->w->kB, 'park_id' => $this->w->parkB, 'mundane_id' => 0, 'unit_id' => 0, 'name' => 'W02 foreign event']);
        $staff = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($staff, ['event_id' => $event], 'create');
        $this->assertSame(200, $this->put('suspension', $staff, ['suspended' => true], $this->kingdomCreate())->status);
    }

    public function testAnInertRowIsNotCounted(): void
    {
        // a non-admin row with every scope column zero confers nothing (ruling 3)
        $t = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($t, [], 'create');
        $this->assertSame(200, $this->put('suspension', $t, ['suspended' => true], $this->kingdomCreate())->status);
    }

    public function testEveryScopeOfAMultiScopeRowMustBeCovered(): void
    {
        // a legacy row naming park A AND kingdom B: covering park A (park A create) is not enough (ruling 4); the
        // kingdom B scope is outside the target's home family, so for moderation the home Monarch (kingdom A create)
        // covers it (W-08 review I-1), while the strict set still needs kingdom B
        $t = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->fx->insert('authorization', ['mundane_id' => $t, 'park_id' => $this->w->parkA, 'kingdom_id' => $this->w->kB, 'event_id' => 0, 'unit_id' => 0, 'role' => 'create']);
        $this->assertProblem($this->put('restriction', $t, ['restricted' => true], $this->w->parkCreate), 403, 'forbidden');
        $this->assertSame(0, (int) $this->w->column($t, 'restricted'));
        $kc = $this->kingdomCreate();
        $m = new ApiDataPlayerModeration();
        $this->assertFalse($m->authority_covered($kc, $t, true), 'strict: every scope, kingdom B included');
        $both = $this->kingdomCreate();
        $this->w->grant($both, ['kingdom_id' => $this->w->kB], 'create');
        $this->assertTrue($m->authority_covered($both, $t, true));
        $this->assertSame(200, $this->put('suspension', $t, ['suspended' => true], $kc)->status);
    }

    public function testAnOfficerMayChangeTheirOwnRecord(): void
    {
        $r = $this->put('restriction', $this->w->parkEdit, ['restricted' => true], $this->w->parkEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
    }

    public function testAPlainWriteIsAudited(): void
    {
        $this->put('restriction', $this->w->target, ['restricted' => true], $this->w->parkEdit);
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($rows, 'event'));
        $this->assertSame('setPlayerRestriction', $rows[0]['operation']);
        $this->assertSame($this->w->parkEdit, (int) $rows[0]['actor_mundane_id']);
    }

    public function testSuspensionRefusalsAre404(): void
    {
        // the kingdom comes from a parentless player fact: a refused caller gets 404 (P3-21)
        foreach ([$this->w->parkCreate, $this->w->foreign, $this->w->stranger] as $actor) {
            $this->assertProblem($this->put('suspension', $this->w->target, ['suspended' => true], $actor), 404, 'not_found');
        }
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'suspended'));
        $this->assertProblem($this->put('suspension', 2147000000, ['suspended' => true], $this->w->kingdomEdit), 404, 'not_found');
    }

    public function testSuspensionInputRules(): void
    {
        $r = $this->put('suspension', $this->w->target, ['suspended' => true, 'suspended_until' => $this->dbDate(-1)], $this->w->kingdomEdit);
        $this->assertProblem($r, 422, 'validation_failed');
        $r = $this->put('suspension', $this->w->target, ['suspended' => false, 'reason' => 'x'], $this->w->kingdomEdit);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.reason'], array_column($this->json($r)['errors'], 'field'));
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'suspended'));
    }

    public function testActingKeySuspendsAsItsOwner(): void
    {
        $key = ['key_type' => 'secret', 'scopes' => ['players:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->kingdomEdit];
        $r = $this->call('PUT', '/v2/players/' . $this->w->target . '/suspension', ['key' => $key, 'body' => ['suspended' => true]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->w->kingdomEdit, (int) $this->w->column($this->w->target, 'suspended_by_id'), 'the domain attributes the owner');
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($rows, 'event'));
        $this->assertSame($this->w->kingdomEdit, (int) $rows[0]['actor_mundane_id']);
        $audit = $this->w->dangerAudit('Player', $this->w->target, 'Player::SetPlayerSuspension');
        $this->assertSame($this->w->kingdomEdit, (int) $audit[0]['by_whom_id']);
    }

    // -- ban -----------------------------------------------------------------------------------------------------

    public function testAdminBansThroughAnAdminWriteKey(): void
    {
        $r = $this->put('ban', $this->w->target, ['banned' => true], $this->w->admin, $this->adminKey());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['banned' => true], $this->json($r)['data']);
        $this->assertMatchesSchema($r, 'PlayerBanState');
        $this->assertSame(1, (int) $this->w->column($this->w->target, 'penalty_box'));

        $r = $this->put('ban', $this->w->target, ['banned' => false], $this->w->admin, $this->adminKey());
        $this->assertSame(['banned' => false], $this->json($r)['data'] ?? null, (string) $r->body);
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'penalty_box'));

        $this->assertProblem($this->put('ban', 2147000000, ['banned' => true], $this->w->admin, $this->adminKey()), 404, 'not_found');
    }

    public function testBanRefusals(): void
    {
        // an admin:write key owned by a non-admin loses the scope; officers are not admins
        $officerKey = ['key_type' => 'secret', 'scopes' => ['admin:write'], 'owner_mundane_id' => $this->w->kingdomEdit];
        $r = $this->put('ban', $this->w->target, ['banned' => true], $this->w->kingdomEdit, $officerKey);
        $this->assertContains($r->status, [403], (string) $r->body);
        $pub = ['key_type' => 'publishable', 'scopes' => ['players:write'], 'owner_mundane_id' => $this->w->admin];
        $this->assertSame(403, $this->put('ban', $this->w->target, ['banned' => true], $this->w->admin, $pub)->status);
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'penalty_box'));
    }
}
