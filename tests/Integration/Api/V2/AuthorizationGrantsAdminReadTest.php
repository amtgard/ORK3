<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/GrantsWriteFixture.php';

/**
 * Phase 3 W-08.3: the admin grant reads (GET /v2/admin/global-admins, GET /v2/admin/permissions) through the real kernel
 * and the compiled routes (run `php tools/api-spec/build.php` first). The global-admin list is not fixture-scoped (every
 * global admin in the sandbox is on it), so assertions look for the fixture's rows, never at the whole list's size.
 */
final class AuthorizationGrantsAdminReadTest extends ApiTestCase
{
    private GrantsWriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new GrantsWriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function adminKey(): array
    {
        return ['key_type' => 'secret', 'scopes' => ['admin:read'], 'owner_mundane_id' => $this->w->admin];
    }

    private function permissions(int $actor, array $query, ?array $key = null): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', '/v2/admin/permissions', ['key' => $key ?? $this->adminKey(), 'actor' => $actor, 'query' => $query]);
    }

    public function testBoundaries(): void
    {
        $this->assertBoundary('listAdminGlobalAdmins', []);
        $this->assertBoundary('listAdminPermissions', [], null, ['scope_type' => 'kingdom', 'scope_id' => $this->w->kA]);
    }

    public function testTheGlobalAdminListHasOnlyUnscopedAdminGrants(): void
    {
        $scopedAdmin = $this->w->grant($this->w->grantee, ['kingdom_id' => $this->w->kA], 'admin');
        $inert = $this->w->grant($this->w->grantee2, [], 'create');
        $r = $this->call('GET', '/v2/admin/global-admins', ['key' => $this->adminKey(), 'actor' => $this->w->admin]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AuthorizationScopeGrant');
        $rows = $this->json($r)['data'];
        $byId = array_column($rows, null, 'authorization_id');
        $mine = (int) $this->w->grantsOf($this->w->admin, [])[0]['authorization_id'];
        $this->assertSame(
            ['authorization_id' => $mine, 'role' => 'admin', 'player_id' => $this->w->admin, 'officer_role' => null, 'is_office' => false, 'scope_type' => 'ork', 'scope_id' => 0],
            array_intersect_key($byId[$mine], array_flip(['authorization_id', 'role', 'player_id', 'officer_role', 'is_office', 'scope_type', 'scope_id']))
        );
        $this->assertStringStartsWith('W08 admin', (string) $byId[$mine]['persona']);
        $this->assertArrayNotHasKey($scopedAdmin, $byId);
        $this->assertArrayNotHasKey($inert, $byId);
        foreach ($rows as $row) {
            $this->assertSame(['admin', 'ork', 0], [$row['role'], $row['scope_type'], $row['scope_id']]);
            $this->assertSame(['authorization_id', 'role', 'player_id', 'persona', 'officer_role', 'is_office', 'scope_type', 'scope_id', 'modified'], array_keys($row));
        }
    }

    public function testPermissionsListsOneScopeLikeItsOwnList(): void
    {
        $aid = $this->w->grant($this->w->grantee, ['kingdom_id' => $this->w->kA], 'create');
        $this->w->seat($this->w->grantee, $this->w->kA, 0, 'Regent', $aid);
        $r = $this->permissions($this->w->admin, ['scope_type' => 'kingdom', 'scope_id' => $this->w->kA]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AuthorizationScopeGrant');
        $rows = $this->json($r)['data'];
        $this->assertEqualsCanonicalizing([$this->w->kingdomCreate, $this->w->kingdomEdit, $this->w->grantee], array_column($rows, 'player_id'));
        $this->assertSame('regent', array_column($rows, 'officer_role', 'authorization_id')[$aid]);
        $this->assertTrue(array_column($rows, 'is_office', 'authorization_id')[$aid]);

        // the same rows as the scoped list an officer reads
        $scoped = $this->call('GET', "/v2/kingdoms/{$this->w->kA}/authorizations", ['key' => ['key_type' => 'secret', 'scopes' => ['org:write']], 'actor' => $this->w->kingdomCreate]);
        $this->assertSame($rows, $this->json($scoped)['data']);

        foreach (['park' => $this->w->parkA, 'event' => $this->w->event, 'unit' => $this->w->unit] as $type => $id) {
            $p = $this->permissions($this->w->admin, ['scope_type' => $type, 'scope_id' => $id]);
            $this->assertSame(200, $p->status, (string) $p->body);
            foreach ($this->json($p)['data'] as $row) {
                $this->assertSame([$type, $id], [$row['scope_type'], $row['scope_id']]);
            }
        }
        $units = $this->json($this->permissions($this->w->admin, ['scope_type' => 'unit', 'scope_id' => $this->w->unit]))['data'];
        $this->assertSame([$this->w->unitCreate], array_column($units, 'player_id'));
    }

    public function testOnlyAdminsReadThem(): void
    {
        // a kingdom create holder, even over the scope asked about, with a key that holds admin:read (it is dropped for a non-admin owner)
        $officerKey = ['key_type' => 'secret', 'scopes' => ['admin:read'], 'owner_mundane_id' => $this->w->kingdomCreate];
        $this->assertSame(403, $this->permissions($this->w->kingdomCreate, ['scope_type' => 'kingdom', 'scope_id' => $this->w->kA], $officerKey)->status);
        $this->assertSame(403, $this->call('GET', '/v2/admin/global-admins', ['key' => $officerKey, 'actor' => $this->w->kingdomCreate])->status);
        // a non-admin learns nothing about whether a scope exists
        $this->assertSame(403, $this->permissions($this->w->kingdomCreate, ['scope_type' => 'kingdom', 'scope_id' => 2147000000], $officerKey)->status);
        // an admin whose key lacks admin:read
        $noScope = ['key_type' => 'secret', 'scopes' => ['org:write'], 'owner_mundane_id' => $this->w->admin];
        $this->assertProblem($this->call('GET', '/v2/admin/global-admins', ['key' => $noScope, 'actor' => $this->w->admin]), 403, 'insufficient_scope');
        $this->assertProblem($this->permissions($this->w->admin, ['scope_type' => 'kingdom', 'scope_id' => $this->w->kA], $noScope), 403, 'insufficient_scope');
    }

    public function testPermissionsInputs(): void
    {
        $this->assertProblem($this->permissions($this->w->admin, ['scope_type' => 'kingdom', 'scope_id' => 2147000000]), 404, 'not_found');
        $this->assertProblem($this->permissions($this->w->admin, ['scope_type' => 'event', 'scope_id' => 2147000000]), 404, 'not_found');
        $this->assertProblem($this->permissions($this->w->admin, ['scope_type' => 'ork', 'scope_id' => 1]), 422, 'validation_failed');
        $this->assertProblem($this->permissions($this->w->admin, ['scope_type' => 'kingdom']), 422, 'validation_failed');
        $this->assertProblem($this->permissions($this->w->admin, ['scope_id' => $this->w->kA]), 422, 'validation_failed');
        $this->assertProblem($this->permissions($this->w->admin, ['scope_type' => 'kingdom', 'scope_id' => 0]), 422, 'validation_failed');
    }

    public function testNoRouteWritesAGlobalAdminGrant(): void
    {
        // U-P3-1: there is no write on /v2/admin/global-admins, and the scoped routes never reach the global-admin grant
        foreach (['POST', 'PUT', 'DELETE', 'PATCH'] as $method) {
            $r = $this->call($method, '/v2/admin/global-admins', ['key' => ['key_type' => 'secret', 'scopes' => ['admin:write', 'admin:read'], 'owner_mundane_id' => $this->w->admin], 'actor' => $this->w->admin, 'body' => ['player_id' => $this->w->grantee]]);
            $this->assertContains($r->status, [404, 405], $method . ' ' . $r->body);
        }
        $mine = (int) $this->w->grantsOf($this->w->admin, [])[0]['authorization_id'];
        $r = $this->call('DELETE', '/v2/admin/global-admins/' . $mine, ['key' => ['key_type' => 'secret', 'scopes' => ['admin:write'], 'owner_mundane_id' => $this->w->admin], 'actor' => $this->w->admin]);
        $this->assertContains($r->status, [404, 405]);
        $this->assertTrue($this->w->grantExists($mine));
        $this->assertSame([], $this->w->grantsOf($this->w->grantee, []));
    }
}
