<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W09WriteFixture.php';

/**
 * Phase 3 W-09: the Units write routes through the real kernel and the compiled routes (run
 * `php tools/api-spec/build.php` first). The fixture (W09WriteFixture) is one kingdom with a park, a household with a
 * manager and a member, and one player per authority level; units the API creates are removed with their rosters,
 * grants and audit rows.
 */
final class UnitsWriteTest extends ApiTestCase
{
    private const OFFICE = ['key_type' => 'secret', 'scopes' => ['org:write']];

    private W09WriteFixture $w;
    /** @var list<string> idempotency keys to remove */
    private array $idemKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W09WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->idemKeys as $k) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $k)]);
            }
        }
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /** A request as $actor (null: key only), with an optional body and headers. */
    private function send(string $method, string $path, ?int $actor, ?array $body = null, ?array $key = null, array $headers = []): \Ork\Api\Kernel\Response
    {
        $o = ['key' => $key ?? self::OFFICE];
        if ($actor !== null) {
            $o['actor'] = $actor;
        }
        if ($body !== null) {
            $o['body'] = $body;
        }
        if ($headers !== []) {
            $o['headers'] = $headers;
        }
        return $this->call($method, $path, $o);
    }

    private function idem(): array
    {
        $k = 'w09-' . bin2hex(random_bytes(8));
        $this->idemKeys[] = $k;
        return ['Idempotency-Key' => $k];
    }

    /** Units whose name starts with the fixture tag and $suffix. */
    private function unitsNamed(string $suffix): int
    {
        return $this->w->count('unit', 'name LIKE ?', ["{$this->w->tag}{$suffix}%"]);
    }

    private function newUnit(array $over = []): array
    {
        return $over + ['name' => "{$this->w->tag} New", 'type' => 'household', 'description' => 'About us', 'history' => 'Long ago', 'url' => 'https://example.org/new'];
    }

    private function created(\Ork\Api\Kernel\Response $r): int
    {
        $this->assertSame(201, $r->status, (string) $r->body);
        return $this->w->track($this->json($r)['data']['unit_id']);
    }

    private function actingKey(int $owner, array $scopes = ['org:write']): array
    {
        return ['key_type' => 'secret', 'scopes' => $scopes, 'acts_as_owner' => 1, 'owner_mundane_id' => $owner];
    }

    // ---- W-09.1: POST /units ------------------------------------------------------------------------------------

    public function testCreateUnitBoundaryCases(): void
    {
        $this->assertBoundary('createUnit', [], $this->newUnit());
        $this->assertSame(0, $this->unitsNamed(' New'), 'no boundary case reached the domain');
    }

    public function testAnySignedInPlayerCreatesAHouseholdAndBecomesItsManager(): void
    {
        $r = $this->send('POST', '/v2/units', $this->w->stranger, $this->newUnit());
        $id = $this->created($r);
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/units/$id", $this->header($r, 'Location'));
        $this->assertSame("{$this->w->tag} New", $d['name']);
        $this->assertSame('household', $d['type']);
        $this->assertTrue($d['active']);
        $this->assertSame('About us', $d['description']);
        $this->assertSame('https://example.org/new', $d['url']);
        $this->assertMatchesSchema($r, 'Unit');
        // the same body GET /units/{id} returns
        $get = $this->call('GET', "/v2/units/$id", ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]);
        $this->assertSame($d, $this->json($get)['data']);
        // the creator is the manager and the first member
        $this->assertSame(1, $this->w->count('authorization', 'unit_id = ? AND mundane_id = ? AND role = ?', [$id, $this->w->stranger, 'create']));
        $m = $this->w->row('SELECT role, title, active FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_id = ? AND mundane_id = ?', [$id, $this->w->stranger]);
        $this->assertSame(['role' => 'lord', 'title' => 'Founder', 'active' => 'Active'], $m);
        $this->assertSame($this->w->stranger, (int) $this->w->audit('Unit::CreateUnit', 'Unit', $id)['by_whom_id']);
    }

    public function testCreatingACompanySetsTheCreatorsCompanyAndASecondOneIs409(): void
    {
        $first = $this->send('POST', '/v2/units', $this->w->stranger, $this->newUnit(['type' => 'company', 'name' => "{$this->w->tag} CoA"]));
        $id = $this->created($first);
        $this->assertSame('company', $this->json($first)['data']['type']);
        $this->assertSame($id, (int) $this->w->row('SELECT company_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?', [$this->w->stranger])['company_id']);
        $this->assertSame('captain', $this->w->row('SELECT role FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_id = ? AND mundane_id = ?', [$id, $this->w->stranger])['role']);

        $second = $this->send('POST', '/v2/units', $this->w->stranger, $this->newUnit(['type' => 'company', 'name' => "{$this->w->tag} CoB"]));
        $this->assertProblem($second, 409, 'conflict');
        $this->assertSame(0, $this->unitsNamed(' CoB'), 'no second company was created');
        $this->assertSame($id, (int) $this->w->row('SELECT company_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?', [$this->w->stranger])['company_id'], 'the first company stays');
        // a household is still allowed
        $this->created($this->send('POST', '/v2/units', $this->w->stranger, $this->newUnit(['name' => "{$this->w->tag} HouseB"])));
    }

    public function testCreateUnitReplaysOnTheSameIdempotencyKey(): void
    {
        $h = $this->idem();
        $first = $this->send('POST', '/v2/units', $this->w->stranger, $this->newUnit(), null, $h);
        $id = $this->created($first);
        $replay = $this->send('POST', '/v2/units', $this->w->stranger, $this->newUnit(), null, $h);
        $this->assertSame(201, $replay->status);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame((string) $first->body, (string) $replay->body);
        $this->assertSame(1, $this->unitsNamed(' New'), 'one unit, not two');
        $this->assertSame($id, $this->json($replay)['data']['unit_id']);
    }

    public function testCreateUnitRefusesBadInput(): void
    {
        foreach ([
            ['name' => '   '], ['name' => str_repeat('x', 101)], ['type' => 'event'], ['type' => 'party'],
            ['url' => 'ftp://example.org/x'], ['url' => 'javascript:alert(1)'],
        ] as $bad) {
            $this->assertProblem($this->send('POST', '/v2/units', $this->w->stranger, $this->newUnit($bad)), 422, 'validation_failed');
        }
        $this->assertProblem($this->send('POST', '/v2/units', $this->w->stranger, ['type' => 'household']), 422, 'validation_failed');
        $this->assertSame(0, $this->unitsNamed(' New'));
    }

    public function testAnActingKeyCreatesAUnitAsItsOwner(): void
    {
        $r = $this->send('POST', '/v2/units', null, $this->newUnit(), $this->actingKey($this->w->stranger));
        $id = $this->created($r);
        $this->assertSame($this->w->stranger, (int) $this->w->audit('Unit::CreateUnit', 'Unit', $id)['by_whom_id'], 'the domain audit names the owner');
        $this->assertSame(1, $this->w->count('authorization', 'unit_id = ? AND mundane_id = ?', [$id, $this->w->stranger]));
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $write);
        $this->assertSame($this->w->stranger, (int) $write[0]['actor_mundane_id'], 'the request.write row names the owner');
    }

    // ---- W-09.1: PATCH /units/{unit_id} -------------------------------------------------------------------------

    public function testUpdateUnitBoundaryCases(): void
    {
        $this->assertBoundary('updateUnit', ['unit_id' => $this->w->unit], ['name' => "{$this->w->tag} Renamed"]);
        $this->assertSame("{$this->w->tag} House", $this->w->unitRow($this->w->unit)['name']);
    }

    public function testPatchMergesOverTheStoredRowAndNullClears(): void
    {
        $u = $this->w->unit;
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'unit SET description = ?, history = ?, url = ? WHERE unit_id = ?')
            ->execute(['Old description', 'Old history', 'https://example.org/old', $u]);
        // only the url is sent: name, description and history survive (SetUnit alone would blank them)
        $r = $this->send('PATCH', "/v2/units/$u", $this->w->manager, ['url' => 'https://example.org/changed']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame('https://example.org/changed', $d['url']);
        $this->assertSame('Old description', $d['description']);
        $this->assertSame('Old history', $d['history']);
        $this->assertSame("{$this->w->tag} House", $d['name']);
        $this->assertMatchesSchema($r, 'Unit');
        // null clears a nullable property; the rest stays
        $r = $this->send('PATCH', "/v2/units/$u", $this->w->manager, ['history' => null, 'name' => "{$this->w->tag} Renamed"]);
        $d = $this->json($r)['data'];
        $this->assertNull($d['history']);
        $this->assertSame("{$this->w->tag} Renamed", $d['name']);
        $this->assertSame('Old description', $d['description']);
        $this->assertSame('Household', $this->w->unitRow($u)['type'], 'the type is not a PATCH property');
        // an empty body changes nothing
        $this->assertSame(200, $this->send('PATCH', "/v2/units/$u", $this->w->manager, [])->status);
        $this->assertSame('Old description', $this->w->unitRow($u)['description']);
    }

    public function testPatchCannotReachTheTypeTheRetirementOrTheHeraldry(): void
    {
        $u = $this->w->unit;
        foreach ([['type' => 'company'], ['active' => false], ['heraldry' => 'AAAA'], ['unit_id' => 1]] as $body) {
            $r = $this->send('PATCH', "/v2/units/$u", $this->w->manager, $body);
            $this->assertProblem($r, 422, 'validation_failed');
        }
        $row = $this->w->unitRow($u);
        $this->assertSame('Household', $row['type']);
        $this->assertSame('Active', $row['active']);
    }

    public function testPatchRefusesAnOutsiderAndChangesNothing(): void
    {
        $u = $this->w->unit;
        foreach ([$this->w->stranger, $this->w->far, $this->w->member] as $who) {
            $this->assertProblem($this->send('PATCH', "/v2/units/$u", $who, ['name' => "{$this->w->tag} Hijack"]), 403, 'forbidden');
        }
        $this->assertSame(0, $this->unitsNamed(' Hijack'));
        $this->assertSame("{$this->w->tag} House", $this->w->unitRow($u)['name']);
        $this->assertProblem($this->send('PATCH', '/v2/units/999999999', $this->w->manager, ['name' => 'x']), 404, 'not_found');
    }

    public function testPatchRefusesBadValues(): void
    {
        $u = $this->w->unit;
        foreach ([['name' => ''], ['name' => ' '], ['name' => null], ['url' => 'mailto:a@example.org'], ['description' => str_repeat('x', 20001)]] as $bad) {
            $this->assertProblem($this->send('PATCH', "/v2/units/$u", $this->w->manager, $bad), 422, 'validation_failed');
        }
        $this->assertSame("{$this->w->tag} House", $this->w->unitRow($u)['name']);
    }

    public function testAnActingKeyPatchesAsItsOwner(): void
    {
        $u = $this->w->unit;
        $r = $this->send('PATCH', "/v2/units/$u", null, ['url' => 'https://example.org/acting'], $this->actingKey($this->w->manager));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('https://example.org/acting', $this->w->unitRow($u)['url']);
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $write);
        $this->assertSame($this->w->manager, (int) $write[0]['actor_mundane_id'], 'the request.write row names the owner');
        // the owner's authority is what counts: a key owned by a stranger is refused
        $this->assertProblem($this->send('PATCH', "/v2/units/$u", null, ['url' => 'https://example.org/x'], $this->actingKey($this->w->stranger)), 403, 'forbidden');
    }

    // ---- W-09.1: PUT/DELETE /units/{unit_id}/retirement ---------------------------------------------------------

    public function testRetirementBoundaryCases(): void
    {
        $this->assertBoundary('retireUnit', ['unit_id' => $this->w->unit]);
        $this->assertBoundary('restoreUnit', ['unit_id' => $this->w->unit]);
        $this->assertSame('Active', $this->w->unitRow($this->w->unit)['active']);
    }

    public function testAManagerRetiresAUnitAndAnOfficerRestoresIt(): void
    {
        $u = $this->w->unit;
        $r = $this->send('PUT', "/v2/units/$u/retirement", $this->w->manager);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertFalse($this->json($r)['data']['active']);
        $this->assertMatchesSchema($r, 'Unit');
        $this->assertSame('Retired', $this->w->unitRow($u)['active']);
        $this->assertSame($this->w->manager, (int) $this->w->audit('Unit::RetireUnit', 'Unit', $u)['by_whom_id']);
        // repeating is harmless
        $this->assertSame(200, $this->send('PUT', "/v2/units/$u/retirement", $this->w->manager)->status);

        // the unit's own manager is not a unit officer: restoring is the roster's officers' job
        $this->assertProblem($this->send('DELETE', "/v2/units/$u/retirement", $this->w->manager), 403, 'forbidden');
        $this->assertSame('Retired', $this->w->unitRow($u)['active']);
        $r = $this->send('DELETE', "/v2/units/$u/retirement", $this->w->officer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame('Active', $this->w->unitRow($u)['active']);
        $this->assertSame($this->w->officer, (int) $this->w->audit('Unit::RestoreUnit', 'Unit', $u)['by_whom_id']);
    }

    public function testRetirementRefusesOutsidersAndChangesNothing(): void
    {
        $u = $this->w->unit;
        foreach ([$this->w->stranger, $this->w->far, $this->w->member] as $who) {
            $this->assertProblem($this->send('PUT', "/v2/units/$u/retirement", $who), 403, 'forbidden');
        }
        $this->assertSame('Active', $this->w->unitRow($u)['active']);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "unit SET active = 'Retired' WHERE unit_id = ?")->execute([$u]);
        foreach ([$this->w->stranger, $this->w->far, $this->w->member] as $who) {
            $this->assertProblem($this->send('DELETE', "/v2/units/$u/retirement", $who), 403, 'forbidden');
        }
        $this->assertSame('Retired', $this->w->unitRow($u)['active']);
        $this->assertProblem($this->send('PUT', '/v2/units/999999999/retirement', $this->w->manager), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', '/v2/units/999999999/retirement', $this->w->officer), 404, 'not_found');
    }

    public function testAnActingKeyRetiresAsItsOwner(): void
    {
        $u = $this->w->unit;
        $r = $this->send('PUT', "/v2/units/$u/retirement", null, null, $this->actingKey($this->w->manager));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->w->manager, (int) $this->w->audit('Unit::RetireUnit', 'Unit', $u)['by_whom_id'], 'the domain audit names the owner');
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame($this->w->manager, (int) $write[0]['actor_mundane_id']);
    }

    // ---- W-09.1: PUT /units/{unit_id}/type ----------------------------------------------------------------------

    public function testSetUnitTypeBoundaryCases(): void
    {
        $this->assertBoundary('setUnitType', ['unit_id' => $this->w->unit], ['type' => 'company']);
        $this->assertSame('Household', $this->w->unitRow($this->w->unit)['type']);
    }

    public function testAManagerConvertsAUnitBothWaysAndTheSameTypeIsANoOp(): void
    {
        $u = $this->w->unit;
        $r = $this->send('PUT', "/v2/units/$u/type", $this->w->manager, ['type' => 'company']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('company', $this->json($r)['data']['type']);
        $this->assertMatchesSchema($r, 'Unit');
        $this->assertSame('Company', $this->w->unitRow($u)['type']);
        // repeating the same type is a no-op, not a 422
        $this->assertSame(200, $this->send('PUT', "/v2/units/$u/type", $this->w->manager, ['type' => 'company'])->status);
        $r = $this->send('PUT', "/v2/units/$u/type", $this->w->manager, ['type' => 'household']);
        $this->assertSame('household', $this->json($r)['data']['type']);
        $this->assertSame('Household', $this->w->unitRow($u)['type']);
        $this->assertProblem($this->send('PUT', "/v2/units/$u/type", $this->w->manager, ['type' => 'event']), 422, 'validation_failed');
    }

    public function testAnEventUnitCannotBeConverted(): void
    {
        $e = $this->w->unit("{$this->w->tag} Evt", 'Event');
        $this->w->grantUnit($this->w->manager, $e);
        $this->assertProblem($this->send('PUT', "/v2/units/$e/type", $this->w->manager, ['type' => 'company']), 409, 'conflict');
        $this->assertSame('Event', $this->w->unitRow($e)['type']);
    }

    public function testSetUnitTypeRefusesOutsidersAndChangesNothing(): void
    {
        $u = $this->w->unit;
        foreach ([$this->w->stranger, $this->w->far, $this->w->member] as $who) {
            $this->assertProblem($this->send('PUT', "/v2/units/$u/type", $who, ['type' => 'company']), 403, 'forbidden');
        }
        $this->assertSame('Household', $this->w->unitRow($u)['type']);
        $this->assertProblem($this->send('PUT', '/v2/units/999999999/type', $this->w->manager, ['type' => 'company']), 404, 'not_found');
    }

    public function testAnActingKeyConvertsAsItsOwner(): void
    {
        $u = $this->w->unit;
        $r = $this->send('PUT', "/v2/units/$u/type", null, ['type' => 'company'], $this->actingKey($this->w->manager));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('Company', $this->w->unitRow($u)['type']);
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame($this->w->manager, (int) $write[0]['actor_mundane_id']);
    }

    // ---- W-09.2: members ----------------------------------------------------------------------------------------

    private function memberRow(int $memberId): array
    {
        return $this->w->row('SELECT * FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_mundane_id = ?', [$memberId]);
    }

    private function unitGrants(int $unit, int $player): int
    {
        return $this->w->count('authorization', 'unit_id = ? AND mundane_id = ?', [$unit, $player]);
    }

    /** The unit's roster as GET /units/{id}/members lists it, keyed by unit_member_id. */
    private function roster(int $unit): array
    {
        $r = $this->call('GET', "/v2/units/$unit/members", ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]);
        $out = [];
        foreach ($this->json($r)['data'] as $m) {
            $out[$m['unit_member_id']] = $m;
        }
        return $out;
    }

    public function testMemberBoundaryCases(): void
    {
        $u = $this->w->unit;
        $newcomer = $this->w->person('Boundary');
        $this->assertBoundary('createUnitMember', ['unit_id' => $u], ['player_id' => $newcomer, 'role' => 'member']);
        $this->assertBoundary('updateUnitMember', ['unit_id' => $u, 'unit_member_id' => $this->w->unitMemberMember], ['title' => 'Boundary']);
        $this->assertBoundary('deleteUnitMember', ['unit_id' => $u, 'unit_member_id' => $this->w->unitMemberMember]);
        $this->assertSame(0, $this->w->count('unit_mundane', 'unit_id = ? AND mundane_id = ?', [$u, $newcomer]));
        $this->assertSame('Squire', $this->memberRow($this->w->unitMemberMember)['title']);
    }

    public function testAManagerAddsAMemberAndTheRosterShowsIt(): void
    {
        $u = $this->w->unit;
        $p = $this->w->person('Joiner');
        $r = $this->send('POST', "/v2/units/$u/members", $this->w->manager, ['player_id' => $p, 'role' => 'captain', 'title' => 'Marshal']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/units/$u/members/{$d['unit_member_id']}", $this->header($r, 'Location'));
        $this->assertSame('captain', $d['role']);
        $this->assertSame('Marshal', $d['title']);
        $this->assertSame($p, $d['player']['player_id']);
        $this->assertMatchesSchema($r, 'UnitMember');
        $this->assertSame($d, $this->roster($u)[$d['unit_member_id']], 'the same body the member list shows');
        $row = $this->memberRow($d['unit_member_id']);
        $this->assertSame(['unit_id' => $u, 'mundane_id' => $p, 'active' => 'Active'], ['unit_id' => (int) $row['unit_id'], 'mundane_id' => (int) $row['mundane_id'], 'active' => $row['active']]);
        $this->assertSame(0, $this->unitGrants($u, $p), 'a member is not a manager');
        // no title: stored empty, listed as null
        $q = $this->w->person('Joiner2');
        $r = $this->send('POST', "/v2/units/$u/members", $this->w->manager, ['player_id' => $q, 'role' => 'member']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertNull($this->json($r)['data']['title']);
    }

    public function testAddingARetiredMemberRevivesTheMembershipAndAnActiveOneIs409(): void
    {
        $u = $this->w->unit;
        $p = $this->w->person('Returner');
        $old = $this->w->addMember($u, $p, 'member', 'Old title', 'Retired');
        $r = $this->send('POST', "/v2/units/$u/members", $this->w->manager, ['player_id' => $p, 'role' => 'lord', 'title' => 'New title']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame($old, $this->json($r)['data']['unit_member_id'], 'the retired row is revived, not duplicated');
        $row = $this->memberRow($old);
        $this->assertSame(['Active', 'lord', 'New title'], [$row['active'], $row['role'], $row['title']]);
        $this->assertSame(1, $this->w->count('unit_mundane', 'unit_id = ? AND mundane_id = ?', [$u, $p]));
        // already active
        $again = $this->send('POST', "/v2/units/$u/members", $this->w->manager, ['player_id' => $p, 'role' => 'member']);
        $this->assertProblem($again, 409, 'conflict');
        $this->assertSame(1, $this->w->count('unit_mundane', 'unit_id = ? AND mundane_id = ?', [$u, $p]));
    }

    public function testAddMemberRefusesAnUnknownPlayerALegendAndBadInput(): void
    {
        $u = $this->w->unit;
        $r = $this->send('POST', "/v2/units/$u/members", $this->w->manager, ['player_id' => 999999999, 'role' => 'member']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.player_id', array_column($this->json($r)['errors'], 'field'));
        $r = $this->send('POST', "/v2/units/$u/members", $this->w->manager, ['player_id' => $this->w->legend, 'role' => 'member']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.player_id', array_column($this->json($r)['errors'], 'field'));
        $this->assertSame(0, $this->w->count('unit_mundane', 'unit_id = ? AND mundane_id IN (?, ?)', [$u, $this->w->legend, 999999999]));
        foreach ([['role' => 'king'], ['role' => 'member', 'title' => str_repeat('x', 101)], ['player_id' => 0]] as $bad) {
            $this->assertProblem($this->send('POST', "/v2/units/$u/members", $this->w->manager, $bad + ['player_id' => $this->w->stranger, 'role' => 'member']), 422, 'validation_failed');
        }
        $this->assertProblem($this->send('POST', "/v2/units/$u/members", $this->w->manager, ['player_id' => $this->w->stranger]), 422, 'validation_failed');
        $this->assertSame(0, $this->w->count('unit_mundane', 'unit_id = ? AND mundane_id = ?', [$u, $this->w->stranger]));
    }

    public function testMemberWritesRefuseOutsidersAndChangeNothing(): void
    {
        $u = $this->w->unit;
        $target = $this->w->unitMemberMember;
        $p = $this->w->person('Refused');
        foreach ([$this->w->stranger, $this->w->far, $this->w->member] as $who) {
            $this->assertProblem($this->send('POST', "/v2/units/$u/members", $who, ['player_id' => $p, 'role' => 'member']), 403, 'forbidden');
            $this->assertProblem($this->send('PATCH', "/v2/units/$u/members/$target", $who, ['title' => 'Hijack']), 403, 'forbidden');
            $this->assertProblem($this->send('PATCH', "/v2/units/$u/members/$target", $who, ['active' => false]), 403, 'forbidden');
            $this->assertProblem($this->send('DELETE', "/v2/units/$u/members/$target", $who), 403, 'forbidden');
        }
        $this->assertSame(0, $this->w->count('unit_mundane', 'unit_id = ? AND mundane_id = ?', [$u, $p]));
        $row = $this->memberRow($target);
        $this->assertSame(['Squire', 'Active'], [$row['title'], $row['active']]);
    }

    public function testAMemberOfAnotherUnitIs404EvenForTheManagerOfBoth(): void
    {
        $u = $this->w->unit;
        $other = $this->w->unit("{$this->w->tag} Other");
        $this->w->grantUnit($this->w->manager, $other);
        $theirs = $this->w->addMember($other, $this->w->stranger, 'member', 'Theirs');
        // the manager of $u names a membership of $other under $u's path: refused, and nothing changes
        $this->assertProblem($this->send('PATCH', "/v2/units/$u/members/$theirs", $this->w->manager, ['title' => 'Stolen']), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', "/v2/units/$u/members/$theirs", $this->w->manager), 404, 'not_found');
        // someone with no authority over $other is refused on the row's own unit first (the kernel defers the parent check)
        $this->assertProblem($this->send('DELETE', "/v2/units/$u/members/$theirs", $this->w->member), 403, 'forbidden');
        $row = $this->memberRow($theirs);
        $this->assertSame(['Theirs', 'Active', $other], [$row['title'], $row['active'], (int) $row['unit_id']]);
        $this->assertProblem($this->send('PATCH', "/v2/units/$u/members/999999999", $this->w->manager, ['title' => 'x']), 404, 'not_found');
    }

    public function testPatchRoleOrTitleMergesAndTheStateStaysActive(): void
    {
        $u = $this->w->unit;
        $m = $this->w->unitMemberMember;
        $r = $this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['role' => 'captain']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame(['captain', 'Squire'], [$d['role'], $d['title']], 'the title survives a role change');
        $this->assertMatchesSchema($r, 'UnitMember');
        $this->assertSame($d, $this->roster($u)[$m]);
        $r = $this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['title' => null]);
        $d = $this->json($r)['data'];
        $this->assertSame(['captain', null], [$d['role'], $d['title']], 'null clears the title and keeps the role');
        $r = $this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['title' => 'Keeper', 'role' => 'member']);
        $this->assertSame(['member', 'Keeper'], [$this->json($r)['data']['role'], $this->json($r)['data']['title']]);
        $this->assertSame('Active', $this->memberRow($m)['active']);
        $this->assertSame(200, $this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, [])->status);
    }

    public function testPatchActiveFalseRetiresTheMemberAndStripsTheUnitGrant(): void
    {
        $u = $this->w->unit;
        // the member is also a manager: retiring strips the grant, a role change would not
        $this->w->grantUnit($this->w->member, $u);
        $this->assertSame(1, $this->unitGrants($u, $this->w->member));
        $m = $this->w->unitMemberMember;
        $r = $this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['active' => false]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('Retired', $this->memberRow($m)['active']);
        $this->assertSame(0, $this->unitGrants($u, $this->w->member), 'RetireMember strips the grant');
        $this->assertArrayNotHasKey($m, $this->roster($u), 'a retired member leaves the list');
        $this->assertSame($this->w->manager, (int) $this->w->audit('Unit::RetireMember', 'Unit', $u)['by_whom_id']);
        // retiring again is harmless; the role of a retired membership is not editable
        $this->assertSame(200, $this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['active' => false])->status);
        $this->assertProblem($this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['role' => 'captain']), 409, 'conflict');
        $this->assertSame('member', $this->memberRow($m)['role']);
    }

    public function testPatchCannotReactivateAMemberOrSendBothInOneGo(): void
    {
        $u = $this->w->unit;
        $m = $this->w->unitMemberMember;
        $this->assertProblem($this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['active' => true]), 422, 'validation_failed');
        $this->assertProblem($this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['unit_id' => 1]), 422, 'validation_failed');
        // role and retirement together: retired first, then the new role stored on the retired row
        $r = $this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['active' => false, 'role' => 'lord']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $row = $this->memberRow($m);
        $this->assertSame(['Retired', 'lord'], [$row['active'], $row['role']]);
    }

    public function testALegendsMembershipCanChangeTitleButNeverRetireOrLeave(): void
    {
        $u = $this->w->unit;
        $m = $this->w->addMember($u, $this->w->legend, 'member', 'Of old');
        $r = $this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['title' => 'Of yore']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertProblem($this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['active' => false, 'title' => 'Never']), 403, 'forbidden');
        $this->assertProblem($this->send('DELETE', "/v2/units/$u/members/$m", $this->w->manager), 403, 'forbidden');
        $row = $this->memberRow($m);
        $this->assertSame(['Of yore', 'Active'], [$row['title'], $row['active']], 'a refused retirement changes nothing, title included');
    }

    public function testDeleteRemovesTheRosterRowAndTheUnitGrant(): void
    {
        $u = $this->w->unit;
        $m = $this->w->unitManagerMember;
        $this->assertSame(1, $this->unitGrants($u, $this->w->manager));
        $other = $this->w->person('Co');
        $this->w->grantUnit($other, $u);
        $r = $this->send('DELETE', "/v2/units/$u/members/$m", $other);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame([], $this->memberRow($m), 'a hard delete');
        $this->assertSame(0, $this->unitGrants($u, $this->w->manager));
        $this->assertSame(1, $this->unitGrants($u, $other), 'the acting manager keeps theirs');
        $this->assertSame($other, (int) $this->w->audit('Unit::RemoveMember', 'Unit', $u)['by_whom_id']);
        $this->assertProblem($this->send('DELETE', "/v2/units/$u/members/$m", $other), 404, 'not_found');
    }

    public function testAnActingKeyManagesMembersAsItsOwner(): void
    {
        $u = $this->w->unit;
        $p = $this->w->person('ActingJoin');
        $r = $this->send('POST', "/v2/units/$u/members", null, ['player_id' => $p, 'role' => 'member'], $this->actingKey($this->w->manager));
        $this->assertSame(201, $r->status, (string) $r->body);
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame($this->w->manager, (int) $write[0]['actor_mundane_id'], 'the request.write row names the owner');
        $m = $this->json($r)['data']['unit_member_id'];
        $r = $this->send('DELETE', "/v2/units/$u/members/$m", null, null, $this->actingKey($this->w->manager));
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame($this->w->manager, (int) $this->w->audit('Unit::RemoveMember', 'Unit', $u)['by_whom_id'], 'the domain audit names the owner');
        // a key owned by someone without authority is refused
        $this->assertProblem($this->send('POST', "/v2/units/$u/members", null, ['player_id' => $p, 'role' => 'member'], $this->actingKey($this->w->stranger)), 403, 'forbidden');
    }

    // ---- W-09.3: claims, owner, merges --------------------------------------------------------------------------

    /** A unit with no manager and a captain on its roster. @return array{0:int,1:int} unit id, captain id */
    private function claimable(string $label): array
    {
        $unit = $this->w->unit("{$this->w->tag} $label", 'Company');
        $leader = $this->w->person("Lead$label");
        $this->w->addMember($unit, $leader, 'captain', 'Captain');
        return [$unit, $leader];
    }

    public function testClaimBoundaryCases(): void
    {
        [$unit] = $this->claimable('ClaimB');
        $this->assertBoundary('createUnitClaim', ['unit_id' => $unit]);
        $this->assertSame(0, $this->w->count('authorization', 'unit_id = ?', [$unit]));
    }

    public function testALeaderClaimsAUnitWithNoManager(): void
    {
        [$unit, $leader] = $this->claimable('Claim');
        $r = $this->send('POST', "/v2/units/$unit/claims", $leader);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['unit_id' => $unit, 'player_id' => $leader], $this->json($r)['data']);
        $this->assertMatchesSchema($r, 'UnitClaim');
        $this->assertSame(1, $this->w->count('authorization', 'unit_id = ? AND mundane_id = ? AND role = ?', [$unit, $leader, 'create']));
        $this->assertSame($leader, (int) $this->w->audit('Unit::ClaimUnit', 'Unit', $unit)['by_whom_id']);
        // the claimant now manages it, so a second claim is a conflict
        $this->assertProblem($this->send('POST', "/v2/units/$unit/claims", $leader), 409, 'conflict');
        $this->assertSame(1, $this->w->count('authorization', 'unit_id = ?', [$unit]));
    }

    public function testOnlyALeaderOfAnUnmanagedUnitMayClaimAndANonexistentUnitIs404(): void
    {
        [$unit, $leader] = $this->claimable('ClaimN');
        $plain = $this->w->person('PlainMember');
        $this->w->addMember($unit, $plain, 'member');
        $retired = $this->w->person('RetiredLead');
        $this->w->addMember($unit, $retired, 'lord', '', 'Retired');
        foreach ([$plain, $retired, $this->w->stranger, $this->w->far] as $who) {
            $this->assertProblem($this->send('POST', "/v2/units/$unit/claims", $who), 403, 'forbidden');
        }
        $this->assertSame(0, $this->w->count('authorization', 'unit_id = ?', [$unit]), 'nobody was granted anything');
        // a unit that has a manager cannot be claimed, even by a leader on its roster
        $lord = $this->w->person('LordOfHouse');
        $this->w->addMember($this->w->unit, $lord, 'lord');
        $this->assertProblem($this->send('POST', "/v2/units/{$this->w->unit}/claims", $lord), 409, 'conflict');
        $this->assertSame(0, $this->unitGrants($this->w->unit, $lord));
        $this->assertProblem($this->send('POST', '/v2/units/999999999/claims', $leader), 404, 'not_found');
    }

    public function testAnActingKeyClaimsAsItsOwner(): void
    {
        [$unit, $leader] = $this->claimable('ClaimA');
        $r = $this->send('POST', "/v2/units/$unit/claims", null, null, $this->actingKey($leader));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($leader, $this->json($r)['data']['player_id']);
        $this->assertSame($leader, (int) $this->w->audit('Unit::ClaimUnit', 'Unit', $unit)['by_whom_id']);
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame($leader, (int) $write[0]['actor_mundane_id']);
    }

    public function testSetUnitOwnerBoundaryCases(): void
    {
        $this->assertBoundary('setUnitOwner', ['unit_id' => $this->w->unit], ['player_id' => $this->w->member]);
        $this->assertSame(1, $this->unitGrants($this->w->unit, $this->w->manager));
        $this->assertSame(0, $this->unitGrants($this->w->unit, $this->w->member));
    }

    public function testAManagerHandsTheUnitToARosterMemberAndStepsDown(): void
    {
        $u = $this->w->unit;
        $r = $this->send('PUT', "/v2/units/$u/owner", $this->w->manager, ['player_id' => $this->w->member]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame(1, $this->unitGrants($u, $this->w->member));
        $this->assertSame(0, $this->unitGrants($u, $this->w->manager), 'the old manager steps down');
        $this->assertSame('member', $this->memberRow($this->w->unitMemberMember)['role'], 'a role they already hold is kept');
        $this->assertSame('Active', $this->memberRow($this->w->unitManagerMember)['active'], 'the old manager stays on the roster');
        $this->assertSame($this->w->manager, (int) $this->w->audit('Unit::TransferOwnership', 'Unit', $u)['by_whom_id']);
        // the old manager can no longer write; the new one can
        $this->assertProblem($this->send('PATCH', "/v2/units/$u", $this->w->manager, ['url' => 'https://example.org/old']), 403, 'forbidden');
        $this->assertSame(200, $this->send('PATCH', "/v2/units/$u", $this->w->member, ['url' => 'https://example.org/new']) ->status);
    }

    public function testTheNewOwnerMustBeAnActiveMemberAndGoodStanding(): void
    {
        $u = $this->w->unit;
        $bad = [];
        $bad['outsider'] = $this->w->person('NotOnRoster');
        $bad['retired'] = $this->w->person('RetiredOnRoster');
        $this->w->addMember($u, $bad['retired'], 'member', '', 'Retired');
        foreach (['banned' => ['penalty_box' => 1], 'suspended' => ['suspended' => 1], 'legend' => ['is_legend' => 1]] as $k => $set) {
            $bad[$k] = $this->w->person("Std$k");
            $this->w->addMember($u, $bad[$k], 'member');
            $this->w->fx->updatePlayer($bad[$k], $set);
        }
        foreach ($bad as $label => $target) {
            $r = $this->send('PUT', "/v2/units/$u/owner", $this->w->manager, ['player_id' => $target]);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains('body.player_id', array_column($this->json($r)['errors'], 'field'), $label);
            $this->assertSame(0, $this->unitGrants($u, $target), "$label was granted nothing");
        }
        $this->assertSame(1, $this->unitGrants($u, $this->w->manager), 'a refused handover leaves the manager in place');
        // a member in good standing is accepted; handing the unit to oneself changes nothing
        $this->assertSame(204, $this->send('PUT', "/v2/units/$u/owner", $this->w->manager, ['player_id' => $this->w->manager])->status);
        $this->assertSame(1, $this->unitGrants($u, $this->w->manager));
    }

    public function testSetUnitOwnerRefusesAnUnknownPlayerAndOutsiders(): void
    {
        $u = $this->w->unit;
        $r = $this->send('PUT', "/v2/units/$u/owner", $this->w->manager, ['player_id' => 999999999]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.player_id', array_column($this->json($r)['errors'], 'field'));
        // the domain's officer branch (authority over the actor's own park) is not reachable: the policy is the gate
        foreach ([$this->w->officer, $this->w->stranger, $this->w->far, $this->w->member] as $who) {
            $this->assertProblem($this->send('PUT', "/v2/units/$u/owner", $who, ['player_id' => $who]), 403, 'forbidden');
        }
        $this->assertSame(0, $this->unitGrants($u, $this->w->officer) + $this->unitGrants($u, $this->w->stranger) + $this->unitGrants($u, $this->w->far) + $this->unitGrants($u, $this->w->member));
        $this->assertProblem($this->send('PUT', '/v2/units/999999999/owner', $this->w->manager, ['player_id' => $this->w->member]), 404, 'not_found');
    }

    public function testAnActingKeyHandsOverAsItsOwner(): void
    {
        $u = $this->w->unit;
        $r = $this->send('PUT', "/v2/units/$u/owner", null, ['player_id' => $this->w->member], $this->actingKey($this->w->manager));
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame($this->w->manager, (int) $this->w->audit('Unit::TransferOwnership', 'Unit', $u)['by_whom_id'], 'the domain audit names the owner');
        $this->assertSame(0, $this->unitGrants($u, $this->w->manager), 'the owner of the key stepped down, not some other player');
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame($this->w->manager, (int) $write[0]['actor_mundane_id']);
    }

    /** A second unit the manager also manages (and sits on the roster of), with one member of its own. @return array{0:int,1:int} unit id, member id */
    private function secondUnit(string $label): array
    {
        $b = $this->w->unit("{$this->w->tag} $label");
        $this->w->grantUnit($this->w->manager, $b);
        $this->w->addMember($b, $this->w->manager, 'lord', 'Founder'); // a creator is always on the roster of a unit they manage
        $own = $this->w->person("Own$label");
        $this->w->addMember($b, $own, 'member');
        return [$b, $own];
    }

    public function testMergeUnitsBoundaryCases(): void
    {
        [$b] = $this->secondUnit('MergeB');
        $this->assertBoundary('createUnitMerge', ['unit_id' => $this->w->unit], ['into_unit_id' => $b], null, $this->idem());
        $this->assertSame(1, $this->w->count('unit', 'unit_id = ?', [$this->w->unit]), 'no boundary case reached the domain');
    }

    public function testAManagerOfBothUnitsMergesOneIntoTheOther(): void
    {
        $a = $this->w->unit;
        [$b, $own] = $this->secondUnit('MergeInto');
        $h = $this->idem();
        $r = $this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $b], null, $h);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['from_unit_id' => $a, 'into_unit_id' => $b, 'members_moved' => 2], $this->json($r)['data']);
        $this->assertMatchesSchema($r, 'UnitMerge');
        $this->assertSame([], $this->w->unitRow($a), 'the merged unit is deleted');
        $this->assertSame(3, $this->w->count('unit_mundane', 'unit_id = ?', [$b]), 'its roster moved over; the manager on both rosters is kept once');
        $this->assertSame(1, $this->w->count('unit_mundane', 'unit_id = ? AND mundane_id = ?', [$b, $this->w->manager]));
        $this->assertSame(1, $this->unitGrants($b, $this->w->manager), 'a manager of both units ends with one grant');
        $this->assertSame(0, $this->w->count('unit_mundane', 'unit_id = ?', [$a]));
        $this->assertSame($this->w->manager, (int) $this->w->audit('Unit::MergeUnits', 'Unit', $a)['by_whom_id']);
        // A retry with the same key replays the stored answer although the merged unit is gone (CL-P3B: a completed record is
        // replayed before the policy); another player presenting the same key gets the policy's answer, not the replay.
        $retry = $this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $b], null, $h);
        $this->assertSame(200, $retry->status, (string) $retry->body);
        $this->assertSame('true', $this->header($retry, 'Idempotent-Replayed'));
        $this->assertSame($this->json($r)['data'], $this->json($retry)['data']);
        $this->assertProblem($this->send('POST', "/v2/units/$a/merges", $this->w->officer, ['into_unit_id' => $b], null, $h), 404, 'not_found');
        $this->assertSame(3, $this->w->count('unit_mundane', 'unit_id = ?', [$b]));
        // a missing key is refused before anything happens
        $this->assertProblem($this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $b]), 400, 'idempotency_key_required');
        $this->assertSame($own, (int) $this->w->row('SELECT mundane_id FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_id = ? AND mundane_id = ?', [$b, $own])['mundane_id']);
    }

    public function testMergeRefusesAManagerOfOnlyOneSideAndChangesNothing(): void
    {
        $a = $this->w->unit;
        $b = $this->w->unit("{$this->w->tag} Foreign");
        $theirManager = $this->w->person('ForeignMgr');
        $this->w->grantUnit($theirManager, $b);
        $this->w->addMember($b, $theirManager, 'lord');
        // the manager of A has no authority over B, and the manager of B none over A
        $this->assertProblem($this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $b], null, $this->idem()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/units/$b/merges", $this->w->manager, ['into_unit_id' => $a], null, $this->idem()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/units/$b/merges", $theirManager, ['into_unit_id' => $a], null, $this->idem()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/units/$a/merges", $this->w->stranger, ['into_unit_id' => $b], null, $this->idem()), 403, 'forbidden');
        $this->assertSame(2, $this->w->count('unit_mundane', 'unit_id = ?', [$a]));
        $this->assertSame(1, $this->w->count('unit_mundane', 'unit_id = ?', [$b]));
        $this->assertSame(2, $this->w->count('unit', 'unit_id IN (?, ?)', [$a, $b]));
        // an unknown destination is 404, and merging a unit into itself is 422
        $this->assertProblem($this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => 999999999], null, $this->idem()), 404, 'not_found');
        $self = $this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $a], null, $this->idem());
        $this->assertProblem($self, 422, 'validation_failed');
        $this->assertContains('body.into_unit_id', array_column($this->json($self)['errors'], 'field'));
        $this->assertSame(1, $this->w->count('unit', 'unit_id = ?', [$a]));
    }

    public function testPlayersOnBothRostersAreResolvedIntoTheDestination(): void
    {
        $a = $this->w->unit;
        [$b] = $this->secondUnit('MergeShared');
        // $member is Active in the source and Retired in the destination: the kept row becomes Active
        $retiredHere = $this->w->addMember($b, $this->w->member, 'captain', 'Kept title', 'Retired');
        $r = $this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $b], null, $this->idem());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->w->unitRow($a));
        $this->assertSame(3, $this->w->count('unit_mundane', 'unit_id = ?', [$b]));
        $row = $this->memberRow($retiredHere);
        $this->assertSame(['Active', 'captain', 'Kept title'], [$row['active'], $row['role'], $row['title']], 'the destination row is kept and revived');
        $this->assertSame(1, $this->w->count('unit_mundane', 'unit_id = ? AND mundane_id = ?', [$b, $this->w->member]));
        $this->assertSame(1, $this->unitGrants($b, $this->w->manager));
    }

    public function testAPlayerWhoCreatedTwoUnitsThroughTheApiCanMergeThem(): void
    {
        $who = $this->w->stranger;
        $a = $this->created($this->send('POST', '/v2/units', $who, $this->newUnit(['name' => "{$this->w->tag} CreatedA"])));
        $b = $this->created($this->send('POST', '/v2/units', $who, $this->newUnit(['name' => "{$this->w->tag} CreatedB"])));
        $r = $this->send('POST', "/v2/units/$a/merges", $who, ['into_unit_id' => $b], null, $this->idem());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->w->unitRow($a));
        $this->assertSame(1, $this->w->count('unit_mundane', 'unit_id = ? AND mundane_id = ? AND active = ?', [$b, $who, 'Active']));
        $this->assertSame(1, $this->unitGrants($b, $who), 'one grant, not two');
        $this->assertSame(200, $this->send('PATCH', "/v2/units/$b", $who, ['url' => 'https://example.org/merged'])->status);
    }

    public function testMergeNeedsTheSameTypeAndAnActiveDestination(): void
    {
        $a = $this->w->unit; // household
        $co = $this->w->unit("{$this->w->tag} CoDest", 'Company');
        $this->w->grantUnit($this->w->manager, $co);
        $this->assertProblem($this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $co], null, $this->idem()), 409, 'conflict');
        [$b] = $this->secondUnit('MergeRetired');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "unit SET active = 'Retired' WHERE unit_id = ?")->execute([$b]);
        $this->assertProblem($this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $b], null, $this->idem()), 409, 'conflict');
        $this->assertSame(2, $this->w->count('unit', 'unit_id IN (?, ?)', [$a, $b]));
        $this->assertSame(2, $this->w->count('unit_mundane', 'unit_id = ?', [$a]));
    }

    public function testAMergeThatFailsInTheDomainRollsTheRosterResolutionBack(): void
    {
        $a = $this->w->unit;
        [$b] = $this->secondUnit('MergeRollback');
        // an actor who manages neither unit passes no policy, so drive the wrapper directly: the domain refuses and nothing changes
        $this->w->fx->updatePlayer($this->w->stranger, ['company_id' => 0]);
        $retiredHere = $this->w->addMember($b, $this->w->member, 'member', '', 'Retired');
        $token = $this->sessions->seedSession($this->w->stranger);
        $r = (new ApiDataUnits())->merge_units($a, $b, $token);
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertSame(2, $this->w->count('unit_mundane', 'unit_id = ?', [$a]), 'the source roster is intact');
        $this->assertSame('Retired', $this->memberRow($retiredHere)['active'], 'the destination row was not revived');
        $this->assertSame(1, $this->w->count('unit', 'unit_id = ?', [$a]));
    }

    // ---- CL-P3B: the merge is one READ COMMITTED transaction ----------------------------------------------------

    /** The state a failed merge must leave untouched: both units, both rosters (with state), every unit grant, the audit. */
    private function mergeState(int $a, int $b): array
    {
        $rows = function (string $sql, array $params): array {
            $st = $this->pdo->prepare($sql);
            $st->execute($params);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        };
        $p = DB_PREFIX;
        return [
            'units' => $rows("SELECT unit_id, name, active FROM {$p}unit WHERE unit_id IN (?, ?) ORDER BY unit_id", [$a, $b]),
            'rosters' => $rows("SELECT unit_mundane_id, unit_id, mundane_id, role, title, active FROM {$p}unit_mundane WHERE unit_id IN (?, ?) ORDER BY unit_mundane_id", [$a, $b]),
            'grants' => $rows("SELECT authorization_id, mundane_id, unit_id, role FROM {$p}authorization WHERE unit_id IN (?, ?) ORDER BY authorization_id", [$a, $b]),
            'audit' => $rows("SELECT danger_audit_id FROM {$p}danger_audit WHERE method_call = 'Unit::MergeUnits' AND entity = 'Unit' AND entity_id = ?", [$a]),
        ];
    }

    public function testARefusedRetireLeavesRoleAndTitleUntouched(): void
    {
        $u = $this->w->unit;
        $m = $this->w->addMember($u, $this->w->legend, 'member', 'Of old');
        $r = $this->send('PATCH', "/v2/units/$u/members/$m", $this->w->manager, ['active' => false, 'role' => 'lord', 'title' => 'Never']);
        $this->assertProblem($r, 403, 'forbidden');
        $row = $this->memberRow($m);
        $this->assertSame(['member', 'Of old', 'Active'], [$row['role'], $row['title'], $row['active']]);
    }

    public function testAFailedRoleStepUndoesTheRetireAndKeepsTheGrant(): void
    {
        $u = $this->w->unit;
        $m = $this->w->unitMemberMember;
        $this->w->grantUnit($this->w->member, $u);
        $data = new class () extends ApiDataUnits {
            protected function set_member(array $request): mixed
            {
                return ['Status' => 5, 'Error' => 'refused', 'Detail' => ''];
            }
        };
        $row = $data->member_row($m);
        $r = $data->update_member($row, ['retire' => true, 'role' => 'lord', 'title' => 'Never'], $this->sessions->seedSession($this->w->manager));
        $this->assertSame(5, (int) $r['Status']);
        $after = $this->memberRow($m);
        $this->assertSame(['member', 'Squire', 'Active'], [$after['role'], $after['title'], $after['active']], 'the retire was rolled back with the failed step');
        $this->assertSame(1, $this->unitGrants($u, $this->w->member), 'the grant was not stripped');
        $this->assertSame(0, $this->w->count('danger_audit', "method_call = 'Unit::RetireMember' AND entity = 'Unit' AND entity_id = ? AND by_whom_id = ?", [$u, $this->w->manager]));
    }

    public function testAMergeThatFailsAfterTheDomainMovedEverythingLeavesEverythingAsItWas(): void
    {
        $a = $this->w->unit;
        [$b] = $this->secondUnit('MergeLateFail');
        $this->w->addMember($b, $this->w->member, 'member', 'Old', 'Retired'); // a shared player the resolution would revive
        $before = $this->mergeState($a, $b);
        $data = new class () extends ApiDataUnits {
            protected function dedupe_unit_grants(int $into): void
            {
                throw new \RuntimeException('injected failure after the domain merged');
            }
        };
        $r = $data->merge_units($a, $b, $this->sessions->seedSession($this->w->manager));
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertSame($before, $this->mergeState($a, $b), 'the roster resolution, the domain merge and its audit are all rolled back');
    }

    public function testAMergeThatFailsInsideTheDomainLeavesEverythingAsItWas(): void
    {
        global $DB;
        $a = $this->w->unit;
        [$b] = $this->secondUnit('MergeMidFail');
        $this->w->addMember($b, $this->w->member, 'member', 'Old', 'Retired');
        $before = $this->mergeState($a, $b);
        // hold the source unit's row: the domain's last statement (`delete from unit`) times out after the others ran
        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT unit_id FROM ' . DB_PREFIX . 'unit WHERE unit_id = ? FOR UPDATE')->execute([$a]);
        $DB->Execute('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $r = @(new ApiDataUnits())->merge_units($a, $b, $this->sessions->seedSession($this->w->manager));
        } finally {
            $DB->Execute('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $this->pdo->rollBack();
        }
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertSame($before, $this->mergeState($a, $b), 'the statements before the failing one are rolled back too');
        $this->assertFalse((bool) $DB->InTrans(), 'no transaction is left open');
    }

    public function testMergeDeDuplicationKeepsTheStrongestGrant(): void
    {
        $a = $this->w->unit;
        [$b] = $this->secondUnit('MergeStrongest');
        // a co-manager with edit on the destination (older row) and create on the source (newer row): create survives
        $co = $this->w->person('EditThenCreate');
        $this->w->addMember($b, $co, 'member');
        $edit = $this->w->grantUnit($co, $b, 'edit');
        $create = $this->w->grantUnit($co, $a, 'create');
        // two equal rows: the lowest id survives
        $twin = $this->w->person('Twins');
        $this->w->addMember($b, $twin, 'member');
        $low = $this->w->grantUnit($twin, $b, 'edit');
        $high = $this->w->grantUnit($twin, $a, 'edit');
        $this->assertSame(200, $this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $b], null, $this->idem())->status);
        $grants = fn (int $who): array => array_map(
            fn (array $r): array => [(int) $r['authorization_id'], $r['role']],
            ($st = $this->pdo->prepare('SELECT authorization_id, role FROM ' . DB_PREFIX . 'authorization WHERE unit_id = ? AND mundane_id = ? ORDER BY authorization_id')) && $st->execute([$b, $who]) ? $st->fetchAll(PDO::FETCH_ASSOC) : []
        );
        $this->assertSame([[$create, 'create']], $grants($co), 'create beats an older edit row');
        $this->assertNotSame($edit, $create);
        $this->assertSame([[$low, 'edit']], $grants($twin), 'equal roles keep the lowest id');
        $this->assertNotSame($low, $high);
        $this->assertSame(1, $this->unitGrants($b, $this->w->manager));
    }

    public function testTheMergeAndAMemberRetirementLeaveTheConnectionAtTheSessionIsolationLevel(): void
    {
        global $DB;
        $a = $this->w->unit;
        [$b] = $this->secondUnit('MergeIsolation');
        $this->assertSame(200, $this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $b], null, $this->idem())->status);
        $this->assertFalse((bool) $DB->InTrans());
        $this->assertNextTransactionIsRepeatableRead($b, 'after a merge');
        $row = (int) $this->w->row('SELECT unit_mundane_id FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_id = ? AND mundane_id = ?', [$b, $this->w->member])['unit_mundane_id'];
        $this->assertSame(200, $this->send('PATCH', "/v2/units/$b/members/$row", $this->w->manager, ['active' => false])->status);
        $this->assertFalse((bool) $DB->InTrans());
        $this->assertNextTransactionIsRepeatableRead($b, 'after a member retirement');
    }

    /** The next transaction on the app connection repeats its first read despite a commit between: REPEATABLE READ, the session default. */
    private function assertNextTransactionIsRepeatableRead(int $unit, string $when): void
    {
        global $DB;
        $read = function () use ($DB, $unit): string {
            $DB->Clear();
            $DB->ub = $unit;
            $rs = $DB->DataSet('SELECT url FROM ' . DB_PREFIX . 'unit WHERE unit_id = :ub');
            return $rs->Next() ? (string) $rs->url : '';
        };
        $changed = 'https://example.org/elsewhere-' . bin2hex(random_bytes(4));
        $DB->BeginTrans();
        try {
            $first = $read();
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'unit SET url = ? WHERE unit_id = ?')->execute([$changed, $unit]);
            $second = $read();
        } finally {
            $DB->RollbackTrans();
        }
        $this->assertSame($first, $second, "$when: the one-shot READ COMMITTED did not leak into the next transaction");
        $this->assertSame($changed, $read(), 'outside the transaction the commit is visible');
    }

    // ---- fix round 1: grants, retired units ---------------------------------------------------------------------

    public function testRetiringOrRemovingAMemberStripsEveryUnitGrant(): void
    {
        $u = $this->w->unit;
        $co = $this->w->person('CoManager');
        $this->w->grantUnit($co, $u);
        $this->w->addMember($u, $co, 'lord');
        // two duplicate grant rows, as a merge leaves behind
        $dup = $this->w->person('DupGrants');
        $retire = $this->w->addMember($u, $dup, 'member');
        $this->w->grantUnit($dup, $u);
        $this->w->grantUnit($dup, $u);
        $this->assertSame(200, $this->send('PATCH', "/v2/units/$u", $dup, ['url' => 'https://example.org/dup'])->status, 'the duplicate holder manages the unit');
        $r = $this->send('PATCH', "/v2/units/$u/members/$retire", $co, ['active' => false]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(0, $this->unitGrants($u, $dup), 'no grant row survives retirement');
        $this->assertProblem($this->send('PATCH', "/v2/units/$u", $dup, ['url' => 'https://example.org/after']), 403, 'forbidden');
        $this->assertSame('https://example.org/dup', $this->w->unitRow($u)['url']);
        // the same for a removal
        $gone = $this->w->person('DupRemoved');
        $row = $this->w->addMember($u, $gone, 'member');
        $this->w->grantUnit($gone, $u);
        $this->w->grantUnit($gone, $u);
        $this->assertSame(204, $this->send('DELETE', "/v2/units/$u/members/$row", $co)->status);
        $this->assertSame(0, $this->unitGrants($u, $gone));
        $this->assertProblem($this->send('PATCH', "/v2/units/$u", $gone, ['url' => 'https://example.org/after']), 403, 'forbidden');
    }

    public function testAMergedManagerOfBothUnitsLosesTheGrantWhenRetired(): void
    {
        $a = $this->w->unit;
        [$b] = $this->secondUnit('MergeThenRetire');
        $co = $this->w->person('CoMgrB');
        $this->w->grantUnit($co, $b);
        $this->w->addMember($b, $co, 'lord');
        $this->assertSame(200, $this->send('POST', "/v2/units/$a/merges", $this->w->manager, ['into_unit_id' => $b], null, $this->idem())->status);
        $row = (int) $this->w->row('SELECT unit_mundane_id FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_id = ? AND mundane_id = ?', [$b, $this->w->manager])['unit_mundane_id'];
        $this->assertSame(200, $this->send('PATCH', "/v2/units/$b/members/$row", $co, ['active' => false])->status);
        $this->assertSame(0, $this->unitGrants($b, $this->w->manager));
        $this->assertProblem($this->send('PATCH', "/v2/units/$b", $this->w->manager, ['url' => 'https://example.org/x']), 403, 'forbidden');
    }

    public function testARetiredUnitRefusesWritesButCanBeRestored(): void
    {
        $u = $this->w->unit;
        $target = $this->w->unitMemberMember;
        $p = $this->w->person('RetiredJoin');
        $this->assertSame(200, $this->send('PUT', "/v2/units/$u/retirement", $this->w->manager)->status);
        $this->assertProblem($this->send('PATCH', "/v2/units/$u", $this->w->manager, ['name' => "{$this->w->tag} Nope"]), 409, 'conflict');
        $this->assertProblem($this->send('PUT', "/v2/units/$u/type", $this->w->manager, ['type' => 'company']), 409, 'conflict');
        $this->assertProblem($this->send('PUT', "/v2/units/$u/owner", $this->w->manager, ['player_id' => $this->w->member]), 409, 'conflict');
        $this->assertProblem($this->send('POST', "/v2/units/$u/members", $this->w->manager, ['player_id' => $p, 'role' => 'member']), 409, 'conflict');
        $this->assertProblem($this->send('PATCH', "/v2/units/$u/members/$target", $this->w->manager, ['title' => 'Nope']), 409, 'conflict');
        $this->assertProblem($this->send('DELETE', "/v2/units/$u/members/$target", $this->w->manager), 409, 'conflict');
        $row = $this->w->unitRow($u);
        $this->assertSame(["{$this->w->tag} House", 'Household'], [$row['name'], $row['type']]);
        $this->assertSame(0, $this->w->count('unit_mundane', 'unit_id = ? AND mundane_id = ?', [$u, $p]));
        $this->assertSame('Squire', $this->memberRow($target)['title']);
        $this->assertSame(1, $this->unitGrants($u, $this->w->manager));
        // restoring still works, and then writes do too
        $this->assertSame(204, $this->send('DELETE', "/v2/units/$u/retirement", $this->w->officer)->status);
        $this->assertSame(200, $this->send('PATCH', "/v2/units/$u", $this->w->manager, ['name' => "{$this->w->tag} Back"])->status);
    }

    public function testAnActingKeyMergesAsItsOwner(): void
    {
        $a = $this->w->unit;
        [$b] = $this->secondUnit('MergeActing');
        $r = $this->send('POST', "/v2/units/$a/merges", null, ['into_unit_id' => $b], $this->actingKey($this->w->manager), $this->idem());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->w->manager, (int) $this->w->audit('Unit::MergeUnits', 'Unit', $a)['by_whom_id'], 'the domain audit names the owner');
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a2): bool => $a2['event'] === 'request.write'));
        $this->assertSame($this->w->manager, (int) $write[0]['actor_mundane_id']);
    }
}
