<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/GrantsWriteFixture.php';

/**
 * Event and unit authorization grants (list, grant, revoke) through the real kernel and the compiled
 * routes (run `php tools/api-spec/build.php` first). Every count is scoped to fixture ids.
 */
final class AuthorizationGrantsEventUnitWriteTest extends ApiTestCase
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

    private function key(string $type): array
    {
        return ['key_type' => 'secret', 'scopes' => [$type === 'event' ? 'events:write' : 'org:write']];
    }

    private function adminKey(string $type, bool $adminWrite = true): array
    {
        $scopes = [$type === 'event' ? 'events:write' : 'org:write'];
        return ['key_type' => 'secret', 'scopes' => $adminWrite ? [...$scopes, 'admin:write'] : $scopes, 'owner_mundane_id' => $this->w->admin];
    }

    private function grant(string $type, int $id, int $actor, array $body, ?array $key = null, array $headers = []): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/authorizations/$type/$id", ['key' => $key ?? $this->key($type), 'actor' => $actor, 'body' => $body, 'headers' => $headers]);
    }

    private function revoke(string $type, int $id, int $authorizationId, int $actor, ?array $key = null): \Ork\Api\Kernel\Response
    {
        return $this->call('DELETE', "/v2/authorizations/$type/$id/$authorizationId", ['key' => $key ?? $this->key($type), 'actor' => $actor]);
    }

    private function listOf(string $type, int $id, int $actor, ?array $key = null): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', "/v2/authorizations/$type/$id", ['key' => $key ?? $this->key($type), 'actor' => $actor]);
    }

    private function idem(): array
    {
        $k = 'w08u-' . bin2hex(random_bytes(8));
        $this->idemKeys[] = $k;
        return ['Idempotency-Key' => $k];
    }

    // -- boundary ------------------------------------------------------------------------------------------------

    public function testBoundaries(): void
    {
        $eGrant = $this->w->grant($this->w->grantee, ['event_id' => $this->w->event], 'edit');
        $uGrant = $this->w->grant($this->w->grantee, ['unit_id' => $this->w->unit], 'edit');
        $body = ['player_id' => $this->w->grantee2, 'role' => 'edit'];
        $this->assertBoundary('listAuthorizations@event', ['scope_type' => 'event', 'scope_id' => $this->w->event]);
        $this->assertBoundary('createAuthorization@event', ['scope_type' => 'event', 'scope_id' => $this->w->event], $body);
        $this->assertBoundary('deleteAuthorization@event', ['scope_type' => 'event', 'scope_id' => $this->w->event, 'authorization_id' => $eGrant]);
        $this->assertBoundary('listAuthorizations@unit', ['scope_type' => 'unit', 'scope_id' => $this->w->unit]);
        $this->assertBoundary('createAuthorization@unit', ['scope_type' => 'unit', 'scope_id' => $this->w->unit], $body);
        $this->assertBoundary('deleteAuthorization@unit', ['scope_type' => 'unit', 'scope_id' => $this->w->unit, 'authorization_id' => $uGrant]);
        $this->assertSame(0, $this->w->grantCount($this->w->grantee2));
        $this->assertSame([], $this->w->membership($this->w->unit, $this->w->grantee2));
        $this->assertTrue($this->w->grantExists($eGrant));
        $this->assertTrue($this->w->grantExists($uGrant));
    }

    // -- events --------------------------------------------------------------------------------------------------

    public function testTheEventCreatorGrantsListsAndRevokes(): void
    {
        $r = $this->grant('event', $this->w->event, $this->w->eventOwner, ['player_id' => $this->w->grantee2, 'role' => 'create']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AuthorizationScopeGrant');
        $data = $this->json($r)['data'];
        $this->assertSame(['event', $this->w->event, 'create', $this->w->grantee2], [$data['scope_type'], $data['scope_id'], $data['role'], $data['player_id']]);
        $aid = $data['authorization_id'];
        $this->assertSame("/api/v2/authorizations/event/{$this->w->event}/$aid", $this->header($r, 'Location'));
        $this->assertCount(1, $this->w->grantsOf($this->w->grantee2, ['event_id' => $this->w->event]));
        $audit = $this->w->dangerAudit($this->w->grantee2, 'Authorization::AddAuthorization');
        $this->assertCount(1, $audit);
        $this->assertSame($this->w->eventOwner, (int) $audit[0]['by_whom_id']);
        $this->assertSame(['MundaneId' => $this->w->grantee2, 'Type' => 'Event', 'Id' => $this->w->event, 'Role' => 'create'], json_decode($audit[0]['parameters'], true));
        $this->assertSame($this->w->event, json_decode($audit[0]['post_state'], true)['event_id']);

        $list = $this->listOf('event', $this->w->event, $this->w->eventOwner);
        $this->assertSame(200, $list->status);
        $this->assertSame([$data], $this->json($list)['data']);

        $this->assertSame(204, $this->revoke('event', $this->w->event, $aid, $this->w->eventOwner)->status);
        $this->assertFalse($this->w->grantExists($aid));
        $this->assertCount(1, $this->w->dangerAudit($this->w->grantee2, 'Authorization::RemoveAuthorization'));
    }

    public function testEventAuthorityCascadesFromTheParkAndKingdomButNotFromEdit(): void
    {
        $this->assertSame(201, $this->grant('event', $this->w->event, $this->w->parkCreate, ['player_id' => $this->w->grantee, 'role' => 'edit'])->status);
        $this->assertSame(201, $this->grant('event', $this->w->event, $this->w->kingdomCreate, ['player_id' => $this->w->grantee, 'role' => 'create'])->status);
        foreach ([$this->w->parkEdit, $this->w->kingdomEdit, $this->w->foreign, $this->w->grantee2] as $who) {
            $this->assertProblem($this->grant('event', $this->w->event, $who, ['player_id' => $this->w->grantee2, 'role' => 'edit']), 403, 'forbidden');
            $this->assertProblem($this->listOf('event', $this->w->event, $who), 403, 'forbidden');
        }
        // an event `edit` holder cannot grant either
        $this->w->grant($this->w->grantee2, ['event_id' => $this->w->event], 'edit');
        $this->assertProblem($this->grant('event', $this->w->event, $this->w->grantee2, ['player_id' => $this->w->grantee2, 'role' => 'create']), 403, 'forbidden');
        $this->assertCount(1, $this->w->grantsOf($this->w->grantee2, ['event_id' => $this->w->event]));
        $this->assertCount(2, $this->w->grantsOf($this->w->grantee, ['event_id' => $this->w->event]));
    }

    public function testADraftEventIsNotFoundToCallersWhoCannotSeeIt(): void
    {
        $draft = $this->w->event(['kingdom_id' => $this->w->kA, 'park_id' => $this->w->parkA, 'mundane_id' => $this->w->eventOwner, 'unit_id' => 0, 'name' => 'W08 draft', 'status' => 'draft']);
        $this->assertProblem($this->grant('event', $draft, $this->w->foreign, ['player_id' => $this->w->foreign, 'role' => 'create']), 404, 'not_found');
        $this->assertProblem($this->listOf('event', $draft, $this->w->foreign), 404, 'not_found');
        $this->assertSame([], $this->w->grantsOf($this->w->foreign, ['event_id' => $draft]));
        $this->assertSame(201, $this->grant('event', $draft, $this->w->eventOwner, ['player_id' => $this->w->grantee, 'role' => 'edit'])->status);
        $this->assertProblem($this->grant('event', 2147000000, $this->w->eventOwner, ['player_id' => $this->w->grantee, 'role' => 'edit']), 404, 'not_found');
    }

    public function testAGrantOfAnotherEventOrTypeIsNotFoundUnderTheEventPath(): void
    {
        $other = $this->w->event(['kingdom_id' => $this->w->kA, 'park_id' => $this->w->parkA, 'mundane_id' => $this->w->eventOwner, 'unit_id' => 0, 'name' => 'W08 other', 'status' => 'published']);
        $otherGrant = $this->w->grant($this->w->grantee, ['event_id' => $other], 'edit');
        $parkGrant = $this->w->grant($this->w->grantee, ['park_id' => $this->w->parkA], 'edit');
        $unitGrant = $this->w->grant($this->w->grantee, ['unit_id' => $this->w->unit], 'edit');
        foreach ([$otherGrant, $parkGrant, $unitGrant] as $aid) {
            $this->assertProblem($this->revoke('event', $this->w->event, $aid, $this->w->eventOwner), 404, 'not_found');
            $this->assertProblem($this->revoke('event', $this->w->event, $aid, $this->w->kingdomCreate), 404, 'not_found');
            $this->assertTrue($this->w->grantExists($aid));
        }
        // the creator of one event is not the creator of another's grants through the wrong path, nor a stranger through the right one
        $this->assertProblem($this->revoke('event', $other, $otherGrant, $this->w->foreign), 403, 'forbidden');
        $this->assertTrue($this->w->grantExists($otherGrant));
    }

    public function testARowNamingAnEventAndAParkNeedsCreateOverBoth(): void
    {
        // The domain ranks the event first and would let the event's creator strip a park grant; the wrapper refuses.
        $aid = $this->w->grant($this->w->grantee, ['event_id' => $this->w->event, 'park_id' => $this->w->parkA2], 'create');
        $this->assertProblem($this->revoke('event', $this->w->event, $aid, $this->w->eventOwner), 403, 'forbidden');
        $this->assertProblem($this->revoke('event', $this->w->event, $aid, $this->w->parkCreate), 403, 'forbidden');
        $this->assertTrue($this->w->grantExists($aid));
        $this->assertSame([], $this->w->dangerAudit($this->w->grantee, 'Authorization::RemoveAuthorization'));
        // a kingdom create holder covers the event (through its park) and park A2
        $this->assertSame(204, $this->revoke('event', $this->w->event, $aid, $this->w->kingdomCreate)->status);
        $this->assertFalse($this->w->grantExists($aid));
    }

    // -- units ---------------------------------------------------------------------------------------------------

    public function testAUnitGrantAlsoAddsTheGranteeToTheRoster(): void
    {
        $r = $this->grant('unit', $this->w->unit, $this->w->unitCreate, ['player_id' => $this->w->grantee, 'role' => 'create']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AuthorizationScopeGrant');
        $aid = $this->json($r)['data']['authorization_id'];
        $this->assertSame(['unit', $this->w->unit], [$this->json($r)['data']['scope_type'], $this->json($r)['data']['scope_id']]);
        $member = $this->w->membership($this->w->unit, $this->w->grantee);
        $this->assertCount(1, $member);
        $this->assertSame(['member', 'Active', ''], [strtolower($member[0]['role']), $member[0]['active'], $member[0]['title']]);
        $audit = $this->w->dangerAudit($this->w->grantee, 'Authorization::AddAuthorization');
        $this->assertCount(1, $audit);
        $this->assertSame($this->w->unitCreate, (int) $audit[0]['by_whom_id']);
        $this->assertSame(['MundaneId' => $this->w->grantee, 'Type' => 'Unit', 'Id' => $this->w->unit, 'Role' => 'create'], json_decode($audit[0]['parameters'], true));

        $ids = array_column($this->json($this->listOf('unit', $this->w->unit, $this->w->unitCreate))['data'], 'player_id');
        $this->assertEqualsCanonicalizing([$this->w->unitCreate, $this->w->grantee], $ids);

        // revoking leaves the roster as it is (website parity)
        $this->assertSame(204, $this->revoke('unit', $this->w->unit, $aid, $this->w->unitCreate)->status);
        $this->assertFalse($this->w->grantExists($aid));
        $this->assertCount(1, $this->w->membership($this->w->unit, $this->w->grantee));
    }

    public function testARetiredUnitRefusesGrantsButStillRevokes(): void
    {
        $existing = $this->w->grant($this->w->grantee2, ['unit_id' => $this->w->unit], 'edit');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "unit SET active = 'Retired' WHERE unit_id = ?")->execute([$this->w->unit]);

        $r = $this->grant('unit', $this->w->unit, $this->w->unitCreate, ['player_id' => $this->w->grantee, 'role' => 'edit']);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame(0, $this->w->grantCount($this->w->grantee));
        $this->assertSame([], $this->w->membership($this->w->unit, $this->w->grantee));
        $this->assertSame([], $this->w->dangerAudit($this->w->grantee, 'Authorization::AddAuthorization'));
        // an admin through admin:write is refused the same way
        $this->assertProblem($this->grant('unit', $this->w->unit, $this->w->admin, ['player_id' => $this->w->grantee, 'role' => 'edit'], $this->adminKey('unit')), 409, 'conflict');
        $this->assertSame(0, $this->w->grantCount($this->w->grantee));

        // the list and revoke still work, so the grants can be cleaned up
        $this->assertSame(200, $this->listOf('unit', $this->w->unit, $this->w->unitCreate)->status);
        $this->assertSame(204, $this->revoke('unit', $this->w->unit, $existing, $this->w->unitCreate)->status);
        $this->assertFalse($this->w->grantExists($existing));
    }

    public function testACurrentMemberKeepsTheirRoleAndAFormerOneIsRestored(): void
    {
        $this->w->fx->insert('unit_mundane', ['unit_id' => $this->w->unit, 'mundane_id' => $this->w->grantee, 'role' => 'captain', 'title' => 'Captain', 'active' => 'Active']);
        $this->w->fx->insert('unit_mundane', ['unit_id' => $this->w->unit, 'mundane_id' => $this->w->grantee2, 'role' => 'lord', 'title' => 'Old', 'active' => 'Retired']);
        $this->assertSame(201, $this->grant('unit', $this->w->unit, $this->w->unitCreate, ['player_id' => $this->w->grantee, 'role' => 'edit'])->status);
        $this->assertSame(201, $this->grant('unit', $this->w->unit, $this->w->unitCreate, ['player_id' => $this->w->grantee2, 'role' => 'edit'])->status);
        $current = $this->w->membership($this->w->unit, $this->w->grantee);
        $this->assertCount(1, $current);
        $this->assertSame(['captain', 'Captain', 'Active'], [$current[0]['role'], $current[0]['title'], $current[0]['active']]);
        $former = $this->w->membership($this->w->unit, $this->w->grantee2);
        $this->assertCount(1, $former);
        $this->assertSame(['member', '', 'Active'], [strtolower($former[0]['role']), $former[0]['title'], $former[0]['active']]);
    }

    public function testOnlyUnitCreateHoldersGrantOverAUnit(): void
    {
        // a kingdom create holder whose players are on the roster manages the unit on the website, but not grants here
        $this->w->fx->insert('unit_mundane', ['unit_id' => $this->w->unit, 'mundane_id' => $this->w->unitCreate, 'role' => 'captain', 'title' => '', 'active' => 'Active']);
        foreach ([$this->w->kingdomCreate, $this->w->parkCreate, $this->w->foreign, $this->w->grantee] as $who) {
            $this->assertProblem($this->grant('unit', $this->w->unit, $who, ['player_id' => $who, 'role' => 'create']), 403, 'forbidden');
            $this->assertProblem($this->listOf('unit', $this->w->unit, $who), 403, 'forbidden');
        }
        // a unit edit holder cannot grant
        $this->w->grant($this->w->grantee2, ['unit_id' => $this->w->unit], 'edit');
        $this->assertProblem($this->grant('unit', $this->w->unit, $this->w->grantee2, ['player_id' => $this->w->grantee2, 'role' => 'create']), 403, 'forbidden');
        $this->assertSame([], $this->w->grantsOf($this->w->kingdomCreate, ['unit_id' => $this->w->unit]));
        $this->assertSame([], $this->w->membership($this->w->unit, $this->w->kingdomCreate));
        $this->assertSame([], $this->w->membership($this->w->unit, $this->w->foreign));
        $this->assertCount(1, $this->w->grantsOf($this->w->grantee2, ['unit_id' => $this->w->unit]));
        $this->assertProblem($this->listOf('unit', 2147000000, $this->w->unitCreate), 404, 'not_found');
    }

    public function testALegendIsNeitherGrantedNorAddedToTheRoster(): void
    {
        $r = $this->grant('unit', $this->w->unit, $this->w->unitCreate, ['player_id' => $this->w->legend, 'role' => 'edit']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.player_id', $this->json($r)['errors'][0]['field'] ?? null);
        $this->assertSame(0, $this->w->grantCount($this->w->legend));
        $this->assertSame([], $this->w->membership($this->w->unit, $this->w->legend));
        $this->assertProblem($this->grant('event', $this->w->event, $this->w->eventOwner, ['player_id' => $this->w->legend, 'role' => 'edit']), 422, 'validation_failed');
    }

    public function testAUnitGrantReplaysOnTheSameIdempotencyKey(): void
    {
        $h = $this->idem();
        $body = ['player_id' => $this->w->grantee, 'role' => 'create'];
        $first = $this->grant('unit', $this->w->unit, $this->w->unitCreate, $body, null, $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $replay = $this->grant('unit', $this->w->unit, $this->w->unitCreate, $body, null, $h);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame((string) $first->body, (string) $replay->body);
        $this->assertCount(1, $this->w->grantsOf($this->w->grantee, ['unit_id' => $this->w->unit]));
        $this->assertCount(1, $this->w->membership($this->w->unit, $this->w->grantee));
        $this->assertCount(1, $this->w->dangerAudit($this->w->grantee, 'Authorization::AddAuthorization'));
    }

    public function testUnitAndEventRefuseUnknownPropertiesAndTheAdminRole(): void
    {
        foreach (['unit' => $this->w->unitCreate, 'event' => $this->w->eventOwner] as $type => $actor) {
            $id = $type === 'unit' ? $this->w->unit : $this->w->event;
            $this->assertProblem($this->grant($type, $id, $actor, ['player_id' => $this->w->grantee, 'role' => 'edit', 'unit_id' => 1]), 422, 'validation_failed');
            $this->assertProblem($this->grant($type, $id, $actor, ['player_id' => $this->w->grantee, 'role' => 'admin']), 422, 'validation_failed');
        }
        $this->assertSame(0, $this->w->grantCount($this->w->grantee));
        $this->assertSame([], $this->w->membership($this->w->unit, $this->w->grantee));
    }

    public function testAGrantOfAnotherUnitIsNotFoundUnderTheUnitPath(): void
    {
        $other = $this->w->unit('W08 other unit');
        $otherGrant = $this->w->grant($this->w->grantee, ['unit_id' => $other], 'create');
        $this->w->grant($this->w->unitCreate, ['unit_id' => $other], 'edit');
        $this->assertProblem($this->revoke('unit', $this->w->unit, $otherGrant, $this->w->unitCreate), 404, 'not_found');
        // edit over the other unit is not enough through its own path
        $this->assertProblem($this->revoke('unit', $other, $otherGrant, $this->w->unitCreate), 403, 'forbidden');
        $this->assertTrue($this->w->grantExists($otherGrant));
    }

    public function testAnActingKeyGrantsOverAUnitAsItsOwner(): void
    {
        $key = ['key_type' => 'secret', 'scopes' => ['org:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->unitCreate];
        $r = $this->call('POST', "/v2/authorizations/unit/{$this->w->unit}", ['key' => $key, 'body' => ['player_id' => $this->w->grantee, 'role' => 'edit']]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame($this->w->unitCreate, (int) $this->auditRows($this->lastRequest->requestId)[0]['actor_mundane_id']);
        $this->assertSame($this->w->unitCreate, (int) $this->w->dangerAudit($this->w->grantee, 'Authorization::AddAuthorization')[0]['by_whom_id']);
        $this->assertCount(1, $this->w->membership($this->w->unit, $this->w->grantee));
    }

    public function testAGlobalAdminNeedsAnAdminWriteKeyForEventsAndUnits(): void
    {
        $body = ['player_id' => $this->w->grantee, 'role' => 'edit'];
        $this->assertProblem($this->grant('unit', $this->w->unit, $this->w->admin, $body, $this->adminKey('unit', false)), 403, 'insufficient_scope');
        $this->assertProblem($this->grant('event', $this->w->event, $this->w->admin, $body, $this->adminKey('event', false)), 403, 'insufficient_scope');
        $this->assertSame(0, $this->w->grantCount($this->w->grantee));
        $this->assertSame([], $this->w->membership($this->w->unit, $this->w->grantee));
        $this->assertSame(201, $this->grant('unit', $this->w->unit, $this->w->admin, $body, $this->adminKey('unit'))->status);
        $this->assertSame(201, $this->grant('event', $this->w->event, $this->w->admin, $body, $this->adminKey('event'))->status);
        $this->assertCount(1, $this->w->membership($this->w->unit, $this->w->grantee));
    }
}
