<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../Support/KingdomsWriteFixture.php';

/**
 * The Kingdoms write routes through the real kernel and the compiled routes (run `php tools/api-spec/build.php`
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
        // a create officer may edit too, an admin needs the admin scope on the key to count as one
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

    // ---- configuration, park titles, recommendation visibility -----------------------------------------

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

    // ---- officer seats and the award catalogue ---------------------------------------------------------

    private function seat(string $role, int $kingdom, ?int $player, string $method = 'PUT', array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call($method, "/v2/officers/kingdom/$kingdom/$role", ($player === null ? [] : ['body' => ['player_id' => $player]]) + $opts + ['key' => self::ORG_KEY, 'actor' => $this->w->create]);
    }

    private function seatRow(int $kingdom, string $office): array
    {
        return $this->w->row('SELECT o.mundane_id, o.authorization_id, a.mundane_id AS auth_mundane, a.role AS auth_role FROM ' . DB_PREFIX . 'officer o LEFT JOIN ' . DB_PREFIX . 'authorization a ON a.authorization_id = o.authorization_id WHERE o.kingdom_id = ? AND o.park_id = 0 AND o.role = ?', [$kingdom, $office]);
    }

    public function testSeatsBoundary(): void
    {
        $this->assertBoundary('setOfficer@kingdom', ['org_type' => 'kingdom', 'org_id' => $this->w->kingdom, 'role' => 'monarch'], ['player_id' => $this->w->member]);
        $this->assertBoundary('vacateOfficer@kingdom', ['org_type' => 'kingdom', 'org_id' => $this->w->kingdom, 'role' => 'monarch']);
        $award = $this->award('Boundary Award');
        $this->assertBoundary('createKingdomAward', ['kingdom_id' => $this->w->kingdom], ['name' => 'B', 'award_id' => $this->awardDefinition()]);
        $this->assertBoundary('updateKingdomAward', ['kingdom_id' => $this->w->kingdom, 'kingdom_award_id' => $award], ['reign_limit' => 1]);
        $this->assertBoundary('deleteKingdomAward', ['kingdom_id' => $this->w->kingdom, 'kingdom_award_id' => $award]);
    }

    public function testSeatingMovesTheCreateGrantToTheNewHolder(): void
    {
        $before = $this->seatRow($this->w->kingdom, 'Monarch');
        $this->assertNotSame($this->w->member, (int) $before['mundane_id']);
        $r = $this->seat('monarch', $this->w->kingdom, $this->w->member);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Officer');
        $d = $this->json($r)['data'];
        $this->assertSame(['monarch', $this->w->member], [$d['role'], $d['player_id']]);
        $this->assertArrayHasKey('given_name', $d, 'a create officer holds the officer tier of the kingdom');
        $after = $this->seatRow($this->w->kingdom, 'Monarch');
        $this->assertSame([$this->w->member, $this->w->member, 'create'], [(int) $after['mundane_id'], (int) $after['auth_mundane'], $after['auth_role']]);
        $this->assertSame($before['authorization_id'], $after['authorization_id'], 'the same grant row moved');
        // the list GET shows the same officer
        $list = $this->json($this->call('GET', "/v2/officers/kingdom/{$this->w->kingdom}", ['key' => self::ORG_KEY, 'actor' => $this->w->create]))['data'];
        $this->assertContains($d, $list);
        // the seat is audited with the actor, and nothing flushed memcached
        $by = $this->w->row('SELECT by_whom_id FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Kingdom' AND entity_id = ? AND method_call = 'Kingdom::SetOfficer' ORDER BY danger_audit_id DESC LIMIT 1", [$this->w->kingdom]);
        $this->assertSame($this->w->create, (int) $by['by_whom_id']);
        $this->assertSame(0, $this->spy->flushes);
        // seating the holder again succeeds
        $this->assertSame(200, $this->seat('monarch', $this->w->kingdom, $this->w->member)->status);
        // a seat with no grant (Champion) is just a seat
        $r = $this->seat('champion', $this->w->kingdom, $this->w->member);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->w->member, (int) $this->seatRow($this->w->kingdom, 'Champion')['mundane_id']);
        $r = $this->seat('prime_minister', $this->w->kingdom, $this->w->member);
        $this->assertSame('prime_minister', $this->json($r)['data']['role']);
        $this->assertSame($this->w->member, (int) $this->seatRow($this->w->kingdom, 'Prime Minister')['auth_mundane']);
    }

    public function testSeatingRefusals(): void
    {
        $before = $this->seatRow($this->w->kingdom, 'Regent');
        $legend = $this->w->player($this->w->kingdom, ['is_legend' => 1]);
        $outsider = $this->w->player($this->w->other);
        foreach ([$legend, $outsider, 2147000000] as $player) {
            $r = $this->seat('regent', $this->w->kingdom, $player);
            $this->assertProblem($r, 422, 'validation_failed');
        }
        // an edit officer may not move a seat's create grant, nor may anyone from outside
        foreach ([$this->w->edit, $this->w->far, $this->w->stranger, $this->w->member] as $actor) {
            $this->assertProblem($this->seat('regent', $this->w->kingdom, $this->w->member, 'PUT', ['actor' => $actor]), 403, 'forbidden');
            $this->assertProblem($this->seat('regent', $this->w->kingdom, null, 'DELETE', ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertSame($before, $this->seatRow($this->w->kingdom, 'Regent'));
        $this->assertProblem($this->seat('regent', 2147000000, $this->w->member), 404, 'not_found');
        $r = $this->seat('king', $this->w->kingdom, $this->w->member);
        $this->assertContains($r->status, [404, 422], (string) $r->body);
        $this->assertSame($before, $this->seatRow($this->w->kingdom, 'Regent'));
        // the admin needs the admin scope for the grant to count
        $this->assertProblem($this->seat('regent', $this->w->kingdom, $this->w->member, 'PUT', ['actor' => $this->w->admin]), 403, 'insufficient_scope');
        $this->assertSame(200, $this->seat('regent', $this->w->kingdom, $this->w->member, 'PUT', ['actor' => $this->w->admin, 'key' => self::ADMIN_KEY])->status);
    }

    public function testVacatingASeat(): void
    {
        $this->assertSame(200, $this->seat('regent', $this->w->kingdom, $this->w->member)->status);
        $r = $this->seat('regent', $this->w->kingdom, null, 'DELETE');
        $this->assertSame(204, $r->status, (string) $r->body);
        $row = $this->seatRow($this->w->kingdom, 'Regent');
        $this->assertSame([0, 0], [(int) $row['mundane_id'], (int) $row['auth_mundane']]);
        $this->assertSame(204, $this->seat('regent', $this->w->kingdom, null, 'DELETE')->status, 'an empty seat stays empty');
        $this->assertSame(204, $this->seat('gmr', $this->w->kingdom, null, 'DELETE')->status);
        $this->assertProblem($this->seat('regent', 2147000000, null, 'DELETE'), 404, 'not_found');
        $this->assertSame(0, $this->spy->flushes);
        // the list no longer shows it
        $list = $this->json($this->call('GET', "/v2/officers/kingdom/{$this->w->kingdom}"))['data'];
        $this->assertNotContains('regent', array_column($list, 'role'));
    }

    // awards

    private function awardDefinition(): int
    {
        return (int) $this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . "award WHERE name = 'Order of the Rose' LIMIT 1")->fetchColumn();
    }

    private function award(string $name, ?int $kingdom = null): int
    {
        return $this->w->fx->insert('kingdomaward', ['kingdom_id' => $kingdom ?? $this->w->kingdom, 'award_id' => $this->awardDefinition(), 'name' => "{$this->w->tag} $name", 'reign_limit' => 3, 'month_limit' => 1, 'is_title' => 0, 'title_class' => 0]);
    }

    private function postAward(array $body, array $opts = [], ?int $kingdom = null): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', '/v2/kingdoms/' . ($kingdom ?? $this->w->kingdom) . '/awards', ['body' => $body] + $opts + ['key' => self::ORG_KEY, 'actor' => $this->w->create]);
    }

    public function testCreateAward(): void
    {
        $name = "{$this->w->tag} Order of Writes";
        $r = $this->postAward(['name' => "  $name  ", 'award_id' => $this->awardDefinition(), 'reign_limit' => 2, 'is_title' => true, 'title_class' => 15]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'KingdomAward');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/kingdoms/{$this->w->kingdom}/awards/{$d['kingdom_award_id']}", $this->header($r, 'Location'));
        $this->assertSame([$name, 2, 0, true, 15], [$d['name'], $d['reign_limit'], $d['month_limit'], $d['is_title'], $d['title_class']]);
        $row = $this->w->row('SELECT kingdom_id, award_id, name, reign_limit, is_title FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ?', [$d['kingdom_award_id']]);
        $this->assertSame([$this->w->kingdom, $this->awardDefinition(), $name, 2, 1], [(int) $row['kingdom_id'], (int) $row['award_id'], $row['name'], (int) $row['reign_limit'], (int) $row['is_title']]);
        // the catalogue GET lists exactly this object
        $list = $this->json($this->call('GET', "/v2/kingdoms/{$this->w->kingdom}/awards"))['data'];
        $this->assertContains($d, $list);
    }

    public function testCreateAwardRefusals(): void
    {
        $name = "{$this->w->tag} Dup";
        $this->award('Dup');
        $count = fn () => $this->w->count('kingdomaward', 'kingdom_id = ?', [$this->w->kingdom]);
        $before = $count();
        $def = $this->awardDefinition();
        $this->assertProblem($this->postAward(['name' => $name, 'award_id' => $def]), 409, 'conflict');
        $r = $this->postAward(['name' => 'No such award', 'award_id' => 2147000000]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.award_id', $this->json($r)['errors'][0]['field']);
        foreach ([['name' => ''], ['name' => '   '], ['reign_limit' => 128], ['month_limit' => -1], ['title_class' => 1001], ['is_title' => 'yes'], ['award_id' => 0]] as $bad) {
            $this->assertProblem($this->postAward($bad + ['name' => 'Valid Name', 'award_id' => $def]), 422, 'validation_failed');
        }
        foreach ([$this->w->edit, $this->w->far, $this->w->stranger, $this->w->member] as $actor) {
            $this->assertProblem($this->postAward(['name' => 'Denied', 'award_id' => $def], ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertProblem($this->postAward(['name' => 'Nowhere', 'award_id' => $def], [], 2147000000), 404, 'not_found');
        $this->assertSame($before, $count());
        $this->assertSame(0, $this->w->count('kingdomaward', 'name = ?', [$this->w->tag . ' Denied']));
    }

    public function testCreateAwardReplayWithTheSameKeyAddsOne(): void
    {
        $body = ['name' => "{$this->w->tag} Replayed", 'award_id' => $this->awardDefinition()];
        $headers = ['Idempotency-Key' => 'award-' . bin2hex(random_bytes(6))];
        $first = $this->postAward($body, ['headers' => $headers]);
        $this->assertSame(201, $first->status, (string) $first->body);
        $second = $this->postAward($body, ['headers' => $headers]);
        $this->assertSame(201, $second->status);
        $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data']['kingdom_award_id'], $this->json($second)['data']['kingdom_award_id']);
        $this->assertSame(1, $this->w->count('kingdomaward', 'kingdom_id = ? AND name = ?', [$this->w->kingdom, "{$this->w->tag} Replayed"]));
    }

    private function patchAward(int $kingdom, int $award, array $body, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('PATCH', "/v2/kingdoms/$kingdom/awards/$award", ['body' => $body] + $opts + ['key' => self::ORG_KEY, 'actor' => $this->w->create]);
    }

    public function testPatchAwardChangesOnlyWhatIsSent(): void
    {
        $id = $this->award('Patch Me');
        $r = $this->patchAward($this->w->kingdom, $id, ['reign_limit' => 5]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'KingdomAward');
        $d = $this->json($r)['data'];
        $this->assertSame(["{$this->w->tag} Patch Me", 5, 1], [$d['name'], $d['reign_limit'], $d['month_limit']], 'name and month_limit kept');
        $r = $this->patchAward($this->w->kingdom, $id, ['name' => "{$this->w->tag} Patched", 'is_title' => true, 'title_class' => 7, 'month_limit' => 0]);
        $d = $this->json($r)['data'];
        $this->assertSame(["{$this->w->tag} Patched", 5, 0, true, 7], [$d['name'], $d['reign_limit'], $d['month_limit'], $d['is_title'], $d['title_class']]);
        $this->assertSame($this->awardDefinition(), (int) $this->w->row('SELECT award_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ?', [$id])['award_id'], 'the definition never changes');
        $this->assertSame(200, $this->patchAward($this->w->kingdom, $id, [])->status, 'an empty body is a no-op');
        $this->assertSame(200, $this->patchAward($this->w->kingdom, $id, ['name' => "{$this->w->tag} Patched"])->status, 'its own name is not a conflict');
    }

    public function testPatchAwardRefusalsAndTenancy(): void
    {
        $mine = $this->award('Mine');
        $other = $this->award('Theirs');
        $foreign = $this->award('Foreign', $this->w->other);
        $snapshot = fn () => $this->w->row('SELECT SUM(reign_limit) AS r, GROUP_CONCAT(name ORDER BY kingdomaward_id) AS n FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id IN (?, ?, ?)', [$mine, $other, $foreign]);
        $before = $snapshot();
        $this->assertProblem($this->patchAward($this->w->kingdom, $mine, ['name' => "{$this->w->tag} Theirs"]), 409, 'conflict');
        $this->assertProblem($this->patchAward($this->w->kingdom, $mine, ['name' => '  ']), 422, 'validation_failed');
        $this->assertProblem($this->patchAward($this->w->kingdom, $mine, ['reign_limit' => 200]), 422, 'validation_failed');
        // an award of another kingdom under this kingdom's path is not found, whoever asks; so is the reverse
        $this->assertProblem($this->patchAward($this->w->kingdom, $foreign, ['reign_limit' => 9]), 404, 'not_found');
        $this->assertProblem($this->patchAward($this->w->other, $mine, ['reign_limit' => 9], ['actor' => $this->w->far]), 404, 'not_found');
        $this->assertProblem($this->patchAward($this->w->kingdom, 2147000000, ['reign_limit' => 9]), 404, 'not_found');
        foreach ([$this->w->edit, $this->w->far, $this->w->stranger] as $actor) {
            $this->assertProblem($this->patchAward($this->w->kingdom, $mine, ['reign_limit' => 9], ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertSame($before, $snapshot());
    }

    private function deleteAward(int $kingdom, int $award, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('DELETE', "/v2/kingdoms/$kingdom/awards/$award", $opts + ['key' => self::ORG_KEY, 'actor' => $this->w->create]);
    }

    public function testDeleteAwardAndTheInUseGuard(): void
    {
        $free = $this->award('Free');
        $r = $this->deleteAward($this->w->kingdom, $free);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame(0, $this->w->count('kingdomaward', 'kingdomaward_id = ?', [$free]));
        $by = $this->w->row('SELECT by_whom_id FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Kingdom' AND entity_id = ? AND method_call = 'Kingdom::RemoveAward' ORDER BY danger_audit_id DESC LIMIT 1", [$this->w->kingdom]);
        $this->assertSame($this->w->create, (int) $by['by_whom_id']);
        $this->assertProblem($this->deleteAward($this->w->kingdom, $free), 404, 'not_found');

        // one award per kind of reference: each blocks the delete and leaves the row
        $given = $this->award('Given');
        $this->w->fx->insert('awards', ['kingdomaward_id' => $given, 'mundane_id' => $this->w->member, 'kingdom_id' => $this->w->kingdom, 'award_id' => $this->awardDefinition()]);
        $recommended = $this->award('Recommended');
        $this->w->fx->insert('recommendations', ['kingdomaward_id' => $recommended, 'mundane_id' => $this->w->member, 'award_id' => $this->awardDefinition()]);
        $courted = $this->award('Courted');
        $this->w->fx->insert('court_award', ['kingdomaward_id' => $courted, 'mundane_id' => $this->w->member, 'award_id' => $this->awardDefinition()]);
        foreach ([$given, $recommended, $courted] as $id) {
            $r = $this->deleteAward($this->w->kingdom, $id);
            $this->assertProblem($r, 409, 'conflict');
            $this->assertSame(1, $this->w->count('kingdomaward', 'kingdomaward_id = ?', [$id]));
        }
    }

    public function testDeleteAwardTenancyAndAuthority(): void
    {
        $mine = $this->award('Keep');
        $foreign = $this->award('Foreign Keep', $this->w->other);
        $this->assertProblem($this->deleteAward($this->w->kingdom, $foreign), 404, 'not_found');
        $this->assertProblem($this->deleteAward($this->w->other, $mine, ['actor' => $this->w->far]), 404, 'not_found');
        foreach ([$this->w->edit, $this->w->far, $this->w->stranger, $this->w->member] as $actor) {
            $this->assertProblem($this->deleteAward($this->w->kingdom, $mine, ['actor' => $actor]), 403, 'forbidden');
        }
        $this->assertProblem($this->deleteAward($this->w->kingdom, $mine, ['actor' => $this->w->admin]), 403, 'insufficient_scope');
        $this->assertSame(2, $this->w->count('kingdomaward', 'kingdomaward_id IN (?, ?)', [$mine, $foreign]));
        $this->assertSame(204, $this->deleteAward($this->w->kingdom, $mine, ['actor' => $this->w->admin, 'key' => self::ADMIN_KEY])->status);
    }

    // ---- fix round 1 ---------------------------------------------------------------------------------------------

    public function testReparentingAKingdomThatHasPrincipalitiesIsRefused(): void
    {
        $x = $this->w->seedKingdom("{$this->w->tag} X");
        $y = $this->w->seedKingdom("{$this->w->tag} Y", $x);
        $r = $this->put($x, 'parent', ['parent_kingdom_id' => $this->w->kingdom]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.parent_kingdom_id', $this->json($r)['errors'][0]['field']);
        $parent = fn (int $id) => (int) $this->w->row('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?', [$id])['parent_kingdom_id'];
        $this->assertSame([0, $x], [$parent($x), $parent($y)]);
        // making it independent is still allowed
        $this->assertSame(200, $this->put($x, 'parent', ['parent_kingdom_id' => null])->status);
    }

    public function testParentOfficersAndPrincipalityOfficers(): void
    {
        $pr = $this->w->seedKingdom("{$this->w->tag} Prinz", $this->w->kingdom);
        $prOfficer = $this->w->player($pr);
        $this->w->grant($prOfficer, $pr, 'create');
        // a principality's officer has no authority over the parent
        $this->assertProblem($this->patchConfig(['DuesAmount' => 3], ['actor' => $prOfficer]), 403, 'forbidden');
        $this->assertProblem($this->seat('monarch', $this->w->kingdom, $this->w->member, 'PUT', ['actor' => $prOfficer]), 403, 'forbidden');
        $this->assertProblem($this->put($pr, 'parent', ['parent_kingdom_id' => null], ['actor' => $prOfficer]), 403, 'forbidden');
        // a member of a principality may hold the parent kingdom's office, but not the other way round
        $this->assertSame(200, $this->seat('gmr', $this->w->kingdom, $prOfficer)->status);
        $this->assertProblem($this->seat('gmr', $pr, $this->w->member), 422, 'validation_failed');
        // the parent's officers: the domain's cascade decides, and the route says what it did
        $r = $this->patchConfig(['DuesAmount' => 3], ['actor' => $this->w->edit], $pr);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(0, $this->spy->flushes);
    }

    public function testTheLadderFlagIsTheEffectiveOne(): void
    {
        $def = (int) $this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . 'award WHERE is_ladder = 0 ORDER BY award_id LIMIT 1')->fetchColumn();
        $mk = fn (string $n, int $ladder) => $this->w->fx->insert('kingdomaward', ['kingdom_id' => $this->w->kingdom, 'award_id' => $def, 'name' => "{$this->w->tag} $n", 'reign_limit' => 1, 'month_limit' => 0, 'is_title' => 0, 'title_class' => 0, 'is_ladder' => $ladder]);
        $own = $mk('Own Ladder', 1);
        $plain = $mk('Plain', 0);
        $ladders = array_column($this->json($this->call('GET', "/v2/kingdoms/{$this->w->kingdom}/awards", ['query' => ['is_ladder' => 'true']]))['data'], 'kingdom_award_id');
        $this->assertContains($own, $ladders, 'ka.is_ladder = 1 makes a ladder');
        $this->assertNotContains($plain, $ladders);
        $this->assertTrue($this->json($this->patchAward($this->w->kingdom, $own, ['reign_limit' => 4]))['data']['is_ladder'], 'the write read-back agrees');
        $this->assertFalse($this->json($this->patchAward($this->w->kingdom, $plain, ['reign_limit' => 4]))['data']['is_ladder']);
    }

    public function testABlankConfigurationKindReadsAsNull(): void
    {
        $this->w->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $this->w->kingdom, 'key' => 'DuesAmount', 'value' => '"10"', 'var_type' => '', 'user_setting' => 1, 'allowed_values' => 'null']);
        $r = $this->call('GET', "/v2/kingdoms/{$this->w->kingdom}/configuration", ['key' => self::ORG_KEY, 'actor' => $this->w->edit]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNull($this->json($r)['data'][0]['value_type']);
        $this->assertMatchesSchema($r, 'KingdomConfiguration');
    }

    public function testPatchNeverPassesKingdomConfigurationToTheDomain(): void
    {
        // the spy is a real Memcached subclass, so the domain's `instanceof Memcached` flush branch would count here
        $this->cfgRow($this->w->kingdom, 'DuesAmount', '"10"');
        $this->assertSame(200, $this->patch($this->w->kingdom, ['description' => 'x'])->status);
        $this->assertSame(200, $this->patchConfig(['DuesAmount' => 11])->status);
        $this->assertSame(0, $this->spy->flushes);
    }

    /** Replaces the Memcached client behind Ghettocache with one that counts flushes and remembers busted keys. */
    private function spyMemcache(): object
    {
        $spy = new class () extends \Memcached {
            public int $flushes = 0;
            /** @var list<string> */
            public array $deleted = [];
            public function addServer(string $host, int $port, int $weight = 0): bool
            {
                return true;
            }
            public function get(string $key, ?callable $cache_cb = null, int $get_flags = 0): mixed
            {
                return false;
            }
            public function set(string $key, mixed $value, int $expiration = 0): bool
            {
                return true;
            }
            public function delete(string $key, int $time = 0): bool
            {
                $this->deleted[] = $key;
                return true;
            }
            public function flush(int $delay = 0): bool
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
