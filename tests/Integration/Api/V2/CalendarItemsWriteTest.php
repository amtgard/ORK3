<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/CalendarWriteFixture.php';

/**
 * W-13 (calendar item writes). Run `php tools/api-spec/build.php` first: assertBoundary reads the built spec.
 *
 * World: CalendarWriteFixture (a kingdom with two parks, a park officer, a kingdom officer, a stranger, a far officer, an
 * admin, three seeded items). Every count is scoped to the fixture's own park and kingdom ids.
 */
final class CalendarItemsWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['events:write']];

    private ApiFactsFixture $fx;
    private CalendarWriteFixture $w;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->w = new CalendarWriteFixture($this->fx, $this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w, $this->fx);
        }
        parent::tearDown();
    }

    private function parkBody(array $over = []): array
    {
        return $over + ['park_id' => $this->w->park, 'name' => $this->w->tag . ' Armor Inspection', 'start' => '2030-05-06T10:00:00', 'end' => '2030-05-06T12:30:00'];
    }

    private function post(array $body, ?int $actor, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', '/v2/calendar-items', ['key' => $opts['key'] ?? self::KEY, 'body' => $body] + ($actor !== null ? ['actor' => $actor] : []) + ($opts['headers'] ?? []));
    }

    private function patch(int $id, array $body, ?int $actor, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('PATCH', "/v2/calendar-items/$id", ['key' => $key, 'body' => $body] + ($actor !== null ? ['actor' => $actor] : []));
    }

    private function row(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'calendar_item WHERE calendar_item_id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('createCalendarItem', [], $this->parkBody());
        $this->assertBoundary('updateCalendarItem', ['calendar_item_id' => $this->w->parkItem], ['name' => 'x']);
        $this->assertBoundary('deleteCalendarItem', ['calendar_item_id' => $this->w->parkItem]);
    }

    // ---- POST -------------------------------------------------------------------------------------------------------

    public function testParkOfficerCreatesAParkItemWithItsKingdomDerived(): void
    {
        $w = $this->w;
        $r = $this->post($this->parkBody(['description' => 'Bring kit', 'color' => '#AABBCC', 'is_officer_only' => true]), $w->parkOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CalendarItem');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/calendar-items/{$d['calendar_item_id']}", $this->header($r, 'Location'));
        $this->assertSame($w->park, $d['park_id']);
        $this->assertSame($w->kingdom, $d['kingdom_id'], 'the kingdom is derived from the park');
        $this->assertSame('2030-05-06T10:00:00', $d['start']);
        $this->assertSame('2030-05-06T12:30:00', $d['end']);
        $this->assertSame('#aabbcc', $d['color']);
        $this->assertSame('Bring kit', $d['description']);
        $this->assertFalse($d['all_day']);
        // The creator holds create authority over the park: the officer tier (the visibility flags) is presented.
        $this->assertTrue($d['is_officer_only']);
        $this->assertFalse($d['is_locals_only']);
        $row = $this->row($d['calendar_item_id']);
        $this->assertSame((string) $w->parkOfficer, (string) $row['created_by']);
        $this->assertSame((string) $w->park, (string) $row['park_id']);
        $this->assertSame((string) $w->kingdom, (string) $row['kingdom_id']);
        // The same body as the GET shows (an officer-only item is hidden from its manager's GET unless seated as an officer, so use a plain one).
        $plain = $this->json($this->post($this->parkBody(['name' => "{$w->tag} Plain"]), $w->parkOfficer))['data'];
        $get = $this->call('GET', "/v2/calendar-items/{$plain['calendar_item_id']}", ['key' => self::KEY, 'actor' => $w->parkOfficer]);
        $this->assertSame($plain, $this->json($get)['data']);
    }

    public function testKingdomOfficerCreatesAKingdomItemAndAllDayPinsTheTimes(): void
    {
        $w = $this->w;
        $r = $this->post(['kingdom_id' => $w->kingdom, 'name' => "{$w->tag} Crown", 'start' => '2030-06-01T15:00:00', 'end' => '2030-06-03T09:00:00', 'all_day' => true], $w->kingdomOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertNull($d['park_id']);
        $this->assertSame($w->kingdom, $d['kingdom_id']);
        $this->assertTrue($d['all_day']);
        $this->assertSame('2030-06-01T00:00:00', $d['start']);
        $this->assertSame('2030-06-03T23:59:59', $d['end']);
        $this->assertSame('#64748b', $d['color'], 'the default colour');
        // A kingdom officer may also create at a park of their kingdom.
        $this->assertSame(201, $this->post($this->parkBody(['park_id' => $w->park2]), $w->kingdomOfficer)->status);
    }

    public function testEndDefaultsToStart(): void
    {
        $r = $this->post(['park_id' => $this->w->park, 'name' => "{$this->w->tag} Single", 'start' => '2030-05-06T10:00'], $this->w->parkOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame('2030-05-06T10:00:00', $d['start']);
        $this->assertSame('2030-05-06T10:00:00', $d['end']);
    }

    public function testCrossTenantAndUnauthorizedCallersChangeNothing(): void
    {
        $w = $this->w;
        $before = count($w->items());
        $this->assertProblem($this->post($this->parkBody(), $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->post($this->parkBody(), $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->post($this->parkBody(['park_id' => $w->park2]), $w->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->post(['kingdom_id' => $w->kingdom, 'name' => 'n', 'start' => '2030-05-06T10:00:00'], $w->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->post($this->parkBody(['park_id' => 2147000000]), $w->parkOfficer), 404, 'not_found');
        $this->assertSame($before, count($w->items()));
    }

    public function testBothScopesIsA422AndNoScopeAt404(): void
    {
        $w = $this->w;
        $before = count($w->items());
        // park_id wins the policy (the park officer is allowed); the kingdom is then refused by the handler.
        $r = $this->post($this->parkBody(['kingdom_id' => $w->kingdom]), $w->parkOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.kingdom_id', array_column($this->json($r)['errors'], 'field'));
        // Even a kingdom other than the park's own (the domain would trust it): refused, nothing filed.
        $this->assertProblem($this->post($this->parkBody(['kingdom_id' => $w->farKingdom]), $w->parkOfficer), 422, 'validation_failed');
        // No scope at all: the policy has nothing to authorise (404, as POST /attendance).
        $none = $this->parkBody();
        unset($none['park_id']);
        $this->assertProblem($this->post($none, $w->parkOfficer), 404, 'not_found');
        $this->assertSame($before, count($w->items()));
    }

    public function testValidation(): void
    {
        $w = $this->w;
        $before = count($w->items());
        foreach ([
            ['name' => ''], ['name' => '   '], ['name' => str_repeat('a', 121)], ['color' => 'red'], ['color' => '#12345'], ['color' => '#12345g'],
            ['start' => '2030-13-01T10:00:00'], ['start' => '2030-05-06'], ['end' => 'soon'], ['all_day' => 'yes'], ['is_locals_only' => 1],
            ['zz_not_a_property' => 1], ['park_id' => 0],
        ] as $over) {
            $this->assertProblem($this->post($this->parkBody($over), $w->parkOfficer), 422, 'validation_failed');
        }
        $missing = $this->parkBody();
        unset($missing['name']);
        $this->assertProblem($this->post($missing, $w->parkOfficer), 422, 'validation_failed');
        // An end before the start is refused, not clamped.
        $r = $this->post($this->parkBody(['end' => '2030-05-06T09:00:00']), $w->parkOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame($before, count($w->items()));
    }

    public function testIdempotencyIsOptionalAndAReplayCreatesOneItem(): void
    {
        $w = $this->w;
        // Without a key the request is accepted.
        $this->assertSame(201, $this->post($this->parkBody(['name' => "{$w->tag} NoKey"]), $w->parkOfficer)->status);
        $name = "{$w->tag} Replay";
        $idem = 'w13-replay-' . bin2hex(random_bytes(8));
        $opts = ['headers' => ['headers' => ['Idempotency-Key' => $idem]]];
        try {
            $first = $this->post($this->parkBody(['name' => $name]), $w->parkOfficer, $opts);
            $second = $this->post($this->parkBody(['name' => $name]), $w->parkOfficer, $opts);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame(201, $second->status);
            $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
            $this->assertSame($this->json($first)['data']['calendar_item_id'], $this->json($second)['data']['calendar_item_id']);
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'calendar_item WHERE park_id = ? AND name = ?');
            $count->execute([$w->park, $name]);
            $this->assertSame(1, (int) $count->fetchColumn());
            $other = $this->post($this->parkBody(['name' => $name . ' other']), $w->parkOfficer, $opts);
            $this->assertProblem($other, 422, 'idempotency_key_reuse');
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    // ---- PATCH ------------------------------------------------------------------------------------------------------

    public function testPatchMergesOnlyTheSentKeys(): void
    {
        $w = $this->w;
        $before = $this->row($w->parkItem);
        $r = $this->patch($w->parkItem, ['name' => "{$w->tag} Renamed"], $w->parkOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CalendarItem');
        $d = $this->json($r)['data'];
        $this->assertSame("{$w->tag} Renamed", $d['name']);
        $this->assertSame('About it', $d['description']);
        $this->assertSame('#336699', $d['color']);
        $this->assertSame('2030-03-04T10:00:00', $d['start']);
        $this->assertSame('2030-03-04T12:00:00', $d['end']);
        $this->assertSame($w->park, $d['park_id']);
        $row = $this->row($w->parkItem);
        $this->assertSame($before['event_start'], $row['event_start']);
        $this->assertSame((string) $w->kingdom, (string) $row['kingdom_id']);
        // A second patch of other keys keeps the first one.
        $r = $this->patch($w->parkItem, ['color' => '#FF0000', 'is_locals_only' => true, 'description' => null], $w->parkOfficer);
        $d = $this->json($r)['data'];
        $this->assertSame("{$w->tag} Renamed", $d['name']);
        $this->assertSame('#ff0000', $d['color']);
        $this->assertTrue($d['is_locals_only']);
        $this->assertNull($d['description'], 'null clears the description');
        $this->assertFalse($d['is_officer_only']);
    }

    public function testPatchDatesMergeAndTheMergedEndMustNotPrecedeTheStart(): void
    {
        $w = $this->w;
        $r = $this->patch($w->parkItem, ['start' => '2030-03-04T11:00:00'], $w->parkOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('2030-03-04T12:00:00', $this->json($r)['data']['end']);
        $r = $this->patch($w->parkItem, ['start' => '2030-03-04T13:00:00'], $w->parkOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('2030-03-04 11:00:00', $this->row($w->parkItem)['event_start'], 'nothing changed');
        $r = $this->patch($w->parkItem, ['all_day' => true], $w->parkOfficer);
        $d = $this->json($r)['data'];
        $this->assertSame('2030-03-04T00:00:00', $d['start']);
        $this->assertSame('2030-03-04T23:59:59', $d['end']);
        $this->assertProblem($this->patch($w->parkItem, [], $w->parkOfficer), 422, 'validation_failed');
        $this->assertProblem($this->patch($w->parkItem, ['color' => 'blue'], $w->parkOfficer), 422, 'validation_failed');
        $this->assertProblem($this->patch($w->parkItem, ['park_id' => $w->park2], $w->parkOfficer), 422, 'validation_failed');
    }

    public function testRefusedCallersChangeNothingOnTheRowRoutes(): void
    {
        $w = $this->w;
        $before = $w->items();
        foreach ([$w->stranger, $w->farOfficer] as $actor) {
            $this->assertProblem($this->patch($w->parkItem, ['name' => 'hijack'], $actor), 403, 'forbidden');
            $this->assertProblem($this->call('DELETE', "/v2/calendar-items/{$w->parkItem}", ['key' => self::KEY, 'actor' => $actor]), 403, 'forbidden');
        }
        // A park officer has no authority over a kingdom item or another kingdom's item.
        $this->assertProblem($this->patch($w->kingdomItem, ['name' => 'hijack'], $w->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->patch($w->farItem, ['name' => 'hijack'], $w->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->call('DELETE', "/v2/calendar-items/{$w->farItem}", ['key' => self::KEY, 'actor' => $w->kingdomOfficer]), 403, 'forbidden');
        $this->assertProblem($this->patch(2147000000, ['name' => 'x'], $w->parkOfficer), 404, 'not_found');
        $this->assertSame($before, $w->items());
    }

    // ---- DELETE -----------------------------------------------------------------------------------------------------

    public function testDeleteRemovesTheItemAndASecondDeleteIs404(): void
    {
        $w = $this->w;
        $r = $this->call('DELETE', "/v2/calendar-items/{$w->kingdomItem}", ['key' => self::KEY, 'actor' => $w->kingdomOfficer]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertNull($this->row($w->kingdomItem));
        $this->assertNotNull($this->row($w->parkItem));
        $this->assertProblem($this->call('DELETE', "/v2/calendar-items/{$w->kingdomItem}", ['key' => self::KEY, 'actor' => $w->kingdomOfficer]), 404, 'not_found');
        // A kingdom officer may delete a park item of the kingdom; the park officer may delete it too.
        $this->assertSame(204, $this->call('DELETE', "/v2/calendar-items/{$w->parkItem}", ['key' => self::KEY, 'actor' => $w->parkOfficer])->status);
    }

    // ---- keys -------------------------------------------------------------------------------------------------------

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->parkOfficer];
        $r = $this->post($this->parkBody(), null, ['key' => $key]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->json($r)['data']['calendar_item_id'];
        $this->assertSame((string) $w->parkOfficer, (string) $this->row($id)['created_by']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->parkOfficer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createCalendarItem', $audit[0]['operation']);
        // The same key patches and deletes as the owner; a far owner is refused.
        $this->assertSame(200, $this->call('PATCH', "/v2/calendar-items/$id", ['key' => $key, 'body' => ['name' => "{$w->tag} Acting"]])->status);
        $far = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer];
        $this->assertProblem($this->call('DELETE', "/v2/calendar-items/$id", ['key' => $far]), 403, 'forbidden');
        $this->assertSame(204, $this->call('DELETE', "/v2/calendar-items/$id", ['key' => $key])->status);
    }

    public function testAnAdminWithoutAGrantOverTheScopeNeedsTheAdminWriteScope(): void
    {
        $w = $this->w;
        $before = count($w->items());
        $this->assertProblem($this->post($this->parkBody(), $w->admin), 403, 'insufficient_scope');
        $this->assertSame($before, count($w->items()));
        $ok = $this->post($this->parkBody(), $w->admin, ['key' => ['key_type' => 'secret', 'scopes' => ['events:write', 'admin:write'], 'owner_mundane_id' => $w->admin]]);
        $this->assertSame(201, $ok->status, (string) $ok->body);
    }
}
