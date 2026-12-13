<?php

declare(strict_types=1);

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Policy\PolicySupport;

/**
 * U-P3-2 / P3-22 end to end, through the real kernel with real keys and sessions: on a write, authority that rests ONLY
 * on the global-admin grant needs a secret key whose effective scopes hold `admin:write`. One test per caller type
 * (overview 5.2 table): publishable key + Bearer, secret key + Bearer without and with admin:write, an admin:write key
 * whose owner is not an admin, an acting key owned by an admin, and the non-admin callers, on a park write, a GET of
 * the same policy, a `domain` write whose handler asks the domain itself, and the real `POST /players/{id}/notes`.
 */
final class AdminWriteGateTest extends ApiTestCase
{
    private ApiFactsFixture $fx;
    private int $kA;
    private int $kB;
    private int $parkA;
    private int $parkB;
    private int $admin;
    private int $adminPark;
    private int $offB;
    private int $plain;
    private int $notAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $tag = bin2hex(random_bytes(2));
        $this->kA = $this->fx->insert('kingdom', ['name' => "AW-A$tag", 'abbreviation' => 'AW', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->kB = $this->fx->insert('kingdom', ['name' => "AW-B$tag", 'abbreviation' => 'AW', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->parkA = $this->fx->insert('park', ['kingdom_id' => $this->kA, 'name' => "AWpark$tag", 'abbreviation' => 'AP', 'active' => 'Active']);
        $this->parkB = $this->fx->insert('park', ['kingdom_id' => $this->kB, 'name' => "AWpark$tag", 'abbreviation' => 'AP', 'active' => 'Active']);
        $pl = fn (int $k, int $p) => $this->fx->player(['kingdom_id' => $k, 'park_id' => $p]);
        $this->admin = $pl($this->kA, $this->parkA);
        $this->adminPark = $pl($this->kA, $this->parkA);
        $this->offB = $pl($this->kB, $this->parkB);
        $this->plain = $pl($this->kB, $this->parkB);
        $this->notAdmin = $pl($this->kA, $this->parkA);
        $g = fn (int $who, array $scope, string $role) => $this->fx->insert('authorization', array_merge(
            ['mundane_id' => $who, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role],
            $scope
        ));
        $g($this->admin, [], 'admin');
        $g($this->adminPark, [], 'admin');
        $g($this->adminPark, ['park_id' => $this->parkA], 'edit');
        $g($this->offB, ['kingdom_id' => $this->kB], 'create');

        $parkB = $this->parkB;
        $params = ['type' => 'object', 'nullable' => false, 'properties' => ['park_id' => ['type' => 'integer', 'nullable' => false]], 'required' => ['park_id']];
        $op = static fn (string $id, array $over) => $over + [
            'id' => $id, 'handler' => ['Fx', $id], 'scope' => 'org:write', 'policy' => ['name' => 'park', 'id' => 'path.park_id', 'role' => 'edit'], 'cost' => 1,
            'cache' => null, 'idempotency' => 'none', 'if_match' => false, 'max_body' => 65536, 'body_types' => [],
            'params' => $params, 'query' => ['type' => 'object', 'nullable' => false, 'properties' => []],
            'body' => null, 'response' => ['schema' => 'FxDomain', 'collection' => false],
            'replaces' => [], 'deprecated' => false, 'sunset' => null,
        ];
        $routes = [
            'api_version' => '2.0.0',
            'static' => ['POST /v2/_t/domain-write' => 3],
            'dynamic' => [
                'GET' => [['#^/v2/_t/parks/(\d+)$#', ['park_id'], 0]],
                'PATCH' => [['#^/v2/_t/parks/(\d+)$#', ['park_id'], 1]],
                'DELETE' => [['#^/v2/_t/parks/(\d+)$#', ['park_id'], 2]],
            ],
            'ops' => [
                0 => $op('fxReadPark', []),
                1 => $op('fxPatchPark', []),
                2 => $op('fxDeletePark', []),
                3 => $op('fxDomainWrite', ['policy' => ['name' => 'domain'], 'params' => ['type' => 'object', 'nullable' => false, 'properties' => []]]),
            ],
        ];
        $schemas = ['FxDomain' => ['type' => 'object', 'nullable' => false, 'required' => ['domain_sees'], 'additionalProperties' => false, 'properties' => [
            'domain_sees' => ['type' => 'boolean', 'nullable' => false, 'visibility' => 'public'],
        ]]];
        // Every handler reports what the domain itself answers for the actor on park B, after the policy.
        $this->useRoutes($routes, $schemas, fn (array $h) => fn (Request $r, Context $ctx) => Result::ok(
            ['domain_sees' => (bool) \Ork3::$Lib->authorization->HasAuthority($ctx->actorId(), 'Park', $parkB, 'edit')],
            'FxDomain'
        ));
    }

    protected function tearDown(): void
    {
        PolicySupport::useFacts(null);
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function pub(): array
    {
        return ['key_type' => 'publishable', 'scopes' => ['org:write'], 'owner_mundane_id' => $this->admin];
    }

    private function secret(bool $adminWrite, ?int $owner = null): array
    {
        return ['key_type' => 'secret', 'scopes' => $adminWrite ? ['org:write', 'admin:write'] : ['org:write'], 'owner_mundane_id' => $owner ?? $this->admin];
    }

    private function outcome(string $method, string $path, array $key, ?int $actor): string
    {
        $r = $this->call($method, $path, ['key' => $key] + ($actor !== null ? ['actor' => $actor] : []));
        if ($r->status === 200) {
            return '200 ' . json_encode($this->json($r)['data'] ?? null);
        }
        return $r->status . ' ' . ($this->json($r)['code'] ?? '');
    }

    public function testPublishableKeyWithAnAdminSession(): void
    {
        $b = '/v2/_t/parks/' . $this->parkB;
        $this->assertSame('403 insufficient_scope', $this->outcome('PATCH', $b, $this->pub(), $this->admin));
        $this->assertSame('403 insufficient_scope', $this->outcome('DELETE', $b, $this->pub(), $this->admin));
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('GET', $b, $this->pub(), $this->admin), 'reads are unchanged');
        $r = $this->call('PATCH', $b, ['key' => $this->pub(), 'actor' => $this->admin]);
        $this->assertProblem($r, 403, 'insufficient_scope');
        $this->assertStringContainsString('admin:write', (string) ($this->json($r)['detail'] ?? ''));
    }

    public function testSecretKeyWithoutAdminWrite(): void
    {
        $b = '/v2/_t/parks/' . $this->parkB;
        $this->assertSame('403 insufficient_scope', $this->outcome('PATCH', $b, $this->secret(false), $this->admin));
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('GET', $b, $this->secret(false), $this->admin));
    }

    public function testSecretKeyWithAdminWrite(): void
    {
        $b = '/v2/_t/parks/' . $this->parkB;
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('PATCH', $b, $this->secret(true), $this->admin), 'the domain keeps the admin grant too');
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('DELETE', $b, $this->secret(true), $this->admin));
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('POST', '/v2/_t/domain-write', $this->secret(true), $this->admin));
    }

    public function testAdminWriteOnAKeyWhoseOwnerIsNotAnAdminIsNoAdminWrite(): void
    {
        // admin:* is effective only while the key's owner is an admin (overview 5.2); the session's admin is not enough.
        $this->assertSame('403 insufficient_scope', $this->outcome('PATCH', '/v2/_t/parks/' . $this->parkB, $this->secret(true, $this->notAdmin), $this->admin));
    }

    public function testActingKeyOwnedByAnAdmin(): void
    {
        $acting = ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $this->admin, 'scopes' => ['org:write', 'admin:write'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $b = '/v2/_t/parks/' . $this->parkB;
        $this->assertSame('403 insufficient_scope', $this->outcome('PATCH', $b, $acting, null), 'admin:write never rides an acting key');
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('GET', $b, $acting, null));
        $this->assertSame('200 {"domain_sees":false}', $this->outcome('POST', '/v2/_t/domain-write', $acting, null));
    }

    public function testAnAdminWithARealGrantPassesOnAPublishableKey(): void
    {
        $this->assertSame(
            '200 {"domain_sees":false}',
            $this->outcome('PATCH', '/v2/_t/parks/' . $this->parkA, $this->pub(), $this->adminPark),
            'the park A grant passes; during the write the domain judges the admin by that grant alone (no reach into park B)'
        );
        $this->assertSame('403 insufficient_scope', $this->outcome('PATCH', '/v2/_t/parks/' . $this->parkB, $this->pub(), $this->adminPark));
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('GET', '/v2/_t/parks/' . $this->parkA, $this->pub(), $this->adminPark));
    }

    public function testADomainRouteIsMaskedInTheHandler(): void
    {
        // Policy `domain` allows every actor; the domain call in the handler is where the rule bites.
        $this->assertSame('200 {"domain_sees":false}', $this->outcome('POST', '/v2/_t/domain-write', $this->pub(), $this->admin));
        $this->assertSame('200 {"domain_sees":false}', $this->outcome('POST', '/v2/_t/domain-write', $this->secret(false), $this->admin));
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('POST', '/v2/_t/domain-write', $this->secret(true), $this->admin));
    }

    public function testNonAdminCallersAreUnaffected(): void
    {
        $b = '/v2/_t/parks/' . $this->parkB;
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('PATCH', $b, $this->pub(), $this->offB), 'the real kingdom officer');
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('PATCH', $b, $this->secret(false), $this->offB));
        $this->assertSame('403 forbidden', $this->outcome('PATCH', $b, $this->pub(), $this->plain));
        $this->assertSame('403 forbidden', $this->outcome('PATCH', $b, $this->secret(true), $this->plain), 'admin:write is no authority on its own');
        $this->assertSame('401 actor_required', $this->outcome('PATCH', $b, $this->pub(), null));
    }

    public function testAMaskedWriteDoesNotLeakIntoTheNextRequest(): void
    {
        $b = '/v2/_t/parks/' . $this->parkB;
        $this->assertSame('403 insufficient_scope', $this->outcome('PATCH', $b, $this->pub(), $this->admin));
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('GET', $b, $this->pub(), $this->admin));
        $this->assertSame('200 {"domain_sees":true}', $this->outcome('PATCH', $b, $this->secret(true), $this->admin));
    }

    private function realRoutes(): void
    {
        $this->useRoutes(require dirname(__DIR__, 3) . '/orkservice/Api/generated/routes.v2.php', require dirname(__DIR__, 3) . '/orkservice/Api/generated/schemas.v2.php');
        unset($this->kernelOverrides['handlerFactory']);
    }

    /** Read-only POST (PolicySupport::READ_ONLY_OPERATIONS): authorization-checks answers for an admin exactly as before W-00.2. */
    public function testAuthorizationChecksIsAReadAndUnmasked(): void
    {
        $this->realRoutes();
        $ask = fn (array $key, array $b) => $this->json($this->call('POST', '/v2/me/authorization-checks', ['key' => $key, 'actor' => $this->admin, 'body' => $b]))['data']['authorized'] ?? null;
        foreach ([['key_type' => 'publishable', 'scopes' => ['account'], 'owner_mundane_id' => $this->admin], $this->secret(false) + ['scopes' => ['account']]] as $key) {
            $key['scopes'] = ['account'];
            $this->assertTrue($ask($key, ['type' => 'park', 'id' => $this->parkB, 'role' => 'edit']), $key['key_type']);
            $this->assertTrue($ask($key, ['type' => 'admin', 'role' => 'edit']), $key['key_type']);
            $this->assertFalse(PolicySupport::adminMasked());
        }
    }

    /** Read-only POSTs: the explorers give an admin without admin:write the officer-only data, exactly as before W-00.2. */
    public function testExplorerQueriesAreReadsAndUnmasked(): void
    {
        $this->realRoutes();
        $this->fx->player(['kingdom_id' => $this->kB, 'park_id' => $this->parkB, 'waivered' => 1, 'restricted' => 0, 'is_legend' => 0]);
        $pub = ['key_type' => 'publishable', 'scopes' => ['explorers:run'], 'owner_mundane_id' => $this->admin];
        $body = ['scope_type' => 'park', 'scope_id' => $this->parkB, 'columns' => ['waivered', 'dues_paid'],
            'criteria' => [['node_id' => 1, 'parent_id' => null, 'kind' => 'leaf', 'field' => 'waivered', 'operator' => 'is', 'values' => ['yes']]]];
        $r = $this->call('POST', '/v2/reports/population/query', ['key' => $pub, 'actor' => $this->admin, 'body' => $body]);
        $this->assertSame(200, $r->status, 'officer-only criteria and columns stay open to an admin: ' . $r->body);
        $this->assertFalse(PolicySupport::adminMasked());
        $r = $this->call('POST', '/v2/reports/population/exports', ['key' => $pub, 'actor' => $this->admin, 'body' => $body]);
        $this->assertSame(200, $r->status, (string) $r->body);
        if (is_callable($r->emit ?? null)) {
            ob_start();
            ($r->emit)();
            ob_end_clean();
        }
        $awards = ['criteria' => [['node_id' => 1, 'parent_id' => null, 'kind' => 'leaf', 'field' => 'kingdom', 'operator' => 'in', 'values' => [(string) $this->kB]]]];
        $r = $this->call('POST', '/v2/reports/awards/query', ['key' => $pub, 'actor' => $this->admin, 'body' => $awards]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertFalse(PolicySupport::adminMasked());
        // A plain player is still refused the officer data (nothing was opened up).
        $r = $this->call('POST', '/v2/reports/population/query', ['key' => $pub, 'actor' => $this->plain, 'body' => $body]);
        $this->assertSame(422, $r->status);
    }

    /** The one Phase 2 write route with an officer policy: `POST /players/{player_id}/notes` (player.officer). */
    public function testARealPhaseTwoWriteRoute(): void
    {
        $this->realRoutes();
        $path = '/v2/players/' . $this->plain . '/notes';
        $body = ['body' => ['title' => 'AW gate note', 'date' => '2026-12-01']];
        $pub = ['key_type' => 'publishable', 'scopes' => ['players:sensitive'], 'owner_mundane_id' => $this->admin];
        $sk = ['key_type' => 'secret', 'scopes' => ['players:sensitive', 'admin:write'], 'owner_mundane_id' => $this->admin];
        $r = $this->call('POST', $path, ['key' => $pub, 'actor' => $this->admin] + $body);
        $this->assertProblem($r, 403, 'insufficient_scope');
        $this->assertSame(0, $this->notes($this->plain), 'nothing written');
        $r = $this->call('POST', $path, ['key' => $sk, 'actor' => $this->admin] + $body);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame(1, $this->notes($this->plain));
        $r = $this->call('POST', $path, ['key' => $pub, 'actor' => $this->offB] + $body);
        $this->assertSame(201, $r->status, 'the home kingdom officer, publishable: ' . $r->body);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_note WHERE mundane_id = ?')->execute([$this->plain]);
    }

    private function notes(int $player): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'mundane_note WHERE mundane_id = ?');
        $st->execute([$player]);
        return (int) $st->fetchColumn();
    }
}
