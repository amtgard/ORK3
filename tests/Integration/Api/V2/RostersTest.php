<?php

declare(strict_types=1);

/**
 * R-11: rosters and officer reports (catalog sections 4, 5 and 13) through the real kernel and the compiled routes.
 * Run `php tools/api-spec/build.php` first (assertBoundary reads the built spec).
 *
 * Fixtures: one kingdom with two parks, one far kingdom with one park, players of every status, officers and
 * authorization grants. Every person-level route has a leak canary: the raw body never carries a fixture player's
 * username, email or real name unless the viewer's tier allows it. No real account is used; rows are removed in
 * tearDown.
 */
final class RostersTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['reports:read']];
    /** The admin tier needs admin:read among the effective scopes (G-17). */
    private const ADMIN_KEY = ['key_type' => 'secret', 'scopes' => ['reports:read', 'admin:read']];

    private ApiFactsFixture $fx;
    private string $t;
    private int $kingdom;
    private int $park;
    private int $otherPark;
    private int $farKingdom;
    private int $farPark;
    /** @var array<string,int> */
    private array $p = [];
    /** @var array<string,string> username per fixture player */
    private array $user = [];
    /** @var list<int> */
    private array $designRows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->t = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "RK$t", 'abbreviation' => 'RK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RKpark$t", 'abbreviation' => 'RP', 'active' => 'Active']);
        $this->otherPark = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "RKother$t", 'abbreviation' => 'RQ', 'active' => 'Active']);
        $this->farKingdom = $this->fx->insert('kingdom', ['name' => "RF$t", 'abbreviation' => 'RF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "RFpark$t", 'abbreviation' => 'RG', 'active' => 'Active']);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $base = ['is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0, 'waivered' => 1, 'suspended_at' => null, 'suspension' => ''];
        $mk = function (string $key, array $v) use ($t, $base): void {
            $id = $this->fx->player($v + $base);
            $this->p[$key] = $id;
            $this->user[$key] = "ru$key$t";
            $this->fx->updatePlayer($id, [
                'username' => $this->user[$key], 'email' => "$key.$t@example.org",
                'given_name' => "Given$key$t", 'surname' => "Sur$key$t",
            ]);
        };
        // The roster cast (home park unless stated).
        $mk('plain', ['persona' => "RP$t Plain"] + $home);
        $mk('optin', ['persona' => "RP$t OptIn"] + $home);
        $mk('restricted', ['persona' => "RP$t Quiet", 'restricted' => 1] + $home);
        $mk('other', ['persona' => "RP$t Other", 'kingdom_id' => $this->kingdom, 'park_id' => $this->otherPark]);
        $mk('retired', ['persona' => "RP$t Retired", 'active' => 0] + $home);
        $mk('legend', ['persona' => "RP$t Legend", 'is_legend' => 1] + $home);
        $mk('suspended', ['persona' => "RP$t Suspended", 'suspended' => 1, 'suspended_until' => date('Y-m-d', strtotime('+30 days'))] + $home);
        $mk('expired', ['persona' => "RP$t Expired", 'suspended' => 1, 'suspended_until' => date('Y-m-d', strtotime('-3 days'))] + $home);
        $mk('banned', ['persona' => "RP$t Banned", 'penalty_box' => 1] + $home);
        $mk('monarch', ['persona' => "RP$t Monarch"] + $home);
        $mk('far', ['persona' => "RP$t Far", 'kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark]);
        // The viewers (no home in either kingdom unless stated, so they are not on the rosters under test).
        $none = ['kingdom_id' => 0, 'park_id' => 0];
        $mk('stranger', ['persona' => "VW$t Stranger"] + $none);
        $mk('officer', ['persona' => "VW$t Officer"] + $none);
        $mk('farOfficer', ['persona' => "VW$t FarOfficer"] + $none);
        $mk('admin', ['persona' => "VW$t Admin"] + $none);
        $grant = fn (int $pl, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $pl, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->p['officer'], ['kingdom_id' => $this->kingdom], 'edit');
        $grant($this->p['farOfficer'], ['kingdom_id' => $this->farKingdom], 'edit');
        $grant($this->p['admin'], [], 'admin');

        $this->design($this->p['optin'], ['show_mundane_first' => 1, 'show_mundane_last' => 1, 'show_email' => 1]);
        $this->design($this->p['restricted'], ['show_mundane_first' => 1, 'show_mundane_last' => 1, 'show_email' => 1]);

        // Offices: monarch holds the park monarchy and the kingdom regency; the far player holds a far park office.
        $office = fn (int $pl, int $kid, int $pid, string $role) => $this->fx->insert('officer', ['kingdom_id' => $kid, 'park_id' => $pid, 'mundane_id' => $pl, 'role' => $role, 'system' => 0, 'authorization_id' => 0]);
        $office($this->p['monarch'], $this->kingdom, $this->park, 'Monarch');
        $office($this->p['monarch'], $this->kingdom, 0, 'Regent');
        $office($this->p['restricted'], $this->kingdom, $this->otherPark, 'Champion');
        $office(0, $this->kingdom, $this->otherPark, 'GMR'); // vacant: never listed
        $office($this->p['far'], $this->farKingdom, $this->farPark, 'Prime Minister');

        $class = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id LIMIT 1')->fetchColumn();
        $this->fx->insert('attendance', [
            'mundane_id' => $this->p['plain'], 'class_id' => $class, 'date' => '2026-11-22', 'park_id' => $this->park, 'kingdom_id' => $this->kingdom,
            'event_id' => 0, 'event_calendardetail_id' => 0, 'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => '',
            'by_whom_id' => 0, 'entry_method' => 'manual', 'online' => 0, 'entered_at' => '2026-11-22 10:00:00',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->designRows as $id) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_design WHERE mundane_id = ?')->execute([$id]);
            }
        }
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function design(int $playerId, array $cols): void
    {
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_design WHERE mundane_id = ?')->execute([$playerId]);
        $cols = ['mundane_id' => $playerId] + $cols;
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'mundane_design (`' . implode('`,`', array_keys($cols)) . '`) VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
        $this->designRows[] = $playerId;
    }

    /** @return array<int,array> data items by player id */
    private function byPlayer(\Ork\Api\Kernel\Response $r): array
    {
        $out = [];
        foreach ($this->json($r)['data'] ?? [] as $row) {
            $out[(int) $row['player_id']] = $row;
        }
        return $out;
    }

    /** Every page of a roster, following the cursor. */
    private function all(string $path, array $opts): array
    {
        $rows = [];
        $query = ($opts['query'] ?? []) + ['limit' => 200];
        for ($i = 0; $i < 20; $i++) {
            $r = $this->call('GET', $path, ['query' => $query] + $opts);
            $this->assertSame(200, $r->status, (string) $r->body);
            $body = $this->json($r);
            foreach ($body['data'] as $row) {
                $rows[(int) $row['player_id']] = $row;
            }
            if (($body['meta']['next_cursor'] ?? null) === null) {
                return $rows;
            }
            $query['cursor'] = $body['meta']['next_cursor'];
        }
        $this->fail('roster did not end');
    }

    /** No fixture username ever; no email or real name of $players. */
    private function assertNoLeak(string $body, array $players, bool $usernamesOnly = false): void
    {
        foreach ($this->user as $u) {
            $this->assertStringNotContainsString($u, $body, 'username leaked');
        }
        if ($usernamesOnly) {
            return;
        }
        foreach ($players as $key) {
            $this->assertStringNotContainsString("Given$key{$this->t}", $body, "given name of $key leaked");
            $this->assertStringNotContainsString("Sur$key{$this->t}", $body, "surname of $key leaked");
            $this->assertStringNotContainsString("$key.{$this->t}@example.org", $body, "email of $key leaked");
        }
    }

    // ---- boundary --------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('listKingdomPlayers', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listParkPlayers', ['park_id' => $this->park]);
        $this->assertBoundary('listReportsOfficerDirectory', []);
    }

    // ---- rosters -------------------------------------------------------------------------------------------

    public function testKingdomRosterDefaultSetAndSchemaForAnonymousKey(): void
    {
        $path = "/v2/kingdoms/{$this->kingdom}/players";
        $r = $this->call('GET', $path, ['key' => self::KEY, 'query' => ['limit' => 200]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RosterPlayer');
        $rows = $this->all($path, ['key' => self::KEY]);
        $ids = array_keys($rows);
        foreach (['plain', 'optin', 'restricted', 'other', 'suspended', 'expired', 'banned', 'monarch'] as $k) {
            $this->assertContains($this->p[$k], $ids, "$k missing");
        }
        foreach (['retired', 'legend', 'far', 'stranger'] as $k) {
            $this->assertNotContains($this->p[$k], $ids, "$k listed");
        }
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids, 'ordered by player id');

        $plain = $rows[$this->p['plain']];
        $this->assertSame("RP{$this->t} Plain", $plain['persona']);
        $this->assertSame($this->park, $plain['park_id']);
        $this->assertSame("RKpark{$this->t}", $plain['park_name']);
        $this->assertSame('2026-11-22', $plain['last_sign_in']);
        $this->assertNull($rows[$this->p['optin']]['last_sign_in']);
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('given_name', $row);
            $this->assertArrayNotHasKey('surname', $row);
            $this->assertArrayNotHasKey('waivered', $row);
            $this->assertArrayNotHasKey('banned', $row);
            $this->assertArrayNotHasKey('email', $row);
            $this->assertArrayNotHasKey('username', $row);
        }
        // Leak canary, per-person list: an application key alone sees no real name, even an opted-in one.
        $this->assertNoLeak((string) $r->body, array_keys($this->p));
    }

    public function testSuspensionAndOfficeFields(): void
    {
        $rows = $this->all("/v2/kingdoms/{$this->kingdom}/players", ['key' => self::KEY]);
        $s = $rows[$this->p['suspended']];
        $this->assertTrue($s['suspended']);
        $this->assertSame(date('Y-m-d', strtotime('+30 days')), $s['suspended_until']);
        // An expired suspension reads as lifted; the row in the database is untouched (read purity below).
        $this->assertFalse($rows[$this->p['expired']]['suspended']);
        $this->assertNull($rows[$this->p['expired']]['suspended_until']);
        // Kingdom roster: kingdom-seat offices only.
        $this->assertSame(['regent'], $rows[$this->p['monarch']]['officer_roles']);
        $this->assertSame([], $rows[$this->p['restricted']]['officer_roles']);

        $park = $this->all("/v2/parks/{$this->park}/players", ['key' => self::KEY]);
        $this->assertSame(['monarch'], $park[$this->p['monarch']]['officer_roles']);
        // An office at another park of the kingdom is not an office of this park's roster.
        $this->assertSame([], $park[$this->p['restricted']]['officer_roles']);
    }

    public function testRosterIsReadOnly(): void
    {
        // GetPlayerRoster cleared expired suspensions site-wide on a read; the v2 roster never writes (P2-22).
        $before = $this->pdo->query('SELECT suspended, suspended_until FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->p['expired'])->fetch(PDO::FETCH_ASSOC);
        $this->call('GET', "/v2/kingdoms/{$this->kingdom}/players", ['key' => self::KEY, 'query' => ['suspended' => 'true']]);
        $this->call('GET', "/v2/parks/{$this->park}/players", ['key' => self::KEY, 'query' => ['suspended' => 'true']]);
        $after = $this->pdo->query('SELECT suspended, suspended_until FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->p['expired'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($before, $after);
        $this->assertSame(1, (int) $after['suspended']);
    }

    public function testFilters(): void
    {
        $path = "/v2/kingdoms/{$this->kingdom}/players";
        $ids = array_keys($this->all($path, ['key' => self::KEY, 'query' => ['include_inactive' => 'true', 'include_legends' => 'true']]));
        $this->assertContains($this->p['retired'], $ids);
        $this->assertContains($this->p['legend'], $ids);

        $susp = array_keys($this->all($path, ['key' => self::KEY, 'query' => ['suspended' => 'true']]));
        $this->assertContains($this->p['suspended'], $susp);
        $this->assertNotContains($this->p['expired'], $susp);
        $this->assertNotContains($this->p['plain'], $susp);

        $notSusp = array_keys($this->all($path, ['key' => self::KEY, 'query' => ['suspended' => 'false']]));
        $this->assertNotContains($this->p['suspended'], $notSusp);
        $this->assertContains($this->p['expired'], $notSusp);

        $park = array_keys($this->all("/v2/parks/{$this->park}/players", ['key' => self::KEY]));
        $this->assertContains($this->p['plain'], $park);
        $this->assertNotContains($this->p['other'], $park);
    }

    public function testSignedInStrangerSeesOnlyOptedInNamesAndNeverRestricted(): void
    {
        $r = $this->call('GET', "/v2/parks/{$this->park}/players", ['key' => self::KEY, 'actor' => $this->p['stranger'], 'query' => ['limit' => 200]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RosterPlayer');
        $rows = $this->byPlayer($r);
        $this->assertSame("Givenoptin{$this->t}", $rows[$this->p['optin']]['given_name']);
        $this->assertSame("Suroptin{$this->t}", $rows[$this->p['optin']]['surname']);
        // A restricted player is listed (never hidden, P2-03) but without names, opt-in or not.
        $this->assertArrayHasKey($this->p['restricted'], $rows);
        $this->assertArrayNotHasKey('given_name', $rows[$this->p['restricted']]);
        $this->assertArrayNotHasKey('given_name', $rows[$this->p['plain']]);
        $this->assertArrayNotHasKey('waivered', $rows[$this->p['plain']]);
        $this->assertNoLeak((string) $r->body, array_diff(array_keys($this->p), ['optin']));
        $this->assertStringNotContainsString("optin.{$this->t}@example.org", (string) $r->body, 'a roster never carries email');
    }

    public function testHomeOfficerSeesNamesAndFlagsCrossKingdomOfficerDoesNot(): void
    {
        $r = $this->call('GET', "/v2/parks/{$this->park}/players", ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => ['limit' => 200]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RosterPlayer');
        $rows = $this->byPlayer($r);
        $this->assertSame("Givenplain{$this->t}", $rows[$this->p['plain']]['given_name']);
        $this->assertSame("Surrestricted{$this->t}", $rows[$this->p['restricted']]['surname']);
        $this->assertTrue($rows[$this->p['plain']]['waivered']);
        $this->assertTrue($rows[$this->p['banned']]['banned']);
        $this->assertFalse($rows[$this->p['plain']]['banned']);
        $this->assertNoLeak((string) $r->body, [], true);

        // An officer of another kingdom is a stranger here (the key policy lets them read the roster, nothing more).
        $far = $this->call('GET', "/v2/parks/{$this->park}/players", ['key' => self::KEY, 'actor' => $this->p['farOfficer'], 'query' => ['limit' => 200]]);
        $this->assertSame(200, $far->status);
        $farRows = $this->byPlayer($far);
        $this->assertArrayNotHasKey('given_name', $farRows[$this->p['plain']]);
        $this->assertArrayNotHasKey('waivered', $farRows[$this->p['plain']]);
        $this->assertNoLeak((string) $far->body, array_diff(array_keys($this->p), ['optin']));
    }

    public function testAdminTierNeedsAdminRead(): void
    {
        $r = $this->call('GET', "/v2/kingdoms/{$this->kingdom}/players", ['key' => self::ADMIN_KEY, 'actor' => $this->p['admin'], 'query' => ['limit' => 200]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = $this->byPlayer($r);
        $this->assertSame("Givenrestricted{$this->t}", $rows[$this->p['restricted']]['given_name']);
        $this->assertArrayHasKey('waivered', $rows[$this->p['plain']]);
        $this->assertNoLeak((string) $r->body, [], true);
    }

    public function testPaginationCursorAndLimits(): void
    {
        $path = "/v2/parks/{$this->park}/players";
        $first = $this->call('GET', $path, ['key' => self::KEY, 'query' => ['limit' => 1]]);
        $this->assertSame(200, $first->status, (string) $first->body);
        $b1 = $this->json($first);
        $this->assertCount(1, $b1['data']);
        $cursor = $b1['meta']['next_cursor'];
        $this->assertIsString($cursor);
        $second = $this->call('GET', $path, ['key' => self::KEY, 'query' => ['limit' => 1, 'cursor' => $cursor]]);
        $this->assertSame(200, $second->status, (string) $second->body);
        $b2 = $this->json($second);
        $this->assertGreaterThan($b1['data'][0]['player_id'], $b2['data'][0]['player_id']);

        // A cursor is bound to its operation, org and filters.
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'query' => ['cursor' => $cursor, 'include_inactive' => 'true']]), 400, 'invalid_cursor');
        $this->assertProblem($this->call('GET', "/v2/parks/{$this->otherPark}/players", ['key' => self::KEY, 'query' => ['cursor' => $cursor]]), 400, 'invalid_cursor');
        $this->assertProblem($this->call('GET', "/v2/kingdoms/{$this->kingdom}/players", ['key' => self::KEY, 'query' => ['cursor' => $cursor]]), 400, 'invalid_cursor');
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'query' => ['cursor' => $cursor . 'x']]), 400, 'invalid_cursor');

        $r = $this->call('GET', $path, ['key' => self::KEY, 'query' => ['limit' => 201]]);
        $this->assertProblem($r, 422, 'validation_failed');
        $r = $this->call('GET', $path, ['key' => self::KEY, 'query' => ['include_inactive' => 'maybe']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('query.include_inactive', array_column($this->json($r)['errors'] ?? [], 'field'));
    }

    public function testUnknownOrgIs404(): void
    {
        $this->assertProblem($this->call('GET', '/v2/kingdoms/2147000000/players', ['key' => self::KEY]), 404, 'not_found');
        $this->assertProblem($this->call('GET', '/v2/parks/2147000000/players', ['key' => self::KEY]), 404, 'not_found');
        $this->assertProblem($this->call('GET', '/v2/reports/officer-directory', ['key' => self::KEY, 'query' => ['kingdom_id' => 2147000000]]), 404, 'not_found');
    }

    // ---- officer directory ---------------------------------------------------------------------------------

    public function testDirectoryParkModePublicFields(): void
    {
        $r = $this->call('GET', '/v2/reports/officer-directory', ['key' => self::KEY, 'query' => ['kingdom_id' => $this->kingdom]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'OfficerDirectoryEntry');
        $data = $this->json($r)['data'];
        $this->assertSame(2, $this->json($r)['meta']['count']);
        // Own parks by park name ("RKother" < "RKpark"); the vacant GMR is not listed; the kingdom seat is not a park office.
        $this->assertSame(
            [[$this->otherPark, 'champion', $this->p['restricted']], [$this->park, 'monarch', $this->p['monarch']]],
            array_map(static fn (array $e): array => [$e['park_id'], $e['role'], $e['player_id']], $data)
        );
        $this->assertSame('park', $data[0]['org_type']);
        $this->assertSame("RP{$this->t} Quiet", $data[0]['persona']);
        foreach ($data as $e) {
            $this->assertArrayNotHasKey('given_name', $e);
            $this->assertArrayNotHasKey('email', $e);
        }
        $this->assertNoLeak((string) $r->body, array_keys($this->p));
        $this->assertStringStartsWith('private, max-age', $this->header($r, 'Cache-Control'));
    }

    public function testDirectoryKingdomModeListsSeats(): void
    {
        $r = $this->call('GET', '/v2/reports/officer-directory', ['key' => self::KEY]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'OfficerDirectoryEntry');
        $mine = array_values(array_filter($this->json($r)['data'], fn (array $e): bool => $e['kingdom_id'] === $this->kingdom));
        $this->assertCount(1, $mine);
        $this->assertSame(['kingdom', null, 'regent', $this->p['monarch']], [$mine[0]['org_type'], $mine[0]['park_id'], $mine[0]['role'], $mine[0]['player_id']]);
        $this->assertNoLeak((string) $r->body, array_keys($this->p), true);
    }

    public function testDirectoryNamesAndEmailAreAdminOnly(): void
    {
        $q = ['kingdom_id' => $this->kingdom];
        // Officer of the kingdom, signed-in stranger and an admin on a key without admin:read: no names, no email.
        foreach ([[self::KEY, 'officer'], [self::KEY, 'stranger'], [self::KEY, 'admin']] as [$key, $who]) {
            $r = $this->call('GET', '/v2/reports/officer-directory', ['key' => $key, 'actor' => $this->p[$who], 'query' => $q]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
            $this->assertNoLeak((string) $r->body, array_keys($this->p));
        }
        $r = $this->call('GET', '/v2/reports/officer-directory', ['key' => self::ADMIN_KEY, 'actor' => $this->p['admin'], 'query' => $q]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'OfficerDirectoryEntry');
        $champion = $this->json($r)['data'][0];
        $this->assertSame("Givenrestricted{$this->t}", $champion['given_name']);
        $this->assertSame("Surrestricted{$this->t}", $champion['surname']);
        $this->assertSame("restricted.{$this->t}@example.org", $champion['email']);
        $this->assertNoLeak((string) $r->body, [], true);
    }
}
