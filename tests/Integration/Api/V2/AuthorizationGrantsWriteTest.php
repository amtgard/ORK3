<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/GrantsWriteFixture.php';

/**
 * Kingdom and park authorization grants (list, grant, revoke) through the real kernel and the compiled
 * routes (run `php tools/api-spec/build.php` first). Every count is scoped to fixture ids.
 */
final class AuthorizationGrantsWriteTest extends ApiTestCase
{
    private GrantsWriteFixture $w;
    /** @var list<string> idempotency keys to remove */
    private array $idemKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new GrantsWriteFixture($this->pdo);
        $this->idemKeys = [];
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            foreach ($this->idemKeys as $k) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $k)]);
            }
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function key(): array
    {
        return ['key_type' => 'secret', 'scopes' => ['org:write']];
    }

    private function adminKey(bool $adminWrite = true): array
    {
        return ['key_type' => 'secret', 'scopes' => $adminWrite ? ['org:write', 'admin:write'] : ['org:write'], 'owner_mundane_id' => $this->w->admin];
    }

    private function grant(string $type, int $id, int $actor, array $body, ?array $key = null, array $headers = []): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/authorizations/$type/$id", ['key' => $key ?? $this->key(), 'actor' => $actor, 'body' => $body, 'headers' => $headers]);
    }

    private function revoke(string $type, int $id, int $authorizationId, int $actor, ?array $key = null): \Ork\Api\Kernel\Response
    {
        return $this->call('DELETE', "/v2/authorizations/$type/$id/$authorizationId", ['key' => $key ?? $this->key(), 'actor' => $actor]);
    }

    private function listOf(string $type, int $id, int $actor, ?array $key = null): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', "/v2/authorizations/$type/$id", ['key' => $key ?? $this->key(), 'actor' => $actor]);
    }

    private function idem(): array
    {
        $k = 'w08-' . bin2hex(random_bytes(8));
        $this->idemKeys[] = $k;
        return ['Idempotency-Key' => $k];
    }

    // -- boundary ------------------------------------------------------------------------------------------------

    public function testBoundaries(): void
    {
        $kGrant = $this->w->grant($this->w->grantee, ['kingdom_id' => $this->w->kA], 'edit');
        $pGrant = $this->w->grant($this->w->grantee, ['park_id' => $this->w->parkA], 'edit');
        $body = ['player_id' => $this->w->grantee2, 'role' => 'edit'];
        $this->assertBoundary('listAuthorizations@kingdom', ['scope_type' => 'kingdom', 'scope_id' => $this->w->kA]);
        $this->assertBoundary('createAuthorization@kingdom', ['scope_type' => 'kingdom', 'scope_id' => $this->w->kA], $body);
        $this->assertBoundary('deleteAuthorization@kingdom', ['scope_type' => 'kingdom', 'scope_id' => $this->w->kA, 'authorization_id' => $kGrant]);
        $this->assertBoundary('listAuthorizations@park', ['scope_type' => 'park', 'scope_id' => $this->w->parkA]);
        $this->assertBoundary('createAuthorization@park', ['scope_type' => 'park', 'scope_id' => $this->w->parkA], $body);
        $this->assertBoundary('deleteAuthorization@park', ['scope_type' => 'park', 'scope_id' => $this->w->parkA, 'authorization_id' => $pGrant]);
        $this->assertSame([], $this->w->grantsOf($this->w->grantee2, ['kingdom_id' => $this->w->kA]));
        $this->assertTrue($this->w->grantExists($kGrant));
        $this->assertTrue($this->w->grantExists($pGrant));
    }

    // -- grant, list, revoke -------------------------------------------------------------------------------------

    public function testAKingdomCreateHolderGrantsListsAndRevokes(): void
    {
        $r = $this->grant('kingdom', $this->w->kA, $this->w->kingdomCreate, ['player_id' => $this->w->grantee, 'role' => 'edit']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AuthorizationScopeGrant');
        $data = $this->json($r)['data'];
        $rows = $this->w->grantsOf($this->w->grantee, ['kingdom_id' => $this->w->kA]);
        $this->assertCount(1, $rows);
        $aid = (int) $rows[0]['authorization_id'];
        $this->assertSame('edit', $rows[0]['role']);
        $this->assertSame("/api/v2/authorizations/kingdom/{$this->w->kA}/$aid", $this->header($r, 'Location'));
        $this->assertSame(['authorization_id' => $aid, 'role' => 'edit', 'player_id' => $this->w->grantee, 'officer_role' => null, 'is_office' => false, 'scope_type' => 'kingdom', 'scope_id' => $this->w->kA],
            array_intersect_key($data, array_flip(['authorization_id', 'role', 'player_id', 'officer_role', 'is_office', 'scope_type', 'scope_id'])));
        $this->assertStringStartsWith('W08 grantee', (string) $data['persona']);
        $this->assertArrayNotHasKey('username', $data);
        $this->assertArrayNotHasKey('given_name', $data);

        // the website's DangerAudit row, against the grantee, naming the actor
        $audit = $this->w->dangerAudit($this->w->grantee, 'Authorization::AddAuthorization');
        $this->assertCount(1, $audit);
        $this->assertSame($this->w->kingdomCreate, (int) $audit[0]['by_whom_id']);
        $this->assertSame(['MundaneId' => $this->w->grantee, 'Type' => 'Kingdom', 'Id' => $this->w->kA, 'Role' => 'edit'], json_decode($audit[0]['parameters'], true));
        $this->assertSame(['authorization_id' => $aid, 'mundane_id' => $this->w->grantee, 'park_id' => 0, 'kingdom_id' => $this->w->kA, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit'], json_decode($audit[0]['post_state'], true));
        $this->assertNull(json_decode($audit[0]['prior_state'], true));
        $write = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($write, 'event'));

        $list = $this->listOf('kingdom', $this->w->kA, $this->w->kingdomCreate);
        $this->assertSame(200, $list->status, (string) $list->body);
        $this->assertMatchesSchema($list, 'AuthorizationScopeGrant');
        $byId = array_column($this->json($list)['data'], null, 'authorization_id');
        $this->assertSame($data, $byId[$aid]);
        $this->assertSame('create', $byId[array_key_first(array_filter($byId, fn ($g) => $g['player_id'] === $this->w->kingdomCreate))]['role']);

        $d = $this->revoke('kingdom', $this->w->kA, $aid, $this->w->kingdomCreate);
        $this->assertSame(204, $d->status, (string) $d->body);
        $this->assertFalse($this->w->grantExists($aid));
        // the domain audits its own removal, exactly once
        $removed = $this->w->dangerAudit($this->w->grantee, 'Authorization::RemoveAuthorization');
        $this->assertCount(1, $removed);
        $this->assertSame($this->w->kingdomCreate, (int) $removed[0]['by_whom_id']);
        $this->assertCount(1, $this->w->dangerAudit($this->w->grantee, 'Authorization::AddAuthorization'));
    }

    public function testAKingdomCreateHolderManagesGrantsOfItsParks(): void
    {
        $r = $this->grant('park', $this->w->parkA2, $this->w->kingdomCreate, ['player_id' => $this->w->grantee, 'role' => 'create']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $aid = $this->json($r)['data']['authorization_id'];
        $this->assertSame('park', $this->json($r)['data']['scope_type']);
        $this->assertCount(1, $this->w->grantsOf($this->w->grantee, ['park_id' => $this->w->parkA2]));

        $ids = array_column($this->json($this->listOf('park', $this->w->parkA2, $this->w->kingdomCreate))['data'], 'authorization_id');
        $this->assertSame([$aid], $ids);
        // park grants are not kingdom grants
        $this->assertNotContains($aid, array_column($this->json($this->listOf('kingdom', $this->w->kA, $this->w->kingdomCreate))['data'], 'authorization_id'));

        $this->assertSame(204, $this->revoke('park', $this->w->parkA2, $aid, $this->w->kingdomCreate)->status);
        $this->assertFalse($this->w->grantExists($aid));
    }

    public function testAParkCreateHolderGrantsOverTheirOwnParkOnly(): void
    {
        $r = $this->grant('park', $this->w->parkA, $this->w->parkCreate, ['player_id' => $this->w->grantee, 'role' => 'create']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertProblem($this->grant('park', $this->w->parkA2, $this->w->parkCreate, ['player_id' => $this->w->grantee, 'role' => 'edit']), 403, 'forbidden');
        $this->assertProblem($this->grant('kingdom', $this->w->kA, $this->w->parkCreate, ['player_id' => $this->w->grantee, 'role' => 'edit']), 403, 'forbidden');
        $this->assertSame([], $this->w->grantsOf($this->w->grantee, ['park_id' => $this->w->parkA2]));
        $this->assertSame([], $this->w->grantsOf($this->w->grantee, ['kingdom_id' => $this->w->kA]));
        $this->assertSame(1, $this->w->grantCount($this->w->grantee));
    }

    // -- escalation ----------------------------------------------------------------------------------------------

    public function testAnEditHolderCannotGrantAnyRole(): void
    {
        foreach (['edit', 'create'] as $role) {
            $this->assertProblem($this->grant('kingdom', $this->w->kA, $this->w->kingdomEdit, ['player_id' => $this->w->grantee, 'role' => $role]), 403, 'forbidden');
            $this->assertProblem($this->grant('park', $this->w->parkA, $this->w->parkEdit, ['player_id' => $this->w->grantee, 'role' => $role]), 403, 'forbidden');
            // nor to themselves
            $this->assertProblem($this->grant('park', $this->w->parkA, $this->w->parkEdit, ['player_id' => $this->w->parkEdit, 'role' => $role]), 403, 'forbidden');
        }
        $this->assertSame(0, $this->w->grantCount($this->w->grantee));
        $this->assertSame(1, $this->w->grantCount($this->w->parkEdit));
    }

    public function testTheAdminRoleIsNeverGranted(): void
    {
        $r = $this->grant('kingdom', $this->w->kA, $this->w->kingdomCreate, ['player_id' => $this->w->grantee, 'role' => 'admin']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.role', $this->json($r)['errors'][0]['field'] ?? null);
        // not even by a global admin through an admin:write key
        $this->assertProblem($this->grant('kingdom', $this->w->kA, $this->w->admin, ['player_id' => $this->w->grantee, 'role' => 'admin'], $this->adminKey()), 422, 'validation_failed');
        $this->assertSame(0, $this->w->grantCount($this->w->grantee));
    }

    public function testAnOfficerOfAnotherKingdomIsRefusedAndNothingChanges(): void
    {
        $this->assertProblem($this->grant('kingdom', $this->w->kA, $this->w->foreign, ['player_id' => $this->w->grantee, 'role' => 'edit']), 403, 'forbidden');
        $this->assertProblem($this->grant('park', $this->w->parkA, $this->w->foreign, ['player_id' => $this->w->foreign, 'role' => 'create']), 403, 'forbidden');
        $this->assertProblem($this->listOf('kingdom', $this->w->kA, $this->w->foreign), 403, 'forbidden');
        $this->assertSame(0, $this->w->grantCount($this->w->grantee));
        $this->assertSame([], $this->w->grantsOf($this->w->foreign, ['park_id' => $this->w->parkA]));

        $victim = $this->w->grant($this->w->grantee, ['kingdom_id' => $this->w->kA], 'edit');
        $this->assertProblem($this->revoke('kingdom', $this->w->kA, $victim, $this->w->foreign), 403, 'forbidden');
        // through its own kingdom's path the grant is not one of that kingdom's
        $this->assertProblem($this->revoke('kingdom', $this->w->kB, $victim, $this->w->foreign), 404, 'not_found');
        $this->assertTrue($this->w->grantExists($victim));
    }

    // -- grantee -------------------------------------------------------------------------------------------------

    public function testTheGranteeMustExistAndNotBeALegend(): void
    {
        foreach ([2147000000, $this->w->legend] as $who) {
            $r = $this->grant('kingdom', $this->w->kA, $this->w->kingdomCreate, ['player_id' => $who, 'role' => 'edit']);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame('body.player_id', $this->json($r)['errors'][0]['field'] ?? null);
        }
        $this->assertSame(0, $this->w->grantCount($this->w->legend));
        $this->assertSame([], $this->w->dangerAudit($this->w->legend, 'Authorization::AddAuthorization'));
    }

    public function testAnIdenticalGrantIsAConflictButAnotherRoleIsNot(): void
    {
        $this->assertSame(201, $this->grant('park', $this->w->parkA, $this->w->parkCreate, ['player_id' => $this->w->grantee, 'role' => 'edit'])->status);
        $this->assertProblem($this->grant('park', $this->w->parkA, $this->w->parkCreate, ['player_id' => $this->w->grantee, 'role' => 'edit']), 409, 'conflict');
        $this->assertSame(201, $this->grant('park', $this->w->parkA, $this->w->parkCreate, ['player_id' => $this->w->grantee, 'role' => 'create'])->status);
        $this->assertCount(2, $this->w->grantsOf($this->w->grantee, ['park_id' => $this->w->parkA]));
        $this->assertCount(2, $this->w->dangerAudit($this->w->grantee, 'Authorization::AddAuthorization'));
    }

    public function testAGrantWhileTheGranteesLockIsHeldIs503Busy(): void
    {
        $name = \ApiDataGrants::grant_lock_name($this->w->grantee, 'park', $this->w->parkA);
        $st = $this->pdo->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute([$name]);
        $this->assertSame('1', (string) $st->fetchColumn());
        try {
            $r = $this->grant('park', $this->w->parkA, $this->w->parkCreate, ['player_id' => $this->w->grantee, 'role' => 'edit']);
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
        $this->assertProblem($r, 503, 'busy');
        $this->assertSame('5', $this->header($r, 'Retry-After'));
        $this->assertSame(0, $this->w->grantCount($this->w->grantee));
        $this->assertSame([], $this->w->dangerAudit($this->w->grantee, 'Authorization::AddAuthorization'));
        $this->assertSame(201, $this->grant('park', $this->w->parkA, $this->w->parkCreate, ['player_id' => $this->w->grantee, 'role' => 'edit'])->status, 'free again once released');
    }

    public function testAReplayWithTheSameIdempotencyKeyMakesOneGrant(): void
    {
        $h = $this->idem();
        $body = ['player_id' => $this->w->grantee, 'role' => 'edit'];
        $first = $this->grant('kingdom', $this->w->kA, $this->w->kingdomCreate, $body, null, $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $replay = $this->grant('kingdom', $this->w->kA, $this->w->kingdomCreate, $body, null, $h);
        $this->assertSame(201, $replay->status);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame((string) $first->body, (string) $replay->body);
        $this->assertCount(1, $this->w->grantsOf($this->w->grantee, ['kingdom_id' => $this->w->kA]));
        $this->assertCount(1, $this->w->dangerAudit($this->w->grantee, 'Authorization::AddAuthorization'));
    }

    public function testInvalidBodies(): void
    {
        $cases = [
            ['player_id' => $this->w->grantee, 'role' => 'edit', 'kingdom_id' => $this->w->kB],
            ['player_id' => $this->w->grantee, 'role' => 'edit', 'mundane_id' => $this->w->kingdomCreate],
            ['player_id' => $this->w->grantee],
            ['role' => 'edit'],
            ['player_id' => 0, 'role' => 'edit'],
            ['player_id' => $this->w->grantee, 'role' => 'Create'],
        ];
        foreach ($cases as $body) {
            $this->assertProblem($this->grant('kingdom', $this->w->kA, $this->w->kingdomCreate, $body), 422, 'validation_failed');
        }
        $this->assertSame(0, $this->w->grantCount($this->w->grantee));
        $this->assertSame([], $this->w->grantsOf($this->w->grantee, ['kingdom_id' => $this->w->kB]));
    }

    // -- actors and keys -----------------------------------------------------------------------------------------

    public function testAnActingKeyGrantsAsItsOwner(): void
    {
        $key = ['key_type' => 'secret', 'scopes' => ['org:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->kingdomCreate];
        $r = $this->call('POST', "/v2/authorizations/kingdom/{$this->w->kA}", ['key' => $key, 'body' => ['player_id' => $this->w->grantee, 'role' => 'create']]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($rows, 'event'));
        $this->assertSame($this->w->kingdomCreate, (int) $rows[0]['actor_mundane_id']);
        $audit = $this->w->dangerAudit($this->w->grantee, 'Authorization::AddAuthorization');
        $this->assertSame($this->w->kingdomCreate, (int) $audit[0]['by_whom_id']);

        $aid = $this->json($r)['data']['authorization_id'];
        $d = $this->call('DELETE', "/v2/authorizations/kingdom/{$this->w->kA}/$aid", ['key' => $key]);
        $this->assertSame(204, $d->status, (string) $d->body);
        $this->assertSame($this->w->kingdomCreate, (int) $this->w->dangerAudit($this->w->grantee, 'Authorization::RemoveAuthorization')[0]['by_whom_id']);
    }

    public function testAGlobalAdminNeedsAnAdminWriteKey(): void
    {
        $body = ['player_id' => $this->w->grantee, 'role' => 'edit'];
        $pub = ['key_type' => 'publishable', 'scopes' => ['org:write'], 'owner_mundane_id' => $this->w->admin];
        $this->assertProblem($this->grant('kingdom', $this->w->kA, $this->w->admin, $body, $pub), 403, 'insufficient_scope');
        $this->assertProblem($this->grant('kingdom', $this->w->kA, $this->w->admin, $body, $this->adminKey(false)), 403, 'insufficient_scope');
        $this->assertSame(0, $this->w->grantCount($this->w->grantee));
        // reads are not masked
        $this->assertSame(200, $this->listOf('kingdom', $this->w->kA, $this->w->admin, $pub)->status);

        $r = $this->grant('kingdom', $this->w->kA, $this->w->admin, $body, $this->adminKey());
        $this->assertSame(201, $r->status, (string) $r->body);
        $aid = $this->json($r)['data']['authorization_id'];
        $this->assertProblem($this->revoke('kingdom', $this->w->kA, $aid, $this->w->admin, $pub), 403, 'insufficient_scope');
        $this->assertTrue($this->w->grantExists($aid));
        $this->assertSame(204, $this->revoke('kingdom', $this->w->kA, $aid, $this->w->admin, $this->adminKey())->status);
    }

    // -- revoke guards -------------------------------------------------------------------------------------------

    public function testAGrantThatBacksAnOfficeIsAConflict(): void
    {
        $aid = $this->w->grant($this->w->grantee, ['kingdom_id' => $this->w->kA], 'create');
        $this->w->seat($this->w->grantee, $this->w->kA, 0, 'Monarch', $aid);
        $list = $this->json($this->listOf('kingdom', $this->w->kA, $this->w->kingdomCreate))['data'];
        $this->assertSame('monarch', array_column($list, 'officer_role', 'authorization_id')[$aid]);
        $this->assertTrue(array_column($list, 'is_office', 'authorization_id')[$aid]);
        // a seat whose office is none of the five standard ones: no officer_role, but still an office (and still 409)
        $other = $this->w->grant($this->w->grantee2, ['kingdom_id' => $this->w->kA], 'edit');
        $this->w->seat($this->w->grantee2, $this->w->kA, 0, '', $other);
        $list = $this->json($this->listOf('kingdom', $this->w->kA, $this->w->kingdomCreate))['data'];
        $byId = array_column($list, null, 'authorization_id');
        $this->assertSame([null, true], [$byId[$other]['officer_role'], $byId[$other]['is_office']]);
        $this->assertProblem($this->revoke('kingdom', $this->w->kA, $other, $this->w->kingdomCreate), 409, 'conflict');
        $this->assertTrue($this->w->grantExists($other));
        $plain = array_filter($list, fn ($g) => $g['player_id'] === $this->w->kingdomEdit);
        $this->assertFalse(array_values($plain)[0]['is_office']);

        $r = $this->revoke('kingdom', $this->w->kA, $aid, $this->w->kingdomCreate);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('officer', (string) $this->json($r)['detail']);
        $this->assertTrue($this->w->grantExists($aid));
        $this->assertSame([], $this->w->dangerAudit($this->w->grantee, 'Authorization::RemoveAuthorization'));
    }

    public function testAGrantOfAnotherScopeIsNotFoundUnderThePath(): void
    {
        $parkGrant = $this->w->grant($this->w->grantee, ['park_id' => $this->w->parkA], 'edit');
        $park2Grant = $this->w->grant($this->w->grantee, ['park_id' => $this->w->parkA2], 'edit');
        $foreignGrant = $this->w->grant($this->w->grantee2, ['kingdom_id' => $this->w->kB], 'edit');
        $kingdomGrant = $this->w->grant($this->w->grantee, ['kingdom_id' => $this->w->kA], 'edit');
        $globalAdmin = (int) $this->w->grantsOf($this->w->admin, [])[0]['authorization_id'];

        // a park grant under its kingdom's path, a kingdom grant under a park path (typed parents)
        $this->assertProblem($this->revoke('kingdom', $this->w->kA, $parkGrant, $this->w->kingdomCreate), 404, 'not_found');
        $this->assertProblem($this->revoke('park', $this->w->parkA, $kingdomGrant, $this->w->kingdomCreate), 404, 'not_found');
        // a sibling park's grant under this park's path
        $this->assertProblem($this->revoke('park', $this->w->parkA, $park2Grant, $this->w->parkCreate), 404, 'not_found');
        // another kingdom's grant under ours
        $this->assertProblem($this->revoke('kingdom', $this->w->kA, $foreignGrant, $this->w->kingdomCreate), 404, 'not_found');
        // the global-admin grant is never reachable, not even by an admin
        $this->assertProblem($this->revoke('kingdom', $this->w->kA, $globalAdmin, $this->w->kingdomCreate), 404, 'not_found');
        $this->assertProblem($this->revoke('kingdom', $this->w->kA, $globalAdmin, $this->w->admin, $this->adminKey()), 404, 'not_found');
        $this->assertProblem($this->revoke('kingdom', $this->w->kA, 2147000000, $this->w->kingdomCreate), 404, 'not_found');
        foreach ([$parkGrant, $park2Grant, $foreignGrant, $kingdomGrant, $globalAdmin] as $aid) {
            $this->assertTrue($this->w->grantExists($aid));
        }
    }

    public function testRevokingNeedsCreate(): void
    {
        $aid = $this->w->grant($this->w->grantee, ['park_id' => $this->w->parkA], 'edit');
        $this->assertProblem($this->revoke('park', $this->w->parkA, $aid, $this->w->parkEdit), 403, 'forbidden');
        $this->assertProblem($this->revoke('park', $this->w->parkA, $aid, $this->w->kingdomEdit), 403, 'forbidden');
        $this->assertProblem($this->revoke('park', $this->w->parkA, $aid, $this->w->grantee), 403, 'forbidden');
        $this->assertTrue($this->w->grantExists($aid));
        $this->assertSame(204, $this->revoke('park', $this->w->parkA, $aid, $this->w->parkCreate)->status);
    }

    public function testAScopedAdminRowStaysWithTheGlobalAdmins(): void
    {
        // an old scoped admin row: listed, but only a global admin may remove it (the domain's own rule)
        $aid = $this->w->grant($this->w->grantee, ['kingdom_id' => $this->w->kA], 'admin');
        $this->assertSame('admin', array_column($this->json($this->listOf('kingdom', $this->w->kA, $this->w->kingdomCreate))['data'], 'role', 'authorization_id')[$aid]);
        $this->assertProblem($this->revoke('kingdom', $this->w->kA, $aid, $this->w->kingdomCreate), 403, 'forbidden');
        $this->assertTrue($this->w->grantExists($aid));
        $this->assertSame(204, $this->revoke('kingdom', $this->w->kA, $aid, $this->w->admin, $this->adminKey())->status);
    }

    public function testALegacyRowNamingTwoScopesNeedsCreateOverBoth(): void
    {
        // park A plus kingdom B: the path proves park A, the domain ranks kingdom B first; both must be covered
        $aid = $this->w->grant($this->w->grantee, ['park_id' => $this->w->parkA, 'kingdom_id' => $this->w->kB], 'edit');
        $this->assertProblem($this->revoke('park', $this->w->parkA, $aid, $this->w->parkCreate), 403, 'forbidden');
        $this->assertProblem($this->revoke('park', $this->w->parkA, $aid, $this->w->kingdomCreate), 403, 'forbidden');
        $this->assertTrue($this->w->grantExists($aid));
        $both = $this->w->player($this->w->kA, $this->w->parkA, 'W08 both kingdoms');
        $this->w->grant($both, ['kingdom_id' => $this->w->kA], 'create');
        $this->w->grant($both, ['kingdom_id' => $this->w->kB], 'create');
        $this->assertSame(204, $this->revoke('park', $this->w->parkA, $aid, $both)->status);
        $this->assertFalse($this->w->grantExists($aid));
    }

    // -- lists ---------------------------------------------------------------------------------------------------

    public function testListsNeedCreateAndShowOnlyTheirScope(): void
    {
        $this->assertProblem($this->listOf('kingdom', $this->w->kA, $this->w->kingdomEdit), 403, 'forbidden');
        $this->assertProblem($this->listOf('kingdom', $this->w->kA, $this->w->parkCreate), 403, 'forbidden');
        $this->assertProblem($this->listOf('park', $this->w->parkA, $this->w->parkEdit), 403, 'forbidden');
        $this->assertProblem($this->listOf('kingdom', 2147000000, $this->w->kingdomCreate), 404, 'not_found');

        $park = $this->json($this->listOf('park', $this->w->parkA, $this->w->kingdomCreate))['data'];
        $this->assertEqualsCanonicalizing([$this->w->parkCreate, $this->w->parkEdit], array_column($park, 'player_id'));
        $kingdom = $this->json($this->listOf('kingdom', $this->w->kA, $this->w->kingdomCreate))['data'];
        $this->assertEqualsCanonicalizing([$this->w->kingdomCreate, $this->w->kingdomEdit], array_column($kingdom, 'player_id'));
        foreach ($kingdom as $g) {
            $this->assertSame(['authorization_id', 'role', 'player_id', 'persona', 'officer_role', 'is_office', 'scope_type', 'scope_id', 'modified'], array_keys($g));
        }
    }
}
