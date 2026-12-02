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

    // ---- W-06.2: configuration, park titles, recommendation visibility -----------------------------------------

    private function cfgRow(int $kingdom, string $key, string $value, string $type = 'string'): int
    {
        return $this->w->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $kingdom, 'key' => $key, 'value' => $value, 'var_type' => $type, 'user_setting' => 1, 'allowed_values' => 'null']);
    }

    private function patchConfig(array $body, array $opts = [], ?int $kingdom = null): \Ork\Api\Kernel\Response
    {
        $kingdom ??= $this->w->kingdom;
        return $this->call('PATCH', "/v2/kingdoms/$kingdom/configuration", ['body' => $body] + $opts + ['key' => self::ORG_KEY, 'actor' => $this->w->edit]);
    }

    public function testConfigurationBoundary(): void
    {
        $this->assertBoundary('updateKingdomConfiguration', ['kingdom_id' => $this->w->kingdom], ['DuesAmount' => 5]);
        $this->assertBoundary('replaceKingdomParkTitles', ['kingdom_id' => $this->w->kingdom], ['park_titles' => []]);
        $this->assertBoundary('setKingdomRecommendationVisibility', ['kingdom_id' => $this->w->kingdom], ['public' => true]);
    }

    public function testConfigurationUpdatesRowsByKeyAndStoresTheWebsiteForm(): void
    {
        $avg = $this->cfgRow($this->w->kingdom, 'AveragePeriod', '{"Type":"week","Period":"26"}');
        $dues = $this->cfgRow($this->w->kingdom, 'DuesAmount', '"10"');
        $min = $this->cfgRow($this->w->kingdom, 'AttendanceWeeklyMinimum', '"4"');
        $other = $this->cfgRow($this->w->other, 'DuesAmount', '"99"');
        $r = $this->patchConfig([
            'AveragePeriod' => ['type' => 'month', 'period' => 6], 'DuesAmount' => 12.5, 'AttendanceWeeklyMinimum' => null,
            'AtlasColor' => 'ab12cd', 'AwardRecsPublic' => 0, 'IncludePrincipalityInStatistics' => 1, 'MonthlyCreditMaximum' => 8,
        ]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'KingdomConfiguration');
        $cfg = $this->w->configuration($this->w->kingdom);
        $this->assertSame('{"Type":"month","Period":"6"}', $cfg['AveragePeriod']);
        $this->assertSame('"12.5"', $cfg['DuesAmount']);
        $this->assertSame('null', $cfg['AttendanceWeeklyMinimum']);
        $this->assertSame('"AB12CD"', $cfg['AtlasColor']);
        $this->assertSame('"0"', $cfg['AwardRecsPublic']);
        $this->assertSame('"1"', $cfg['IncludePrincipalityInStatistics'], 'a key the kingdom had no row for is added');
        $this->assertSame('"8"', $cfg['MonthlyCreditMaximum']);
        // addressed by kingdom and key: the existing rows were updated in place, no duplicate row, nothing else touched
        $this->assertSame([$avg, $dues, $min], array_map(fn (string $k) => (int) $this->w->row('SELECT configuration_id FROM ' . DB_PREFIX . "configuration WHERE type = 'Kingdom' AND id = ? AND `key` = ?", [$this->w->kingdom, $k])['configuration_id'], ['AveragePeriod', 'DuesAmount', 'AttendanceWeeklyMinimum']));
        $this->assertSame(1, $this->w->count('configuration', "type = 'Kingdom' AND id = ? AND `key` = 'DuesAmount'", [$this->w->kingdom]));
        $this->assertSame('"99"', $this->w->configuration($this->w->other)['DuesAmount']);
        // the response is the full configuration, the same rows GET returns
        $get = $this->json($this->call('GET', "/v2/kingdoms/{$this->w->kingdom}/configuration", ['key' => self::ORG_KEY, 'actor' => $this->w->edit]))['data'];
        $this->assertSame($get, $this->json($r)['data']);
        // every key written has an audit row naming the actor
        $this->assertSame(7, $this->w->count('danger_audit', "entity = 'Kingdom' AND entity_id = ? AND method_call LIKE 'Common::%_config' AND by_whom_id = ?", [$this->w->kingdom, $this->w->edit]));
        $this->assertGreaterThan(0, $other);
    }

    public function testConfigurationBustsOnlyThisKingdomsKeysAndNeverFlushes(): void
    {
        $this->cfgRow($this->w->kingdom, 'DuesAmount', '"10"');
        $this->assertSame(200, $this->patchConfig(['DuesAmount' => 11])->status);
        $this->assertSame(0, $this->spy->flushes, 'a non-admin route must never flush memcached (P3-09)');
        $this->assertNotSame([], $this->spy->deleted, 'this kingdom\'s own keys are busted');
        foreach ($this->spy->deleted as $key) {
            $this->assertStringContainsString((string) $this->w->kingdom, $key);
            $this->assertStringNotContainsString((string) $this->w->other . '.', $key . '.');
        }
        $this->assertTrue((bool) array_filter($this->spy->deleted, fn ($k) => str_contains($k, 'KingdomProfile.GetKingdomPlayersRoster')));
    }

    public function testConfigurationRefusesKeysOutsideTheList(): void
    {
        $this->cfgRow($this->w->kingdom, 'DuesAmount', '"10"');
        $pointers = $this->cfgRow($this->w->kingdom, 'AccountPointers', '{"Cash":1}');
        foreach (['AccountPointers' => ['Cash' => 2], 'OrgUnitTerm' => 'Realm', 'Nonsense' => 1, 'dues_amount' => 3] as $key => $value) {
            $r = $this->patchConfig(['DuesAmount' => 50, $key => $value]);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains("body.$key", array_column($this->json($r)['errors'], 'field'));
        }
        $cfg = $this->w->configuration($this->w->kingdom);
        $this->assertSame('"10"', $cfg['DuesAmount'], 'nothing is written when any key is refused');
        $this->assertSame('{"Cash":1}', $cfg['AccountPointers']);
        $this->assertGreaterThan(0, $pointers);
    }

    public function testConfigurationRejectsBadValuesBeforeWritingAnything(): void
    {
        $this->cfgRow($this->w->kingdom, 'DuesAmount', '"10"');
        $bad = [
            ['AtlasColor' => 'red'], ['AtlasColor' => 'FE75691'], ['AwardRecsPublic' => 2], ['AwardRecsPublic' => true], ['CountOnlineAttendance' => '1'],
            ['AveragePeriod' => ['type' => 'day', 'period' => 6]], ['AveragePeriod' => ['type' => 'week', 'period' => 0]], ['AveragePeriod' => ['type' => 'week']],
            ['AveragePeriod' => 6], ['DuesPeriod' => ['type' => 'week', 'period' => 53]], ['DuesAmount' => -1], ['DuesAmount' => 'ten'], ['KingdomDuesTake' => null],
            ['AttendanceWeeklyMinimum' => -1], ['MonthlyCreditMaximum' => 'x'],
        ];
        foreach ($bad as $body) {
            $r = $this->patchConfig($body + ['DuesAmount' => 77]);
            $this->assertSame(422, $r->status, 'accepted: ' . json_encode($body));
        }
        $this->assertProblem($this->patchConfig([]), 422, 'validation_failed');
        $this->assertSame('"10"', $this->w->configuration($this->w->kingdom)['DuesAmount']);
    }

    public function testConfigurationAuthority(): void
    {
        $this->cfgRow($this->w->kingdom, 'DuesAmount', '"10"');
        foreach ([$this->w->far, $this->w->stranger, $this->w->member] as $actor) {
            $this->assertProblem($this->patchConfig(['DuesAmount' => 1], ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertSame('"10"', $this->w->configuration($this->w->kingdom)['DuesAmount']);
        $this->assertProblem($this->patchConfig(['DuesAmount' => 1], [], 2147000000), 404, 'not_found');
        $this->assertProblem($this->patchConfig(['DuesAmount' => 1], ['actor' => $this->w->admin]), 403, 'insufficient_scope');
        $this->assertSame(200, $this->patchConfig(['DuesAmount' => 2], ['actor' => $this->w->admin, 'key' => self::ADMIN_KEY])->status);
        $this->assertSame(200, $this->patchConfig(['DuesAmount' => 3], ['actor' => $this->w->create])->status);
        $this->assertSame('"3"', $this->w->configuration($this->w->kingdom)['DuesAmount']);
        $this->assertSame(0, $this->spy->flushes);
    }

    // park titles

    private function title(int $kingdom, string $name, int $class): int
    {
        return $this->w->fx->insert('parktitle', ['kingdom_id' => $kingdom, 'title' => $name, 'class' => $class, 'minimumattendance' => 5, 'minimumcutoff' => 1, 'period' => 'month', 'period_length' => 6]);
    }

    private function putTitles(array $titles, array $opts = [], ?int $kingdom = null): \Ork\Api\Kernel\Response
    {
        $kingdom ??= $this->w->kingdom;
        return $this->call('PUT', "/v2/kingdoms/$kingdom/park-titles", ['body' => ['park_titles' => $titles]] + $opts + ['key' => self::ORG_KEY, 'actor' => $this->w->edit]);
    }

    private function item(?int $id, string $title, int $class, int $att = 5, int $cut = 1, string $period = 'month', int $len = 6): array
    {
        return ['park_title_id' => $id, 'title' => $title, 'class' => $class, 'minimum_attendance' => $att, 'minimum_cutoff' => $cut, 'period' => $period, 'period_length' => $len];
    }

    public function testParkTitlesAreReplacedByTheList(): void
    {
        $shire = $this->title($this->w->kingdom, 'Shire', 10);
        $barony = $this->title($this->w->kingdom, 'Barony', 20);
        $ducal = $this->title($this->w->kingdom, 'Duchy', 30);
        $foreign = $this->title($this->w->other, 'Elsewhere', 99);
        $r = $this->putTitles([$this->item($shire, 'Hamlet', 0, 0, 0, 'week', 4), $this->item($ducal, 'Duchy', 30), $this->item(null, 'Kingdom Seat', 40, 50, 9)]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'KingdomParkTitle');
        $d = $this->json($r)['data'];
        $this->assertSame(['Kingdom Seat', 'Duchy', 'Hamlet'], array_column($d, 'title'), 'highest class first');
        $byTitle = array_column($d, null, 'title');
        $this->assertSame([0, 0, 0, 'week', 4], [$byTitle['Hamlet']['class'], $byTitle['Hamlet']['minimum_attendance'], $byTitle['Hamlet']['minimum_cutoff'], $byTitle['Hamlet']['period'], $byTitle['Hamlet']['period_length']], 'zeros are written');
        $this->assertSame($shire, $byTitle['Hamlet']['park_title_id'], 'edited in place');
        $this->assertSame(0, $this->w->count('parktitle', 'parktitle_id = ?', [$barony]), 'the omitted title is removed');
        $this->assertSame(1, $this->w->count('parktitle', 'parktitle_id = ?', [$foreign]), 'another kingdom\'s title is untouched');
        $get = $this->json($this->call('GET', "/v2/kingdoms/{$this->w->kingdom}/park-titles"))['data'];
        $this->assertSame($get, $d);
    }

    public function testParkTitleRefusals(): void
    {
        $shire = $this->title($this->w->kingdom, 'Shire', 10);
        $barony = $this->title($this->w->kingdom, 'Barony', 20);
        $foreign = $this->title($this->w->other, 'Elsewhere', 99);
        $this->w->fx->insert('park', ['kingdom_id' => $this->w->kingdom, 'name' => "{$this->w->tag} Titled", 'abbreviation' => 'KWT', 'active' => 'Active', 'parktitle_id' => $barony]);
        $snapshot = fn () => $this->w->row('SELECT COUNT(*) AS n, SUM(parktitle_id) AS s FROM ' . DB_PREFIX . 'parktitle WHERE kingdom_id = ?', [$this->w->kingdom]);
        $before = $snapshot();

        // a title a park holds cannot be removed
        $this->assertProblem($this->putTitles([$this->item($shire, 'Shire', 10)]), 409, 'conflict');
        // another kingdom's id, and the same id twice
        $this->assertProblem($this->putTitles([$this->item($shire, 'Shire', 10), $this->item($barony, 'Barony', 20), $this->item($foreign, 'Stolen', 1)]), 422, 'validation_failed');
        $this->assertProblem($this->putTitles([$this->item($shire, 'A', 10), $this->item($shire, 'B', 11), $this->item($barony, 'Barony', 20)]), 422, 'validation_failed');
        foreach ([$this->item(null, '', 1), $this->item(null, '   ', 1), $this->item(null, 'X', -1), $this->item(null, 'X', 1, 5, 1, 'day'), $this->item(null, 'X', 1, 5, 1, 'week', 0)] as $bad) {
            $this->assertProblem($this->putTitles([$this->item($shire, 'Shire', 10), $this->item($barony, 'Barony', 20), $bad]), 422, 'validation_failed');
        }
        $this->assertSame($before, $snapshot());
        $this->assertSame('Elsewhere', $this->w->row('SELECT title FROM ' . DB_PREFIX . 'parktitle WHERE parktitle_id = ?', [$foreign])['title']);
        // authority
        foreach ([$this->w->far, $this->w->stranger] as $actor) {
            $this->assertProblem($this->putTitles([$this->item($shire, 'Shire', 10), $this->item($barony, 'Barony', 20)], ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertProblem($this->putTitles([], [], 2147000000), 404, 'not_found');
        $this->assertSame($before, $snapshot());
    }

    public function testAnEmptyListRemovesEveryUnusedTitle(): void
    {
        $this->title($this->w->kingdom, 'Shire', 10);
        $r = $this->putTitles([]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
        $this->assertSame(0, $this->w->count('parktitle', 'kingdom_id = ?', [$this->w->kingdom]));
        $this->assertSame(0, $this->spy->flushes);
    }

    // recommendation visibility

    public function testRecommendationVisibility(): void
    {
        $put = fn (bool $public, array $opts = [], ?int $k = null) => $this->call('PUT', '/v2/kingdoms/' . ($k ?? $this->w->kingdom) . '/recommendation-visibility', ['body' => ['public' => $public]] + $opts + ['key' => self::ORG_KEY, 'actor' => $this->w->edit]);
        // no row yet: the domain adds it; then it updates the same row
        $r = $put(false);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame('"0"', $this->w->configuration($this->w->kingdom)['AwardRecsPublic']);
        $this->assertSame(204, $put(true)->status);
        $this->assertSame('"1"', $this->w->configuration($this->w->kingdom)['AwardRecsPublic']);
        $this->assertSame(1, $this->w->count('configuration', "type = 'Kingdom' AND id = ? AND `key` = 'AwardRecsPublic'", [$this->w->kingdom]));
        $this->assertSame(204, $put(true)->status, 'setting the value it already has succeeds');
        $this->assertSame(0, $this->spy->flushes);
        $this->assertNotSame([], $this->spy->deleted);

        foreach ([$this->w->far, $this->w->stranger, $this->w->member] as $actor) {
            $this->assertProblem($put(false, ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertSame('"1"', $this->w->configuration($this->w->kingdom)['AwardRecsPublic']);
        $this->assertSame([], $this->w->configuration($this->w->other), 'another kingdom is untouched');
        $this->assertProblem($put(false, [], 2147000000), 404, 'not_found');
        $bad = $this->call('PUT', "/v2/kingdoms/{$this->w->kingdom}/recommendation-visibility", ['body' => ['public' => 'no'], 'key' => self::ORG_KEY, 'actor' => $this->w->edit]);
        $this->assertProblem($bad, 422, 'validation_failed');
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
