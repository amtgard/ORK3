<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../Support/KingdomsWriteFixture.php';

/**
 * W-06: the Kingdoms write routes through the real kernel and the compiled routes (run `php tools/api-spec/build.php`
 * first). Sub-dispatch .1: create, edit, re-parent, retire and restore.
 *
 * Fixture: one realm with its seats, an `edit` officer, a `create` officer, an officer of another kingdom, a stranger and
 * a global admin (see KingdomsWriteFixture). Every kingdom a test creates is removed in tearDown.
 */
final class KingdomsWriteTest extends ApiTestCase
{
    private const ADMIN_KEY = ['key_type' => 'secret', 'scopes' => ['admin:write', 'org:write']];
    private const ORG_KEY = ['key_type' => 'secret', 'scopes' => ['org:write']];

    private KingdomsWriteFixture $w;
    private object $spy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new KingdomsWriteFixture($this->pdo);
        // The host's Memcached stand-in has no flush(), which the admin routes' domain calls use: every test runs on a counting spy.
        $this->spy = $this->spyMemcache();
    }

    protected function tearDown(): void
    {
        $this->runSpyRestore();
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function createBody(string $name, string $abbr, array $extra = []): array
    {
        return ['name' => $name, 'abbreviation' => $abbr] + $extra;
    }

    private function post(array $body, array $opts = []): \Ork\Api\Kernel\Response
    {
        $opts += ['key' => self::ADMIN_KEY, 'actor' => $this->w->admin, 'headers' => ['Idempotency-Key' => 'ik-' . bin2hex(random_bytes(8))]];
        return $this->call('POST', '/v2/kingdoms', ['body' => $body] + $opts);
    }

    private function created(\Ork\Api\Kernel\Response $r): int
    {
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = (int) $this->json($r)['data']['kingdom_id'];
        $this->w->track($id);
        return $id;
    }

    // ---- boundary --------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('updateKingdom', ['kingdom_id' => $this->w->kingdom], ['description' => 'x']);
        $this->assertBoundary('setKingdomParent', ['kingdom_id' => $this->w->kingdom], ['parent_kingdom_id' => null]);
        $this->assertBoundary('setKingdomActive', ['kingdom_id' => $this->w->kingdom], ['active' => true]);
    }

    public function testCreateBoundary(): void
    {
        $body = $this->createBody('Nope Realm', 'ZZ9');
        $h = ['headers' => ['Idempotency-Key' => 'ik-boundary-' . bin2hex(random_bytes(4))]];
        $this->assertProblem($this->call('POST', '/v2/kingdoms', ['body' => $body] + $h), 401, 'key_required');
        $this->assertProblem($this->call('POST', '/v2/kingdoms', ['body' => $body, 'key' => self::ORG_KEY, 'actor' => $this->w->admin] + $h), 403, 'insufficient_scope');
        $this->assertProblem($this->call('POST', '/v2/kingdoms', ['body' => $body, 'key' => self::ADMIN_KEY] + $h), 401, 'actor_required');
        $r = $this->post($body + ['zz_not_a_property' => 1]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.zz_not_a_property', array_column($this->json($r)['errors'], 'field'));
        $this->assertProblem($this->call('POST', '/v2/kingdoms', ['body' => $body, 'key' => self::ADMIN_KEY, 'actor' => $this->w->admin]), 400, 'idempotency_key_required');
    }

    // ---- POST /kingdoms --------------------------------------------------------------------------------------

    public function testCreateKingdomSetsUpTheStandardKingdom(): void
    {
        $name = "{$this->w->tag} Created";
        $abbr = $this->w->freeAbbreviation();
        $r = $this->post($this->createBody($name, strtolower($abbr)));
        $id = $this->created($r);
        $requestId = $this->lastRequest->requestId;
        $this->assertMatchesSchema($r, 'Kingdom');
        $this->assertSame("/api/v2/kingdoms/$id", $this->header($r, 'Location'));
        $d = $this->json($r)['data'];
        $this->assertSame([$name, $abbr, null, true, false], [$d['name'], $d['abbreviation'], $d['parent_kingdom_id'], $d['active'], $d['is_principality']]);
        // the admin form's defaults
        $this->assertSame('week', $d['configuration']['average_period_type']);
        $this->assertSame(26, $d['configuration']['average_period_length']);
        $this->assertSame('month', $d['configuration']['dues_period_type']);
        $this->assertSame(6, $d['configuration']['dues_period_length']);
        $this->assertSame(5, $this->w->count('officer', 'kingdom_id = ? AND park_id = 0', [$id]), 'the five seats');
        $this->assertSame(5, $this->w->count('parktitle', 'kingdom_id = ?', [$id]));
        // the same body as GET
        $get = $this->json($this->call('GET', "/v2/kingdoms/$id"))['data'];
        $this->assertSame($get, $d);
        $this->assertSame(1, $this->spy->flushes, 'an admin-only route keeps the domain flush (stated in its description)');
        // the request.write audit row names the token actor
        $rows = array_values(array_filter($this->auditRows($requestId), fn ($a) => $a['event'] === 'request.write'));
        $this->assertCount(1, $rows);
        $this->assertSame($this->w->admin, (int) $rows[0]['actor_mundane_id']);
    }

    public function testCreateWithAParentMakesAPrincipality(): void
    {
        $r = $this->post($this->createBody("{$this->w->tag} Prince", $this->w->freeAbbreviation(), ['parent_kingdom_id' => $this->w->kingdom, 'dues_amount' => 12.5, 'attendance_weekly_minimum' => 3]));
        $id = $this->created($r);
        $d = $this->json($r)['data'];
        $this->assertSame([$this->w->kingdom, true], [$d['parent_kingdom_id'], $d['is_principality']]);
        $cfg = $this->w->configuration($id);
        $this->assertEquals(12.5, json_decode($cfg['DuesAmount']));
        $this->assertEquals(3, json_decode($cfg['AttendanceWeeklyMinimum']));
    }

    public function testCreateRefusalsLeaveNothingBehind(): void
    {
        $name = "{$this->w->tag} Refused";
        $before = $this->w->count('kingdom', 'name LIKE ?', ["{$this->w->tag}%"]);
        // a duplicate name and a duplicate abbreviation are state conflicts
        $dup = $this->post($this->createBody("{$this->w->tag} Realm", $this->w->freeAbbreviation()));
        $this->assertProblem($dup, 409, 'conflict');
        $taken = $this->w->row('SELECT abbreviation FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$this->w->kingdom])['abbreviation'];
        $this->assertProblem($this->post($this->createBody($name, strtolower($taken))), 409, 'conflict');
        // a parent that is missing, or itself a principality
        $r = $this->post($this->createBody($name, $this->w->freeAbbreviation(), ['parent_kingdom_id' => 2147000000]));
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.parent_kingdom_id', $this->json($r)['errors'][0]['field']);
        $child = $this->w->seedKingdom("{$this->w->tag} Child", $this->w->kingdom);
        $this->assertProblem($this->post($this->createBody($name, $this->w->freeAbbreviation(), ['parent_kingdom_id' => $child])), 422, 'validation_failed');
        // field shapes
        foreach ([['abbreviation' => 'ABCD'], ['abbreviation' => 'A-B'], ['name' => '   '], ['name' => ''], ['attendance_period' => 0], ['dues_amount' => -1], ['attendance_period_type' => 'day']] as $bad) {
            $this->assertProblem($this->post($bad + $this->createBody($name, $this->w->freeAbbreviation())), 422, 'validation_failed');
        }
        $this->assertSame($before + 1, $this->w->count('kingdom', 'name LIKE ?', ["{$this->w->tag}%"]), 'only the seeded child was added');
        $this->assertSame(0, $this->w->kingdomByName($name));
    }

    public function testCreateRequiresAnAdminWithTheAdminScope(): void
    {
        $body = $this->createBody("{$this->w->tag} Denied", $this->w->freeAbbreviation());
        foreach ([$this->w->create, $this->w->edit, $this->w->stranger] as $actor) {
            $this->assertProblem($this->post($body, ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertSame(0, $this->w->kingdomByName("{$this->w->tag} Denied"));
    }

    public function testCreateReplayWithTheSameKeyMakesOneKingdom(): void
    {
        $body = $this->createBody("{$this->w->tag} Once", $this->w->freeAbbreviation());
        $headers = ['Idempotency-Key' => 'replay-' . bin2hex(random_bytes(6))];
        $first = $this->post($body, ['headers' => $headers]);
        $id = $this->created($first);
        $second = $this->post($body, ['headers' => $headers]);
        $this->assertSame(201, $second->status);
        $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
        $this->assertSame($id, (int) $this->json($second)['data']['kingdom_id']);
        $this->assertSame(1, $this->w->count('kingdom', 'name = ?', ["{$this->w->tag} Once"]));
    }

    // ---- PATCH /kingdoms/{id} --------------------------------------------------------------------------------

    private function patch(int $kingdom, array $body, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('PATCH', "/v2/kingdoms/$kingdom", ['body' => $body] + $opts + ['key' => self::ORG_KEY, 'actor' => $this->w->edit]);
    }

    public function testPatchChangesOnlyWhatIsSent(): void
    {
        $before = $this->w->row('SELECT name, abbreviation, description, url FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$this->w->kingdom]);
        $r = $this->patch($this->w->kingdom, ['description' => 'A realm of tests.', 'url' => 'https://example.org/realm']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Kingdom');
        $d = $this->json($r)['data'];
        $this->assertSame([$before['name'], 'A realm of tests.', 'https://example.org/realm'], [$d['name'], $d['description'], $d['url']]);
        $this->assertSame($before['abbreviation'], $d['abbreviation']);

        // null clears, a new name and a lower-case abbreviation are applied
        $abbr = $this->w->freeAbbreviation();
        $r = $this->patch($this->w->kingdom, ['url' => null, 'description' => null, 'name' => "{$this->w->tag} Renamed", 'abbreviation' => strtolower($abbr)]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame(["{$this->w->tag} Renamed", $abbr, null, null], [$d['name'], $d['abbreviation'], $d['description'], $d['url']]);
        $row = $this->w->row('SELECT name, abbreviation, description, url FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$this->w->kingdom]);
        $this->assertSame(["{$this->w->tag} Renamed", $abbr], [$row['name'], $row['abbreviation']]);
        $this->assertSame('', (string) $row['url']);
        $this->assertSame($this->json($this->call('GET', "/v2/kingdoms/{$this->w->kingdom}"))['data'], $d);
    }

    public function testPatchWithAnEmptyBodyChangesNothing(): void
    {
        $r = $this->patch($this->w->kingdom, []);
        $this->assertSame(200, $r->status);
        $this->assertSame(0, $this->w->count('danger_audit', "entity = 'Kingdom' AND entity_id = ? AND method_call = 'Kingdom::SetKingdomDetails'", [$this->w->kingdom]));
    }

    public function testPatchConflictsAndBadValues(): void
    {
        $otherName = $this->w->row('SELECT name, abbreviation FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$this->w->other]);
        $this->assertProblem($this->patch($this->w->kingdom, ['name' => $otherName['name']]), 409, 'conflict');
        $this->assertProblem($this->patch($this->w->kingdom, ['abbreviation' => $otherName['abbreviation']]), 409, 'conflict');
        foreach ([['name' => ''], ['name' => '  '], ['abbreviation' => 'TOOLONG'], ['url' => 'javascript:alert(1)'], ['url' => 'not a url']] as $bad) {
            $this->assertProblem($this->patch($this->w->kingdom, $bad), 422, 'validation_failed');
        }
        // renaming to its own name is not a conflict
        $own = $this->w->row('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$this->w->kingdom])['name'];
        $this->assertSame(200, $this->patch($this->w->kingdom, ['name' => $own])->status);
    }

    public function testPatchAuthority(): void
    {
        $before = $this->w->row('SELECT name, description FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$this->w->kingdom]);
        foreach ([$this->w->far, $this->w->stranger, $this->w->member] as $actor) {
            $this->assertProblem($this->patch($this->w->kingdom, ['description' => 'hijacked'], ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertSame($before, $this->w->row('SELECT name, description FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$this->w->kingdom]));
        $this->assertProblem($this->patch(2147000000, ['description' => 'x']), 404, 'not_found');
        // a create officer may edit too, an admin needs the admin scope on the key to count as one (U-P3-2)
        $this->assertSame(200, $this->patch($this->w->kingdom, ['description' => 'by the create officer'], ['actor' => $this->w->create])->status);
        $this->assertProblem($this->patch($this->w->kingdom, ['description' => 'masked'], ['actor' => $this->w->admin]), 403, 'insufficient_scope');
        $this->assertSame(200, $this->patch($this->w->kingdom, ['description' => 'by the admin'], ['actor' => $this->w->admin, 'key' => self::ADMIN_KEY])->status);
    }

    public function testPatchNeverTouchesConfigurationOrFlushesMemcached(): void
    {
        $spy = $this->spy;
        $config = $this->w->configuration($this->w->kingdom);
        $this->assertSame(200, $this->patch($this->w->kingdom, ['description' => 'no flush'])->status);
        $this->assertSame(0, $spy->flushes, 'a non-admin route must never flush memcached (P3-09)');
        $this->assertSame($config, $this->w->configuration($this->w->kingdom));
    }

    public function testAnActingKeyEditsAsItsOwner(): void
    {
        $key = ['key_type' => 'secret', 'scopes' => ['org:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->edit];
        $r = $this->call('PATCH', "/v2/kingdoms/{$this->w->kingdom}", ['body' => ['description' => 'by the acting key'], 'key' => $key]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $rows = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn ($a) => $a['event'] === 'request.write'));
        $this->assertCount(1, $rows);
        $this->assertSame($this->w->edit, (int) $rows[0]['actor_mundane_id']);
        $by = $this->w->row('SELECT by_whom_id FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Kingdom' AND entity_id = ? AND method_call = 'Kingdom::SetKingdomDetails' ORDER BY danger_audit_id DESC LIMIT 1", [$this->w->kingdom]);
        $this->assertSame($this->w->edit, (int) $by['by_whom_id']);
    }

    // ---- PUT /kingdoms/{id}/parent and /active ---------------------------------------------------------------

    private function put(int $kingdom, string $what, array $body, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('PUT', "/v2/kingdoms/$kingdom/$what", ['body' => $body] + $opts + ['key' => self::ADMIN_KEY, 'actor' => $this->w->admin]);
    }

    public function testSetParentAndClearIt(): void
    {
        $child = $this->w->seedKingdom("{$this->w->tag} Moves");
        $r = $this->put($child, 'parent', ['parent_kingdom_id' => $this->w->kingdom]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Kingdom');
        $d = $this->json($r)['data'];
        $this->assertSame([$this->w->kingdom, true], [$d['parent_kingdom_id'], $d['is_principality']]);
        $this->assertSame($this->w->kingdom, (int) $this->w->row('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$child])['parent_kingdom_id']);

        $r = $this->put($child, 'parent', ['parent_kingdom_id' => null]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNull($this->json($r)['data']['parent_kingdom_id']);
        $this->assertSame(0, (int) $this->w->row('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$child])['parent_kingdom_id']);
    }

    public function testSetParentRefusals(): void
    {
        $child = $this->w->seedKingdom("{$this->w->tag} Kid", $this->w->kingdom);
        $this->assertProblem($this->put($this->w->kingdom, 'parent', ['parent_kingdom_id' => $this->w->kingdom]), 422, 'validation_failed');
        $this->assertProblem($this->put($this->w->kingdom, 'parent', ['parent_kingdom_id' => $child]), 422, 'validation_failed'); // a descendant (and a principality)
        $this->assertProblem($this->put($this->w->other, 'parent', ['parent_kingdom_id' => $child]), 422, 'validation_failed'); // a principality
        $this->assertProblem($this->put($this->w->other, 'parent', ['parent_kingdom_id' => 2147000000]), 422, 'validation_failed');
        $this->assertProblem($this->put(2147000000, 'parent', ['parent_kingdom_id' => null]), 404, 'not_found');
        foreach ([$this->w->create, $this->w->edit, $this->w->stranger] as $actor) {
            $this->assertProblem($this->put($this->w->other, 'parent', ['parent_kingdom_id' => $this->w->kingdom], ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertSame(0, (int) $this->w->row('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$this->w->other])['parent_kingdom_id']);
    }

    public function testRetireAndRestore(): void
    {
        $target = $this->w->seedKingdom("{$this->w->tag} Waffle");
        $r = $this->put($target, 'active', ['active' => false]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Kingdom');
        $this->assertFalse($this->json($r)['data']['active']);
        $this->assertSame('Retired', $this->w->row('SELECT active FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$target])['active']);
        $this->assertSame(200, $this->put($target, 'active', ['active' => false])->status, 'already retired is not an error');

        $r = $this->put($target, 'active', ['active' => true]);
        $this->assertSame(200, $r->status);
        $this->assertTrue($this->json($r)['data']['active']);
        $this->assertSame('Active', $this->w->row('SELECT active FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$target])['active']);
    }

    public function testActiveRefusals(): void
    {
        foreach ([$this->w->create, $this->w->edit, $this->w->stranger] as $actor) {
            $this->assertProblem($this->put($this->w->kingdom, 'active', ['active' => false], ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertSame('Active', $this->w->row('SELECT active FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$this->w->kingdom])['active']);
        $this->assertProblem($this->put(2147000000, 'active', ['active' => false]), 404, 'not_found');
        $this->assertProblem($this->put($this->w->kingdom, 'active', ['active' => 'no']), 422, 'validation_failed');
    }

    /** Replaces the Memcached client behind Ghettocache with one that counts flushes and remembers busted keys. */
    private function spyMemcache(): object
    {
        $spy = new class () {
            public int $flushes = 0;
            /** @var list<string> */
            public array $deleted = [];
            public function addServer($host, $port): bool
            {
                return true;
            }
            public function get(string $key): mixed
            {
                return false;
            }
            public function set(string $key, mixed $value, int $expiration = 0): bool
            {
                return true;
            }
            public function delete(string $key): bool
            {
                $this->deleted[] = $key;
                return true;
            }
            public function flush(): bool
            {
                $this->flushes++;
                return true;
            }
        };
        $cache = Ork3::$Lib->ghettocache;
        $original = $cache->memcache;
        $cache->memcache = $spy;
        $this->restore = static function () use ($cache, $original): void {
            $cache->memcache = $original;
        };
        return $spy;
    }

    private ?\Closure $restore = null;

    protected function runSpyRestore(): void
    {
        if ($this->restore !== null) {
            ($this->restore)();
            $this->restore = null;
        }
    }
}
