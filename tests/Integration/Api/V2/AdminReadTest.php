<?php

declare(strict_types=1);

/**
 * R-21: the admin reads (catalog section 19). Every route is policy `admin` on scope `admin:read`. Fixtures are the
 * test's own admin and stranger players, key, usage rows (days in 2001, which no real usage reaches), audit rows
 * with a unique event name, and sessions with a unique community-app user agent.
 */
final class AdminReadTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['admin:read']];
    private const DAY = '2001-03-05';

    private ApiFactsFixture $fx;
    private string $tag;
    private int $admin;
    private int $stranger;
    /** @var array<int,array{0:string,1:array<int,mixed>}> */
    private array $undo = [];

    protected function setUp(): void
    {
        parent::setUp();
        \Ork\Api\V2\Support\AdminSupport::reset();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = strtoupper(bin2hex(random_bytes(3)));
        $home = ['kingdom_id' => 0, 'park_id' => 0, 'active' => 1, 'suspended' => 0, 'is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0];
        $this->admin = $this->fx->player(['persona' => "AR{$this->tag} Admin"] + $home);
        $this->stranger = $this->fx->player(['persona' => "AR{$this->tag} Stranger"] + $home);
        $this->fx->insert('authorization', ['mundane_id' => $this->admin, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'admin']);
    }

    protected function tearDown(): void
    {
        foreach ($this->undo as [$sql, $args]) {
            $this->pdo->prepare($sql)->execute($args);
        }
        $this->undo = [];
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function get(string $path, array $query = [], bool $admin = true): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, ['key' => self::KEY, 'query' => $query, 'actor' => $admin ? $this->admin : $this->stranger]);
    }

    private function usageRow(int $keyId, string $client, string $endpoint, int $calls, int $e4 = 0, int $e5 = 0, int $ms = 0): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'api_usage (day, api_version, api_key_id, client, endpoint, calls, errors_4xx, errors_5xx, limited_429, ms_total, ms_max, b_lt100, b_lt300, b_lt1000, b_lt3000, b_ge3000) VALUES (?, 2, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, 0, 0, 0)')
            ->execute([self::DAY, $keyId, $client, $endpoint, $calls, $e4, $e5, $ms, $ms, $calls]);
        $this->undo[] = ['DELETE FROM ' . DB_PREFIX . 'api_usage WHERE day = ? AND api_key_id = ? AND client = ? AND endpoint = ?', [self::DAY, $keyId, $client, $endpoint]];
    }

    public function testBoundary(): void
    {
        $this->assertBoundary('getAdminApiUsage', []);
        $this->assertBoundary('getAdminApiUsageV1', []);
        $this->assertBoundary('listAdminAppVersions', []);
        $this->assertBoundary('listAdminApiAudit', []);
        $key = $this->seedKey(['scopes' => ['players:read']]);
        $this->assertBoundary('getAdminApiUsageKey', ['key_prefix' => $key['row']['key_prefix']]);
    }

    public function testEveryRouteRefusesANonAdminAndAKeyWithoutAdminRead(): void
    {
        $key = $this->seedKey(['scopes' => ['players:read']]);
        $prefix = (string) $key['row']['key_prefix'];
        foreach (['/v2/admin/api-usage', '/v2/admin/api-usage/v1', '/v2/admin/app-versions', '/v2/admin/api-audit', "/v2/admin/api-usage/keys/$prefix"] as $path) {
            $this->assertProblem($this->get($path, [], false), 403, 'forbidden');
            // an admin on a key that lacks admin:read never reaches the policy (G-17)
            $r = $this->call('GET', $path, ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']], 'actor' => $this->admin]);
            $this->assertProblem($r, 403, 'insufficient_scope');
        }
    }

    public function testUsageTotalsAndGroupsOverAWindowNobodyElseUses(): void
    {
        $key = $this->seedKey(['scopes' => ['players:read']]);
        $keyId = (int) $key['row']['api_key_id'];
        $this->usageRow($keyId, "r21-{$this->tag}", "getFoo{$this->tag}", 100, 3, 1, 5000);
        $this->usageRow($keyId, "r21-{$this->tag}", "getBar{$this->tag}", 50, 0, 0, 1000);
        $this->usageRow(0, "r21-{$this->tag}", "getFoo{$this->tag}", 7);
        $r = $this->get('/v2/admin/api-usage', ['from' => '2001-03-01', 'to' => '2001-03-31', 'api_version' => 2]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminApiUsage');
        $d = $this->json($r)['data'];
        $this->assertSame(157, $d['totals']['calls']);
        $this->assertSame(3, $d['totals']['errors_4xx']);
        $this->assertSame(1, $d['totals']['errors_5xx']);
        $this->assertSame(6000, $d['totals']['total_ms']);
        $this->assertSame(157, $d['totals']['buckets']['lt100']);
        $this->assertSame(2, $d['api_version']);
        $byEndpoint = array_column($d['endpoints'], 'usage', 'endpoint');
        $this->assertSame(107, $byEndpoint["getFoo{$this->tag}"]['calls']);
        $this->assertSame(50, $byEndpoint["getBar{$this->tag}"]['calls']);
        $this->assertSame([150, 7], array_map(fn (array $k): int => $k['usage']['calls'], $d['keys']));
        $this->assertSame($key['row']['key_prefix'], $d['keys'][0]['key_prefix']);
        $this->assertNull($d['keys'][1]['key_prefix'], 'calls without a key have no prefix');
        $this->assertSame(157, array_sum(array_map(fn (array $c): int => $c['usage']['calls'], $d['clients'])));
        // limit trims every list; a window of one day outside the data reads zero
        $one = $this->json($this->get('/v2/admin/api-usage', ['from' => '2001-03-01', 'to' => '2001-03-31', 'limit' => 1]))['data'];
        $this->assertCount(1, $one['endpoints']);
        $this->assertCount(1, $one['keys']);
        $none = $this->json($this->get('/v2/admin/api-usage', ['from' => '2001-04-01', 'to' => '2001-04-02']))['data'];
        $this->assertSame(0, $none['totals']['calls']);
        $this->assertSame([], $none['endpoints']);
    }

    public function testUsageValidatesTheWindow(): void
    {
        foreach ([['from' => '2001-03-31', 'to' => '2001-03-01'], ['from' => '2001-02-30'], ['from' => '2000-01-01', 'to' => '2002-01-01'], ['limit' => 101], ['api_version' => 0]] as $q) {
            $r = $this->get('/v2/admin/api-usage', $q);
            $this->assertSame(422, $r->status, json_encode($q) . ' ' . $r->body);
            $this->assertNotEmpty($this->json($r)['errors'] ?? []);
        }
    }

    public function testKeyUsageNamesTheKeyByPrefixAndNeverShowsASecret(): void
    {
        $key = $this->seedKey(['scopes' => ['players:read']]);
        $prefix = (string) $key['row']['key_prefix'];
        $keyId = (int) $key['row']['api_key_id'];
        $this->usageRow($keyId, "r21-{$this->tag}", "getFoo{$this->tag}", 10, 2, 0, 400);
        $this->usageRow($keyId + 1, "r21-{$this->tag}", "getOther{$this->tag}", 99);
        $r = $this->get("/v2/admin/api-usage/keys/$prefix", ['from' => '2001-03-01', 'to' => '2001-03-31']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminApiUsageKey');
        $d = $this->json($r)['data'];
        $this->assertSame($prefix, $d['key_prefix']);
        $this->assertSame(10, $d['totals']['calls']);
        $this->assertSame(['getFoo' . $this->tag], array_column($d['endpoints'], 'endpoint'), 'another key\'s rows are not counted');
        $this->assertSame('secret', $d['key_type']);
        $body = (string) $r->body;
        $this->assertStringNotContainsString((string) $key['row']['secret_hash'], $body);
        $this->assertStringNotContainsString((string) $key['key'], $body);
        $this->assertStringNotContainsString('secret_hash', $body);
        $this->assertProblem($this->get('/v2/admin/api-usage/keys/zzzzzzzzzzzz'), 404, 'not_found');
        $this->assertSame(422, $this->get('/v2/admin/api-usage/keys/short')->status, 'a prefix that is not 12 letters or digits is a validation error');
    }

    public function testV1UsageComesFromTheTally(): void
    {
        if ($this->pdo->query("SHOW TABLES LIKE '" . DB_PREFIX . "api_tally'")->fetchColumn() === false) {
            // The sandbox has no v1 tally table (a migration not deployed there): the domain answers empty lists.
            $r = $this->get('/v2/admin/api-usage/v1', ['days' => 3]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'AdminApiUsageV1');
            $this->assertSame([], $this->json($r)['data']['clients']);
            $this->assertSame(422, $this->get('/v2/admin/api-usage/v1', ['days' => 91])->status);

            return;
        }
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'api_tally (day, client, endpoint, calls, ms_total) VALUES (CURDATE(), ?, ?, 4000000000, 8000000000) ON DUPLICATE KEY UPDATE calls = 4000000000')->execute(["r21{$this->tag}", "R21/{$this->tag}"]);
        $this->undo[] = ['DELETE FROM ' . DB_PREFIX . 'api_tally WHERE client = ?', ["r21{$this->tag}"]];
        $this->bustGhetto('Report.GetApiUsage');
        $r = $this->get('/v2/admin/api-usage/v1', ['days' => 3]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminApiUsageV1');
        $d = $this->json($r)['data'];
        $this->assertSame(3, $d['days']);
        $this->assertContains("r21{$this->tag}", array_column($d['clients'], 'client'));
        $this->assertContains("R21/{$this->tag}", array_column($d['endpoints'], 'endpoint'));
        $this->assertSame(422, $this->get('/v2/admin/api-usage/v1', ['days' => 91])->status);
        $this->bustGhetto('Report.GetApiUsage');
    }

    public function testAppVersionsCountSessionsAndPlayers(): void
    {
        $agent = "mORK/9.{$this->tag} (Test)";
        foreach ([$this->admin, $this->admin, $this->stranger] as $i => $p) {
            $id = $this->fx->session($p, "r21-{$this->tag}-$i");
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'session SET user_agent = ? WHERE session_id = ?')->execute([$agent, $id]);
        }
        $this->bustGhetto('Report.GetCommunityAppVersions');
        $r = $this->get('/v2/admin/app-versions');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminAppVersion');
        $mine = array_values(array_filter($this->json($r)['data'], fn (array $v): bool => $v['client'] === $agent));
        $this->assertCount(1, $mine);
        $this->assertSame(3, $mine[0]['sessions']);
        $this->assertSame(2, $mine[0]['players']);
        $this->assertFalse($this->json($r)['meta']['truncated']);
        $this->assertStringNotContainsString("AR{$this->tag}", (string) $r->body, 'no player is named');
        $this->bustGhetto('Report.GetCommunityAppVersions');
    }

    private function audit(string $event, int $keyId, int $actor, string $detail, string $created): int
    {
        $id = $this->fx->insert('api_audit', ['created_at' => $created, 'event' => $event, 'api_key_id' => $keyId, 'actor_mundane_id' => $actor, 'operation' => 'putThing', 'target' => 'thing:1', 'status' => 200, 'request_id' => strtoupper(bin2hex(random_bytes(13))), 'ip' => '203.0.113.9', 'detail' => $detail]);

        return $id;
    }

    public function testApiAuditPagesNewestFirstFiltersAndRedacts(): void
    {
        $key = $this->seedKey(['scopes' => ['players:read']]);
        $keyId = (int) $key['row']['api_key_id'];
        $ev = "r21.{$this->tag}";
        $a = $this->audit($ev, $keyId, $this->admin, '{"scope":"admin:write","password":"hunter2","nested":{"Token":"abc","ok":1}}', '2001-03-05 10:00:00');
        $b = $this->audit($ev, $keyId, $this->stranger, '{}', '2001-03-06 10:00:00');
        $c = $this->audit($ev, 0, 0, '', '2001-03-07 10:00:00');
        $this->audit("other.{$this->tag}", $keyId, $this->admin, '{}', '2001-03-08 10:00:00');

        $r = $this->get('/v2/admin/api-audit', ['event' => $ev, 'limit' => 2]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminApiAuditEvent');
        $page1 = $this->json($r);
        $this->assertSame([$c, $b], array_column($page1['data'], 'api_audit_id'));
        $this->assertNotNull($page1['meta']['next_cursor']);
        $this->assertNull($page1['data'][0]['key_prefix']);
        $this->assertNull($page1['data'][0]['actor_player_id']);
        $this->assertNull($page1['data'][0]['detail']);
        $this->assertSame($key['row']['key_prefix'], $page1['data'][1]['key_prefix']);
        $this->assertSame('2001-03-06T10:00:00Z', $page1['data'][1]['created_at']);

        $r2 = $this->get('/v2/admin/api-audit', ['event' => $ev, 'limit' => 2, 'cursor' => $page1['meta']['next_cursor']]);
        $page2 = $this->json($r2);
        $this->assertSame([$a], array_column($page2['data'], 'api_audit_id'));
        $this->assertNull($page2['meta']['next_cursor']);
        $detail = json_decode((string) $page2['data'][0]['detail'], true);
        $this->assertSame('[redacted]', $detail['password']);
        $this->assertSame('[redacted]', $detail['nested']['Token']);
        $this->assertSame('admin:write', $detail['scope']);
        $this->assertStringNotContainsString('hunter2', (string) $r2->body);

        // a cursor is bound to its filters, and a tampered one is refused
        $this->assertProblem($this->get('/v2/admin/api-audit', ['event' => "other.{$this->tag}", 'cursor' => $page1['meta']['next_cursor']]), 400, 'invalid_cursor');
        $this->assertProblem($this->get('/v2/admin/api-audit', ['event' => $ev, 'cursor' => $page1['meta']['next_cursor'] . 'x']), 400, 'invalid_cursor');

        // filters: key prefix, actor, day window
        $byKey = $this->json($this->get('/v2/admin/api-audit', ['event' => $ev, 'key_prefix' => $key['row']['key_prefix']]))['data'];
        $this->assertSame([$b, $a], array_column($byKey, 'api_audit_id'));
        $byActor = $this->json($this->get('/v2/admin/api-audit', ['event' => $ev, 'actor_player_id' => $this->stranger]))['data'];
        $this->assertSame([$b], array_column($byActor, 'api_audit_id'));
        $window = $this->json($this->get('/v2/admin/api-audit', ['event' => $ev, 'from' => '2001-03-06', 'to' => '2001-03-06']))['data'];
        $this->assertSame([$b], array_column($window, 'api_audit_id'));
        $this->assertProblem($this->get('/v2/admin/api-audit', ['key_prefix' => 'zzzzzzzzzzzz']), 404, 'not_found');
    }

    public function testApiAuditLimitIsCappedAt200AndDatesAreValidated(): void
    {
        $this->assertSame(422, $this->get('/v2/admin/api-audit', ['limit' => 201])->status);
        $this->assertSame(422, $this->get('/v2/admin/api-audit', ['limit' => 0])->status);
        $r = $this->get('/v2/admin/api-audit', ['from' => '2001-03-09', 'to' => '2001-03-01']);
        $this->assertSame(422, $r->status);
        $this->assertContains('query.from', array_column($this->json($r)['errors'] ?? [], 'field'));
        $this->assertSame(200, $this->get('/v2/admin/api-audit', ['limit' => 200, 'event' => "none.{$this->tag}"])->status);
    }

    private function bustGhetto(string $class): void
    {
        $g = \Ork3::$Lib->ghettocache;
        [$c, $m] = explode('.', $class);
        if ($m === 'GetApiUsage') {
            foreach ([3, 7] as $days) {
                $g->bust($c . '.' . $m, $g->key(['api-usage-v2', $days]));
            }
        } else {
            $g->bust($c . '.' . $m, $g->key(['community-app-versions']));
        }
    }
}
