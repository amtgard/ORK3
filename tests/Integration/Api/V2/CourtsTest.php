<?php

declare(strict_types=1);

/**
 * The Courts read routes (catalog section 11) through the real kernel and the compiled routes. Run
 * `php tools/api-spec/build.php` first (assertBoundary reads the built spec).
 *
 * Fixtures: a kingdom with a park, a kingdom-court set, a park court, a court with lines, notes and an artisan; a
 * kingdom officer (edit authority), a park officer, a far-kingdom officer, a stranger and a recipient. No real
 * account is used; rows are removed in tearDown.
 */
final class CourtsTest extends ApiTestCase
{
    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $park;
    private int $farKingdom;
    private int $officer;     // kingdom edit
    private int $parkOfficer; // park edit
    private int $farOfficer;  // other kingdom edit
    private int $stranger;
    private int $recipient;
    private int $recorder;
    private int $kcourt;      // kingdom court with lines and notes
    private int $pcourt;      // park court
    private int $oldCourt;    // published, past, nothing recorded
    private int $stalledCourt;
    private int $doneCourt;   // complete
    private int $line1;
    private int $line2;
    private int $line3;       // backed by a Monarchy Only recommendation
    private int $note1;
    private int $rec;
    private int $doneLine;
    private int $hiddenCiteLine;
    private int $revokedLine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = 'CT' . bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "CTK$t", 'abbreviation' => 'CK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "CTP$t", 'abbreviation' => 'CP', 'active' => 'Active']);
        $this->farKingdom = $this->fx->insert('kingdom', ['name' => "CTF$t", 'abbreviation' => 'CF', 'parent_kingdom_id' => 0, 'active' => 'Active']);

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $this->officer = $this->fx->player($home + $plain);
        $this->parkOfficer = $this->fx->player($home + $plain);
        $this->farOfficer = $this->fx->player(['kingdom_id' => $this->farKingdom, 'park_id' => 0] + $plain);
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->recipient = $this->fx->player(['persona' => "Recip$t", 'given_name' => "Given$t", 'surname' => "Sur$t", 'email' => "mail$t@example.org"] + $home + $plain);
        $this->recorder = $this->fx->player(['persona' => "Scribe$t"] + $home + $plain);
        $auth = ['event_id' => 0, 'unit_id' => 0, 'role' => 'edit'];
        $this->fx->insert('authorization', ['mundane_id' => $this->officer, 'kingdom_id' => $this->kingdom, 'park_id' => 0] + $auth);
        $this->fx->insert('authorization', ['mundane_id' => $this->parkOfficer, 'kingdom_id' => 0, 'park_id' => $this->park] + $auth);
        $this->fx->insert('authorization', ['mundane_id' => $this->farOfficer, 'kingdom_id' => $this->farKingdom, 'park_id' => 0] + $auth);

        $court = fn (array $v) => $this->fx->insert('court', $v + ['kingdom_id' => $this->kingdom, 'park_id' => 0, 'status' => 'published', 'mode' => 'plan', 'created_by' => $this->officer]);
        $future = $this->dbDate(30);
        $past = $this->dbDate(-20);
        $this->kcourt = $court(['name' => "$t Crown", 'court_date' => $future, 'recorder_mundane_id' => $this->recorder]);
        $this->pcourt = $court(['name' => "$t Park", 'court_date' => $future, 'park_id' => $this->park]);
        $this->oldCourt = $court(['name' => "$t Old", 'court_date' => $past, 'recorder_mundane_id' => $this->recorder]);
        $this->stalledCourt = $court(['name' => "$t Stalled", 'court_date' => $past]);
        $this->doneCourt = $court(['name' => "$t Done", 'court_date' => $past, 'status' => 'complete']);

