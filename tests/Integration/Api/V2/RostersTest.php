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
    private int $grant;
    private int $dues;
    /**
     * Voting kingdom seeded by one test. VotingRules keys its stored rules by hard-coded kingdom id, so the row must
     * take one of those ids: the test claims the first supported id that is free with INSERT IGNORE (a row another
     * worktree holds is never touched) and removes only its own row in tearDown.
     */
    private ?int $votingKingdom = null;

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
        $mk('legend', ['persona' => "RP$t Legend", 'is_legend' => 1, 'active' => 0] + $home); // a Legend is retired, as in production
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

        // R-11.2: a retired player who still signs in; an active player gone for years; a park grant; dues.
        $this->fx->insert('attendance', [
            'mundane_id' => $this->p['retired'], 'class_id' => $class, 'date' => date('Y-m-d', strtotime('-10 days')), 'park_id' => $this->park,
            'kingdom_id' => $this->kingdom, 'event_id' => 0, 'event_calendardetail_id' => 0, 'credits' => 1, 'persona' => '', 'flavor' => '',
            'note' => '', 'by_whom_id' => 0, 'entry_method' => 'manual', 'online' => 0, 'entered_at' => '2026-11-22 10:00:00',
        ]);
        $this->fx->updatePlayer($this->p['optin'], ['park_member_since' => '2010-01-01']);
        $this->fx->updatePlayer($this->p['plain'], ['park_member_since' => '2010-01-01']);
        $this->grant = $grant($this->p['plain'], ['park_id' => $this->park], 'create');
        $this->dues = $this->fx->insert('dues', [
            'mundane_id' => $this->p['plain'], 'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'created_on' => '2026-06-01', 'created_by' => 0,
            'dues_from' => '2026-06-01', 'terms' => 1, 'dues_until' => date('Y-m-d', strtotime('+200 days')), 'dues_for_life' => 0, 'revoked' => 0,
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
        // Only a kingdom row this test itself inserted (INSERT IGNORE affected one row) is removed.
        if ($this->votingKingdom !== null && isset($this->pdo)) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ? AND name = ?')->execute([$this->votingKingdom, "RV{$this->t}"]);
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

        // include_legends alone adds the (retired) Legends and only them; include_inactive alone adds retired non-Legends.
        $legends = array_keys($this->all($path, ['key' => self::KEY, 'query' => ['include_legends' => 'true']]));
        $this->assertContains($this->p['legend'], $legends);
        $this->assertNotContains($this->p['retired'], $legends);
        $this->assertContains($this->p['plain'], $legends);
        $inactive = array_keys($this->all($path, ['key' => self::KEY, 'query' => ['include_inactive' => 'true']]));
        $this->assertContains($this->p['retired'], $inactive);
        $this->assertNotContains($this->p['legend'], $inactive);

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

    // ---- R-11.2: officer reports ---------------------------------------------------------------------------

    public function testReportBoundaryCases(): void
    {
        $park = ['scope_type' => 'park', 'scope_id' => $this->park];
        $this->assertBoundary('listReportsRostersAuthorizations', [], null, $park);
        $this->assertBoundary('listReportsRostersDuesPaid', [], null, $park);
        $this->assertBoundary('listReportsVotingEligible', [], null, $park);
        $this->assertBoundary('listReportsPlayerStatusReconciliation', [], null, $park + ['category' => 'inactive_with_attendance']);
        $this->assertBoundary('listReportsLadderGrid', [], null, ['park_id' => $this->park]);
    }

    /** Every org(scope, edit) report refuses a signed-in stranger and an officer of another kingdom (cross-tenant). */
    public function testOfficerReportsRefuseStrangersAndOtherKingdoms(): void
    {
        $routes = [
            '/v2/reports/rosters/authorizations' => [],
            '/v2/reports/rosters/dues-paid' => [],
            '/v2/reports/voting-eligible' => [],
            '/v2/reports/player-status-reconciliation' => ['category' => 'inactive_with_attendance'],
        ];
        foreach ($routes as $path => $extra) {
            $query = ['scope_type' => 'park', 'scope_id' => $this->park] + $extra;
            foreach (['stranger', 'farOfficer', 'optin'] as $who) {
                $r = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->p[$who], 'query' => $query]);
                $this->assertSame(403, $r->status, "$path as $who: " . $r->body);
            }
            // An admin may name an org that does not exist: 404, not an empty report.
            $r = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->p['admin'], 'query' => ['scope_type' => 'park', 'scope_id' => 2147000000] + $extra]);
            $this->assertProblem($r, 404, 'not_found');
        }
    }

    public function testAuthorizationRosterNeverCarriesUsername(): void
    {
        $r = $this->call('GET', '/v2/reports/rosters/authorizations', ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => ['scope_type' => 'park', 'scope_id' => $this->park]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RosterAuthorization');
        $rows = array_column($this->json($r)['data'], null, 'authorization_id');
        $this->assertArrayHasKey($this->grant, $rows);
        $g = $rows[$this->grant];
        $this->assertSame(['create', $this->p['plain'], "RP{$this->t} Plain", null], [$g['role'], $g['player_id'], $g['persona'], $g['officer_role']]);
        $this->assertSame("Givenplain{$this->t}", $g['given_name']);
        $this->assertNoLeak((string) $r->body, [], true);
        $this->assertStringNotContainsString('"username"', (string) $r->body);

        // An officer of the kingdom sees the kingdom-level grants (its own), names included for its own players only.
        $k = $this->call('GET', '/v2/reports/rosters/authorizations', ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => ['scope_type' => 'kingdom', 'scope_id' => $this->kingdom]]);
        $this->assertSame(200, $k->status, (string) $k->body);
        $this->assertContains($this->p['officer'], array_column($this->json($k)['data'], 'player_id'));
        // J-5: the report is judged on the kingdom it is for, so the kingdom officer sees the names of every holder
        // even though the holder is homeless.
        $kRow = array_column($this->json($k)['data'], null, 'player_id')[$this->p['officer']];
        $this->assertSame("Givenofficer{$this->t}", $kRow['given_name']);
        $this->assertNoLeak((string) $k->body, [], true);
    }

    public function testDuesPaidListNamesAtOfficerTier(): void
    {
        $r = $this->call('GET', '/v2/reports/rosters/dues-paid', ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => ['scope_type' => 'park', 'scope_id' => $this->park]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'DuesPaidEntry');
        $data = $this->json($r)['data'];
        $this->assertSame([$this->p['plain']], array_column($data, 'player_id'));
        $this->assertSame($this->dues, $data[0]['dues_id']);
        $this->assertSame(date('Y-m-d', strtotime('+200 days')), $data[0]['dues_until']);
        $this->assertFalse($data[0]['dues_for_life']);
        $this->assertSame("Givenplain{$this->t}", $data[0]['given_name']);
        $this->assertNoLeak((string) $r->body, [], true);

        // Admin on a key without admin:read is capped at officer (G-17), which still sees the names of the org's players.
        $a = $this->call('GET', '/v2/reports/rosters/dues-paid', ['key' => self::KEY, 'actor' => $this->p['admin'], 'query' => ['scope_type' => 'kingdom', 'scope_id' => $this->kingdom]]);
        $this->assertSame(200, $a->status, (string) $a->body);
        $this->assertSame([$this->p['plain']], array_column($this->json($a)['data'], 'player_id'));

        $empty = $this->call('GET', '/v2/reports/rosters/dues-paid', ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => ['scope_type' => 'park', 'scope_id' => $this->otherPark]]);
        $this->assertSame(200, $empty->status, (string) $empty->body);
        $this->assertSame([], $this->json($empty)['data']);
    }

    public function testVotingEligibleUnsupportedKingdom(): void
    {
        $r = $this->call('GET', '/v2/reports/voting-eligible', ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => ['scope_type' => 'kingdom', 'scope_id' => $this->kingdom]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $body = $this->json($r);
        $this->assertSame([], $body['data']);
        $this->assertFalse($body['meta']['supported']);
    }

    public function testVotingEligibleSupportedKingdom(): void
    {
        $insert = $this->pdo->prepare('INSERT IGNORE INTO ' . DB_PREFIX . "kingdom (kingdom_id, name, abbreviation, parent_kingdom_id, active) VALUES (?, ?, 'RV', 0, 'Active')");
        foreach (VotingRules::supportedKingdomIds() as $candidate) {
            $insert->execute([(int) $candidate, "RV{$this->t}"]);
            if ($insert->rowCount() === 1) {
                $this->votingKingdom = (int) $candidate;
                break;
            }
        }
        if ($this->votingKingdom === null) {
            $this->markTestSkipped('every kingdom id with stored voting rules is taken in this database');
        }
        $id = $this->votingKingdom;
        $park = $this->fx->insert('park', ['kingdom_id' => $id, 'name' => "RVpark{$this->t}", 'abbreviation' => 'RV', 'active' => 'Active']);
        $voter = $this->fx->player(['persona' => "RV{$this->t} Voter", 'kingdom_id' => $id, 'park_id' => $park, 'waivered' => 1, 'is_legend' => 0, 'restricted' => 0]);
        $this->fx->updatePlayer($voter, ['given_name' => "GivenVoter{$this->t}", 'email' => "voter.{$this->t}@example.org"]);
        $officer = $this->fx->player(['persona' => "RV{$this->t} Officer", 'kingdom_id' => 0, 'park_id' => 0]);
        $this->fx->insert('authorization', ['mundane_id' => $officer, 'park_id' => $park, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);

        $r = $this->call('GET', '/v2/reports/voting-eligible', ['key' => self::KEY, 'actor' => $officer, 'query' => ['scope_type' => 'park', 'scope_id' => $park]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'VotingEligiblePlayer');
        $body = $this->json($r);
        $this->assertTrue($body['meta']['supported']);
        $this->assertSame([$voter], array_column($body['data'], 'player_id'));
        $row = $body['data'][0];
        $this->assertFalse($row['eligible'], 'no attendance and no dues');
        $this->assertSame(0, $row['attendance_count']);
        $this->assertTrue($row['waivered'], 'officer tier over a home-park player');
        $this->assertFalse($row['dues_paid']);
        $this->assertStringNotContainsString("GivenVoter{$this->t}", (string) $r->body);
        $this->assertStringNotContainsString("voter.{$this->t}@example.org", (string) $r->body);
    }

    public function testStatusReconciliationCategoriesAndPaging(): void
    {
        $path = '/v2/reports/player-status-reconciliation';
        $q = ['scope_type' => 'park', 'scope_id' => $this->park];
        $r = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => $q + ['category' => 'inactive_with_attendance']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RosterStatusEntry');
        $data = $this->json($r)['data'];
        $this->assertSame([$this->p['retired']], array_column($data, 'player_id'));
        $this->assertSame(1, $data[0]['sign_in_count']);
        $this->assertSame(date('Y-m-d', strtotime('-10 days')), $data[0]['last_sign_in']);
        $this->assertSame("Givenretired{$this->t}", $data[0]['given_name']);

        // Same id as a kingdom must not answer the park's list (the legacy cache collided them, P2-22).
        $k = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => ['scope_type' => 'kingdom', 'scope_id' => $this->kingdom, 'category' => 'inactive_with_attendance']]);
        $this->assertSame([$this->p['retired']], array_column($this->json($k)['data'], 'player_id'));

        $active = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => $q + ['category' => 'active_without_attendance', 'limit' => 1]]);
        $this->assertSame(200, $active->status, (string) $active->body);
        $b = $this->json($active);
        $this->assertCount(1, $b['data']);
        $seen = array_column($b['data'], 'player_id');
        $cursor = $b['meta']['next_cursor'];
        while ($cursor !== null) {
            $n = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => $q + ['category' => 'active_without_attendance', 'limit' => 1, 'cursor' => $cursor]]);
            $this->assertSame(200, $n->status, (string) $n->body);
            $seen = array_merge($seen, array_column($this->json($n)['data'], 'player_id'));
            $cursor = $this->json($n)['meta']['next_cursor'];
        }
        $this->assertContains($this->p['optin'], $seen);
        $this->assertNotContains($this->p['plain'], $seen, 'signed in this month');
        $this->assertNotContains($this->p['suspended'], $seen);
        $this->assertNotContains($this->p['legend'], $seen);

        // The cursor is bound to the category.
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => $q + ['category' => 'inactive_with_attendance', 'cursor' => $b['meta']['next_cursor']]]), 400, 'invalid_cursor');
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => $q + ['category' => 'nope']]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->p['officer'], 'query' => $q]), 422, 'validation_failed');
    }

    public function testLadderGridForAnySignedInCaller(): void
    {
        $awardId = (int) $this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . 'award WHERE is_ladder = 1 AND award_id <> 31 ORDER BY award_id LIMIT 1')->fetchColumn();
        if ($awardId <= 0) {
            $this->markTestSkipped('no ladder award in this database');
        }
        $ka = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $awardId, 'name' => "RLadder{$this->t}", 'is_ladder' => 1, 'is_title' => 0, 'title_class' => 0, 'reign_limit' => 0, 'month_limit' => 0]);
        $this->fx->insert('awards', [
            'kingdomaward_id' => $ka, 'mundane_id' => $this->p['plain'], 'award_id' => $awardId, 'rank' => 3, 'date' => '2025-09-13',
            'given_by_id' => 0, 'note' => '', 'at_park_id' => $this->park, 'at_kingdom_id' => $this->kingdom, 'at_event_id' => 0, 'custom_name' => '',
            'by_whom_id' => 0, 'entered_at' => '2025-09-13 10:00:00', 'revoked' => 0, 'revocation' => '', 'revoked_by_id' => 0, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom,
        ]);

        $r = $this->call('GET', '/v2/reports/ladder-grid', ['key' => self::KEY, 'actor' => $this->p['stranger'], 'query' => ['park_id' => $this->park]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RosterLadderGridRow');
        $body = $this->json($r);
        $this->assertSame("RK{$this->t} — RKpark{$this->t}", $body['meta']['scope_name']);
        $this->assertFalse($body['meta']['truncated']);
        $this->assertSame(1, $body['meta']['count']);
        $this->assertContains((string) $awardId, array_column($body['meta']['columns'], 'key'));
        $this->assertSame([$this->p['plain']], array_column($body['data'], 'player_id'));
        $this->assertSame([['column' => (string) $awardId, 'rank' => 3, 'is_master' => false, 'last_date' => '2025-09-13']], $body['data'][0]['ranks']);
        $this->assertTrue($body['data'][0]['recent_sign_in']);
        // Leak canary: persona-level only.
        $this->assertNoLeak((string) $r->body, array_keys($this->p));

        $this->assertProblem($this->call('GET', '/v2/reports/ladder-grid', ['key' => self::KEY, 'actor' => $this->p['stranger'], 'query' => []]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/reports/ladder-grid', ['key' => self::KEY, 'actor' => $this->p['stranger'], 'query' => ['park_id' => $this->park, 'kingdom_id' => $this->kingdom]]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/reports/ladder-grid', ['key' => self::KEY, 'actor' => $this->p['stranger'], 'query' => ['park_id' => 2147000000]]), 404, 'not_found');
    }

    // ---- fix round 1: the reviewer's tier probe, as assertions --------------------------------------------

    /** @return array{0:int,1:int} a home-park officer and an officer of the other park of the same kingdom */
    private function parkOfficers(): array
    {
        $homeOff = $this->fx->player(['persona' => "VW{$this->t} HomeOff", 'kingdom_id' => 0, 'park_id' => 0]);
        $otherOff = $this->fx->player(['persona' => "VW{$this->t} OtherOff", 'kingdom_id' => 0, 'park_id' => 0]);
        $this->fx->insert('authorization', ['mundane_id' => $homeOff, 'park_id' => $this->park, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $this->fx->insert('authorization', ['mundane_id' => $otherOff, 'park_id' => $this->otherPark, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        return [$homeOff, $otherOff];
    }

    public function testRosterTiersForParkOfficersSelfAndPublishableKey(): void
    {
        [$homeOff, $otherOff] = $this->parkOfficers();

        // Park-level officer: names and flags for their own park's players only, also on the kingdom roster.
        $k = $this->byPlayer($this->call('GET', "/v2/kingdoms/{$this->kingdom}/players", ['key' => self::KEY, 'actor' => $homeOff, 'query' => ['limit' => 200]]));
        $this->assertSame("Givenplain{$this->t}", $k[$this->p['plain']]['given_name']);
        $this->assertArrayHasKey('waivered', $k[$this->p['plain']]);
        $this->assertArrayNotHasKey('given_name', $k[$this->p['other']]);
        $this->assertArrayNotHasKey('waivered', $k[$this->p['other']]);

        // An officer of the other park of the same kingdom is a stranger to this park's players.
        $r = $this->call('GET', "/v2/parks/{$this->park}/players", ['key' => self::KEY, 'actor' => $otherOff, 'query' => ['limit' => 200]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        foreach ($this->byPlayer($r) as $row) {
            $this->assertArrayNotHasKey('waivered', $row);
            $this->assertArrayNotHasKey('banned', $row);
        }
        $this->assertNoLeak((string) $r->body, array_diff(array_keys($this->p), ['optin']));

        // Self: the player sees their own names and waiver, and no one else's.
        $r = $this->call('GET', "/v2/kingdoms/{$this->kingdom}/players", ['key' => self::KEY, 'actor' => $this->p['other'], 'query' => ['limit' => 200]]);
        $rows = $this->byPlayer($r);
        $this->assertSame("Givenother{$this->t}", $rows[$this->p['other']]['given_name']);
        // J-5: waiver is `player.self_or_officer`, so the player sees their own and nobody else's.
        $this->assertTrue($rows[$this->p['other']]['waivered']);
        $this->assertArrayNotHasKey('waivered', $rows[$this->p['plain']]);
        $this->assertNoLeak((string) $r->body, array_diff(array_keys($this->p), ['optin', 'other']));

        // A publishable key (browser key, no Bearer): persona level only.
        $pub = ['key_type' => 'publishable', 'scopes' => ['reports:read'], 'allowed_origins' => ['https://example.org']];
        $r = $this->call('GET', "/v2/parks/{$this->park}/players", ['key' => $pub, 'headers' => ['Origin' => 'https://example.org'], 'query' => ['limit' => 200]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        foreach ($this->byPlayer($r) as $row) {
            $this->assertArrayNotHasKey('given_name', $row);
            $this->assertArrayNotHasKey('waivered', $row);
        }
        $this->assertNoLeak((string) $r->body, array_keys($this->p));

        // A publishable key never holds admin:read, so even an admin's Bearer sees no directory names or email (G-17).
        $r = $this->call('GET', '/v2/reports/officer-directory', ['key' => $pub, 'headers' => ['Origin' => 'https://example.org'], 'actor' => $this->p['admin'], 'query' => ['kingdom_id' => $this->kingdom]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNotSame([], $this->json($r)['data']);
        $this->assertNoLeak((string) $r->body, array_keys($this->p));
    }

    public function testOfficerReportsParkOfficersAndRestrictedPlayer(): void
    {
        [$homeOff, $otherOff] = $this->parkOfficers();
        $this->fx->updatePlayer($this->p['restricted'], ['park_member_since' => '2010-01-01']);
        $this->fx->insert('dues', [
            'mundane_id' => $this->p['restricted'], 'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'created_on' => '2026-06-01', 'created_by' => 0,
            'dues_from' => '2026-06-01', 'terms' => 1, 'dues_until' => null, 'dues_for_life' => 1, 'revoked' => 0,
        ]);
        $restrictedGrant = $this->fx->insert('authorization', ['mundane_id' => $this->p['restricted'], 'park_id' => $this->park, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $park = ['scope_type' => 'park', 'scope_id' => $this->park];
        $routes = [
            '/v2/reports/rosters/authorizations' => [],
            '/v2/reports/rosters/dues-paid' => [],
            '/v2/reports/player-status-reconciliation' => ['category' => 'active_without_attendance'],
        ];
        foreach ($routes as $path => $extra) {
            // A park officer may not read the kingdom's report, nor another park's.
            $this->assertSame(403, $this->call('GET', $path, ['key' => self::KEY, 'actor' => $homeOff, 'query' => ['scope_type' => 'kingdom', 'scope_id' => $this->kingdom] + $extra])->status, $path);
            $this->assertSame(403, $this->call('GET', $path, ['key' => self::KEY, 'actor' => $otherOff, 'query' => $park + $extra])->status, $path);
        }

        // A restricted player is listed on every officer report (never hidden, P2-03).
        $dues = $this->call('GET', '/v2/reports/rosters/dues-paid', ['key' => self::KEY, 'actor' => $homeOff, 'query' => $park]);
        $this->assertSame(200, $dues->status, (string) $dues->body);
        $row = array_column($this->json($dues)['data'], null, 'player_id')[$this->p['restricted']] ?? null;
        $this->assertNotNull($row);
        $this->assertTrue($row['dues_for_life']);
        $this->assertNull($row['dues_until']);
        // Real names of a restricted player: officer tier over their home park, as the player.* rules allow officers.
        $this->assertSame("Givenrestricted{$this->t}", $row['given_name']);
        $this->assertNoLeak((string) $dues->body, [], true);

        $rec = $this->call('GET', '/v2/reports/player-status-reconciliation', ['key' => self::KEY, 'actor' => $homeOff, 'query' => $park + ['category' => 'active_without_attendance', 'limit' => 200]]);
        $this->assertSame(200, $rec->status, (string) $rec->body);
        $this->assertContains($this->p['restricted'], array_column($this->json($rec)['data'], 'player_id'));

        // GetAuthorizations blanks a restricted holder's names itself: listed, names null even for the home officer.
        $auth = $this->call('GET', '/v2/reports/rosters/authorizations', ['key' => self::KEY, 'actor' => $homeOff, 'query' => $park]);
        $this->assertSame(200, $auth->status, (string) $auth->body);
        $g = array_column($this->json($auth)['data'], null, 'authorization_id')[$restrictedGrant] ?? null;
        $this->assertNotNull($g);
        $this->assertSame("RP{$this->t} Quiet", $g['persona']);
        $this->assertNull($g['given_name'] ?? null);
        $this->assertNull($g['surname'] ?? null);
        $this->assertNoLeak((string) $auth->body, ['restricted']);
    }

    /** J-5: an officer report is judged on the org it is for, so a park officer sees every row, wherever it is homed. */
    public function testDuesPaidIsJudgedOnTheReportOrgNotTheHomePark(): void
    {
        [$homeOff, $otherOff] = $this->parkOfficers();
        // 'other' lives in the other park but paid dues at this park.
        $this->fx->insert('dues', [
            'mundane_id' => $this->p['other'], 'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'created_on' => '2026-06-01', 'created_by' => 0,
            'dues_from' => '2026-06-01', 'terms' => 1, 'dues_until' => date('Y-m-d', strtotime('+100 days')), 'dues_for_life' => 0, 'revoked' => 0,
        ]);
        $park = ['scope_type' => 'park', 'scope_id' => $this->park];

        $r = $this->call('GET', '/v2/reports/rosters/dues-paid', ['key' => self::KEY, 'actor' => $homeOff, 'query' => $park]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'DuesPaidEntry');
        $rows = array_column($this->json($r)['data'], null, 'player_id');
        foreach (['plain', 'other'] as $who) {
            $this->assertArrayHasKey($this->p[$who], $rows);
            $row = $rows[$this->p[$who]];
            $this->assertSame("Given$who{$this->t}", $row['given_name'], "$who names");
            $this->assertSame("Sur$who{$this->t}", $row['surname'], "$who surname");
            $this->assertTrue($row['waivered'], "$who waiver");
            $this->assertNotNull($row['dues_until'], "$who dues");
            $this->assertNotNull($row['dues_from'], "$who dues_from");
            $this->assertArrayHasKey('dues_for_life', $row);
        }

        // A stranger, a viewer without authority over the org and the other park's officer see none of it.
        foreach ([$this->p['stranger'], $otherOff, $this->p['optin']] as $viewer) {
            $d = $this->call('GET', '/v2/reports/rosters/dues-paid', ['key' => self::KEY, 'actor' => $viewer, 'query' => $park]);
            $this->assertSame(403, $d->status, (string) $d->body);
            $this->assertStringNotContainsString("Givenother{$this->t}", (string) $d->body);
        }
        // The same stranger sees the roster rows without names, waiver or dues.
        $ro = $this->byPlayer($this->call('GET', "/v2/kingdoms/{$this->kingdom}/players", ['key' => self::KEY, 'actor' => $this->p['stranger'], 'query' => ['limit' => 200]]));
        $this->assertArrayNotHasKey('given_name', $ro[$this->p['other']]);
        $this->assertArrayNotHasKey('waivered', $ro[$this->p['other']]);
    }

    /** J-5: a player on the roster sees their own waiver, and only theirs. */
    public function testPlayerSeesOwnWaiverOnTheRoster(): void
    {
        $r = $this->call('GET', "/v2/parks/{$this->park}/players", ['key' => self::KEY, 'actor' => $this->p['optin'], 'query' => ['limit' => 200]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = $this->byPlayer($r);
        $this->assertTrue($rows[$this->p['optin']]['waivered']);
        $this->assertArrayNotHasKey('waivered', $rows[$this->p['plain']]);
        $this->assertArrayNotHasKey('banned', $rows[$this->p['optin']], 'the ban flag stays officer only');
    }
}
