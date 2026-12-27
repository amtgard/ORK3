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
        $this->assertBoundary('bulkStageCourtLines', ['court_id' => $w->court]);
        $this->assertBoundary('createCourtPrepopulation', ['court_id' => $w->court]);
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

    /** Wave 3C review I-1: a line drawn from a recommendation is staged at the recommendation's rank or higher. */
    public function testStageKeepsALineAtItsRecommendationsRankOrHigher(): void
    {
        $w = $this->w;
        $rec = $w->fx->insert('recommendations', ['mundane_id' => $w->recipient, 'kingdomaward_id' => $w->ka, 'rank' => 5, 'reason' => 'Ranked', 'monarchy_only' => 0, 'recommended_by_id' => $w->maker, 'mask_giver' => 0]);
        $line = $w->makeLine($w->court, $w->ka, 60, ['recommendations_id' => $rec, 'rank' => 5, 'row_version' => 1]);
        $low = $this->stage($w->court, $line, $w->officer, '"rv-1"', ['rank' => 4]);
        $this->assertProblem($low, 422, 'validation_failed');
        $this->assertStringContainsString('the recommended rank or higher', (string) $low->body, 'the reason reaches the client (re-review: not dropped by sanitise)');
        $this->assertSame('planned', $w->lineRow($line)['status']);
        $r = $this->stage($w->court, $line, $w->officer, '"rv-1"', ['rank' => 6]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(6, $this->json($r)['data']['rank']);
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

    public function testUnstageReturnsTheLineToPlannedAndKeepsTheComment(): void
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
        $this->assertSame('Read', $d['public_comment']);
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

    // ---- bulk staging -----------------------------------------------------------------------------------------------

    public function testBulkStagingStagesEveryPlannedLineUnderTheMonarchAndKeepsAGiverAlreadyChosen(): void
    {
        $w = $this->w;
        $chosen = $this->r->line($w->court, ['given_by_mundane_id' => $w->officer, 'row_version' => 1]);
        $r = $this->send('POST', "/v2/courts/{$w->court}/staging/bulk", $w->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtBulkStaging');
        $d = $this->json($r)['data'];
        $this->assertSame(2, $d['staged']);
        $this->assertSame(2, $d['staged_count']);
        $this->assertSame($this->r->monarch, $d['given_by_id']);
        $byId = array_column($d['lines'], null, 'line_id');
        $this->assertSame('staged', $byId[$w->line1]['status']);
        $this->assertSame($this->r->monarch, $byId[$w->line1]['given_by_id']);
        $this->assertSame('"rv-5"', $byId[$w->line1]['etag']);
        $this->assertSame(2, $byId[$w->line1]['rank'], 'the planned rank is kept');
        $this->assertSame('For service.', $byId[$w->line1]['public_comment'], 'the planned citation is kept');
        $this->assertSame('announced', $byId[$w->line2]['status'], 'announced lines are left alone');
        $this->assertSame($w->officer, $byId[$chosen]['given_by_id'], 'a giver already chosen is kept');
        // Running it again stages nothing more (only lines planned since).
        $again = $this->json($this->send('POST', "/v2/courts/{$w->court}/staging/bulk", $w->officer))['data'];
        $this->assertSame(0, $again['staged']);
        $this->assertSame(2, $again['staged_count']);
        $this->assertSame(5, (int) $w->lineRow($w->line1)['row_version']);
    }

    public function testBulkStagingRefusesCourtsWithoutAMonarchUnpublishedCourtsAndOutsiders(): void
    {
        $w = $this->w;
        $this->r->line($w->parkCourt, ['row_version' => 1]);
        $this->r->line($w->draft, ['row_version' => 1]);
        $before = $this->r->snapshot();
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->parkCourt}/staging/bulk", $w->officer), 409, 'conflict');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->draft}/staging/bulk", $w->officer), 409, 'conflict');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->done}/staging/bulk", $w->officer), 409, 'conflict');
        foreach ([$w->stranger, $w->farOfficer, $w->parkOfficer] as $outsider) {
            $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/staging/bulk", $outsider), 403, 'forbidden');
        }
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->far}/staging/bulk", $w->officer), 403, 'forbidden');
        $this->assertProblem($this->send('POST', '/v2/courts/2147000000/staging/bulk', $w->officer), 404, 'not_found');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/staging/bulk", $w->officer, ['given_by_id' => $w->officer]), 415, 'unsupported_media_type');
        $this->assertSame($before, $this->r->snapshot());
    }

    public function testBulkStagingRefusesALegendMonarchAtACourtHeldTodayOrLater(): void
    {
        $w = $this->w;
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "officer SET mundane_id = ? WHERE kingdom_id = ? AND park_id = 0 AND role = 'Monarch'")->execute([$w->legend, $w->kingdom]);
        $before = $this->r->snapshot();
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/staging/bulk", $w->officer), 409, 'conflict');
        $this->assertSame($before, $this->r->snapshot());
    }

    public function testAnActingKeyBulkStagesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->officer];
        $far = ['key_type' => 'secret', 'scopes' => ['courts:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer];
        $before = $this->r->snapshot();
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/staging/bulk", null, null, ['key' => $far]), 403, 'forbidden');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/prepopulations", null, null, ['key' => $far]), 403, 'forbidden');
        $this->assertSame($before, $this->r->snapshot());
        $r = $this->send('POST', "/v2/courts/{$w->court}/staging/bulk", null, null, ['key' => $key]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame((string) $w->officer, (string) $this->writeAudit()[0]['actor_mundane_id']);
        $this->assertSame('bulkStageCourtLines', $this->writeAudit()[0]['operation']);
    }

    // ---- prepopulation ----------------------------------------------------------------------------------------------

    /** The last completed kingdom court, newer than the W-16 world's own: its ungiven lines are what prepopulation copies. */
    private function lastCourt(): array
    {
        $w = $this->w;
        $last = $w->makeCourt($w->kingdom, ['name' => "{$w->tag} Last", 'court_date' => '2030-03-01', 'status' => 'complete']);
        $lines = [
            'walkOn' => $this->r->line($last, ['kingdomaward_id' => $this->r->ladderKa, 'rank' => 4, 'status' => 'planned', 'notes' => 'carry']),
            'recLine' => $this->r->line($last, ['recommendations_id' => $w->rec, 'rank' => 1, 'status' => 'cancelled', 'public_comment' => 'Kept']),
            'closed' => $this->r->line($last, ['recommendations_id' => $w->deletedRec, 'rank' => 5, 'status' => 'planned']),
            'onCourt' => $this->r->line($last, ['rank' => 2, 'status' => 'planned']),
            'given' => $this->r->line($last, ['rank' => 6, 'status' => 'given']),
        ];
        return ['court' => $last] + $lines;
    }

    public function testPrepopulationCopiesTheLastCourtsUngivenLinesOnceAndSkipsClosedRecommendations(): void
    {
        $w = $this->w;
        $this->lastCourt();
        $r = $this->send('POST', "/v2/courts/{$w->court}/prepopulations", $w->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtPrepopulation');
        $d = $this->json($r)['data'];
        $this->assertSame(2, $d['added']);
        $this->assertSame(1, $d['skipped']);
        $this->assertCount(4, $d['lines']);
        $new = array_values(array_filter($d['lines'], static fn (array $l): bool => !in_array($l['line_id'], [$w->line1, $w->line2], true)));
        $this->assertEqualsCanonicalizing([[$this->r->ladderKa, 4, null], [$w->ka, 1, $w->rec]], array_map(static fn (array $l): array => [$l['kingdom_award_id'], $l['rank'], $l['recommendation_id']], $new));
        foreach ($new as $l) {
            $this->assertSame('planned', $l['status']);
        }
        $this->assertNotContains($w->deletedRec, array_column($d['lines'], 'recommendation_id'));
        // Running it again adds nothing new.
        $again = $this->json($this->send('POST', "/v2/courts/{$w->court}/prepopulations", $w->officer))['data'];
        $this->assertSame(0, $again['added']);
        $this->assertCount(4, $w->lines($w->court));
    }

    public function testPrepopulationRefusesUnpublishedCourtsAndOutsiders(): void
    {
        $w = $this->w;
        $this->lastCourt();
        $before = $this->r->snapshot();
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->draft}/prepopulations", $w->officer), 409, 'conflict');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->done}/prepopulations", $w->officer), 409, 'conflict');
        foreach ([$w->stranger, $w->farOfficer, $w->parkOfficer] as $outsider) {
            $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/prepopulations", $outsider), 403, 'forbidden');
        }
        $this->assertProblem($this->send('POST', '/v2/courts/2147000000/prepopulations', $w->officer), 404, 'not_found');
        $this->assertProblem($this->send('POST', "/v2/courts/{$w->court}/prepopulations", $w->officer, ['from_court_id' => $w->done]), 415, 'unsupported_media_type');
        $this->assertSame($before, $this->r->snapshot());
    }

    /** Review M-3: the recipient of a line backed by a recommendation hidden from them gets the walk-on answers: nothing reveals it. */
    public function testARecipientsOwnLineWithAHiddenRecommendationAnswersLikeAWalkOn(): void
    {
        $w = $this->w;
        $hidden = $this->r->rec($w->officer, $w->ka, 1, "HID{$w->tag}", 2);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'recommendations SET deleted_at = NOW(), deleted_by = ? WHERE recommendations_id = ?')->execute([$w->recorder, $hidden]);
        $own = $this->r->line($w->court, ['mundane_id' => $w->officer, 'recommendations_id' => $hidden, 'row_version' => 1]);
        $walkOn = $this->r->line($w->court, ['mundane_id' => $w->officer, 'row_version' => 1]);
        $a = $this->send('POST', $this->path($w->court, $own, '/pass-to-local'), $w->officer);
        $b = $this->send('POST', $this->path($w->court, $walkOn, '/pass-to-local'), $w->officer);
        $this->assertProblem($a, 409, 'conflict');
        $this->assertSame($this->json($b)['detail'], $this->json($a)['detail'], 'the same answer as a walk-on');
        $this->assertSame(0, (int) $this->r->recRow($hidden)['passed_to_local']);
        // Staging is not refused for a closed recommendation the recipient cannot know about (finalize refuses it neutrally).
        $r = $this->stage($w->court, $own, $w->officer, '"rv-1"');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertStringNotContainsString("HID{$w->tag}", (string) $r->body);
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