        $ka = (int) $this->pdo->query('SELECT kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward ORDER BY kingdomaward_id LIMIT 1')->fetchColumn();
        $line = fn (int $court, int $order, array $v = []) => $this->fx->insert('court_award', $v + [
            'court_id' => $court, 'mundane_id' => $this->recipient, 'kingdomaward_id' => $ka, 'sort_order' => $order, 'status' => 'planned',
            'row_version' => 4, 'public_comment' => '', 'notes' => '',
        ]);
        $this->line1 = $line($this->kcourt, 1, ['public_comment' => 'For service.', 'rank' => 2]);
        $this->line2 = $line($this->kcourt, 2, ['row_version' => 7, 'status' => 'announced']);
        $this->rec = $this->fx->insert('recommendations', [
            'mundane_id' => $this->stranger, 'kingdomaward_id' => $ka,
            'reason' => "SECRETREASON$t", 'monarchy_only' => 1, 'recommended_by_id' => $this->parkOfficer, 'mask_giver' => 0,
        ]);
        $this->line3 = $line($this->kcourt, 3, ['mundane_id' => $this->stranger, 'recommendations_id' => $this->rec]);
        $this->fx->insert('court_award_artisan', ['court_award_id' => $this->line1, 'mundane_id' => $this->recorder, 'contribution' => 'Calligraphy']);
        $this->note1 = $this->fx->insert('court_note', ['court_id' => $this->kcourt, 'title' => 'Opening', 'details' => 'Welcome', 'sort_order' => 0, 'row_version' => 1]);
        $line($this->stalledCourt, 1, ['status' => 'staged']);
        $this->doneLine = $line($this->doneCourt, 1, ['status' => 'given', 'public_comment' => 'Done well']);
        $this->fx->insert('court_award_artisan', ['court_award_id' => $this->doneLine, 'mundane_id' => $this->recorder, 'contribution' => 'Binding']);
        // A given line whose citation IS a hidden recommendation's reason: the report withholds it.
        $this->hiddenCiteLine = $line($this->doneCourt, 2, ['status' => 'given', 'recommendations_id' => $this->rec, 'public_comment' => "SECRETREASON$t"]);
        // A given line whose ledger award was revoked: the report leaves it out.
        $revoked = $this->fx->insert('awards', ['revoked' => 1, 'mundane_id' => $this->recipient]);
        $this->revokedLine = $line($this->doneCourt, 3, ['status' => 'given', 'award_id' => $revoked]);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function as(int $actor, string $path, array $query = []): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, ['actor' => $actor, 'query' => $query, 'key' => ['key_type' => 'secret', 'scopes' => ['courts:read']]]);
    }

    private function ids(array $rows, string $field = 'court_id'): array
    {
        return array_column($rows, $field);
    }

    // ---- boundary ---------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $q = ['kingdom_id' => $this->kingdom];
        $this->assertBoundary('listCourts', [], null, $q);
        $this->assertBoundary('listCourtsAttention', [], null, $q + ['reason' => 'unrecorded']);
        $this->assertBoundary('listCourtsAttention', [], null, $q + ['reason' => 'stalled']);
        $this->assertBoundary('getCourt', ['court_id' => $this->kcourt]);
        $this->assertBoundary('getCourtState', ['court_id' => $this->kcourt]);
    }

    // ---- GET /courts ------------------------------------------------------------------------------------------

    public function testListKingdomOwnCourtsOnlyByDefault(): void
    {
        $r = $this->as($this->officer, '/v2/courts', ['kingdom_id' => $this->kingdom]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtSummary');
        $body = $this->json($r);
        $this->assertEqualsCanonicalizing([$this->kcourt, $this->oldCourt, $this->stalledCourt, $this->doneCourt], $this->ids($body['data']));
        $this->assertSame(4, $body['meta']['count']);
        $k = $body['data'][array_search($this->kcourt, $this->ids($body['data']), true)];
        $this->assertSame(3, $k['award_count']);
        $this->assertSame('plan', $k['mode']);
        $this->assertNull($k['park_id']);
        $this->assertNull($k['occurrence_id']);
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
    }

    public function testListIncludeParkCourtsAndParkScope(): void
    {
        $all = $this->json($this->as($this->officer, '/v2/courts', ['kingdom_id' => $this->kingdom, 'include_park_courts' => 'true']))['data'];
        $this->assertContains($this->pcourt, $this->ids($all));
        $this->assertContains($this->kcourt, $this->ids($all));
        // A park alone names its kingdom; only that park's courts come back.
        $r = $this->as($this->parkOfficer, '/v2/courts', ['park_id' => $this->park]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $park = $this->json($r)['data'];
        $this->assertSame([$this->pcourt], $this->ids($park));
        $this->assertSame($this->park, $park[0]['park_id']);
        $this->assertSame("CTP{$this->tag}", $park[0]['park_name']);
    }

    public function testListPolicyOutcomes(): void
    {
        $q = ['kingdom_id' => $this->kingdom];
        $this->assertSame(403, $this->as($this->stranger, '/v2/courts', $q)->status);
        $this->assertSame(403, $this->as($this->farOfficer, '/v2/courts', $q)->status);
        // A park officer manages the park, not the kingdom's own courts.
        $this->assertSame(403, $this->as($this->parkOfficer, '/v2/courts', $q)->status);
        $this->assertSame(404, $this->as($this->officer, '/v2/courts', ['kingdom_id' => 2147000000])->status);
        $this->assertSame(404, $this->as($this->officer, '/v2/courts')->status);
        $this->assertSame(404, $this->as($this->officer, '/v2/courts', ['kingdom_id' => $this->farKingdom, 'park_id' => $this->park])->status);
        $this->assertSame(422, $this->as($this->officer, '/v2/courts', ['kingdom_id' => 0])->status);
    }

    // ---- reads have no side effects -----------------------------------------------------------------------------

    private function notifications(): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE type = 'court_awaiting_record' AND mundane_id IN (?, ?)");
        $st->execute([$this->recorder, $this->officer]);
        return (int) $st->fetchColumn();
    }

    public function testListsNeverCallTheNotifier(): void
    {
        $before = $this->notifications();
        foreach ([['/v2/courts', []], ['/v2/courts/attention', ['reason' => 'unrecorded']], ['/v2/courts/attention', ['reason' => 'stalled']]] as [$path, $query]) {
            $r = $this->as($this->officer, $path, $query + ['kingdom_id' => $this->kingdom]);
            $this->assertSame(200, $r->status, $path . (string) $r->body);
        }
        // The old court is published, past and unrecorded with a recorder: the website would notify. The API must not.
        $this->assertSame($before, $this->notifications());
        $this->assertSame(0, $this->notifications());
    }

    // ---- unrecorded and stalled ---------------------------------------------------------------------------------

    public function testUnrecordedAndStalled(): void
    {
        $un = $this->json($this->as($this->officer, '/v2/courts/attention', ['reason' => 'unrecorded', 'kingdom_id' => $this->kingdom]));
        $this->assertSame([$this->oldCourt], $this->ids($un['data']));
        $this->assertSame('published', $un['data'][0]['status']);
        $this->assertSame($this->recorder, $un['data'][0]['recorder_id']);
        $this->assertSame(20, $un['data'][0]['days_since']);

        $r = $this->as($this->officer, '/v2/courts/attention', ['reason' => 'stalled', 'kingdom_id' => $this->kingdom]);
        $this->assertMatchesSchema($r, 'CourtAttention');
        $st = $this->json($r)['data'];
        $this->assertSame([$this->stalledCourt], $this->ids($st));
        $this->assertSame(1, $st[0]['staged_count']);
        $this->assertNull($st[0]['recorder_id']);
        $this->assertSame(403, $this->as($this->stranger, '/v2/courts/attention', ['reason' => 'stalled', 'kingdom_id' => $this->kingdom])->status);
        $this->assertSame(422, $this->as($this->officer, '/v2/courts/attention', ['kingdom_id' => $this->kingdom])->status, 'a reason is required');
    }

    // ---- GET /courts/{id} ---------------------------------------------------------------------------------------

    public function testGetCourtWithLinesNotesAndEtags(): void
    {
        $r = $this->as($this->officer, '/v2/courts/' . $this->kcourt);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Court');
        $d = $this->json($r)['data'];
        $this->assertSame("{$this->tag} Crown", $d['name']);
        $this->assertSame($this->kingdom, $d['kingdom_id']);
        $this->assertNull($d['park_id']);
        $this->assertSame('plan', $d['mode']);
        $this->assertSame($this->recorder, $d['recorder_id']);
        $this->assertSame("Scribe{$this->tag}", $d['recorder_persona']);
        $this->assertFalse($d['held_before_today']);
        $this->assertNull($d['last_printed_at']);
        $this->assertSame([$this->line1, $this->line2, $this->line3], array_column($d['lines'], 'line_id'));
        $this->assertSame(['"rv-4"', '"rv-7"', '"rv-4"'], array_column($d['lines'], 'etag'));
        $this->assertSame('For service.', $d['lines'][0]['public_comment']);
        $this->assertSame(2, $d['lines'][0]['rank']);
        $this->assertSame('Calligraphy', $d['lines'][0]['artisans'][0]['contribution']);
        $this->assertSame($this->recipient, $d['lines'][0]['recipient_id']);
        $this->assertTrue($d['lines'][0]['is_walk_on']);
        $this->assertSame([$this->note1], array_column($d['notes'], 'court_note_id'));
        $this->assertSame('Welcome', $d['notes'][0]['details']);
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
    }

    public function testGetCourtMasksHiddenRecommendationLikeTheDomain(): void
    {
        // The handler passes the actor to getCourtAwards, so the masking is the domain's own.
        $expected = (new \Court())->getCourtAwards($this->kcourt, $this->officer);
        $row = array_values(array_filter($expected, fn ($a) => $a['CourtAwardId'] === $this->line3))[0];
        $d = $this->json($this->as($this->officer, '/v2/courts/' . $this->kcourt))['data'];
        $line = array_values(array_filter($d['lines'], fn ($l) => $l['line_id'] === $this->line3))[0];
        $this->assertSame($row['RecReason'] === '' ? null : $row['RecReason'], $line['rec_reason']);
        $this->assertSame($row['RecByPersona'], $line['rec_by_persona']);
        // A caller the visibility rule refuses (the park officer holds no kingdom court authority, so use the actor
        // id 0 path of the domain): with no viewer nothing is revealed, and the API never passes a request viewer.
        $none = (new \Court())->getCourtAwards($this->kcourt, 0);
        $hidden = array_values(array_filter($none, fn ($a) => $a['CourtAwardId'] === $this->line3))[0];
        $this->assertSame('', $hidden['RecReason']);
    }

    public function testRecipientManagerDoesNotLearnAHiddenRecommendation(): void
    {
        $this->fx->insert('authorization', ['mundane_id' => $this->stranger, 'kingdom_id' => $this->kingdom, 'park_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $r = $this->as($this->stranger, '/v2/courts/' . $this->kcourt);
        $this->assertSame(200, $r->status, (string) $r->body);
        $line = array_values(array_filter($this->json($r)['data']['lines'], fn ($l) => $l['line_id'] === $this->line3))[0];
        $this->assertNull($line['rec_reason']);
        $this->assertNull($line['recommendation_id']);
        $this->assertTrue($line['is_walk_on']);
        $this->assertFalse($line['rec_monarchy_only']);
        $this->assertStringNotContainsString("SECRETREASON{$this->tag}", (string) $r->body);
    }

    public function testGetCourtPolicyAndUnknown(): void
    {
        $this->assertSame(403, $this->as($this->stranger, '/v2/courts/' . $this->kcourt)->status);
        $this->assertSame(403, $this->as($this->farOfficer, '/v2/courts/' . $this->kcourt)->status);
        $this->assertSame(404, $this->as($this->officer, '/v2/courts/2147000000')->status);
        $this->assertSame(404, $this->as($this->officer, '/v2/courts/0')->status);
        // A park officer reads the park's court, not the kingdom's.
        $this->assertSame(200, $this->as($this->parkOfficer, '/v2/courts/' . $this->pcourt)->status);
        $this->assertSame(403, $this->as($this->parkOfficer, '/v2/courts/' . $this->kcourt)->status);
    }

    // ---- GET /courts/{id}/state ---------------------------------------------------------------------------------

    public function testStateUsesItsHashAsEtagAndAnswers304(): void
    {
        $r = $this->as($this->officer, '/v2/courts/' . $this->kcourt . '/state');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtState');
        $d = $this->json($r)['data'];
        $this->assertSame('"' . $d['version'] . '"', $this->header($r, 'ETag'));
        $this->assertSame('plan', $d['mode']);
        $this->assertSame('published', $d['court_status']);
        $this->assertSame([$this->line1, $this->line2, $this->line3], array_column($d['lines'], 'line_id'));
        $this->assertSame('"rv-7"', $d['lines'][1]['etag']);
        $opts = ['actor' => $this->officer, 'key' => ['key_type' => 'secret', 'scopes' => ['courts:read']], 'headers' => ['If-None-Match' => $this->header($r, 'ETag')]];
        $this->assertSame(304, $this->call('GET', '/v2/courts/' . $this->kcourt . '/state', $opts)->status);

        // Any line edit flips the version, so the old tag no longer matches.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'court_award SET row_version = row_version + 1 WHERE court_award_id = ?')->execute([$this->line1]);
        $again = $this->call('GET', '/v2/courts/' . $this->kcourt . '/state', $opts);
        $this->assertSame(200, $again->status);
        $this->assertNotSame($d['version'], $this->json($again)['data']['version']);
    }

    public function testStateWritesNothing(): void
    {
        $snapshot = function (): array {
            $st = $this->pdo->prepare('SELECT court_award_id, status, sort_order, row_version, modified FROM ' . DB_PREFIX . 'court_award WHERE court_id = ? ORDER BY court_award_id');
            $st->execute([$this->kcourt]);
            $c = $this->pdo->prepare('SELECT status, mode, modified, last_printed_at FROM ' . DB_PREFIX . 'court WHERE court_id = ?');
            $c->execute([$this->kcourt]);
            $n = $this->pdo->prepare('SELECT court_note_id, sort_order, row_version, modified FROM ' . DB_PREFIX . 'court_note WHERE court_id = ?');
            $n->execute([$this->kcourt]);
            return [$st->fetchAll(PDO::FETCH_ASSOC), $c->fetchAll(PDO::FETCH_ASSOC), $n->fetchAll(PDO::FETCH_ASSOC)];
        };
        $before = $snapshot();
        foreach (['/v2/courts/' . $this->kcourt, '/v2/courts/' . $this->kcourt . '/state'] as $path) {
            $this->assertSame(200, $this->as($this->officer, $path)->status);
        }
        $this->assertSame($before, $snapshot());
    }

    public function testStateAndCourtPolicyOutcomes(): void
    {
        $this->assertSame(403, $this->as($this->stranger, '/v2/courts/' . $this->kcourt . '/state')->status);
        $this->assertSame(404, $this->as($this->officer, '/v2/courts/2147000000/state')->status);
    }

    // ---- GET /courts/{id}/lines and /notes ------------------------------------------------------------------------

    public function testLinesCarryTheirEtagInTheBody(): void
    {
        $r = $this->as($this->officer, '/v2/courts/' . $this->kcourt . '/lines');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtLine');
        $body = $this->json($r);
        $this->assertSame([$this->line1, $this->line2, $this->line3], array_column($body['data'], 'line_id'));
        $this->assertSame(['"rv-4"', '"rv-7"', '"rv-4"'], array_column($body['data'], 'etag'));
        $this->assertSame(3, $body['meta']['count']);
        $this->assertSame([], $this->json($this->as($this->officer, '/v2/courts/' . $this->pcourt . '/lines'))['data']);
    }

    public function testLinesAndNotesPolicy(): void
    {
        foreach (['lines', 'notes'] as $sub) {
            $path = '/v2/courts/' . $this->kcourt . '/' . $sub;
            $this->assertSame(403, $this->as($this->stranger, $path)->status, $sub);
            $this->assertSame(403, $this->as($this->farOfficer, $path)->status, $sub);
            $this->assertSame(403, $this->as($this->parkOfficer, $path)->status, $sub);
            $this->assertSame(404, $this->as($this->officer, '/v2/courts/2147000000/' . $sub)->status, $sub);
        }
    }

    public function testLinesMaskHiddenRecommendationForTheRecipientManager(): void
    {
        $this->fx->insert('authorization', ['mundane_id' => $this->stranger, 'kingdom_id' => $this->kingdom, 'park_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $r = $this->as($this->stranger, '/v2/courts/' . $this->kcourt . '/lines');
        $line = array_values(array_filter($this->json($r)['data'], fn ($l) => $l['line_id'] === $this->line3))[0];
        $this->assertNull($line['rec_reason']);
        $this->assertNull($line['recommendation_id']);
        $this->assertStringNotContainsString("SECRETREASON{$this->tag}", (string) $r->body);
    }

    public function testNotes(): void
    {
        $r = $this->as($this->officer, '/v2/courts/' . $this->kcourt . '/notes');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtNote');
        $d = $this->json($r)['data'];
        $this->assertSame([$this->note1], array_column($d, 'court_note_id'));
        $this->assertSame(['court_note_id', 'title', 'details', 'sort_order'], array_keys($d[0]));
    }

    public function testLinesAndNotesBoundary(): void
    {
        $this->assertBoundary('listCourtLines', ['court_id' => $this->kcourt]);
        $this->assertBoundary('listCourtNotes', ['court_id' => $this->kcourt]);
    }

    // ---- court reports (login-only) --------------------------------------------------------------------

    private function report(?int $actor, string $path, array $query = []): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, ['query' => $query, 'key' => ['key_type' => 'secret', 'scopes' => ['courts:read']]] + ($actor !== null ? ['actor' => $actor] : []));
    }

    public function testReportBoundary(): void
    {
        $this->assertBoundary('listCourtReports', [], null, ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('getCourtReport', ['court_id' => $this->doneCourt]);
    }

    public function testReportsNeedASignedInCaller(): void
    {
        $this->assertProblem($this->report(null, '/v2/court-reports', ['kingdom_id' => $this->kingdom]), 401, 'actor_required');
        $this->assertProblem($this->report(null, '/v2/court-reports/' . $this->doneCourt), 401, 'actor_required');
        // Any signed-in player may read them, as on the website (no manager role needed).
        $this->assertSame(200, $this->report($this->stranger, '/v2/court-reports', ['kingdom_id' => $this->kingdom])->status);
    }

    public function testReportListCountsGivenHonorsAndHasNoCacheHint(): void
    {
        $r = $this->report($this->stranger, '/v2/court-reports', ['kingdom_id' => $this->kingdom]);
        $this->assertMatchesSchema($r, 'CourtReport');
        $d = $this->json($r)['data'];
        // Only the complete court appears; the revoked line is not counted (two of its three lines are given and live).
        $this->assertSame([$this->doneCourt], array_column($d, 'court_id'));
        $this->assertSame(2, $d[0]['given_count']);
        $this->assertNull($d[0]['park_id']);
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
        $this->assertStringNotContainsString('public', $this->header($r, 'Cache-Control'));
        // A window that excludes the court date lists nothing.
        $none = $this->report($this->stranger, '/v2/court-reports', ['kingdom_id' => $this->kingdom, 'from' => date('Y-m-d', strtotime('-5 days')), 'to' => date('Y-m-d')]);
        $this->assertSame([], $this->json($none)['data']);
        $byPark = $this->report($this->stranger, '/v2/court-reports', ['park_id' => $this->park]);
        $this->assertSame(200, $byPark->status, (string) $byPark->body);
    }

    public function testReportListValidation(): void
    {
        $k = ['kingdom_id' => $this->kingdom];
        $this->assertSame(422, $this->report($this->stranger, '/v2/court-reports')->status);
        $over = $this->report($this->stranger, '/v2/court-reports', $k + ['from' => '2024-01-01', 'to' => '2026-01-02']);
        $this->assertSame(422, $over->status);
        $this->assertContains('query.from', array_column($this->json($over)['errors'] ?? [], 'field'));
        $this->assertSame(200, $this->report($this->stranger, '/v2/court-reports', $k + ['from' => '2025-01-01', 'to' => '2026-01-01'])->status);
        $this->assertSame(422, $this->report($this->stranger, '/v2/court-reports', $k + ['from' => '2026-02-01', 'to' => '2026-01-01'])->status);
        $this->assertSame(422, $this->report($this->stranger, '/v2/court-reports', $k + ['from' => '2026-13-45'])->status);
        $this->assertSame(404, $this->report($this->stranger, '/v2/court-reports', ['kingdom_id' => 2147000000])->status);
        $this->assertSame(404, $this->report($this->stranger, '/v2/court-reports', ['park_id' => $this->park, 'kingdom_id' => $this->farKingdom])->status);
    }

    public function testReportDetailHidesRevokedAndWithholdsHiddenCitations(): void
    {
        $r = $this->report($this->stranger, '/v2/court-reports/' . $this->doneCourt);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CourtReportDetail');
        $d = $this->json($r)['data'];
        $this->assertSame("{$this->tag} Done", $d['name']);
        $this->assertSame("CTK{$this->tag}", $d['kingdom_name']);
        $by = array_column($d['awards'], null, 'line_id');
        $this->assertSame([$this->doneLine, $this->hiddenCiteLine], array_keys($by));
        $this->assertArrayNotHasKey($this->revokedLine, $by);
        $this->assertSame('Done well', $by[$this->doneLine]['citation']);
        $this->assertSame("Recip{$this->tag}", $by[$this->doneLine]['recipient_persona']);
        $this->assertSame('Binding', $by[$this->doneLine]['artisans'][0]['contribution']);
        $this->assertNull($by[$this->hiddenCiteLine]['citation']);
        $this->assertStringNotContainsString("SECRETREASON{$this->tag}", (string) $r->body);
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
    }

    public function testReportDetailOnlyForCompleteCourts(): void
    {
        $this->assertSame(404, $this->report($this->stranger, '/v2/court-reports/' . $this->kcourt)->status);
        $this->assertSame(404, $this->report($this->stranger, '/v2/court-reports/2147000000')->status);
        $this->assertSame(404, $this->report($this->stranger, '/v2/court-reports/0')->status);
    }

    public function testReportsLeakCanary(): void
    {
        foreach (['/v2/court-reports/' . $this->doneCourt, '/v2/court-reports?kingdom_id=' . $this->kingdom] as $path) {
            [$p, $qs] = array_pad(explode('?', $path, 2), 2, '');
            parse_str($qs, $query);
            $raw = (string) $this->report($this->stranger, $p, $query)->body;
            foreach (["Given{$this->tag}", "Sur{$this->tag}", "mail{$this->tag}", '@example.org', 'APIFACTS-'] as $secret) {
                $this->assertStringNotContainsString($secret, $raw, $path);
            }
        }
        $raw = (string) $this->as($this->officer, '/v2/courts/' . $this->kcourt)->body;
        foreach (["Given{$this->tag}", "Sur{$this->tag}", "mail{$this->tag}"] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
    }
}
