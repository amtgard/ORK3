<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W16CourtsWriteFixture.php';

/**
 * W-16.2 and W-16.3 (court presence, lines, line status, order, tracking and artisans). Run `php tools/api-spec/build.php` first:
 * assertBoundary reads the built spec.
 *
 * World: W16CourtsWriteFixture. Every count and snapshot is scoped to the fixture's own kingdoms.
 */
final class CourtLinesWriteTest extends ApiTestCase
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

    /** A request with an If-Match header ($etag) on a line route. */
    private function guarded(string $method, string $path, ?int $actor, ?string $etag, ?array $body = null, array $opts = []): \Ork\Api\Kernel\Response
    {
        $headers = ($opts['headers']['headers'] ?? []) + ($etag !== null ? ['If-Match' => $etag] : []);
        return $this->send($method, $path, $actor, $body, ['headers' => ['headers' => $headers]] + $opts);
    }

    private function lineBody(array $over = []): array
    {
        return $over + ['recipient_id' => $this->w->recipient, 'kingdom_award_id' => $this->w->ka, 'rank' => 1];
    }

    private function linePath(int $court, int $line, string $tail = ''): string
    {
        return "/v2/courts/$court/lines/$line$tail";
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $this->assertBoundary('touchCourtPresence', ['court_id' => $w->court]);
        $this->assertBoundary('createCourtLine', ['court_id' => $w->court], $this->lineBody());
        $if = ['If-Match' => '"rv-4"']; // the handler answers 428 before the policy's actor check would otherwise be reached
        $this->assertBoundary('updateCourtLine', ['court_id' => $w->court, 'line_id' => $w->line1], ['notes' => 'x'], null, $if);
        $this->assertBoundary('deleteCourtLine', ['court_id' => $w->court, 'line_id' => $w->line1], null, null, $if);
        $this->assertBoundary('setCourtLineStatus', ['court_id' => $w->court, 'line_id' => $w->line1], ['status' => 'announced'], null, $if);
        $this->assertBoundary('reorderCourtLines', ['court_id' => $w->court], ['order' => [['type' => 'line', 'id' => $w->line1]]]);
        $this->assertBoundary('setCourtLineTracking', ['court_id' => $w->court, 'line_id' => $w->line1, 'kind' => 'scroll'], ['status' => 1]);
        $this->assertBoundary('createCourtLineArtisan', ['court_id' => $w->court, 'line_id' => $w->line1], ['player_id' => $w->maker]);
        $this->assertBoundary('deleteCourtLineArtisan', ['court_id' => $w->court, 'line_id' => $w->line1, 'artisan_id' => $w->artisan1]);
    }

    // ---- presence ---------------------------------------------------------------------------------------------------

    public function testPresenceRosterSharesTheWebsiteKeyAndDropsStaleManagers(): void
    {
        $w = $this->w;
        // The host-side Memcached is a stub that stores nothing: give the cache a real in-memory store for this test.
        $cache = Ork3::$Lib->ghettocache;
        $original = $cache->memcache;
        $cache->memcache = new class {
            /** @var array<string,mixed> */
            public array $store = [];

            public function addServer(): bool
            {
                return true;
            }

            public function get(string $key): mixed
            {
                return $this->store[$key] ?? false;
            }

            public function set(string $key, mixed $value, int $expiration = 0): bool
            {
                $this->store[$key] = $value;
                return true;
            }

            public function delete(string $key): bool
            {
                unset($this->store[$key]);
                return true;
            }
        };
        try {
            $this->presenceRoundTrip();
        } finally {
            $cache->memcache = $original;
        }
    }

    private function presenceRoundTrip(): void
    {
        $w = $this->w;
        $r = $this->send('PUT', "/v2/courts/{$w->court}/presence", $w->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtPresence');
        $this->assertSame([$w->officer], array_column($this->json($r)['data'], 'player_id'));
        $second = $this->json($this->send('PUT', "/v2/courts/{$w->court}/presence", $w->recorder))['data'];
        $this->assertEqualsCanonicalizing([$w->officer, $w->recorder], array_column($second, 'player_id'));
        $this->assertContains("{$w->tag} Scribe", array_column($second, 'persona'));
        // The roster is the website's GhettoCache entry: an entry written there is read here, and an aged one is pruned.
        $cache = Ork3::$Lib->ghettocache;
        $cache->get('CourtAjax.presence', (string) $w->court, 45);
        $cache->cache('CourtAjax.presence', (string) $w->court, [
            $w->parkOfficer => ['uid' => $w->parkOfficer, 'name' => 'Web Manager', 'last_seen' => time() - 5],
            $w->maker => ['uid' => $w->maker, 'name' => 'Gone', 'last_seen' => time() - 600],
        ]);
        $third = $this->json($this->send('PUT', "/v2/courts/{$w->court}/presence", $w->officer))['data'];
        $this->assertEqualsCanonicalizing([$w->parkOfficer, $w->officer], array_column($third, 'player_id'));
    }

    public function testPresenceRefusesUnauthorizedAndUnknown(): void
    {
        $w = $this->w;
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->court}/presence", $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->far}/presence", $w->officer), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', '/v2/courts/2147000000/presence', $w->officer), 404, 'not_found');
        // A complete court's roster is still shared.
        $this->assertSame(200, $this->send('PUT', "/v2/courts/{$w->done}/presence", $w->officer)->status);
    }

    // ---- POST /lines ------------------------------------------------------------------------------------------------

    public function testAWalkOnIsAppendedWithItsEtagAndAttributedToTheCourt(): void
    {
        $w = $this->w;
        $r = $this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['notes' => ' Bring it ', 'public_comment' => 'For service.', 'pass_to_local' => true]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtLine');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/courts/{$w->court}/lines/{$d['line_id']}", $this->header($r, 'Location'));
        $this->assertSame($d['etag'], $this->header($r, 'ETag'));
        $this->assertSame($w->recipient, $d['recipient_id']);
        $this->assertSame($w->ka, $d['kingdom_award_id']);
        $this->assertSame(1, $d['rank']);
        $this->assertTrue($d['is_walk_on']);
        $this->assertTrue($d['pass_to_local']);
        $this->assertSame('planned', $d['status']);
        $this->assertSame('Bring it', $d['notes']);
        $this->assertSame(30, $d['sort_order'], 'the end of the running order, notes included');
        $row = $w->lineRow($d['line_id']);
        $this->assertSame((string) $w->court, (string) $row['court_id']);
        $this->assertSame('planned', $row['status']);
        // The body is the line GET /lines shows.
        $list = $this->json($this->call('GET', "/v2/courts/{$w->court}/lines", ['key' => ['key_type' => 'secret', 'scopes' => ['courts:read']], 'actor' => $w->officer]))['data'];
        $this->assertContains($d, $list);
    }

    public function testARecommendationBackedLineIsAddedOnceAndAReaddReturnsTheSameLine(): void
    {
        $w = $this->w;
        $r = $this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['recommendation_id' => $w->rec]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame($w->rec, $d['recommendation_id']);
        $this->assertFalse($d['is_walk_on']);
        $again = $this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['recommendation_id' => $w->rec, 'notes' => 'ignored']));
        $this->assertSame(200, $again->status, (string) $again->body);
        $this->assertSame($d['line_id'], $this->json($again)['data']['line_id']);
        $this->assertSame($d['etag'], $this->header($again, 'ETag'));
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'court_award WHERE court_id = ? AND recommendations_id = ?');
        $count->execute([$w->court, $w->rec]);
        $this->assertSame(1, (int) $count->fetchColumn());
    }

    public function testTheAwardMustBelongToTheCourtsKingdomAndTheRecommendationMustBeUsable(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $r = $this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['kingdom_award_id' => $w->farKa]));
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['kingdom_award_id' => 2147000000])), 422, 'validation_failed');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['recipient_id' => 2147000000])), 422, 'validation_failed');
        // A recommendation about someone else, and an unknown one.
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['recommendation_id' => $w->otherRec])), 422, 'validation_failed');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['recommendation_id' => 2147000000])), 422, 'validation_failed');
        $this->assertSame($before, $w->snapshot());
    }

    public function testAHiddenRecommendationIsRefusedToACallerWhoCannotSeeItAndItsTextIsNeverACitation(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        // The park officer manages the park court but cannot see a kingdom-level Monarchy Only recommendation.
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->parkCourt}/lines", $w->parkOfficer, $this->lineBody(['recommendation_id' => $w->hiddenRec])), 422, 'validation_failed');
        // The kingdom officer can see it, but its reason is never a citation.
        $r = $this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['recommendation_id' => $w->hiddenRec, 'public_comment' => "SECRET{$w->tag}"]));
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertStringContainsString('Monarchy Only', $this->json($r)['detail']);
        $this->assertSame($before, $w->snapshot());
        $ok = $this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['recommendation_id' => $w->hiddenRec, 'public_comment' => 'My own words.']));
        $this->assertSame(201, $ok->status, (string) $ok->body);
        $d = $this->json($ok)['data'];
        $this->assertSame('My own words.', $d['public_comment']);
        $this->assertTrue($d['rec_monarchy_only'] || $d['rec_reason'] !== null);
    }

    public function testAddingToACompleteCourtIsRefusedAndCrossTenantChangesNothing(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->done}/lines", $w->officer, $this->lineBody()), 409, 'conflict');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->stranger, $this->lineBody()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->farOfficer, $this->lineBody()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->far}/lines", $w->officer, $this->lineBody(['kingdom_award_id' => $w->farKa])), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->parkOfficer, $this->lineBody()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', '/v2/courts/2147000000/lines', $w->officer, $this->lineBody()), 404, 'not_found');
        $this->assertSame($before, $w->snapshot());
    }

    public function testLineValidationAndStatusNeverComesFromTheBody(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        foreach ([['rank' => -1], ['rank' => 11], ['recipient_id' => 0], ['notes' => 5], ['pass_to_local' => 1], ['status' => 'given'], ['given_by_id' => $w->officer], ['row_version' => 9], ['recommendation_id' => 0]] as $over) {
            $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody($over)), 422, 'validation_failed');
        }
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, ['recipient_id' => $w->recipient]), 422, 'validation_failed');
        $this->assertSame($before, $w->snapshot());
    }

    public function testIdempotencyIsOptionalAndAReplayAddsOneLine(): void
    {
        $w = $this->w;
        $idem = 'w16-line-' . bin2hex(random_bytes(8));
        $opts = ['headers' => ['headers' => ['Idempotency-Key' => $idem]]];
        try {
            $first = $this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['notes' => 'replay']), $opts);
            $second = $this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['notes' => 'replay']), $opts);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame(201, $second->status);
            $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
            $this->assertSame($this->json($first)['data']['line_id'], $this->json($second)['data']['line_id']);
            $this->assertCount(3, $w->lines($w->court));
            $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['notes' => 'other']), $opts), 422, 'idempotency_key_reuse');
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    // ---- PATCH /lines/{id} ------------------------------------------------------------------------------------------

    public function testPatchChangesOnlyTheSentKeysAndReturnsTheNewEtag(): void
    {
        $w = $this->w;
        $r = $this->guarded('PATCH', $this->linePath($w->court, $w->line1), $w->officer, '"rv-4"', ['notes' => 'New note', 'scroll_maker_id' => $w->maker, 'pass_to_local' => true]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtLine');
        $d = $this->json($r)['data'];
        $this->assertSame('"rv-5"', $d['etag']);
        $this->assertSame('"rv-5"', $this->header($r, 'ETag'));
        $this->assertSame('New note', $d['notes']);
        $this->assertSame($w->maker, $d['scroll_maker_id']);
        $this->assertTrue($d['pass_to_local']);
        $this->assertSame('For service.', $d['public_comment'], 'an unsent key is left alone');
        $this->assertSame('planned', $d['status']);
        $this->assertSame(2, $d['rank']);
        // The new etag is the next If-Match; null clears a maker; the old etag is now stale.
        $r = $this->guarded('PATCH', $this->linePath($w->court, $w->line1), $w->officer, '"rv-5"', ['scroll_maker_id' => null, 'public_comment' => '', 'public_comment_cleared' => true]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame('"rv-6"', $d['etag']);
        $this->assertNull($d['scroll_maker_id']);
        $this->assertNull($d['public_comment']);
        $this->assertTrue($d['public_comment_cleared']);
        $this->assertProblem($this->guarded('PATCH', $this->linePath($w->court, $w->line1), $w->officer, '"rv-4"', ['notes' => 'late']), 412, 'stale_resource');
    }

    public function testPatchStaleMissingAndMalformedIfMatchChangeNothing(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $this->assertProblem($this->guarded('PATCH', $this->linePath($w->court, $w->line1), $w->officer, '"rv-3"', ['notes' => 'x']), 412, 'stale_resource');
        $this->assertProblem($this->guarded('PATCH', $this->linePath($w->court, $w->line1), $w->officer, 'W/"rv-4"', ['notes' => 'x']), 412, 'stale_resource');
        $this->assertProblem($this->guarded('PATCH', $this->linePath($w->court, $w->line1), $w->officer, 'nonsense', ['notes' => 'x']), 412, 'stale_resource');
        $this->assertProblem($this->guarded('PATCH', $this->linePath($w->court, $w->line1), $w->officer, null, ['notes' => 'x']), 428, 'precondition_required');
        $this->assertSame($before, $w->snapshot());
    }

    public function testPatchRefusesAnEmptyBodyBadMakersAHiddenCitationAndLinesThatCannotChange(): void
    {
        $w = $this->w;
        $path = $this->linePath($w->court, $w->line1);
        $before = $w->snapshot();
        $this->assertProblem($this->guarded('PATCH', $path, $w->officer, '"rv-4"', []), 422, 'validation_failed');
        $this->assertProblem($this->guarded('PATCH', $path, $w->officer, '"rv-4"', ['scroll_maker_id' => 2147000000]), 422, 'validation_failed');
        // A line cannot reach status, giver, rank or recipient through the PATCH.
        foreach (['status' => 'given', 'given_by_id' => $w->officer, 'rank' => 5, 'recipient_id' => $w->maker, 'sort_order' => 1, 'etag' => '"rv-9"'] as $k => $v) {
            $this->assertProblem($this->guarded('PATCH', $path, $w->officer, '"rv-4"', [$k => $v]), 422, 'validation_failed');
        }
        // A citation that is a hidden recommendation's text.
        $backed = $w->makeLine($w->court, $w->ka, 40, ['recommendations_id' => $w->hiddenRec, 'row_version' => 1]);
        $r = $this->guarded('PATCH', $this->linePath($w->court, $backed), $w->officer, '"rv-1"', ['public_comment' => "SECRET{$w->tag}"]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertStringContainsString('Monarchy Only', $this->json($r)['detail']);
        $this->assertSame('', (string) $w->lineRow($backed)['public_comment']);
        // A given line and a complete court's lines are never edited.
        $this->assertProblem($this->guarded('PATCH', $this->linePath($w->done, $w->doneLine), $w->officer, '"rv-2"', ['notes' => 'rewrite history']), 409, 'conflict');
        $given = $w->makeLine($w->court, $w->ka, 50, ['status' => 'given', 'row_version' => 1]);
        $this->assertProblem($this->guarded('PATCH', $this->linePath($w->court, $given), $w->officer, '"rv-1"', ['notes' => 'rewrite']), 409, 'conflict');
        $after = $w->snapshot();
        $this->assertSame($before[0], $after[0]);
        $this->assertSame('', (string) $w->lineRow($given)['notes']);
        $this->assertSame((string) $before[1][0]['notes'], (string) $w->lineRow($w->line1)['notes']);
    }

    public function testALineUnderTheWrongCourtIs404AndCrossTenantChangesNothing(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        // A real line of another court, under a court the caller manages: 404 on every line route, nothing changed.
        foreach ([['PATCH', '', ['notes' => 'x']], ['DELETE', '', null], ['PUT', '/status', ['status' => 'announced']]] as [$method, $tail, $body]) {
            $this->assertProblem($this->guarded($method, $this->linePath($w->court, $w->farLine, $tail), $w->officer, '"rv-1"', $body), 404, 'not_found');
            $this->assertProblem($this->guarded($method, $this->linePath($w->done, $w->line1, $tail), $w->officer, '"rv-4"', $body), 404, 'not_found');
            $this->assertProblem($this->guarded($method, $this->linePath($w->court, 2147000000, $tail), $w->officer, '"rv-1"', $body), 404, 'not_found');
            $this->assertProblem($this->guarded($method, $this->linePath($w->court, $w->line1, $tail), $w->stranger, '"rv-4"', $body), 403, 'forbidden');
            $this->assertProblem($this->guarded($method, $this->linePath($w->court, $w->line1, $tail), $w->farOfficer, '"rv-4"', $body), 403, 'forbidden');
            $this->assertProblem($this->guarded($method, $this->linePath($w->far, $w->farLine, $tail), $w->officer, '"rv-1"', $body), 403, 'forbidden');
        }
        $this->assertSame($before, $w->snapshot());
    }

    // ---- DELETE /lines/{id} -----------------------------------------------------------------------------------------

    public function testDeleteRemovesTheLineAndItsArtisansOnAMatchingVersion(): void
    {
        $w = $this->w;
        $path = $this->linePath($w->court, $w->line1);
        $this->assertProblem($this->guarded('DELETE', $path, $w->officer, null), 428, 'precondition_required');
        $this->assertProblem($this->guarded('DELETE', $path, $w->officer, '"rv-3"'), 412, 'stale_resource');
        $this->assertNotNull($w->lineRow($w->line1));
        $r = $this->guarded('DELETE', $path, $w->officer, '"rv-4"');
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertNull($w->lineRow($w->line1));
        $this->assertNull($w->artisanRow($w->artisan1), 'the line\'s artisans go with it');
        $this->assertNotNull($w->lineRow($w->line2));
        $this->assertProblem($this->guarded('DELETE', $path, $w->officer, '"rv-4"'), 404, 'not_found');
    }

    public function testDeleteRefusesAGivenLineAndACompleteCourt(): void
    {
        $w = $this->w;
        $given = $w->makeLine($w->court, $w->ka, 50, ['status' => 'given', 'row_version' => 1]);
        $this->assertProblem($this->guarded('DELETE', $this->linePath($w->court, $given), $w->officer, '"rv-1"'), 409, 'conflict');
        $this->assertProblem($this->guarded('DELETE', $this->linePath($w->done, $w->doneLine), $w->officer, '"rv-2"'), 409, 'conflict');
        $this->assertNotNull($w->lineRow($given));
        $this->assertNotNull($w->lineRow($w->doneLine));
        $this->assertNotNull($w->artisanRow($w->doneArtisan));
    }

    // ---- PUT /lines/{id}/status -------------------------------------------------------------------------------------

    public function testStatusMovesBetweenPlanningStatesAndBumpsTheVersion(): void
    {
        $w = $this->w;
        $path = $this->linePath($w->court, $w->line1, '/status');
        $r = $this->guarded('PUT', $path, $w->officer, '"rv-4"', ['status' => 'announced']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtLine');
        $d = $this->json($r)['data'];
        $this->assertSame('announced', $d['status']);
        $this->assertSame('"rv-5"', $d['etag']);
        $this->assertSame('"rv-5"', $this->header($r, 'ETag'));
        $this->assertSame('cancelled', $this->json($this->guarded('PUT', $path, $w->officer, '"rv-5"', ['status' => 'cancelled']))['data']['status']);
        $this->assertSame('planned', $this->json($this->guarded('PUT', $path, $w->officer, '"rv-6"', ['status' => 'planned']))['data']['status']);
    }

    public function testStatusRefusesStagedGivenStaleMissingAndAGivenLine(): void
    {
        $w = $this->w;
        $path = $this->linePath($w->court, $w->line1, '/status');
        $before = $w->snapshot();
        foreach (['staged', 'given', 'bogus'] as $status) {
            $this->assertProblem($this->guarded('PUT', $path, $w->officer, '"rv-4"', ['status' => $status]), 422, 'validation_failed');
        }
        $this->assertProblem($this->guarded('PUT', $path, $w->officer, '"rv-3"', ['status' => 'announced']), 412, 'stale_resource');
        $this->assertProblem($this->guarded('PUT', $path, $w->officer, null, ['status' => 'announced']), 428, 'precondition_required');
        $given = $w->makeLine($w->court, $w->ka, 50, ['status' => 'given', 'row_version' => 1]);
        $this->assertProblem($this->guarded('PUT', $this->linePath($w->court, $given, '/status'), $w->officer, '"rv-1"', ['status' => 'planned']), 409, 'conflict');
        $this->assertProblem($this->guarded('PUT', $this->linePath($w->done, $w->doneLine, '/status'), $w->officer, '"rv-2"', ['status' => 'planned']), 409, 'conflict');
        $this->assertSame('given', $w->lineRow($given)['status']);
        $this->assertSame($before[1], array_slice($w->snapshot()[1], 0, count($before[1])));
    }

    // ---- PUT /lines/order -------------------------------------------------------------------------------------------

    public function testReorderPlacesLinesAndNotesTogetherAndLeavesUnlistedRowsAlone(): void
    {
        $w = $this->w;
        $r = $this->send('PUT', "/v2/courts/{$w->court}/lines/order", $w->officer, ['order' => [
            ['type' => 'line', 'id' => $w->line2], ['type' => 'note', 'id' => $w->note1], ['type' => 'line', 'id' => $w->line1],
        ]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Court');
        $d = $this->json($r)['data'];
        $orders = array_column($d['lines'], 'sort_order', 'line_id');
        $this->assertSame(10, $orders[$w->line2]);
        $this->assertSame(30, $orders[$w->line1]);
        $this->assertSame(20, $d['notes'][0]['sort_order']);
        $etags = array_column($d['lines'], 'etag', 'line_id');
        $this->assertSame('"rv-5"', $etags[$w->line1], 'a moved line carries its new version');
        // An unlisted line keeps its place.
        $extra = $w->makeLine($w->court, $w->ka, 99, ['row_version' => 1]);
        $this->assertSame(200, $this->send('PUT', "/v2/courts/{$w->court}/lines/order", $w->officer, ['order' => [['type' => 'line', 'id' => $w->line1]]])->status);
        $this->assertSame(99, (int) $w->lineRow($extra)['sort_order']);
        $this->assertSame(10, (int) $w->lineRow($w->line1)['sort_order']);
    }

    public function testReorderRefusesForeignDuplicateAndMalformedEntriesWithNothingMoved(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $path = "/v2/courts/{$w->court}/lines/order";
        $bad = [
            [['type' => 'line', 'id' => $w->line1], ['type' => 'line', 'id' => $w->farLine]],
            [['type' => 'line', 'id' => $w->line1], ['type' => 'note', 'id' => $w->farNote]],
            [['type' => 'line', 'id' => $w->line1], ['type' => 'line', 'id' => $w->doneLine]],
            [['type' => 'line', 'id' => $w->line1], ['type' => 'line', 'id' => $w->line1]],
            [['type' => 'line', 'id' => $w->note1]],
            [['type' => 'line', 'id' => 2147000000]],
            [['type' => 'row', 'id' => $w->line1]],
            [['type' => 'line']],
            [],
        ];
        foreach ($bad as $order) {
            $this->assertProblem($this->send('PUT', $path, $w->officer, ['order' => $order]), 422, 'validation_failed');
        }
        $this->assertSame($before, $w->snapshot());
    }

    public function testReorderIsRefusedOnACompleteCourtAndCrossTenant(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $one = ['order' => [['type' => 'line', 'id' => $w->line1]]];
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->done}/lines/order", $w->officer, ['order' => [['type' => 'line', 'id' => $w->doneLine]]]), 409, 'conflict');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->court}/lines/order", $w->stranger, $one), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->court}/lines/order", $w->farOfficer, $one), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->far}/lines/order", $w->officer, ['order' => [['type' => 'line', 'id' => $w->farLine]]]), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', '/v2/courts/2147000000/lines/order', $w->officer, $one), 404, 'not_found');
        $this->assertSame($before, $w->snapshot());
    }

    // ---- PUT /lines/{id}/tracking/{kind} ----------------------------------------------------------------------------

    public function testTrackingIsSetByValueAndARetryChangesNothingMore(): void
    {
        $w = $this->w;
        $path = $this->linePath($w->court, $w->line1, '/tracking/scroll');
        $r = $this->send('PUT', $path, $w->officer, ['status' => 2]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtLine');
        $d = $this->json($r)['data'];
        $this->assertSame(2, $d['scroll_status']);
        $this->assertSame(0, $d['regalia_status']);
        $this->assertSame('"rv-4"', $d['etag'], 'tracking does not change the line version');
        $this->assertSame(2, $this->json($this->send('PUT', $path, $w->officer, ['status' => 2]))['data']['scroll_status'], 'a retry holds the value');
        $this->assertSame(1, $this->json($this->send('PUT', $this->linePath($w->court, $w->line1, '/tracking/regalia'), $w->officer, ['status' => 1]))['data']['regalia_status']);
        $this->assertSame(0, $this->json($this->send('PUT', $path, $w->officer, ['status' => 0]))['data']['scroll_status']);
        $row = $w->lineRow($w->line1);
        $this->assertSame([0, 1], [(int) $row['scroll_status'], (int) $row['regalia_status']]);
    }

    public function testTrackingValidationScopeAndGuards(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $path = $this->linePath($w->court, $w->line1, '/tracking/scroll');
        foreach ([['status' => 3], ['status' => -1], ['status' => '1'], ['status' => null], []] as $body) {
            $this->assertProblem($this->send('PUT', $path, $w->officer, $body), 422, 'validation_failed');
        }
        $r = $this->send('PUT', $this->linePath($w->court, $w->line1, '/tracking/ink'), $w->officer, ['status' => 1]);
        $this->assertContains($r->status, [404, 422], (string) $r->body);
        $this->assertProblem($this->send('PUT', $this->linePath($w->done, $w->doneLine, '/tracking/scroll'), $w->officer, ['status' => 1]), 409, 'conflict');
        $this->assertProblem($this->send('PUT', $this->linePath($w->court, $w->farLine, '/tracking/scroll'), $w->officer, ['status' => 1]), 404, 'not_found');
        $this->assertProblem($this->send('PUT', $this->linePath($w->done, $w->line1, '/tracking/scroll'), $w->officer, ['status' => 1]), 404, 'not_found');
        $this->assertProblem($this->send('PUT', $path, $w->stranger, ['status' => 1]), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', $path, $w->farOfficer, ['status' => 1]), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', $this->linePath($w->far, $w->farLine, '/tracking/scroll'), $w->officer, ['status' => 1]), 403, 'forbidden');
        $this->assertSame($before, $w->snapshot());
    }

    // ---- artisans ---------------------------------------------------------------------------------------------------

    public function testCreateAndDeleteAnArtisan(): void
    {
        $w = $this->w;
        $path = $this->linePath($w->court, $w->line2, '/artisans');
        $r = $this->send('POST', $path, $w->officer, ['player_id' => $w->maker, 'contribution' => '  Illumination ']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtArtisan');
        $d = $this->json($r)['data'];
        $this->assertSame("{$path}/{$d['artisan_id']}", str_replace('/api', '', $this->header($r, 'Location')));
        $this->assertSame($w->maker, $d['player_id']);
        $this->assertSame("{$w->tag} Maker", $d['persona']);
        $this->assertFalse($d['is_legend']);
        $this->assertSame('Illumination', $d['contribution']);
        $row = $w->artisanRow($d['artisan_id']);
        $this->assertSame((string) $w->line2, (string) $row['court_award_id']);
        // The artisan shows on the line, whose version did not change.
        $line = $this->json($this->call('GET', "/v2/courts/{$w->court}/lines", ['key' => ['key_type' => 'secret', 'scopes' => ['courts:read']], 'actor' => $w->officer]))['data'];
        $mine = array_values(array_filter($line, fn (array $l): bool => $l['line_id'] === $w->line2))[0];
        $this->assertSame([$d['artisan_id']], array_column($mine['artisans'], 'artisan_id'));
        $this->assertSame('"rv-7"', $mine['etag']);
        $this->assertSame(201, $this->send('POST', $path, $w->officer, ['player_id' => $w->legend])->status, 'a Legend may be credited');
        $del = $this->send('DELETE', "{$path}/{$d['artisan_id']}", $w->officer);
        $this->assertSame(204, $del->status, (string) $del->body);
        $this->assertNull($w->artisanRow($d['artisan_id']));
        $this->assertProblem($this->send('DELETE', "{$path}/{$d['artisan_id']}", $w->officer), 404, 'not_found');
    }

    public function testArtisanWritesRefuseBadInputWrongLinesCompleteCourtsAndOutsiders(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $path = $this->linePath($w->court, $w->line1, '/artisans');
        foreach ([['player_id' => 2147000000], ['player_id' => 0], ['contribution' => 'x'], ['player_id' => $w->maker, 'contribution' => str_repeat('a', 256)], ['player_id' => $w->maker, 'contribution' => 5]] as $body) {
            $this->assertProblem($this->send('POST', $path, $w->officer, $body), 422, 'validation_failed');
        }
        $body = ['player_id' => $w->maker, 'contribution' => 'Binding'];
        $this->assertProblem($this->send('POST', $this->linePath($w->done, $w->doneLine, '/artisans'), $w->officer, $body), 409, 'conflict');
        $this->assertProblem($this->send('POST', $this->linePath($w->court, $w->farLine, '/artisans'), $w->officer, $body), 404, 'not_found');
        $this->assertProblem($this->send('POST', $this->linePath($w->court, 2147000000, '/artisans'), $w->officer, $body), 404, 'not_found');
        $this->assertProblem($this->send('POST', $path, $w->stranger, $body), 403, 'forbidden');
        $this->assertProblem($this->send('POST', $path, $w->farOfficer, $body), 403, 'forbidden');
        $this->assertProblem($this->send('POST', $this->linePath($w->far, $w->farLine, '/artisans'), $w->officer, $body), 403, 'forbidden');
        // Deleting: an artisan of another line, of another court, of a complete court, and by an outsider.
        $this->assertProblem($this->send('DELETE', $this->linePath($w->court, $w->line2, "/artisans/{$w->artisan1}"), $w->officer), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', $this->linePath($w->court, $w->line1, "/artisans/{$w->farArtisan}"), $w->officer), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', $this->linePath($w->court, $w->line1, "/artisans/{$w->doneArtisan}"), $w->officer), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', $this->linePath($w->court, $w->line1, '/artisans/2147000000'), $w->officer), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', $this->linePath($w->done, $w->doneLine, "/artisans/{$w->doneArtisan}"), $w->officer), 409, 'conflict');
        $this->assertProblem($this->send('DELETE', $this->linePath($w->court, $w->line1, "/artisans/{$w->artisan1}"), $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->send('DELETE', $this->linePath($w->court, $w->line1, "/artisans/{$w->artisan1}"), $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->send('DELETE', $this->linePath($w->far, $w->farLine, "/artisans/{$w->farArtisan}"), $w->officer), 403, 'forbidden');
        $this->assertSame($before, $w->snapshot());
    }

    public function testALineHoldsAtMostFiftyArtisans(): void
    {
        $w = $this->w;
        for ($i = 1; $i < 50; $i++) { // line1 already has one
            $this->fx->insert('court_award_artisan', ['court_award_id' => $w->line1, 'mundane_id' => $w->maker, 'contribution' => "c$i"]);
        }
        $this->assertProblem($this->send('POST', $this->linePath($w->court, $w->line1, '/artisans'), $w->officer, ['player_id' => $w->maker]), 409, 'conflict');
        $this->assertCount(50, array_filter(array_column($this->json($this->call('GET', "/v2/courts/{$w->court}/lines", ['key' => ['key_type' => 'secret', 'scopes' => ['courts:read']], 'actor' => $w->officer]))['data'], 'artisans', 'line_id')[$w->line1]));
    }

    // ---- fix round 1 ------------------------------------------------------------------------------------------------

    public function testADeletedRecommendationIsRefusedAndNeverReadBackThroughALine(): void
    {
        $w = $this->w;
        $before = $w->snapshot();
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['recommendation_id' => $w->deletedRec])), 422, 'validation_failed');
        $this->assertSame($before, $w->snapshot());
        // A line whose recommendation was deleted after it was added: the read-back withholds the reason and recommender.
        $line = $w->makeLine($w->court, $w->ka, 40, ['recommendations_id' => $w->deletedRec, 'row_version' => 1]);
        $r = $this->guarded('PATCH', $this->linePath($w->court, $line), $w->officer, '"rv-1"', ['notes' => 'check']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertNull($d['rec_reason']);
        $this->assertNull($d['rec_by_persona']);
        $this->assertFalse($d['rec_monarchy_only']);
        $this->assertStringNotContainsString("GONE{$w->tag}", (string) $r->body);
    }

    /** CL-P3C item 1: the Phase 2 reads withhold a later-deleted recommendation exactly as the write read-back does. */
    public function testThePhaseTwoCourtReadsWithholdARecommendationDeletedAfterItsLineWasAdded(): void
    {
        $w = $this->w;
        // Its citation was copied word for word from the recommendation's reason: withheld too while the line is not given.
        $line = $w->makeLine($w->court, $w->ka, 40, ['recommendations_id' => $w->deletedRec, 'row_version' => 1, 'public_comment' => "GONE{$w->tag}"]);
        $read = ['key' => ['key_type' => 'secret', 'scopes' => ['courts:read']], 'actor' => $w->officer];

        $r = $this->call('GET', "/v2/courts/{$w->court}", $read);
        $this->assertSame(200, $r->status, (string) $r->body);
        $mine = array_values(array_filter($this->json($r)['data']['lines'], fn (array $l): bool => $l['line_id'] === $line));
        $this->assertCount(1, $mine);
        $this->assertNull($mine[0]['rec_reason']);
        $this->assertNull($mine[0]['rec_by_persona']);
        $this->assertFalse($mine[0]['rec_monarchy_only']);
        $this->assertNull($mine[0]['public_comment']);
        $this->assertStringNotContainsString("GONE{$w->tag}", (string) $r->body);

        $r = $this->call('GET', "/v2/courts/{$w->court}/lines", $read);
        $this->assertSame(200, $r->status, (string) $r->body);
        $mine = array_values(array_filter($this->json($r)['data'], fn (array $l): bool => $l['line_id'] === $line));
        $this->assertCount(1, $mine);
        $this->assertNull($mine[0]['rec_reason']);
        $this->assertNull($mine[0]['rec_by_persona']);
        $this->assertFalse($mine[0]['rec_monarchy_only']);
        $this->assertNull($mine[0]['public_comment']);
        $this->assertStringNotContainsString("GONE{$w->tag}", (string) $r->body);
    }

    /** CL-P3C item 1: a given line is the record of what was read aloud; its citation stays. */
    public function testAGivenLineKeepsACitationThatCopiedADeletedRecommendation(): void
    {
        $w = $this->w;
        $line = $w->makeLine($w->court, $w->ka, 45, ['recommendations_id' => $w->deletedRec, 'row_version' => 1, 'status' => 'given', 'public_comment' => "GONE{$w->tag}"]);
        $r = $this->call('GET', "/v2/courts/{$w->court}/lines", ['key' => ['key_type' => 'secret', 'scopes' => ['courts:read']], 'actor' => $w->officer]);
        $mine = array_values(array_filter($this->json($r)['data'], fn (array $l): bool => $l['line_id'] === $line));
        $this->assertSame("GONE{$w->tag}", $mine[0]['public_comment']);
        $this->assertNull($mine[0]['rec_reason']);
    }

    /** Wave 3C review I-1: a line drawn from a recommendation is for its award, at its rank or higher (the one rank rule). */
    public function testALineMustBeForItsRecommendationsAwardAtItsRankOrHigher(): void
    {
        $w = $this->w;
        $otherKa = $w->fx->insert('kingdomaward', ['kingdom_id' => $w->kingdom, 'award_id' => (int) $this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ' . $w->ka)->fetchColumn(), 'name' => "{$w->tag} Other"]);
        $rec = $w->fx->insert('recommendations', ['mundane_id' => $w->recipient, 'kingdomaward_id' => $w->ka, 'rank' => 5, 'reason' => "RANKED{$w->tag}", 'monarchy_only' => 0, 'recommended_by_id' => $w->maker, 'mask_giver' => 0]);
        $before = $w->snapshot();
        foreach ([['kingdom_award_id' => $otherKa, 'rank' => 5], ['kingdom_award_id' => $w->ka, 'rank' => 4]] as $over) {
            $r = $this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody($over + ['recommendation_id' => $rec]));
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertStringNotContainsString("RANKED{$w->tag}", (string) $r->body);
        }
        $this->assertSame($before, $w->snapshot());
        $this->assertSame(201, $this->send('POST', "/v2/courts/{$w->court}/lines", $w->officer, $this->lineBody(['recommendation_id' => $rec, 'rank' => 6]))->status);
    }

    /** Wave 3C review I-2: a court line is no way round the private-kingdom gate GET /recommendations/{id} applies. */
    public function testAPrivateKingdomsRecommendationNeedsItsKingdomAuthorityOnACourtLine(): void
    {
        $w = $this->w;
        $w->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $w->kingdom, 'key' => 'AwardRecsPublic', 'value' => json_encode('0'), 'var_type' => 'fixed', 'user_setting' => 1, 'allowed_values' => 'null']);
        $before = $w->snapshot();
        // The park officer manages the park court but has no kingdom create: the recommendation is unknown to them.
        $r = $this->send('POST', "/v2/courts/{$w->parkCourt}/lines", $w->parkOfficer, $this->lineBody(['recommendation_id' => $w->rec]));
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertStringNotContainsString('Served well', (string) $r->body);
        $this->assertStringNotContainsString("{$w->tag} Maker", (string) $r->body);
        $this->assertSame($before, $w->snapshot());
        // The kingdom's create officer may.
        $w->fx->insert('authorization', ['mundane_id' => $w->officer, 'kingdom_id' => $w->kingdom, 'park_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'create']);
        $this->assertSame(201, $this->send('POST', "/v2/courts/{$w->parkCourt}/lines", $w->officer, $this->lineBody(['recommendation_id' => $w->rec]))->status);
    }

    public function testAnotherActorReadingBackALineWithAHiddenRecommendationGetsNoReasonOrRecommender(): void
    {
        $w = $this->w;
        $line = $w->makeLine($w->parkCourt, $w->ka, 10, ['recommendations_id' => $w->hiddenRec, 'row_version' => 1]);
        // The park officer cannot see a kingdom-level Monarchy Only recommendation.
        $r = $this->guarded('PATCH', $this->linePath($w->parkCourt, $line), $w->parkOfficer, '"rv-1"', ['notes' => 'mine']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertNull($d['rec_reason']);
        $this->assertNull($d['rec_by_persona']);
        $this->assertStringNotContainsString("SECRET{$w->tag}", (string) $r->body);
        // The kingdom officer sees both.
        $r = $this->guarded('PATCH', $this->linePath($w->parkCourt, $line), $w->officer, '"rv-2"', ['notes' => 'theirs']);
        $d = $this->json($r)['data'];
        $this->assertSame("SECRET{$w->tag}", $d['rec_reason']);
        $this->assertSame("{$w->tag} Maker", $d['rec_by_persona']);
    }

    public function testActingKeyOnArtisansTrackingReorderAndPresence(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->officer];
        $far = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer];
        $audit = function (string $op) use ($w): void {
            $rows = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
            $this->assertCount(1, $rows);
            $this->assertSame((string) $w->officer, (string) $rows[0]['actor_mundane_id']);
            $this->assertSame($op, $rows[0]['operation']);
        };
        $cache = Ork3::$Lib->ghettocache;
        $r = $this->send('POST', $this->linePath($w->court, $w->line2, '/artisans'), null, ['player_id' => $w->maker, 'contribution' => 'Acting'], ['key' => $key]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $audit('createCourtLineArtisan');
        $id = $this->json($r)['data']['artisan_id'];
        $this->assertProblem($this->send('DELETE', $this->linePath($w->court, $w->line2, "/artisans/$id"), null, null, ['key' => $far]), 403, 'forbidden');
        $r = $this->send('DELETE', $this->linePath($w->court, $w->line2, "/artisans/$id"), null, null, ['key' => $key]);
        $this->assertSame(204, $r->status);
        $audit('deleteCourtLineArtisan');
        $r = $this->send('PUT', $this->linePath($w->court, $w->line1, '/tracking/scroll'), null, ['status' => 1], ['key' => $key]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $audit('setCourtLineTracking');
        $this->assertProblem($this->send('PUT', $this->linePath($w->court, $w->line1, '/tracking/scroll'), null, ['status' => 2], ['key' => $far]), 403, 'forbidden');
        $r = $this->send('PUT', "/v2/courts/{$w->court}/lines/order", null, ['order' => [['type' => 'line', 'id' => $w->line2]]], ['key' => $key]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $audit('reorderCourtLines');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->court}/lines/order", null, ['order' => [['type' => 'line', 'id' => $w->line2]]], ['key' => $far]), 403, 'forbidden');
        $r = $this->send('PUT', "/v2/courts/{$w->court}/presence", null, null, ['key' => $key]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $audit('touchCourtPresence');
        $this->assertProblem($this->send('PUT', "/v2/courts/{$w->court}/presence", null, null, ['key' => $far]), 403, 'forbidden');
        unset($cache);
    }

    // ---- keys -------------------------------------------------------------------------------------------------------

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->officer];
        $r = $this->send('POST', "/v2/courts/{$w->court}/lines", null, $this->lineBody(['recommendation_id' => $w->rec]), ['key' => $key]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->officer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createCourtLine', $audit[0]['operation']);
        $id = $this->json($r)['data']['line_id'];
        $etag = $this->json($r)['data']['etag'];
        // The same key edits as the owner (the rec-backed line is visible to the owner); a far owner is refused.
        $this->assertSame(200, $this->guarded('PATCH', $this->linePath($w->court, $id), null, $etag, ['notes' => 'acting'], ['key' => $key])->status);
        $far = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer];
        $this->assertProblem($this->guarded('DELETE', $this->linePath($w->court, $id), null, '"rv-1"', null, ['key' => $far]), 403, 'forbidden');
    }
}
