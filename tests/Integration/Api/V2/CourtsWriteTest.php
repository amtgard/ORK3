<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W16CourtsWriteFixture.php';

/**
 * W-16.1 (court writes: create, update, status, mode, printed). Run `php tools/api-spec/build.php` first: assertBoundary
 * reads the built spec.
 *
 * World: W16CourtsWriteFixture. Every count and snapshot is scoped to the fixture's own kingdoms.
 */
final class CourtsWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['courts:write']];

    private ApiFactsFixture $fx;
    private W16CourtsWriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->w = new W16CourtsWriteFixture($this->fx, $this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w, $this->fx);
        }
        parent::tearDown();
    }

    private function send(string $method, string $path, ?int $actor, ?array $body = null, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call($method, $path, ['key' => $opts['key'] ?? self::KEY]
            + ($body !== null ? ['body' => $body] : []) + ($actor !== null ? ['actor' => $actor] : []) + ($opts['headers'] ?? []));
    }

    private function kingdomBody(array $over = []): array
    {
        return $over + ['kingdom_id' => $this->w->kingdom, 'name' => $this->w->tag . ' Midreign'];
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $this->assertBoundary('createCourt', [], $this->kingdomBody());
        $this->assertBoundary('updateCourt', ['court_id' => $w->court], ['name' => 'x']);
        $this->assertBoundary('setCourtStatus', ['court_id' => $w->court], ['status' => 'draft']);
        $this->assertBoundary('setCourtMode', ['court_id' => $w->court], ['mode' => 'run']);
        $this->assertBoundary('markCourtPrinted', ['court_id' => $w->court]);
    }

    // ---- POST /courts -----------------------------------------------------------------------------------------------

    public function testKingdomOfficerCreatesADraftCourtAttributedToThem(): void
    {
        $w = $this->w;
        $r = $this->send('POST', '/v2/courts', $w->officer, $this->kingdomBody(['court_date' => '2030-06-01', 'occurrence_id' => $w->occ]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Court');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/courts/{$d['court_id']}", $this->header($r, 'Location'));
        $this->assertSame($w->kingdom, $d['kingdom_id']);
        $this->assertNull($d['park_id']);
        $this->assertSame('draft', $d['status']);
        $this->assertSame('run', $d['mode']);
        $this->assertSame('2030-06-01', $d['court_date']);
        $this->assertSame($w->occ, $d['occurrence_id']);
        $this->assertSame($w->officer, $d['created_by_id']);
        $this->assertSame([], $d['lines']);
        $this->assertSame([], $d['notes']);
        $row = $w->courtRow($d['court_id']);
        $this->assertSame((string) $w->officer, (string) $row['created_by']);
        // The same body as GET /courts/{id}.
        $get = $this->send('GET', "/v2/courts/{$d['court_id']}", $w->officer, null, ['key' => ['key_type' => 'secret', 'scopes' => ['courts:read']]]);
        $this->assertSame($d, $this->json($get)['data']);
    }

    public function testParkOfficerCreatesAParkCourtWithItsKingdomDerivedAndAPlanMode(): void
    {
        $w = $this->w;
        $r = $this->send('POST', '/v2/courts', $w->parkOfficer, ['park_id' => $w->park, 'name' => "{$w->tag} Park Court", 'mode' => 'plan']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame($w->park, $d['park_id']);
        $this->assertSame($w->kingdom, $d['kingdom_id'], 'the kingdom is derived from the park');
        $this->assertSame('plan', $d['mode']);
        $this->assertNull($d['court_date']);
    }

    public function testBothScopesIsA422AndNoScopeIs404(): void
    {
        $w = $this->w;
        $before = $w->courtIds();
        $r = $this->send('POST', '/v2/courts', $w->officer, $this->kingdomBody(['park_id' => $w->park]));
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.kingdom_id', array_column($this->json($r)['errors'], 'field'));
        $this->assertProblem($this->send('POST', '/v2/courts', $w->officer, ['name' => 'No scope']), 404, 'not_found');
        $this->assertSame($before, $w->courtIds());
    }

    public function testCrossTenantAndUnauthorizedCallersChangeNothing(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $beforeIds = $w->courtIds();
        $this->assertProblem($this->send('POST', '/v2/courts', $w->stranger, $this->kingdomBody()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', '/v2/courts', $w->farOfficer, $this->kingdomBody()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', '/v2/courts', $w->parkOfficer, $this->kingdomBody()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', '/v2/courts', $w->officer, ['park_id' => 2147000000, 'name' => 'x']), 404, 'not_found');
        $this->assertSame($beforeIds, $w->courtIds());
        $this->assertSame($before, $w->snapshot());
    }

    public function testValidationAndTheOccurrenceMustBelongToTheKingdom(): void
    {
        $w = $this->w;
        $before = $w->courtIds();
        foreach ([
            ['name' => ''], ['name' => '   '], ['name' => str_repeat('a', 101)], ['court_date' => '2030-02-30'], ['court_date' => 'soon'],
            ['mode' => 'sprint'], ['occurrence_id' => 0], ['status' => 'complete'],
        ] as $over) {
            $this->assertProblem($this->send('POST', '/v2/courts', $w->officer, $this->kingdomBody($over)), 422, 'validation_failed');
        }
        $r = $this->send('POST', '/v2/courts', $w->officer, $this->kingdomBody(['occurrence_id' => $w->farOcc]));
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.occurrence_id', array_column($this->json($r)['errors'], 'field'));
        $this->assertProblem($this->send('POST', '/v2/courts', $w->officer, $this->kingdomBody(['occurrence_id' => 2147000000])), 422, 'validation_failed');
        $this->assertSame($before, $w->courtIds());
    }

    public function testIdempotencyIsOptionalAndAReplayCreatesOneCourt(): void
    {
        $w = $this->w;
        $this->assertSame(201, $this->send('POST', '/v2/courts', $w->officer, $this->kingdomBody(['name' => "{$w->tag} NoKey"]))->status);
        $name = "{$w->tag} Replay";
        $idem = 'w16-court-' . bin2hex(random_bytes(8));
        $opts = ['headers' => ['headers' => ['Idempotency-Key' => $idem]]];
        try {
            $first = $this->send('POST', '/v2/courts', $w->officer, $this->kingdomBody(['name' => $name]), $opts);
            $second = $this->send('POST', '/v2/courts', $w->officer, $this->kingdomBody(['name' => $name]), $opts);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame(201, $second->status);
            $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
            $this->assertSame($this->json($first)['data']['court_id'], $this->json($second)['data']['court_id']);
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'court WHERE kingdom_id = ? AND name = ?');
            $count->execute([$w->kingdom, $name]);
            $this->assertSame(1, (int) $count->fetchColumn());
            $this->assertProblem($this->send('POST', '/v2/courts', $w->officer, $this->kingdomBody(['name' => $name . ' other']), $opts), 422, 'idempotency_key_reuse');
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    // ---- PATCH /courts/{id} -----------------------------------------------------------------------------------------

    public function testPatchChangesOnlyTheSentKeysAndNullClears(): void
    {
        $w = $this->w;
        $r = $this->send('PATCH', "/v2/courts/{$w->court}", $w->officer, ['name' => "{$w->tag} Renamed", 'recorder_id' => $w->recorder, 'occurrence_id' => $w->occ]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Court');
        $d = $this->json($r)['data'];
        $this->assertSame("{$w->tag} Renamed", $d['name']);
        $this->assertSame($w->recorder, $d['recorder_id']);
        $this->assertSame($w->occ, $d['occurrence_id']);
        $this->assertSame('2030-05-06', $d['court_date'], 'an unsent key is left alone');
        $this->assertSame('published', $d['status']);
        $this->assertSame('plan', $d['mode']);
        $r = $this->send('PATCH', "/v2/courts/{$w->court}", $w->officer, ['court_date' => null, 'occurrence_id' => null, 'recorder_id' => null]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertNull($d['court_date']);
        $this->assertNull($d['occurrence_id']);
        $this->assertNull($d['recorder_id']);
        $this->assertSame("{$w->tag} Renamed", $d['name']);
        // A save that changes nothing is still a success.
        $this->assertSame(200, $this->send('PATCH', "/v2/courts/{$w->court}", $w->officer, ['name' => "{$w->tag} Renamed"])->status);
    }

    public function testPatchRefusesARecorderWhoCannotManageTheCourtALegendAndAForeignOccurrence(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        foreach ([['recorder_id' => $w->recipient], ['recorder_id' => $w->farOfficer], ['recorder_id' => $w->legend], ['recorder_id' => 2147000000], ['occurrence_id' => $w->farOcc], ['court_date' => '2030-02-30'], ['name' => '  '], []] as $body) {
            $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->court}", $w->officer, $body), 422, 'validation_failed');
        }
        $this->assertSame($before, $w->snapshot());
    }

    public function testPatchCannotReachStatusModeOrPrintedAndRefusesACompleteCourt(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        foreach (['status' => 'draft', 'mode' => 'run', 'last_printed_at' => '2030-01-01T00:00:00', 'kingdom_id' => $w->farKingdom, 'park_id' => $w->park, 'created_by_id' => $w->officer] as $k => $v) {
            $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->court}", $w->officer, [$k => $v]), 422, 'validation_failed');
        }
        $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->done}", $w->officer, ['name' => 'Reopened']), 409, 'conflict');
        $this->assertSame($before, $w->snapshot());
    }

    public function testPatchCrossTenantAndUnknownCourt(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->court}", $w->stranger, ['name' => 'Hijack']), 403, 'forbidden');
        $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->court}", $w->farOfficer, ['name' => 'Hijack']), 403, 'forbidden');
        $this->assertProblem($this->send('PATCH', "/v2/courts/{$w->far}", $w->officer, ['name' => 'Hijack']), 403, 'forbidden');
        $this->assertProblem($this->send('PATCH', '/v2/courts/2147000000', $w->officer, ['name' => 'Hijack']), 404, 'not_found');
        $this->assertSame($before, $w->snapshot());
    }

    // ---- PUT /status ------------------------------------------------------------------------------------------------

    public function testPublishingSetsTheModeTheDefaultRecorderAndTheGiverSnapshot(): void
    {
        $w = $this->w;
        $r = $this->send('PUT', "/v2/courts/{$w->draft}/status", $w->officer, ['status' => 'published', 'mode' => 'plan']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Court');
        $d = $this->json($r)['data'];
        $this->assertSame('published', $d['status']);
        $this->assertSame('plan', $d['mode']);
        $this->assertSame($w->officer, $d['recorder_id'], 'with no Prime Minister seated the publisher records');
        // A court returned to draft and published again keeps its recorder; the mode stays unless one is sent.
        $this->assertSame('draft', $this->json($this->send('PUT', "/v2/courts/{$w->draft}/status", $w->recorder, ['status' => 'draft']))['data']['status']);
        $d = $this->json($this->send('PUT', "/v2/courts/{$w->draft}/status", $w->recorder, ['status' => 'published']))['data'];
        $this->assertSame($w->officer, $d['recorder_id']);
        $this->assertSame('plan', $d['mode']);
    }

    public function testPublishKeepsTheCurrentModeUnlessOneIsSent(): void
    {
        $w = $this->w; // $w->court is published in plan mode
        $this->assertSame('plan', $this->json($this->send('PUT', "/v2/courts/{$w->court}/status", $w->officer, ['status' => 'published']))['data']['mode']);
        $this->assertSame('run', $this->json($this->send('PUT', "/v2/courts/{$w->court}/status", $w->officer, ['status' => 'published', 'mode' => 'run']))['data']['mode']);
        $this->assertSame('run', $w->courtRow($w->court)['mode']);
    }

    public function testALegendDefaultRecorderFallsBackToTheActorAndNoRecorderMeansNoPublish(): void
    {
        $w = $this->w;
        $this->fx->insert('officer', ['kingdom_id' => $w->kingdom, 'park_id' => 0, 'mundane_id' => $w->legend, 'role' => 'Prime Minister', 'authorization_id' => 0]);
        $r = $this->send('PUT', "/v2/courts/{$w->draft}/status", $w->officer, ['status' => 'published']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($w->officer, $this->json($r)['data']['recorder_id']);
        // A Legend cannot sign in, so the wrapper is called directly: neither the default recorder nor the actor can record, the court stays a draft.
        $legendDraft = $w->makeCourt($w->kingdom, ['name' => "{$w->tag} Legend Draft", 'status' => 'draft']);
        $res = (new ApiDataCourts())->set_status($w->legend, $legendDraft, 'published', null);
        $this->assertSame(3, $res['Status']);
        $row = $w->courtRow($legendDraft);
        $this->assertSame('draft', $row['status']);
        $this->assertNull($row['recorder_mundane_id']);
    }

    public function testStatusRefusesCompleteAndAnUnknownValueAndNeverReopensACompleteCourt(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->court}/status", $w->officer, ['status' => 'complete']), 422, 'validation_failed');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->court}/status", $w->officer, ['status' => 'archived']), 422, 'validation_failed');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->court}/status", $w->officer, []), 422, 'validation_failed');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->done}/status", $w->officer, ['status' => 'draft']), 409, 'conflict');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->done}/status", $w->officer, ['status' => 'published']), 409, 'conflict');
        $this->assertSame($before, $w->snapshot());
    }

    public function testStatusCrossTenant(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->draft}/status", $w->stranger, ['status' => 'published']), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->far}/status", $w->officer, ['status' => 'draft']), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', '/v2/courts/2147000000/status', $w->officer, ['status' => 'draft']), 404, 'not_found');
        $this->assertSame($before, $w->snapshot());
    }

    // ---- PUT /mode and POST /printed --------------------------------------------------------------------------------

    public function testModeIsSetAndRefusedOnACompleteCourt(): void
    {
        $w = $this->w;
        $r = $this->send('PUT', "/v2/courts/{$w->court}/mode", $w->officer, ['mode' => 'run']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('run', $this->json($r)['data']['mode']);
        $this->assertSame('run', $w->courtRow($w->court)['mode']);
        $before = $w->snapshot();
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->court}/mode", $w->officer, ['mode' => 'sprint']), 422, 'validation_failed');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->done}/mode", $w->officer, ['mode' => 'plan']), 409, 'conflict');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->court}/mode", $w->stranger, ['mode' => 'plan']), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->far}/mode", $w->officer, ['mode' => 'plan']), 403, 'forbidden');
        $this->assertSame($before, $w->snapshot());
    }

    public function testPrintedStampsTheCourtAndIsRefusedOnACompleteCourt(): void
    {
        $w = $this->w;
        $r = $this->send('POST', "/v2/courts/{$w->court}/printed", $w->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertNotNull($d['last_printed_at']);
        $this->assertSame(2, $d['last_printed_award_count']);
        $this->assertNotNull($w->courtRow($w->court)['last_printed_at']);
        $before = $w->snapshot();
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->done}/printed", $w->officer), 409, 'conflict');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->draft}/printed", $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->far}/printed", $w->officer), 403, 'forbidden');
        $this->assertProblem($this->send('POST', '/v2/courts/2147000000/printed', $w->officer), 404, 'not_found');
        $this->assertSame($before, $w->snapshot());
    }

    // ---- keys -------------------------------------------------------------------------------------------------------

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->officer];
        $r = $this->send('POST', '/v2/courts', null, $this->kingdomBody(['name' => "{$w->tag} Acting"]), ['key' => $key]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->json($r)['data']['court_id'];
        $this->assertSame((string) $w->officer, (string) $w->courtRow($id)['created_by']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->officer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createCourt', $audit[0]['operation']);
        // The same key publishes as the owner; a far owner is refused.
        $this->assertSame(200, $this->send('PUT', "/v2/courts/$id/status", null, ['status' => 'published'], ['key' => $key])->status);
        $this->assertSame($w->officer, (int) $w->courtRow($id)['recorder_mundane_id']);
        $far = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer];
        $this->assertProblem($this->send('PATCH', "/v2/courts/$id", null, ['name' => 'Nope'], ['key' => $far]), 403, 'forbidden');
    }
}
