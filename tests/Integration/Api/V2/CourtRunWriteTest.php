<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W17CourtRunFixture.php';

/**
 * W-17.1 and W-17.2 (running court: stage, unstage, skip, pass to local; bulk staging and prepopulation). Run
 * `php tools/api-spec/build.php` first: assertBoundary reads the built spec.
 *
 * World: W17CourtRunFixture (the W-16 court world plus a Monarch, a far-kingdom recipient and a ladder award). Every count and
 * snapshot is scoped to the fixture's own kingdoms and players.
 */
final class CourtRunWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['courts:write']];

    private ApiFactsFixture $fx;
    private W17CourtRunFixture $r;
    private W16CourtsWriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->r = new W17CourtRunFixture($this->fx, $this->pdo);
        $this->w = $this->r->w;
    }

    protected function tearDown(): void
    {
        if (isset($this->r)) {
            $this->r->cleanup();
            unset($this->r, $this->w, $this->fx);
        }
        parent::tearDown();
    }

    private function send(string $method, string $path, ?int $actor, ?array $body = null, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call($method, $path, ['key' => $opts['key'] ?? self::KEY]
            + ($body !== null ? ['body' => $body] : []) + ($actor !== null ? ['actor' => $actor] : []) + ($opts['headers'] ?? []));
    }

    /** A request with an If-Match header ($etag). */
    private function guarded(string $method, string $path, ?int $actor, ?string $etag, ?array $body = null, array $opts = []): \Ork\Api\Kernel\Response
    {
        $headers = ($opts['headers']['headers'] ?? []) + ($etag !== null ? ['If-Match' => $etag] : []);
        return $this->send($method, $path, $actor, $body, ['headers' => ['headers' => $headers]] + $opts);
    }

    private function path(int $court, int $line, string $tail): string
    {
        return "/v2/courts/$court/lines/$line$tail";
    }

    private function stage(int $court, int $line, ?int $actor, ?string $etag, array $body = [], array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->guarded('POST', $this->path($court, $line, '/stage'), $actor, $etag, $body + ['given_by_id' => $this->r->monarch], $opts);
    }

    /** @return list<array<string,mixed>> request.write audit rows of the last request */
    private function writeAudit(): array
    {
        return array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $line = ['court_id' => $w->court, 'line_id' => $w->line1];
        $if = ['If-Match' => '"rv-4"'];
        $this->assertBoundary('stageCourtLine', $line, ['given_by_id' => $this->r->monarch], null, $if);
        $this->assertBoundary('deleteCourtLineStage', $line, null, null, $if);
        $this->assertBoundary('skipCourtLine', $line, null, null, $if);
        $this->assertBoundary('passCourtLineToLocal', $line);
    }

    // ---- stage ------------------------------------------------------------------------------------------------------

    public function testStageCapturesTheGiverRankAndCitationAndReturnsTheNewEtag(): void
    {
        $w = $this->w;
        $r = $this->stage($w->court, $w->line1, $w->officer, '"rv-4"', ['rank' => 3, 'public_comment' => ' Read aloud ']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtLine');
        $d = $this->json($r)['data'];
        $this->assertSame('staged', $d['status']);
        $this->assertSame($this->r->monarch, $d['given_by_id']);
        $this->assertSame(3, $d['rank']);
        $this->assertSame('Read aloud', $d['public_comment']);
        $this->assertSame('"rv-5"', $d['etag']);
        $this->assertSame('"rv-5"', $this->header($r, 'ETag'));
        $row = $w->lineRow($w->line1);
        $this->assertSame('staged', $row['status']);
        $this->assertNull($row['award_id'], 'nothing reaches the record before finalize');
        $this->assertSame([], $this->r->awardsOf($w->recipient));
    }

    public function testStageKeepsTheLinesRankAndCitationWhenNoneIsSent(): void
    {
        $w = $this->w;
        $r = $this->stage($w->court, $w->line1, $w->officer, '"rv-4"');
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame(2, $d['rank']);
        $this->assertSame('For service.', $d['public_comment']);
        // A stored citation that is a hidden recommendation's text is not carried into the stage.
        $line = $this->r->line($w->court, ['recommendations_id' => $w->hiddenRec, 'public_comment' => "SECRET{$w->tag}", 'row_version' => 1]);
        $r = $this->stage($w->court, $line, $w->officer, '"rv-1"');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('', (string) $w->lineRow($line)['public_comment']);
    }

    public function testStageRefusesBadGiversHiddenCitationsAndLinesThatCannotBeStaged(): void
    {
        $w = $this->w;
        $staged = $this->r->staged($w->court);
        $given = $this->r->line($w->court, ['status' => 'given', 'row_version' => 1]);
        $skipped = $this->r->line($w->court, ['status' => 'cancelled', 'row_version' => 1]);
        $closed = $this->r->line($w->court, ['recommendations_id' => $w->deletedRec, 'row_version' => 1]);
        $hidden = $this->r->line($w->court, ['recommendations_id' => $w->hiddenRec, 'row_version' => 1]);
        $draftLine = $this->r->line($w->draft, ['row_version' => 1]);
        $before = $this->r->snapshot();
        $this->assertProblem($this->stage($w->court, $w->line1, $w->officer, '"rv-4"', ['given_by_id' => 2147000000]), 422, 'validation_failed');
        $this->assertProblem($this->stage($w->court, $w->line1, $w->officer, '"rv-4"', ['given_by_id' => $w->legend]), 422, 'validation_failed');
        $this->assertProblem($this->stage($w->court, $hidden, $w->officer, '"rv-1"', ['public_comment' => "SECRET{$w->tag}"]), 422, 'validation_failed');
        foreach ([[$w->court, $staged], [$w->court, $given], [$w->court, $skipped], [$w->court, $closed], [$w->draft, $draftLine], [$w->done, $w->doneLine]] as [$court, $line]) {
            $etag = '"rv-' . $w->lineRow($line)['row_version'] . '"';
            $this->assertProblem($this->stage($court, $line, $w->officer, $etag), 409, 'conflict');
        }
        // Body validation, never a status or a version from the body.
        foreach ([['given_by_id' => 0], ['rank' => 11], ['public_comment' => 5], ['status' => 'given'], ['row_version' => 9], ['recipient_id' => $w->stranger]] as $bad) {
            $this->assertProblem($this->stage($w->court, $w->line1, $w->officer, '"rv-4"', $bad), 422, 'validation_failed');
        }
        $this->assertSame($before, $this->r->snapshot());
    }

    public function testALegendGiverIsAllowedAtACourtHeldBeforeToday(): void
    {
        $w = $this->w;
        $past = $w->makeCourt($w->kingdom, ['name' => "{$w->tag} Past", 'court_date' => '2020-02-02', 'status' => 'published']);
        $line = $this->r->line($past, ['row_version' => 1]);
        $r = $this->stage($past, $line, $w->officer, '"rv-1"', ['given_by_id' => $w->legend]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($w->legend, $this->json($r)['data']['given_by_id']);
    }

    public function testStageStaleAndMissingIfMatchChangeNothingAndARetryOfTheSameEtagIsStale(): void
    {
        $w = $this->w;
        $before = $this->r->snapshot();
        $this->assertProblem($this->stage($w->court, $w->line1, $w->officer, '"rv-3"'), 412, 'stale_resource');
        $this->assertProblem($this->stage($w->court, $w->line1, $w->officer, null), 428, 'precondition_required');
        $this->assertSame($before, $this->r->snapshot());
        // A replayed stage (the same If-Match) never applies twice: the first moved the version on.
        $this->assertSame(200, $this->stage($w->court, $w->line1, $w->officer, '"rv-4"')->status);
        $this->assertProblem($this->stage($w->court, $w->line1, $w->officer, '"rv-4"'), 412, 'stale_resource');
        $this->assertSame(5, (int) $w->lineRow($w->line1)['row_version']);
    }

    public function testRunWritesAreRefusedCrossTenantAndForALineOfAnotherCourt(): void
    {
        $w = $this->w;
        $before = $this->r->snapshot();
        foreach ([$w->stranger, $w->farOfficer, $w->parkOfficer] as $outsider) {
            $this->assertProblem($this->stage($w->court, $w->line1, $outsider, '"rv-4"'), 403, 'forbidden');
            $this->assertProblem($this->guarded('DELETE', $this->path($w->court, $w->line1, '/stage'), $outsider, '"rv-4"'), 403, 'forbidden');
            $this->assertProblem($this->guarded('POST', $this->path($w->court, $w->line1, '/skip'), $outsider, '"rv-4"'), 403, 'forbidden');
            $this->assertProblem($this->send('POST', $this->path($w->court, $w->line1, '/pass-to-local'), $outsider), 403, 'forbidden');
        }
        // A line of another court under this court's path is 404, whoever asks.
        $this->assertProblem($this->stage($w->court, $w->farLine, $w->officer, '"rv-1"'), 404, 'not_found');
        $this->assertProblem($this->guarded('POST', $this->path($w->court, $w->farLine, '/skip'), $w->officer, '"rv-1"'), 404, 'not_found');
        $this->assertProblem($this->send('POST', $this->path($w->court, $w->farLine, '/pass-to-local'), $w->officer), 404, 'not_found');
        $this->assertProblem($this->stage(2147000000, $w->line1, $w->officer, '"rv-4"'), 404, 'not_found');
        $this->assertSame($before, $this->r->snapshot());
    }

    // ---- unstage ----------------------------------------------------------------------------------------------------

    public function testUnstageReturnsTheLineToPlannedAndClearsTheCapture(): void
    {
        $w = $this->w;
        $etag = $this->json($this->stage($w->court, $w->line1, $w->officer, '"rv-4"', ['public_comment' => 'Read']))['data']['etag'];
        $this->assertProblem($this->guarded('DELETE', $this->path($w->court, $w->line1, '/stage'), $w->officer, '"rv-4"'), 412, 'stale_resource');
        $r = $this->guarded('DELETE', $this->path($w->court, $w->line1, '/stage'), $w->officer, $etag);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtLine');
        $d = $this->json($r)['data'];
        $this->assertSame('planned', $d['status']);
        $this->assertNull($d['given_by_id']);
        $this->assertNull($d['public_comment']);
        $this->assertSame('"rv-6"', $this->header($r, 'ETag'));
        // Not staged any more: 409, nothing changes.
        $before = $this->r->snapshot();
        $this->assertProblem($this->guarded('DELETE', $this->path($w->court, $w->line1, '/stage'), $w->officer, '"rv-6"'), 409, 'conflict');
        $this->assertProblem($this->guarded('DELETE', $this->path($w->done, $w->doneLine, '/stage'), $w->officer, '"rv-2"'), 409, 'conflict');
        $this->assertProblem($this->guarded('DELETE', $this->path($w->court, $w->line1, '/stage'), $w->officer, null), 428, 'precondition_required');
        $this->assertSame($before, $this->r->snapshot());
    }

    // ---- skip -------------------------------------------------------------------------------------------------------

    public function testSkipCancelsAPlannedOrStagedLineButNeverAGivenOne(): void
    {
        $w = $this->w;
        $r = $this->guarded('POST', $this->path($w->court, $w->line2, '/skip'), $w->officer, '"rv-7"');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtLine');
        $this->assertSame('cancelled', $this->json($r)['data']['status']);
        $this->assertSame('"rv-8"', $this->header($r, 'ETag'));
        $staged = $this->r->staged($w->court);
        $this->assertSame(200, $this->guarded('POST', $this->path($w->court, $staged, '/skip'), $w->officer, '"rv-1"')->status);
        $this->assertSame('cancelled', $w->lineRow($staged)['status']);
        $given = $this->r->line($w->court, ['status' => 'given', 'row_version' => 3]);
        $before = $this->r->snapshot();
        $this->assertProblem($this->guarded('POST', $this->path($w->court, $given, '/skip'), $w->officer, '"rv-3"'), 409, 'conflict');
        $this->assertProblem($this->guarded('POST', $this->path($w->court, $w->line1, '/skip'), $w->officer, '"rv-2"'), 412, 'stale_resource');
        $this->assertProblem($this->guarded('POST', $this->path($w->done, $w->doneLine, '/skip'), $w->officer, '"rv-2"'), 409, 'conflict');
        $draftLine = $this->r->line($w->draft, ['row_version' => 1]);
        $before = $this->r->snapshot();
        $this->assertProblem($this->guarded('POST', $this->path($w->draft, $draftLine, '/skip'), $w->officer, '"rv-1"'), 409, 'conflict');
        $this->assertProblem($this->send('POST', $this->path($w->court, $w->line1, '/skip'), $w->officer, ['why' => 'x'], ['headers' => ['headers' => ['If-Match' => '"rv-4"']]]), 415, 'unsupported_media_type');
        $this->assertSame($before, $this->r->snapshot());
    }

    // ---- pass to local ----------------------------------------------------------------------------------------------

    public function testPassToLocalPassesTheRecommendationDownAndRemovesTheLine(): void
    {
        $w = $this->w;
        $line = $this->r->line($w->court, ['recommendations_id' => $w->rec, 'row_version' => 1]);
        $r = $this->send('POST', $this->path($w->court, $line, '/pass-to-local'), $w->officer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertNull($w->lineRow($line));
        $rec = $this->r->recRow($w->rec);
        $this->assertSame(1, (int) $rec['passed_to_local']);
        $this->assertSame($w->officer, (int) $rec['passed_to_local_by']);
        $this->assertNull($rec['deleted_by'], 'passing down is not closing');
    }

    public function testPassToLocalRefusesWalkOnsResolvedLinesClosedRecommendationsAndOutsiders(): void
    {
        $w = $this->w;
        $staged = $this->r->staged($w->court, ['recommendations_id' => $w->rec]);
        $closed = $this->r->line($w->court, ['recommendations_id' => $w->deletedRec, 'row_version' => 1]);
        $doneRec = $this->r->line($w->done, ['recommendations_id' => $w->rec, 'row_version' => 1]);
        // A park officer manages the park court, but passing to local needs kingdom create over the recipient's kingdom.
        $parkLine = $this->r->line($w->parkCourt, ['recommendations_id' => $w->rec, 'row_version' => 1]);
        $before = $this->r->snapshot();
        foreach ([$w->line1, $staged, $closed] as $line) {
            $this->assertProblem($this->send('POST', $this->path($w->court, $line, '/pass-to-local'), $w->officer), 409, 'conflict');
        }
        $this->assertProblem($this->send('POST', $this->path($w->done, $doneRec, '/pass-to-local'), $w->officer), 409, 'conflict');
        $this->assertProblem($this->send('POST', $this->path($w->parkCourt, $parkLine, '/pass-to-local'), $w->parkOfficer), 403, 'forbidden');
        // A kingdom officer with edit (not create) authority manages the court but may not pass a recommendation down.
        $this->assertProblem($this->send('POST', $this->path($w->parkCourt, $parkLine, '/pass-to-local'), $w->recorder), 403, 'forbidden');
        $this->assertSame($before, $this->r->snapshot());
        $this->assertSame(0, (int) $this->r->recRow($w->rec)['passed_to_local']);
    }

    public function testPassToLocalOfARecommendationTheCallerMayNotSeeIsRefusedLikeAnyOther(): void
    {
        $w = $this->w;
        // A far-kingdom recipient's recommendation, on this court: the kingdom officer has no authority over the recipient's kingdom.
        $farRec = $this->r->rec($this->r->farRecipient, $w->ka, 1);
        $line = $this->r->line($w->court, ['mundane_id' => $this->r->farRecipient, 'recommendations_id' => $farRec, 'row_version' => 1]);
        $before = $this->r->snapshot();
        $this->assertProblem($this->send('POST', $this->path($w->court, $line, '/pass-to-local'), $w->officer), 403, 'forbidden');
        $this->assertSame($before, $this->r->snapshot());
    }

    // ---- acting key -------------------------------------------------------------------------------------------------

    public function testAnActingKeyRunsCourtAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->officer];
        $far = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer];
        $r = $this->stage($w->court, $w->line1, null, '"rv-4"', [], ['key' => $key]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $audit = $this->writeAudit();
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->officer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('stageCourtLine', $audit[0]['operation']);
        $this->assertProblem($this->guarded('DELETE', $this->path($w->court, $w->line1, '/stage'), null, '"rv-5"', null, ['key' => $far]), 403, 'forbidden');
        // Pass to local runs the recommendation's own rule as the owner: the passer recorded is the key's owner.
        $line = $this->r->line($w->court, ['recommendations_id' => $w->rec, 'row_version' => 1]);
        $this->assertSame(204, $this->send('POST', $this->path($w->court, $line, '/pass-to-local'), null, null, ['key' => $key])->status);
        $this->assertSame($w->officer, (int) $this->r->recRow($w->rec)['passed_to_local_by']);
        $this->assertSame((string) $w->officer, (string) $this->writeAudit()[0]['actor_mundane_id']);
    }
}
