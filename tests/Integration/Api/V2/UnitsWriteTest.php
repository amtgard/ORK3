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
}
