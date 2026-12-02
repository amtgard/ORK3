<?php

declare(strict_types=1);

/**
 * Phase 3 W-07: the Parks write routes through the real kernel and the compiled routes (run
 * `php tools/api-spec/build.php` first). Fixtures: two kingdoms, a park in each, a park title, and one player per
 * authority level. Parks the API creates are removed with the rows the domain adds beside them (officer seats and
 * their grants, the kingdom's standard events, audit rows).
 */
final class ParksWriteTest extends ApiTestCase
{
    private const OFFICE = ['key_type' => 'secret', 'scopes' => ['org:write']];

    private ApiFactsFixture $fx;
    private int $kingdom;
    private int $park;
    private int $otherPark;      // a second park of $kingdom
    private int $farKingdom;
    private int $farPark;
    private int $title;          // a park title of $kingdom
    private int $farTitle;       // a park title of $farKingdom
    private int $parkOfficer;    // edit on $park
    private int $parkCreator;    // create on $park
    private int $kingdomOfficer; // edit on $kingdom
    private int $farOfficer;     // edit on $farPark
    private int $stranger;
    private int $admin;          // global admin grant
    private string $tag;
    /** @var list<int> parks created through the API */
    private array $created = [];
    /** @var list<string> idempotency keys to remove */
    private array $idemKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = strtoupper(bin2hex(random_bytes(3)));
        $t = $this->tag;
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "PWK$t", 'abbreviation' => 'PW', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farKingdom = $this->fx->insert('kingdom', ['name' => "PWF$t", 'abbreviation' => 'PX', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->title = $this->fx->insert('parktitle', ['kingdom_id' => $this->kingdom, 'title' => "PWTitle$t", 'class' => 20]);
        $this->farTitle = $this->fx->insert('parktitle', ['kingdom_id' => $this->farKingdom, 'title' => "PWFTitle$t", 'class' => 20]);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "PWpark$t", 'abbreviation' => 'PA', 'active' => 'Active', 'parktitle_id' => $this->title]);
        $this->otherPark = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "PWother$t", 'abbreviation' => 'PB', 'active' => 'Active', 'parktitle_id' => $this->title]);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "PWfar$t", 'abbreviation' => 'PA', 'active' => 'Active', 'parktitle_id' => $this->farTitle]);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'suspended_at' => null];
        $this->parkOfficer = $this->fx->player($home + $plain);
        $this->parkCreator = $this->fx->player($home + $plain);
        $this->kingdomOfficer = $this->fx->player($home + $plain);
        $this->farOfficer = $this->fx->player(['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark] + $plain);
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->admin = $this->fx->player(['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark] + $plain);
        $grant = fn (int $p, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->parkOfficer, ['park_id' => $this->park], 'edit');
        $grant($this->parkCreator, ['park_id' => $this->park], 'create');
        $grant($this->kingdomOfficer, ['kingdom_id' => $this->kingdom], 'edit');
        $grant($this->farOfficer, ['park_id' => $this->farPark], 'edit');
        $grant($this->admin, [], 'admin');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $ids = array_merge($this->created, [$this->park ?? 0, $this->otherPark ?? 0, $this->farPark ?? 0]);
            $in = implode(',', array_map('intval', $ids));
            $p = DB_PREFIX;
            $this->pdo->exec("DELETE a FROM {$p}authorization a JOIN {$p}officer o ON o.authorization_id = a.authorization_id WHERE o.park_id IN ($in)");
            $this->pdo->exec("DELETE FROM {$p}officer WHERE park_id IN ($in)");
            $this->pdo->exec("DELETE FROM {$p}event WHERE park_id IN ($in)");
            $this->pdo->exec("DELETE FROM {$p}parkday WHERE park_id IN ($in)");
            $this->pdo->exec("DELETE FROM {$p}danger_audit WHERE entity = 'Park' AND entity_id IN ($in)");
            if ($this->created !== []) {
                $this->pdo->exec("DELETE FROM {$p}park WHERE park_id IN (" . implode(',', array_map('intval', $this->created)) . ')');
            }
            foreach ($this->idemKeys as $k) {
                $this->pdo->prepare("DELETE FROM {$p}api_idempotency WHERE idem_key_hash = ?")->execute([hash('sha256', $k)]);
            }
        }
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function adminKey(): array
    {
        return ['key_type' => 'secret', 'scopes' => ['org:write', 'admin:write'], 'owner_mundane_id' => $this->admin];
    }

    private function row(int $parkId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'park WHERE park_id = ?');
        $st->execute([$parkId]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
    }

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
        $k = 'w07-' . bin2hex(random_bytes(8));
        $this->idemKeys[] = $k;
        return ['Idempotency-Key' => $k];
    }

    private function track(int $parkId): int
    {
        $this->created[] = $parkId;
        return $parkId;
    }

    private function newPark(array $over = []): array
    {
        return $over + ['kingdom_id' => $this->kingdom, 'name' => "PWnew{$this->tag}", 'abbreviation' => 'N' . substr($this->tag, 0, 2), 'park_title_id' => $this->title];
    }

    // ---- W-07.1: POST /parks ------------------------------------------------------------------------------------

    public function testCreateParkBoundaryCases(): void
    {
        // assertBoundary() sends no headers and this route requires an Idempotency-Key (checked before the key), so the
        // generic cases are spelled out with the header.
        $h = $this->idem();
        $body = $this->newPark();
        $this->assertProblem($this->call('POST', '/v2/parks', ['body' => $body, 'headers' => $h]), 401, 'key_required');
        $this->assertProblem($this->call('POST', '/v2/parks', ['body' => $body, 'headers' => $h, 'key' => ['key_type' => 'secret', 'scopes' => ['org:write']]]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('POST', '/v2/parks', ['body' => $body, 'headers' => $h, 'key' => ['key_type' => 'secret', 'scopes' => ['admin:write']]]), 401, 'actor_required');
        $this->assertProblem($this->call('POST', '/v2/parks', ['body' => $body, 'headers' => $h, 'query' => ['key' => 'ork_sk_in_the_url'], 'key' => ['key_type' => 'secret', 'scopes' => ['admin:write']]]), 400, 'credentials_in_query');
        $r = $this->call('POST', '/v2/parks', ['body' => $body + ['zz_not_a_property' => 1], 'headers' => $h, 'key' => ['key_type' => 'secret', 'scopes' => ['admin:write']]]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.zz_not_a_property', array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
        $this->assertSame(0, $this->parksNamed("PWnew{$this->tag}"), 'no boundary case reached the domain');
    }

    private function parksNamed(string $like): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'park WHERE name LIKE ?');
        $st->execute([$like . '%']);
        return (int) $st->fetchColumn();
    }

    public function testAnAdminWithAnAdminWriteKeyCreatesAParkWithItsSeats(): void
    {
        $h = $this->idem();
        $r = $this->send('POST', '/v2/parks', $this->admin, $this->newPark(), $this->adminKey(), $h);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->track($d['park_id']);
        $this->assertSame("/api/v2/parks/{$d['park_id']}", $this->header($r, 'Location'));
        $this->assertSame("PWnew{$this->tag}", $d['name']);
        $this->assertSame($this->kingdom, $d['kingdom_id']);
        $this->assertSame('N' . substr($this->tag, 0, 2), $d['abbreviation']);
        $this->assertSame("PWTitle{$this->tag}", $d['park_title']);
        $this->assertTrue($d['active']);
        $this->assertMatchesSchema($r, 'Park');
        // the same body GET /parks/{id} returns
        $get = $this->call('GET', '/v2/parks/' . $d['park_id'], ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]);
        $this->assertSame($d, $this->json($get)['data']);
        $seats = $this->pdo->query('SELECT role FROM ' . DB_PREFIX . 'officer WHERE park_id = ' . (int) $d['park_id'])->fetchAll(PDO::FETCH_COLUMN);
        sort($seats);
        $this->assertSame(['Champion', 'GMR', 'Monarch', 'Prime Minister', 'Regent'], $seats);
    }

    public function testCreateParkReplaysOnTheSameIdempotencyKey(): void
    {
        $h = $this->idem();
        $first = $this->send('POST', '/v2/parks', $this->admin, $this->newPark(), $this->adminKey(), $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $id = $this->track($this->json($first)['data']['park_id']);
        $replay = $this->send('POST', '/v2/parks', $this->admin, $this->newPark(), $this->adminKey(), $h);
        $this->assertSame(201, $replay->status);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame((string) $first->body, (string) $replay->body);
        $this->assertSame(1, $this->parksNamed("PWnew{$this->tag}"), 'one park, not two');
        $this->assertSame($id, $this->json($replay)['data']['park_id']);
        // a missing key is refused before anything is written
        $none = $this->send('POST', '/v2/parks', $this->admin, $this->newPark(['name' => "PWnone{$this->tag}"]), $this->adminKey());
        $this->assertSame(400, $none->status, (string) $none->body);
        $this->assertSame(0, $this->parksNamed("PWnone{$this->tag}"));
    }

    /** POST /parks is admin-only (P3-29a): a kingdom officer passes the key scope and is refused by the policy. */
    public function testOnlyAnAdminWithAnAdminWriteKeyMayCreateAPark(): void
    {
        $h = $this->idem();
        // the admin:write scope belongs to a key whose OWNER is an admin; the caller's own session is what the policy judges
        foreach ([$this->kingdomOfficer, $this->parkOfficer, $this->stranger] as $who) {
            $this->assertProblem($this->send('POST', '/v2/parks', $who, $this->newPark(), $this->adminKey(), $h), 403, 'forbidden');
        }
        // a key owned by a kingdom officer never holds admin:write, even when it is listed
        $officerKey = ['key_type' => 'secret', 'scopes' => ['org:write', 'admin:write'], 'owner_mundane_id' => $this->kingdomOfficer];
        $this->assertProblem($this->send('POST', '/v2/parks', $this->kingdomOfficer, $this->newPark(), $officerKey, $h), 403, 'insufficient_scope');
        // an admin whose key lacks admin:write is refused for the scope
        $this->assertProblem($this->send('POST', '/v2/parks', $this->admin, $this->newPark(), ['key_type' => 'secret', 'scopes' => ['org:write'], 'owner_mundane_id' => $this->admin], $h), 403, 'insufficient_scope');
        $this->assertSame(0, $this->parksNamed("PWnew{$this->tag}"));
    }

    public function testCreateParkValidatesKingdomTitleAndAbbreviation(): void
    {
        $key = $this->adminKey();
        $cases = [
            ['body.kingdom_id', $this->newPark(['kingdom_id' => 2147000000])],
            ['body.park_title_id', $this->newPark(['park_title_id' => $this->farTitle])],
            ['body.park_title_id', $this->newPark(['park_title_id' => 2147000000])],
            ['body.abbreviation', $this->newPark(['abbreviation' => 'PA'])],   // $park already holds PA in $kingdom
            ['body.abbreviation', $this->newPark(['abbreviation' => 'pa'])],   // case-insensitive
            ['body.abbreviation', $this->newPark(['abbreviation' => 'TOOL'])], // 3 characters at most
            ['body.abbreviation', $this->newPark(['abbreviation' => 'A-B'])],
            ['body.name', $this->newPark(['name' => ''])],
        ];
        foreach ($cases as [$field, $body]) {
            $r = $this->send('POST', '/v2/parks', $this->admin, $body, $key, $this->idem());
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
        }
        $this->assertSame(0, $this->parksNamed("PWnew{$this->tag}"));
    }

    public function testADuplicateNameGetsTheWebsitesSuffix(): void
    {
        $r = $this->send('POST', '/v2/parks', $this->admin, $this->newPark(['name' => "PWpark{$this->tag}"]), $this->adminKey(), $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->track($d['park_id']);
        $this->assertNotSame("PWpark{$this->tag}", $d['name']);
        $this->assertStringStartsWith("PWpark{$this->tag}-", $d['name']);
    }

    // ---- W-07.1: PATCH /parks/{park_id} -------------------------------------------------------------------------

    public function testUpdateParkBoundaryCases(): void
    {
        $this->assertBoundary('updatePark', ['park_id' => $this->park], ['website_url' => 'https://example.org/x']);
        $this->assertBoundary('setParkActive', ['park_id' => $this->park], ['active' => false]);
        $this->assertSame('Active', $this->row($this->park)['active']);
    }

    public function testAParkOfficerChangesTheDetailsTheyOwn(): void
    {
        $body = ['website_url' => 'https://dragonspire.example.org', 'directions' => 'Enter by the north gate.', 'description' => 'A friendly chapter.', 'city' => 'Springfield'];
        $r = $this->send('PATCH', "/v2/parks/{$this->park}", $this->parkOfficer, $body);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame('https://dragonspire.example.org', $d['website_url']);
        $this->assertSame('Enter by the north gate.', $d['directions']);
        $this->assertSame('A friendly chapter.', $d['description']);
        $this->assertSame('Springfield', $d['city']);
        $this->assertSame("PWpark{$this->tag}", $d['name'], 'a field not sent is unchanged');
        $this->assertMatchesSchema($r, 'Park');
        $row = $this->row($this->park);
        $this->assertSame('https://dragonspire.example.org', $row['url']);
        $this->assertSame('PA', $row['abbreviation']);
        $this->assertSame($this->title, (int) $row['parktitle_id']);

        // null clears a nullable field; the others stay
        $r = $this->send('PATCH', "/v2/parks/{$this->park}", $this->parkOfficer, ['directions' => null]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNull($this->json($r)['data']['directions']);
        $this->assertSame('', $this->row($this->park)['directions']);
        $this->assertSame('A friendly chapter.', $this->json($r)['data']['description']);
    }

    public function testAParkOfficerNamingAKingdomFieldIsRefusedByName(): void
    {
        $before = $this->row($this->park);
        foreach (['name' => 'Renamed', 'abbreviation' => 'ZZ', 'park_title_id' => $this->title] as $field => $value) {
            $r = $this->send('PATCH', "/v2/parks/{$this->park}", $this->parkOfficer, [$field => $value, 'city' => 'Elsewhere']);
            $this->assertProblem($r, 403, 'forbidden');
            $this->assertSame("body.$field", $this->json($r)['errors'][0]['field'] ?? null);
        }
        $this->assertSame($before, $this->row($this->park), 'nothing was written, not even the permitted field');
    }

    public function testAKingdomOfficerChangesNameAbbreviationAndTitle(): void
    {
        $title2 = $this->fx->insert('parktitle', ['kingdom_id' => $this->kingdom, 'title' => "PWSecond{$this->tag}", 'class' => 30]);
        $r = $this->send('PATCH', "/v2/parks/{$this->park}", $this->kingdomOfficer, ['name' => "PWrenamed{$this->tag}", 'abbreviation' => 'zq', 'park_title_id' => $title2]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame("PWrenamed{$this->tag}", $d['name']);
        $this->assertSame('ZQ', $d['abbreviation']);
        $this->assertSame("PWSecond{$this->tag}", $d['park_title']);
        $this->assertSame($this->kingdom, $d['kingdom_id'], 'the kingdom never changes here');
    }

    public function testUpdateParkValidation(): void
    {
        $key = self::OFFICE;
        // a title of another kingdom, an abbreviation another park of the kingdom holds, a name another park holds
        foreach ([
            ['body.park_title_id', ['park_title_id' => $this->farTitle]],
            ['body.abbreviation', ['abbreviation' => 'PB']],
            ['body.abbreviation', ['abbreviation' => 'ABCD']],
        ] as [$field, $body]) {
            $r = $this->send('PATCH', "/v2/parks/{$this->park}", $this->kingdomOfficer, $body);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
        }
        $r = $this->send('PATCH', "/v2/parks/{$this->park}", $this->kingdomOfficer, ['name' => "PWother{$this->tag}"]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame("PWpark{$this->tag}", $this->row($this->park)['name']);
        $this->assertProblem($this->send('PATCH', "/v2/parks/{$this->park}", $this->parkOfficer, ['website_url' => 'not a url']), 422, 'validation_failed');
        $this->assertProblem($this->send('PATCH', "/v2/parks/{$this->park}", $this->parkOfficer, ['city' => str_repeat('x', 51)]), 422, 'validation_failed');
    }

    public function testUpdateParkIsRefusedToOtherPrincipals(): void
    {
        $before = $this->row($this->park);
        foreach ([$this->farOfficer, $this->stranger] as $who) {
            $this->assertProblem($this->send('PATCH', "/v2/parks/{$this->park}", $who, ['city' => 'Nowhere']), 403, 'forbidden');
        }
        $this->assertProblem($this->send('PATCH', '/v2/parks/2147000000', $this->admin, ['city' => 'Nowhere'], $this->adminKey()), 404, 'not_found');
        $this->assertSame($before, $this->row($this->park));
    }

    /** An address reaches the geocoder (P3-19): the test only asserts the write succeeded and no warning reached the response. */
    public function testAChangedAddressStillSucceedsWhenTheGeocoderIsUnavailable(): void
    {
        $r = $this->send('PATCH', "/v2/parks/{$this->park}", $this->parkOfficer, ['address' => '12 Oak Street']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertJson((string) $r->body);
        $this->assertStringNotContainsString('Warning', (string) $r->body);
        $this->assertStringNotContainsString('Notice', (string) $r->body);
    }

    // ---- W-07.1: PUT /parks/{park_id}/active ---------------------------------------------------------------------

    public function testAKingdomOfficerRetiresAndRestoresAPark(): void
    {
        $r = $this->send('PUT', "/v2/parks/{$this->park}/active", $this->kingdomOfficer, ['active' => false]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertFalse($this->json($r)['data']['active']);
        $this->assertSame('Retired', $this->row($this->park)['active']);
        $this->assertMatchesSchema($r, 'Park');

        $r = $this->send('PUT', "/v2/parks/{$this->park}/active", $this->kingdomOfficer, ['active' => true]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertTrue($this->json($r)['data']['active']);
        $this->assertSame('Active', $this->row($this->park)['active']);
    }

    /** The kingdom is derived from the park, so a refused caller gets 404, not 403 (P3-21). */
    public function testSetParkActiveIsNotFoundForAnyoneWithoutKingdomAuthority(): void
    {
        foreach ([$this->parkOfficer, $this->parkCreator, $this->farOfficer, $this->stranger] as $who) {
            $this->assertProblem($this->send('PUT', "/v2/parks/{$this->park}/active", $who, ['active' => false]), 404, 'not_found');
        }
        $this->assertProblem($this->send('PUT', '/v2/parks/2147000000/active', $this->kingdomOfficer, ['active' => false]), 404, 'not_found');
        $this->assertSame('Active', $this->row($this->park)['active']);
        $this->assertProblem($this->send('PUT', "/v2/parks/{$this->park}/active", $this->kingdomOfficer, ['active' => 'no']), 422, 'validation_failed');
    }

    // ---- W-07.1: an acting key attributes the write to its owner --------------------------------------------------

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'scopes' => ['org:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->parkOfficer];
        $r = $this->send('PATCH', "/v2/parks/{$this->park}", null, ['website_url' => 'https://acting.example.org'], $acting);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('https://acting.example.org', $this->row($this->park)['url']);
        $st = $this->pdo->prepare('SELECT by_whom_id FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Park::SetParkDetails' AND entity_id = ? ORDER BY danger_audit_id DESC LIMIT 1");
        $st->execute([$this->park]);
        $this->assertSame($this->parkOfficer, (int) $st->fetchColumn(), 'the domain audit names the owner');
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $write);
        $this->assertSame($this->parkOfficer, (int) $write[0]['actor_mundane_id'], 'the request.write row names the owner');
    }

    // ---- W-07.2: POST /parks/{park_id}/merges and /transfers ----------------------------------------------------

    private function parkOf(int $player): array
    {
        $st = $this->pdo->prepare('SELECT park_id, kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $st->execute([$player]);
        return array_map('intval', (array) $st->fetch(PDO::FETCH_ASSOC));
    }

    /** A seat of $park held by $holder, with its grant: what a merge deletes. */
    private function seatOf(int $parkId, int $kingdomId, int $holder, string $role = 'Monarch'): int
    {
        $auth = $this->fx->insert('authorization', ['mundane_id' => $holder, 'park_id' => $parkId, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'create']);
        return $this->fx->insert('officer', ['kingdom_id' => $kingdomId, 'park_id' => $parkId, 'mundane_id' => $holder, 'role' => $role, 'authorization_id' => $auth]);
    }

    private function officerRows(int $parkId): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'officer WHERE park_id = ' . $parkId)->fetchColumn();
    }

    public function testMergeAndTransferBoundaryCases(): void
    {
        $h = $this->idem();
        $path = "/v2/parks/{$this->park}/merges";
        $body = ['into_park_id' => $this->otherPark];
        $scope = ['key_type' => 'secret', 'scopes' => ['admin:write']];
        $this->assertProblem($this->call('POST', $path, ['body' => $body, 'headers' => $h]), 401, 'key_required');
        $this->assertProblem($this->call('POST', $path, ['body' => $body, 'headers' => $h, 'key' => ['key_type' => 'secret', 'scopes' => ['org:write']]]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('POST', $path, ['body' => $body, 'headers' => $h, 'key' => $scope]), 401, 'actor_required');
        $r = $this->call('POST', $path, ['body' => $body + ['zz_not_a_property' => 1], 'headers' => $h, 'key' => $scope]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.zz_not_a_property', array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
        $this->assertBoundary('createParkTransfer', ['park_id' => $this->park], ['kingdom_id' => $this->farKingdom]);
        $this->assertSame($this->kingdom, (int) $this->row($this->park)['kingdom_id']);
    }

    public function testAnAdminMergesAParkIntoAnotherKingdomsPark(): void
    {
        $mover = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->otherPark]);
        $this->seatOf($this->otherPark, $this->kingdom, $mover);
        $this->assertSame(1, $this->officerRows($this->otherPark));
        $h = $this->idem();
        $r = $this->send('POST', "/v2/parks/{$this->otherPark}/merges", $this->admin, ['into_park_id' => $this->farPark], $this->adminKey(), $h);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([
            'from_park_id' => $this->otherPark, 'into_park_id' => $this->farPark, 'into_kingdom_id' => $this->farKingdom, 'players_moved' => 1,
        ], $this->json($r)['data']);
        $this->assertMatchesSchema($r, 'ParkMerge');
        $this->assertSame(['park_id' => $this->farPark, 'kingdom_id' => $this->farKingdom], $this->parkOf($mover));
        $this->assertSame(0, $this->officerRows($this->otherPark), 'the merged park\'s seats are gone');
        $replay = $this->send('POST', "/v2/parks/{$this->otherPark}/merges", $this->admin, ['into_park_id' => $this->farPark], $this->adminKey(), $h);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame((string) $r->body, (string) $replay->body);
        // the audit snapshot the domain writes names the admin
        $st = $this->pdo->prepare('SELECT by_whom_id FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Park::MergeParks' AND entity_id = ? ORDER BY danger_audit_id DESC LIMIT 1");
        $st->execute([$this->otherPark]);
        $this->assertSame($this->admin, (int) $st->fetchColumn());
    }

    public function testMergeIsRefusedToNonAdminsAndInvalidTargets(): void
    {
        $h = $this->idem();
        $mover = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->park]);
        $before = $this->parkOf($mover);
        $path = "/v2/parks/{$this->park}/merges";
        $body = ['into_park_id' => $this->otherPark];
        foreach ([$this->kingdomOfficer, $this->parkOfficer, $this->stranger] as $who) {
            $this->assertProblem($this->send('POST', $path, $who, $body, $this->adminKey(), $h), 403, 'forbidden');
        }
        $this->assertProblem($this->send('POST', $path, $this->admin, $body, ['key_type' => 'secret', 'scopes' => ['org:write'], 'owner_mundane_id' => $this->admin], $h), 403, 'insufficient_scope');
        $this->assertProblem($this->send('POST', $path, $this->admin, ['into_park_id' => $this->park], $this->adminKey(), $this->idem()), 422, 'validation_failed');
        $this->assertProblem($this->send('POST', $path, $this->admin, ['into_park_id' => 2147000000], $this->adminKey(), $this->idem()), 422, 'validation_failed');
        $this->assertProblem($this->send('POST', '/v2/parks/2147000000/merges', $this->admin, $body, $this->adminKey(), $this->idem()), 404, 'not_found');
        $this->assertSame($before, $this->parkOf($mover), 'no player moved');
    }

    public function testAnAdminTransfersAParkToAnotherKingdom(): void
    {
        $mover = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->otherPark]);
        $this->seatOf($this->otherPark, $this->kingdom, $mover);
        $r = $this->send('POST', "/v2/parks/{$this->otherPark}/transfers", $this->admin, ['kingdom_id' => $this->farKingdom, 'abbreviation' => 'pz'], $this->adminKey());
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame($this->farKingdom, $d['kingdom_id']);
        $this->assertSame('PZ', $d['abbreviation']);
        $this->assertMatchesSchema($r, 'Park');
        $this->assertSame($this->farKingdom, $this->parkOf($mover)['kingdom_id'], 'the park\'s players move with it');
        $this->assertSame($this->otherPark, $this->parkOf($mover)['park_id']);
        $this->assertSame($this->farKingdom, (int) $this->pdo->query('SELECT kingdom_id FROM ' . DB_PREFIX . 'officer WHERE park_id = ' . $this->otherPark)->fetchColumn(), 'and so do its seats');
    }

    public function testTransferRefusesCollisionsAndInvalidInput(): void
    {
        $key = $this->adminKey();
        $path = "/v2/parks/{$this->park}/transfers";
        // $park holds PA in $kingdom; $farPark already holds PA in $farKingdom
        $r = $this->send('POST', $path, $this->admin, ['kingdom_id' => $this->farKingdom], $key);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.abbreviation', array_column($this->json($r)['errors'] ?? [], 'field'));
        $this->assertProblem($this->send('POST', $path, $this->admin, ['kingdom_id' => $this->farKingdom, 'abbreviation' => 'PA'], $key), 422, 'validation_failed');
        // a same-named park in the destination: 409, and nothing moved
        $this->fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "PWpark{$this->tag}", 'abbreviation' => 'PQ', 'active' => 'Active', 'parktitle_id' => $this->farTitle]);
        $r = $this->send('POST', $path, $this->admin, ['kingdom_id' => $this->farKingdom, 'abbreviation' => 'PY'], $key);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame($this->kingdom, (int) $this->row($this->park)['kingdom_id']);
        $this->assertProblem($this->send('POST', $path, $this->admin, ['kingdom_id' => $this->kingdom], $key), 422, 'validation_failed');
        $this->assertProblem($this->send('POST', $path, $this->admin, ['kingdom_id' => 2147000000], $key), 422, 'validation_failed');
        $this->assertProblem($this->send('POST', '/v2/parks/2147000000/transfers', $this->admin, ['kingdom_id' => $this->farKingdom], $key), 404, 'not_found');
        foreach ([$this->kingdomOfficer, $this->farOfficer, $this->stranger] as $who) {
            $this->assertProblem($this->send('POST', $path, $who, ['kingdom_id' => $this->farKingdom, 'abbreviation' => 'PY'], $key), 403, 'forbidden');
        }
        $this->assertProblem($this->send('POST', $path, $this->admin, ['kingdom_id' => $this->farKingdom, 'abbreviation' => 'PY'], ['key_type' => 'secret', 'scopes' => ['org:write'], 'owner_mundane_id' => $this->admin]), 403, 'insufficient_scope');
        $this->assertSame($this->kingdom, (int) $this->row($this->park)['kingdom_id']);
    }
}
