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
    }

    public function testBoundaryOfTheSecondGroup(): void
    {
        $this->assertBoundary('listAdminAuditLog', []);
        $this->assertBoundary('listAdminAuditLogMethods', []);
        $this->assertBoundary('getAdminDashboardStats', []);
        $this->assertBoundary('getAdminReleaseUtilization', []);
    }

    public function testBoundaryOfTheReports(): void
    {
        $this->assertBoundary('listAdminReportInactiveKingdoms', []);
        $this->assertBoundary('listAdminReportInactiveParks', []);
        $this->assertBoundary('listAdminReportParkActivity', []);
    }

    public function testBoundaryOfTheNewPlayerReport(): void
    {
        $this->assertBoundary('listAdminReportNewPlayerAttendanceByKingdom', [], null, ['from' => '2002-05-01', 'to' => '2002-05-31']);
    }

    public function testBoundaryOfTheKeyRoute(): void
    {
        $key = $this->seedKey(['scopes' => ['players:read']]);
        $this->assertBoundary('getAdminApiUsageKey', ['key_prefix' => $key['row']['key_prefix']]);
    }

    public function testEveryRouteRefusesANonAdminAndAKeyWithoutAdminRead(): void
    {
        $key = $this->seedKey(['scopes' => ['players:read']]);
        $prefix = (string) $key['row']['key_prefix'];
        foreach (['/v2/admin/api-usage', '/v2/admin/api-usage/v1', '/v2/admin/app-versions', '/v2/admin/api-audit', '/v2/admin/audit-log', '/v2/admin/audit-log/methods', '/v2/admin/dashboard-stats', '/v2/admin/release-utilization', '/v2/admin/reports/inactive-kingdoms', '/v2/admin/reports/inactive-parks', '/v2/admin/reports/park-activity', '/v2/admin/reports/new-player-attendance-by-kingdom', "/v2/admin/api-usage/keys/$prefix"] as $path) {
            $q = str_ends_with($path, 'new-player-attendance-by-kingdom') ? ['from' => '2002-05-01', 'to' => '2002-05-31'] : [];
            $this->assertProblem($this->get($path, $q, false), 403, 'forbidden');
            $pub = $this->call('GET', $path, ['key' => ['key_type' => 'publishable', 'scopes' => ['players:read']], 'actor' => $this->admin, 'query' => $q]);
            $this->assertContains($pub->status, [401, 403], 'a publishable key never reaches an admin route: ' . $path);
            // an admin on a key that lacks admin:read never reaches the policy (G-17)
            $r = $this->call('GET', $path, ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']], 'actor' => $this->admin, 'query' => $q]);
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

    private function danger(string $method, string $at, int $by, int $entityId, string $params, string $entity = 'Player'): int
    {
        return $this->fx->insert('danger_audit', ['method_call' => $method, 'parameters' => $params, 'prior_state' => '{"active":1,"PasswordSalt":"zz"}', 'post_state' => '{"active":0}', 'entity' => $entity, 'entity_id' => $entityId, 'by_whom_id' => $by, 'modified_at' => $at]);
    }

    public function testAuditLogPagesByPositionFiltersAndRedacts(): void
    {
        $m = "R21Test/{$this->tag}";
        $a = $this->danger($m, '2001-03-05 10:00:00', $this->admin, 501, '{"mundane_id":501,"Token":"live-session-token","nested":{"password":"hunter2"}}');
        $b = $this->danger($m, '2001-03-06 10:00:00', $this->admin, 502, '{}', 'Park');
        $c = $this->danger($m, '2001-03-07 10:00:00', $this->stranger, 501, '');
        $window = ['from' => '2001-03-01', 'to' => '2001-03-31', 'method' => $m];

        $r = $this->get('/v2/admin/audit-log', $window + ['limit' => 2]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminAuditLogEntry');
        $p1 = $this->json($r);
        $this->assertSame([$c, $b], array_column($p1['data'], 'danger_audit_id'));
        $this->assertSame("AR{$this->tag} Stranger", $p1['data'][0]['by_persona']);
        $this->assertSame('2001-03-07T10:00:00', $p1['data'][0]['modified_at']);
        $this->assertNull($p1['data'][0]['parameters'], 'an empty text is null');
        $this->assertNotNull($p1['meta']['next_cursor']);

        $r2 = $this->get('/v2/admin/audit-log', $window + ['limit' => 2, 'cursor' => $p1['meta']['next_cursor']]);
        $p2 = $this->json($r2);
        $this->assertSame([$a], array_column($p2['data'], 'danger_audit_id'));
        $this->assertNull($p2['meta']['next_cursor']);
        $params = json_decode((string) $p2['data'][0]['parameters'], true);
        $this->assertSame('[redacted]', $params['Token']);
        $this->assertSame('[redacted]', $params['nested']['password']);
        $this->assertSame(501, $params['mundane_id']);
        $this->assertSame('[redacted]', json_decode((string) $p2['data'][0]['prior_state'], true)['PasswordSalt']);
        foreach (['live-session-token', 'hunter2'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $r2->body);
        }

        // the cursor belongs to its filters and its page size
        $this->assertProblem($this->get('/v2/admin/audit-log', $window + ['limit' => 1, 'cursor' => $p1['meta']['next_cursor']]), 400, 'invalid_cursor');
        $this->assertProblem($this->get('/v2/admin/audit-log', ['method' => 'other'] + $window + ['limit' => 2, 'cursor' => $p1['meta']['next_cursor']]), 400, 'invalid_cursor');
        $this->assertProblem($this->get('/v2/admin/audit-log', $window + ['limit' => 2, 'cursor' => $p1['meta']['next_cursor'] . 'x']), 400, 'invalid_cursor');

        $byPlayer = $this->json($this->get('/v2/admin/audit-log', $window + ['by_player_id' => $this->stranger]))['data'];
        $this->assertSame([$c], array_column($byPlayer, 'danger_audit_id'));
        $byEntity = $this->json($this->get('/v2/admin/audit-log', $window + ['entity_id' => 501, 'entity_type' => 'player']))['data'];
        $this->assertSame([$c, $a], array_column($byEntity, 'danger_audit_id'));
        $wrongType = $this->json($this->get('/v2/admin/audit-log', $window + ['entity_id' => 502, 'entity_type' => 'player']))['data'];
        $this->assertSame([], $wrongType);
        $this->assertSame([], $this->json($this->get('/v2/admin/audit-log', ['method' => "Nope/{$this->tag}"] + $window))['data'], 'an unknown method matches nothing');
        $this->assertSame([$b], array_column($this->json($this->get('/v2/admin/audit-log', ['from' => '2001-03-06', 'to' => '2001-03-06', 'method' => $m]))['data'], 'danger_audit_id'));
    }

    public function testAuditLogDefaultsToTheLastSevenDaysAndValidates(): void
    {
        $m = "R21Now/{$this->tag}";
        $id = $this->danger($m, date('Y-m-d H:i:s'), $this->admin, 7, '{}');
        $this->danger("{$m}.old", '2001-03-05 10:00:00', $this->admin, 7, '{}');
        $this->assertSame([$id], array_column($this->json($this->get('/v2/admin/audit-log', ['method' => $m]))['data'], 'danger_audit_id'));
        $this->assertSame([], $this->json($this->get('/v2/admin/audit-log', ['method' => "{$m}.old"]))['data'], 'outside the default window');
        foreach ([['limit' => 201], ['limit' => 0], ['from' => '2001-03-09', 'to' => '2001-03-01'], ['from' => '2000-01-01', 'to' => '2002-01-01'], ['entity_type' => 'player'], ['entity_id' => 4, 'entity_type' => 'dragon'], ['from' => '2001-02-30']] as $q) {
            $r = $this->get('/v2/admin/audit-log', $q);
            $this->assertSame(422, $r->status, json_encode($q) . ' ' . $r->body);
            $this->assertNotEmpty($this->json($r)['errors'] ?? []);
        }
    }

    public function testAuditMethodsListsDistinctNamesAndPages(): void
    {
        $m = "R21Meth/{$this->tag}";
        $this->danger($m, '2001-03-05 10:00:00', $this->admin, 1, '{}');
        $this->danger($m, '2001-03-05 11:00:00', $this->admin, 2, '{}');
        $seen = [];
        $cursor = null;
        for ($i = 0; $i < 60; $i++) {
            $r = $this->get('/v2/admin/audit-log/methods', ['limit' => 200] + ($cursor === null ? [] : ['cursor' => $cursor]));
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'AdminAuditMethod');
            $body = $this->json($r);
            $this->assertLessThanOrEqual(200, count($body['data']));
            array_push($seen, ...array_column($body['data'], 'method_call'));
            $cursor = $body['meta']['next_cursor'];
            if ($cursor === null) {
                break;
            }
        }
        $this->assertNull($cursor, 'the list ends');
        $this->assertSame(1, count(array_keys($seen, $m, true)), 'the method is listed once');
        $sorted = $seen;
        sort($sorted, SORT_STRING);
        $this->assertSame(count($seen), count(array_unique($seen)));
        $this->assertSame(200, $this->get('/v2/admin/audit-log/methods', ['limit' => 1])->status);
        $this->assertSame(422, $this->get('/v2/admin/audit-log/methods', ['limit' => 201])->status);
    }

    public function testDashboardStatsAreCachedAndAdminOnly(): void
    {
        $r = $this->get('/v2/admin/dashboard-stats');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminDashboardStats');
        $d = $this->json($r)['data'];
        foreach (['awards_year_to_date', 'attendance_year_to_date', 'players_last_12_months', 'recommendations_prior_year_to_date'] as $k) {
            $this->assertIsInt($d['trend'][$k]);
        }
        foreach ($d['prior_weekly'] as $row) {
            $this->assertGreaterThan(0, $row['kingdom_id']);
        }
        $this->assertSame($d, $this->json($this->get('/v2/admin/dashboard-stats'))['data'], 'the second call is the cached answer');
        $this->assertProblem($this->get('/v2/admin/dashboard-stats', [], false), 403, 'forbidden');
    }

    public function testReleaseUtilizationMapsTheWholeTreeAndIsCached(): void
    {
        $r = $this->get('/v2/admin/release-utilization');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminReleaseUtilization');
        $d = $this->json($r)['data'];
        $this->assertNotEmpty($d['releases']);
        $this->assertIsInt($d['totals']['active_players']);
        $features = array_merge(...array_column($d['releases'], 'features'));
        $this->assertNotEmpty($features);
        $this->assertNotEmpty(array_merge(...array_column($features, 'kpis')));
        $charts = array_merge(...array_column($features, 'charts'));
        $this->assertNotEmpty($charts);
        $this->assertContains('pie', array_column($charts, 'type'));
        foreach (array_merge(...array_column($features, 'links')) as $tile) {
            $this->assertLessThanOrEqual(500, count($tile['items']), 'a tile is cut to the schema cap however many rows other suites add (T-1)');
            $this->assertIsBool($tile['truncated']);
        }
        $this->assertStringNotContainsString("AR{$this->tag}", (string) $r->body, 'no player is named');
        sleep(1);
        $this->assertSame($d['generated_at'], $this->json($this->get('/v2/admin/release-utilization'))['data']['generated_at'], 'a second call within the hour is the cached answer');
        $this->assertProblem($this->get('/v2/admin/release-utilization', [], false), 403, 'forbidden');
    }

    /** @return array{kingdom:int,principality:int,retiredKingdom:int,park:int,retiredPark:int,retiredPrincipalityPark:int} */
    private function orgs(): array
    {
        $t = $this->tag;
        $kingdom = $this->fx->insert('kingdom', ['name' => "AR$t Realm", 'abbreviation' => 'AR', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $principality = $this->fx->insert('kingdom', ['name' => "AR$t Outpost", 'abbreviation' => 'AO', 'parent_kingdom_id' => $kingdom, 'active' => 'Retired']);
        $retired = $this->fx->insert('kingdom', ['name' => "AR$t Lost Realm", 'abbreviation' => 'AL', 'parent_kingdom_id' => 0, 'active' => 'Retired']);
        $park = $this->fx->insert('park', ['kingdom_id' => $kingdom, 'name' => "AR$t Alder", 'abbreviation' => 'AA', 'active' => 'Active']);
        $retiredPark = $this->fx->insert('park', ['kingdom_id' => $kingdom, 'name' => "AR$t Birch", 'abbreviation' => 'AB', 'active' => 'Retired']);
        $retiredPrincipalityPark = $this->fx->insert('park', ['kingdom_id' => $principality, 'name' => "AR$t Cedar", 'abbreviation' => 'AC', 'active' => 'Retired']);

        return ['kingdom' => $kingdom, 'principality' => $principality, 'retiredKingdom' => $retired, 'park' => $park, 'retiredPark' => $retiredPark, 'retiredPrincipalityPark' => $retiredPrincipalityPark];
    }

    private function signIn(int $player, int $park, int $kingdom, string $date, bool $online = false): int
    {
        $ts = strtotime($date);

        return $this->fx->insert('attendance', [
            'mundane_id' => $player, 'park_id' => $park, 'kingdom_id' => $kingdom, 'date' => $date,
            'date_year' => (int) date('Y', $ts), 'date_month' => (int) date('n', $ts), 'date_week3' => (int) date('W', $ts),
            'credits' => 1, 'online' => $online ? 1 : 0,
        ]);
    }

    public function testInactiveKingdomsListsRetiredKingdomsAndPrincipalities(): void
    {
        $o = $this->orgs();
        $this->signIn($this->stranger, $o['retiredPrincipalityPark'], $o['principality'], '2023-08-19');
        $r = $this->get('/v2/admin/reports/inactive-kingdoms');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminInactiveKingdom');
        $byId = array_column($this->json($r)['data'], null, 'kingdom_id');
        $this->assertArrayNotHasKey($o['kingdom'], $byId, 'an active kingdom is not listed');
        $p = $byId[$o['principality']];
        $this->assertSame('principality', $p['type']);
        $this->assertSame($o['kingdom'], $p['parent_kingdom_id']);
        $this->assertSame("AR{$this->tag} Realm", $p['parent_kingdom_name']);
        $this->assertSame('2023-08-19', $p['last_attendance']);
        $this->assertSame('Retired', $p['status']);
        $k = $byId[$o['retiredKingdom']];
        $this->assertSame('kingdom', $k['type']);
        $this->assertNull($k['parent_kingdom_id']);
        $this->assertNull($k['last_attendance']);
        $this->assertFalse($this->json($r)['meta']['truncated']);
        $this->assertStringNotContainsString("AR{$this->tag} Stranger", (string) $r->body, 'no player is named');
    }

    public function testInactiveParksNarrowByKingdomAnd404ForAnUnknownOne(): void
    {
        $o = $this->orgs();
        $this->signIn($this->stranger, $o['retiredPark'], $o['kingdom'], '2022-01-15');
        $r = $this->get('/v2/admin/reports/inactive-parks', ['kingdom_id' => $o['kingdom']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminInactivePark');
        $rows = $this->json($r)['data'];
        $mine = array_values(array_filter($rows, fn (array $p): bool => $p['kingdom_id'] === $o['kingdom']));
        $this->assertSame([$o['retiredPark']], array_column($mine, 'park_id'), 'the active park is not listed');
        $this->assertSame('2022-01-15', $mine[0]['last_attendance']);
        $this->assertSame("AR{$this->tag} Realm", $mine[0]['kingdom_name']);
        $all = array_column($this->json($this->get('/v2/admin/reports/inactive-parks'))['data'], 'park_id');
        $this->assertContains($o['retiredPark'], $all);
        $this->assertContains($o['retiredPrincipalityPark'], $all);
        $this->assertProblem($this->get('/v2/admin/reports/inactive-parks', ['kingdom_id' => 2147000000]), 404, 'not_found');
        $this->assertSame(422, $this->get('/v2/admin/reports/inactive-parks', ['kingdom_id' => 0])->status);
    }

    public function testParkActivityCountsTheWindow(): void
    {
        $o = $this->orgs();
        $this->signIn($this->admin, $o['park'], $o['kingdom'], date('Y-m-d', strtotime('-10 days')));
        $this->signIn($this->stranger, $o['park'], $o['kingdom'], date('Y-m-d', strtotime('-10 days')));
        $this->signIn($this->stranger, $o['park'], $o['kingdom'], date('Y-m-d', strtotime('-20 days')));
        $this->signIn($this->stranger, $o['park'], $o['kingdom'], date('Y-m-d', strtotime('-40 months')));
        $this->signIn($this->stranger, $o['retiredPark'], $o['kingdom'], date('Y-m-d', strtotime('-3 days')));
        $r = $this->get('/v2/admin/reports/park-activity', ['kingdom_id' => $o['kingdom'], 'months' => 6]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminParkActivity');
        $body = $this->json($r);
        $this->assertSame([$o['park']], array_column($body['data'], 'park_id'), 'retired parks are left out by default');
        $p = $body['data'][0];
        $this->assertSame(2, $p['signin_days']);
        $this->assertSame(3, $p['attendances']);
        $this->assertSame(2, $p['distinct_players']);
        $this->assertSame(date('Y-m-d', strtotime('-10 days')), $p['last_attendance']);
        $this->assertSame(10, $p['days_inactive']);
        $this->assertSame(date('Y-m-d'), $body['meta']['report_date']);
        $this->assertSame(date('Y-m-d', strtotime('-6 month')), $body['meta']['window_start']);
        $withRetired = $this->json($this->get('/v2/admin/reports/park-activity', ['kingdom_id' => $o['kingdom'], 'months' => 6, 'include_retired' => 'true']))['data'];
        $this->assertEqualsCanonicalizing([$o['park'], $o['retiredPark']], array_column($withRetired, 'park_id'));
        $wide = $this->json($this->get('/v2/admin/reports/park-activity', ['kingdom_id' => $o['kingdom'], 'months' => 60]))['data'];
        $this->assertSame(4, $wide[0]['attendances'], 'a wider window counts the old sign-in');
        foreach ([['months' => 0], ['months' => 121], ['kingdom_id' => 2147000000]] as $q) {
            $this->assertContains($this->get('/v2/admin/reports/park-activity', $q)->status, [404, 422], json_encode($q));
        }
        $this->assertStringNotContainsString("AR{$this->tag} Stranger", (string) $r->body);
    }

    public function testNewPlayerAttendanceByKingdom(): void
    {
        $o = $this->orgs();
        $a = $this->fx->player(['persona' => "AR{$this->tag} NewA", 'kingdom_id' => $o['kingdom'], 'park_id' => $o['park']]);
        $b = $this->fx->player(['persona' => "AR{$this->tag} NewB", 'kingdom_id' => $o['kingdom'], 'park_id' => $o['park']]);
        $c = $this->fx->player(['persona' => "AR{$this->tag} Old", 'kingdom_id' => $o['kingdom'], 'park_id' => $o['park']]);
        $this->signIn($a, $o['park'], $o['kingdom'], '2002-05-03', true);
        $this->signIn($a, $o['park'], $o['kingdom'], '2002-05-10', true);
        $this->signIn($b, $o['park'], $o['kingdom'], '2002-05-04');
        $this->signIn($c, $o['park'], $o['kingdom'], '2001-12-01');
        $this->signIn($c, $o['park'], $o['kingdom'], '2002-05-05');
        $q = ['from' => '2002-05-01', 'to' => '2002-05-31'];
        $mine = fn (\Ork\Api\Kernel\Response $r): array => array_values(array_filter($this->json($r)['data'], fn (array $row): bool => $row['kingdom_id'] === $o['kingdom']))[0] ?? [];

        $r = $this->get('/v2/admin/reports/new-player-attendance-by-kingdom', $q);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AdminNewPlayerKingdom');
        $row = $mine($r);
        $this->assertSame([2, 1, 3], [$row['new_players'], $row['returning_players'], $row['new_player_visits']]);
        $this->assertEqualsWithDelta([50.0, 1.5], [$row['return_pct'], $row['avg_visits_per_new_player']], 0.001);
        $this->assertSame("AR{$this->tag} Realm", $row['kingdom_name']);
        $this->assertStringNotContainsString("AR{$this->tag} New", (string) $r->body, 'no player is named');
        $online = $mine($this->get('/v2/admin/reports/new-player-attendance-by-kingdom', $q + ['attendance_type' => 'online']));
        $this->assertSame([1, 1, 2], [$online['new_players'], $online['returning_players'], $online['new_player_visits']]);
        $person = $mine($this->get('/v2/admin/reports/new-player-attendance-by-kingdom', $q + ['attendance_type' => 'in_person']));
        $this->assertSame([1, 0, 1], [$person['new_players'], $person['returning_players'], $person['new_player_visits']]);

        // the answer is served from the server cache for ten minutes
        $this->signIn($b, $o['park'], $o['kingdom'], '2002-05-20');
        $this->assertSame(1, $mine($this->get('/v2/admin/reports/new-player-attendance-by-kingdom', $q))['returning_players']);
    }

    public function testNewPlayerReportValidatesItsDates(): void
    {
        foreach ([[], ['from' => '2002-05-01'], ['to' => '2002-05-31'], ['from' => '2002-05-31', 'to' => '2002-05-01'], ['from' => '2000-01-01', 'to' => '2002-01-01'],
            ['from' => "2002-05-01' OR '1'='1", 'to' => '2002-05-31'], ['from' => '2002-02-30', 'to' => '2002-05-31'], ['from' => '2002-05-01', 'to' => '2002-05-31', 'attendance_type' => 'sometimes']] as $q) {
            $r = $this->get('/v2/admin/reports/new-player-attendance-by-kingdom', $q);
            $this->assertSame(422, $r->status, json_encode($q) . ' ' . $r->body);
            $this->assertNotEmpty($this->json($r)['errors'] ?? [], json_encode($q));
        }
    }

    public function testRedactionCoversCredentialLookalikesAndKeyShapedValues(): void
    {
        $names = ['SelfRegToken', 'AccessToken', 'RefreshToken', 'session_token', 'LinkToken', 'edit_key', 'client_secret', 'db_passwd', 'PWD', 'pass-hash', 'SessionId', 'csrf', 'Authorization', 'cookie', 'otp_code', 'pin'];
        $detail = ['keep' => 'visible', 'nested' => ['deeper' => ['AccessToken' => 'canary-nested']], 'list' => [['edit_key' => 'canary-list']], 'note' => 'key ork_sk_live_AbCdEf123456_' . str_repeat('x', 32), 'url' => 'https://x.test/a?t=' . str_repeat('ab12', 8) . '&u=1', 'plain' => str_repeat('ab12', 8)];
        foreach ($names as $n) {
            $detail[$n] = 'canary-' . $n;
        }
        $json = json_encode($detail);
        $ev = "r21.red.{$this->tag}";
        $this->audit($ev, 0, 0, $json, '2001-03-05 10:00:00');
        $m = "R21Red/{$this->tag}";
        $this->danger($m, '2001-03-05 10:00:00', $this->admin, 9, $json);
        $api = $this->get('/v2/admin/api-audit', ['event' => $ev]);
        $log = $this->get('/v2/admin/audit-log', ['from' => '2001-03-01', 'to' => '2001-03-31', 'method' => $m]);
        foreach ([[$api, 'detail'], [$log, 'parameters']] as [$r, $field]) {
            $this->assertSame(200, $r->status, (string) $r->body);
            $body = (string) $r->body;
            $this->assertStringNotContainsString('canary-', $body);
            $this->assertStringNotContainsString('ork_sk_live', $body);
            $this->assertStringNotContainsString(str_repeat('ab12', 8) . '&', $body);
            $d = json_decode((string) $this->json($r)['data'][0][$field], true);
            $this->assertSame('visible', $d['keep']);
            $this->assertSame('[redacted]', $d['nested']['deeper']['AccessToken']);
            $this->assertSame('[redacted]', $d['list'][0]['edit_key']);
            $this->assertSame(str_repeat('ab12', 8), $d['plain'], 'a bare hex value outside a URL is left alone');
            foreach ($names as $n) {
                $this->assertSame('[redacted]', $d[$n], $n);
            }
        }
    }
}
