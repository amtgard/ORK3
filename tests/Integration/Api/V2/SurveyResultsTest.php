<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/SurveysReadFixture.php';

use Ork\Api\V2\Support\SurveyResultsMapping;

/**
 * R-17.3: results, results kingdoms, response rows and the CSV export through the real kernel and the compiled routes
 * (run `php tools/api-spec/build.php` first). Identity follows each response's stored consent (P2-26).
 *
 * Fixtures: kingdom K with park P, far kingdom F. Survey S (K, data gate on): a single-choice question (Alpha, Bravo)
 * and a paragraph question, with three stored responses as SurveyResponse stores them: FULL by respondent R (identity
 * kept), PARTIAL (no identity, K, a tenure band) and ANONYMOUS. The partial and anonymous answers start with formula
 * payloads. Survey G (K, data gate OFF): R answers through SurveyResponse::submit asking for full consent, which the
 * domain stores anonymous. Viewers: the K officer (manager), the P officer (shared viewer once S shares results), an F
 * officer, an ORK admin, a stranger.
 */
final class SurveyResultsTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['surveys:read']];
    private const ADMIN_KEY = ['key_type' => 'secret', 'scopes' => ['surveys:read', 'admin:read']];

    private SurveysReadFixture $sf;
    private int $k;
    private int $park;
    private int $far;
    private int $resp;
    private int $kOfficer;
    private int $parkOfficer;
    private int $farOfficer;
    private int $admin;
    private int $stranger;
    private int $survey;
    private int $gateOff;
    private int $single;
    private int $text;
    private string $respPersona;

    protected function setUp(): void
    {
        parent::setUp();
        $sf = $this->sf = new SurveysReadFixture($this->pdo);
        $this->k = $sf->kingdom('Home');
        $this->park = $sf->park($this->k, 'Park');
        $this->far = $sf->kingdom('Far');
        $this->resp = $sf->player('RESPCANARY', $this->k, $this->park);
        $this->respPersona = "{$sf->tag} RESPCANARY";
        $this->kOfficer = $sf->player('KOfficer', $this->k, $this->park);
        $this->parkOfficer = $sf->player('POfficer', $this->k, $this->park);
        $this->farOfficer = $sf->player('FOfficer', $this->far, 0);
        $this->admin = $sf->player('Admin', $this->far, 0);
        $this->stranger = $sf->player('Stranger', $this->k, $this->park);
        $sf->grant($this->kOfficer, 'kingdom', $this->k);
        $sf->grant($this->parkOfficer, 'park', $this->park);
        $sf->grant($this->farOfficer, 'kingdom', $this->far);
        $sf->grant($this->admin, 'admin');

        $this->survey = $sf->survey($this->kOfficer, ['scope_id' => $this->k, 'title' => "{$sf->tag} Results survey"]);
        $page = $sf->page($this->survey);
        $this->single = $sf->question($this->survey, $page, 'single', 'Pick one', ['sort_order' => 0]);
        $alpha = $sf->option($this->single, 'Alpha', 0);
        $bravo = $sf->option($this->single, 'Bravo', 1);
        $this->text = $sf->question($this->survey, $page, 'paragraph', 'Say more', ['sort_order' => 1]);
        $rating = $sf->question($this->survey, $page, 'rating', 'Rate it', ['sort_order' => 2]);

        $full = $sf->response($this->survey, 'full', $this->resp, $this->k, ['tenure_months' => 75, 'submitted_at' => '2026-11-10 14:30:00', 'duration_seconds' => 95]);
        $partial = $sf->response($this->survey, 'partial', null, $this->k, ['tenure_months' => 36, 'submitted_at' => '2026-11-11 00:00:00']);
        $anon = $sf->response($this->survey, 'anonymous', null, null, ['submitted_at' => '2026-11-12 00:00:00']);
        $sf->answer($full, $this->single, ['option_id' => $alpha]);
        $sf->answer($full, $this->text, ['value_text' => 'FULLTEXT answer']);
        $sf->answer($partial, $this->single, ['option_id' => $bravo]);
        $sf->answer($full, $rating, ['value_num' => 4]);
        $sf->answer($partial, $rating, ['value_num' => 2]);
        $sf->answer($partial, $this->text, ['value_text' => "\n=HYPERLINK(\"http://evil.example\")"]);
        $sf->answer($anon, $this->text, ['value_text' => '＝SUM(1)']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "survey SET response_count = 3 WHERE survey_id = {$this->survey}");

        $this->gateOff = $sf->survey($this->kOfficer, ['scope_id' => $this->k, 'title' => "{$sf->tag} Gate off", 'data_gate_enabled' => 0]);
        $sf->question($this->gateOff, $sf->page($this->gateOff), 'short_text', 'Anything?');
        $r = (new SurveyResponse())->submit($this->gateOff, $this->resp, [], 'full', 30, false, true);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('anonymous', $r['Consent'], 'a gate-off survey stores every response anonymous');
    }

    protected function tearDown(): void
    {
        if (isset($this->sf)) {
            $this->sf->cleanup();
            unset($this->sf);
        }
        parent::tearDown();
    }

    private function get(string $path, array $query = [], ?int $actor = null, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        $opts = ['query' => $query, 'key' => $key];
        if ($actor !== null) {
            $opts['actor'] = $actor;
        }
        return $this->call('GET', $path, $opts);
    }

    private function ok(string $path, string $schema, array $query = [], ?int $actor = null, array $key = self::KEY): array
    {
        $r = $this->get($path, $query, $actor, $key);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, $schema);
        return $this->json($r);
    }

    private function csv(array $query = [], int $actor = 0, array $key = self::KEY, ?int $surveyId = null): string
    {
        $r = $this->get('/v2/surveys/' . ($surveyId ?? $this->survey) . '/export.csv', $query, $actor ?: $this->kOfficer, $key);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNotNull($r->emit, 'a stream response');
        ob_start();
        ($r->emit)();
        return (string) ob_get_clean();
    }

    private function activity(string $action, int $actor): int
    {
        return $this->sf->count('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_activity WHERE survey_id = ? AND mundane_id = ? AND action = ?', [$this->survey, $actor, $action]);
    }

    public function testBoundaries(): void
    {
        $this->assertBoundary('getSurveyResults', ['survey_id' => $this->survey]);
        $this->assertBoundary('listSurveyResultsKingdoms', ['survey_id' => $this->survey]);
        $this->assertBoundary('listSurveyResponses', ['survey_id' => $this->survey]);
        $this->assertBoundary('getSurveyExportCsv', ['survey_id' => $this->survey]);
    }

    public function testResponseRowsCarryIdentityOnlyForFullConsent(): void
    {
        foreach ([[$this->kOfficer, self::KEY], [$this->admin, self::ADMIN_KEY]] as [$actor, $key]) {
            $before = $this->activity('rows_view', $actor);
            $body = $this->ok("/v2/surveys/{$this->survey}/responses", 'SurveyResponseRow', [], $actor, $key);
            $this->assertSame(3, $body['meta']['count']);
            $by = array_column($body['data'], null, 'consent');
            $this->assertSame([$this->resp, $this->respPersona, 6, '2026-11-10T14:30:00', 95, $this->k], [$by['full']['player_id'], $by['full']['persona'], $by['full']['tenure_years'], $by['full']['submitted_at'], $by['full']['duration_seconds'], $by['full']['kingdom_id']]);
            foreach (['partial', 'anonymous'] as $c) {
                $this->assertSame([null, null, null, null, null, true], [$by[$c]['player_id'], $by[$c]['persona'], $by[$c]['tenure_years'], $by[$c]['submitted_at'], $by[$c]['duration_seconds'], $by[$c]['time_withheld']], "$c carries no identity, even for an admin");
            }
            $this->assertSame([null, true], [$by['partial']['kingdom_id'], $by['partial']['masked']], 'one partial row in K is under the minimum cell');
            $this->assertSame('2026-11-11', $by['partial']['submitted_on']);
            $this->assertSame(1, $this->activity('rows_view', $actor) - $before, 'the domain audit row is written for the actor');
        }

        // Gate off: the respondent asked for full consent; the stored response is anonymous, so not even an admin sees who.
        $r = $this->get("/v2/surveys/{$this->gateOff}/responses", [], $this->admin, self::ADMIN_KEY);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['anonymous', null], [$this->json($r)['data'][0]['consent'], $this->json($r)['data'][0]['player_id']]);
        $this->assertStringNotContainsString('RESPCANARY', (string) $r->body);
    }

    /**
     * H03-1 ruling (TIGHTEN): identity needs BOTH the response's stored consent AND the survey's data gate as it is now.
     * A manager switching the gate off after a `full` response was stored hides that respondent from the API rows and
     * every CSV format; switching it back on shows them again (the stored consent never changed). The website keeps
     * showing identity per stored consent (SurveyReport's default path is unchanged; asserted last).
     */
    public function testGateTurnedOffAfterConsentHidesIdentityFromRowsAndExports(): void
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "survey SET data_gate_enabled = 0 WHERE survey_id = {$this->survey}");
        foreach ([[$this->kOfficer, self::KEY], [$this->admin, self::ADMIN_KEY]] as [$actor, $key]) {
            $body = $this->ok("/v2/surveys/{$this->survey}/responses", 'SurveyResponseRow', [], $actor, $key);
            $by = array_column($body['data'], null, 'consent');
            $this->assertSame('full', $by['full']['consent'], 'the stored consent is reported as stored');
            $this->assertSame([null, null, null, null, null, true], [$by['full']['player_id'], $by['full']['persona'], $by['full']['tenure_years'], $by['full']['submitted_at'], $by['full']['duration_seconds'], $by['full']['time_withheld']], 'gate off: no identity, even for an admin');
            $this->assertStringNotContainsString('RESPCANARY', json_encode($body));
            foreach (['raw', 'analysis'] as $format) {
                $csv = $this->csv(['format' => $format], $actor, $key);
                $this->assertStringNotContainsString('RESPCANARY', $csv, "$format export, gate off");
                $this->assertStringNotContainsString('"' . $this->resp . '"', $csv, "$format export, gate off: no player id");
                $this->assertStringNotContainsString('14:30', $csv, "$format export, gate off: no exact time");
            }
        }

        // the website path (SurveyReport's default arguments) still follows the stored consent alone
        $site = (new SurveyReport())->rows($this->survey, [], 0, 50);
        $this->assertContains($this->resp, array_column($site['rows'], 'mundane_id'), 'website parity: stored consent alone');
        $this->assertStringContainsString($this->respPersona, (new SurveyReport())->csv($this->survey, []));

        // gate back on: the stored `full` consent shows the respondent again
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "survey SET data_gate_enabled = 1 WHERE survey_id = {$this->survey}");
        $body = $this->ok("/v2/surveys/{$this->survey}/responses", 'SurveyResponseRow', [], $this->kOfficer);
        $this->assertSame($this->resp, array_column($body['data'], null, 'consent')['full']['player_id']);
        $this->assertStringContainsString('"' . $this->respPersona . '","' . $this->resp . '"', $this->csv());
    }

    public function testMapperWithholdsIdentityWhenTheGateIsOff(): void
    {
        $r = ['response_id' => 1, 'consent' => 'full', 'is_test' => 0, 'mundane_id' => 42, 'persona' => 'P', 'kingdom_id' => 3, 'kingdom' => 'K', 'tenure_years' => 6, 'tenure_label' => '5-10', 'masked' => false, 'submitted_at' => '2026-11-10 14:30:00', 'duration_seconds' => 95, 'answers' => []];
        $on = SurveyResultsMapping::row($r, true);
        $this->assertSame([42, 'P', 6, 95, false], [$on['player_id'], $on['persona'], $on['tenure_years'], $on['duration_seconds'], $on['time_withheld']]);
        $off = SurveyResultsMapping::row($r, false);
        $this->assertSame(['full', null, null, null, null, null, true], [$off['consent'], $off['player_id'], $off['persona'], $off['tenure_years'], $off['submitted_at'], $off['duration_seconds'], $off['time_withheld']]);
    }

    public function testResponseRowsPageAndRefuse(): void
    {
        $seen = [];
        $cursor = null;
        for ($i = 0; $i < 4; $i++) {
            $body = $this->ok("/v2/surveys/{$this->survey}/responses", 'SurveyResponseRow', ['limit' => 1] + ($cursor !== null ? ['cursor' => $cursor] : []), $this->kOfficer);
            $seen[] = $body['data'][0]['ordinal'];
            $cursor = $body['meta']['next_cursor'] ?? null;
            if ($cursor === null) {
                break;
            }
        }
        $this->assertSame([1, 2, 3], $seen);
        $first = $this->ok("/v2/surveys/{$this->survey}/responses", 'SurveyResponseRow', ['limit' => 1], $this->kOfficer);
        $c = (string) $first['meta']['next_cursor'];
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/responses", ['cursor' => substr($c, 0, 5) . ($c[5] === 'A' ? 'B' : 'A') . substr($c, 6)], $this->kOfficer), 400, 'invalid_cursor');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/responses", ['cursor' => $c, 'consent' => 'full'], $this->kOfficer), 400, 'invalid_cursor');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/responses", ['limit' => 201], $this->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/responses", ['consent' => 'everyone'], $this->kOfficer), 422, 'validation_failed');
        foreach ([$this->stranger, $this->farOfficer, $this->parkOfficer] as $actor) {
            $this->assertProblem($this->get("/v2/surveys/{$this->survey}/responses", [], $actor), 403, 'forbidden');
        }
        $this->assertProblem($this->get('/v2/surveys/2147000000/responses', [], $this->kOfficer), 404, 'not_found');
        $full = $this->ok("/v2/surveys/{$this->survey}/responses", 'SurveyResponseRow', ['consent' => 'full'], $this->kOfficer);
        $this->assertSame(['full'], array_column($full['data'], 'consent'));
    }

    public function testManagerResultsCarryNoIdentity(): void
    {
        $counts = fn (): array => [
            $this->sf->count('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_response WHERE survey_id = ?', [$this->survey]),
            $this->sf->count('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_answer a JOIN ' . DB_PREFIX . 'survey_response r ON r.response_id = a.response_id WHERE r.survey_id = ?', [$this->survey]),
            $this->sf->count('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_start WHERE survey_id = ?', [$this->survey]),
            $this->sf->count('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_activity WHERE survey_id = ?', [$this->survey]),
        ];
        $before = $counts();
        foreach ([[$this->kOfficer, self::KEY], [$this->admin, self::ADMIN_KEY]] as [$actor, $key]) {
            $r = $this->get("/v2/surveys/{$this->survey}/results", [], $actor, $key);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'SurveyResults');
            $d = $this->json($r)['data'];
            $this->assertSame(['manage', null, 3], [$d['access'], $d['lens'], $d['summary']['responses']]);
            $this->assertSame(['full' => 1, 'partial' => 1, 'anonymous' => 1], $d['summary']['consent_breakdown']);
            [$single, $text, $rate] = $d['questions'];
            $this->assertSame([3.0, 2, 1, 5], [(float) $rate['agg']['mean'], $rate['agg']['n'], $rate['agg']['min'], $rate['agg']['max']]);
            $this->assertSame([1, 1], array_column($single['agg']['counts'], 'count'));
            $this->assertContains('FULLTEXT answer', $text['agg']['texts']);
            $this->assertStringNotContainsString('RESPCANARY', (string) $r->body, 'results never carry identity');
        }
        $this->assertSame($before, $counts(), 'results read writes nothing the fixtures own (edit-link sweep excluded, P2-25)');

        $g = $this->get("/v2/surveys/{$this->gateOff}/results", [], $this->admin, self::ADMIN_KEY);
        $this->assertSame(200, $g->status, (string) $g->body);
        $this->assertStringNotContainsString('RESPCANARY', (string) $g->body);

        $x = $this->ok("/v2/surveys/{$this->survey}/results", 'SurveyResults', ['crosstab_question_id' => $this->single], $this->kOfficer)['data'];
        $this->assertNull($x['questions'][1]['crosstab'], 'free text is never cross-tabbed');
        $this->assertSame($this->single, $x['questions'][2]['crosstab']['survey_question_id']);
        $this->assertSame([true, true], array_column($x['questions'][2]['crosstab']['groups'], 'suppressed'), 'groups under the minimum cell are withheld');
        $this->assertSame([null, null], array_column($x['questions'][2]['crosstab']['groups'], 'agg'));

        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/results", [], $this->stranger), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/results", [], $this->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/surveys/2147000000/results', [], $this->kOfficer), 404, 'not_found');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/results", ['context_type' => 'park'], $this->kOfficer), 422, 'validation_failed');
    }

    public function testSharedResultsAreCountsOnlyForTheOrgBelow(): void
    {
        $q = ['context_type' => 'park', 'context_id' => $this->park];
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/results", $q, $this->parkOfficer), 403, 'forbidden', 'not shared yet');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "survey SET results_share = 'all', results_share_timing = 'ongoing' WHERE survey_id = {$this->survey}");

        $r = $this->get("/v2/surveys/{$this->survey}/results", $q, $this->parkOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyResults');
        $d = $this->json($r)['data'];
        $this->assertSame(['shared', 'all'], [$d['access'], $d['lens']]);
        foreach ($d['questions'] as $qq) {
            $this->assertSame([], $qq['agg']['texts']);
            $this->assertSame([], $qq['agg']['other_texts']);
        }
        $this->assertStringNotContainsString('FULLTEXT', (string) $r->body, 'a shared view never carries verbatim text');
        $this->assertStringNotContainsString('RESPCANARY', (string) $r->body);
        $this->assertSame([], $this->ok("/v2/surveys/{$this->survey}/results/kingdoms", 'SurveyResultKingdom', $q, $this->parkOfficer)['data'], 'no one-kingdom pick of fewer than 5');

        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/results", [], $this->parkOfficer), 403, 'forbidden', 'a shared view needs its context');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/results", $q, $this->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/responses", [], $this->parkOfficer), 403, 'forbidden', 'rows stay with managers');
    }

    public function testResultKingdomsForManagers(): void
    {
        $rows = $this->ok("/v2/surveys/{$this->survey}/results/kingdoms", 'SurveyResultKingdom', [], $this->kOfficer)['data'];
        $this->assertSame([['kingdom_id' => $this->k, 'name' => "{$this->sf->tag} Home", 'count' => 1]], $rows, 'the lone partial row is neither named nor counted');
        $this->assertSame([], $this->ok("/v2/surveys/{$this->gateOff}/results/kingdoms", 'SurveyResultKingdom', [], $this->admin, self::ADMIN_KEY)['data'], 'gate off: responses carry no kingdom');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/results/kingdoms", [], $this->stranger), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/surveys/2147000000/results/kingdoms', [], $this->kOfficer), 404, 'not_found');
    }

    public function testExportEscapesFormulasAndAudits(): void
    {
        $before = $this->activity('export', $this->kOfficer);
        $raw = $this->csv();
        $this->assertStringStartsWith("\xEF\xBB\xBF\"Response\",\"Consent\",\"Persona\"", $raw);
        $this->assertStringContainsString('"' . $this->respPersona . '","' . $this->resp . '"', $raw, 'full consent: persona and player id');
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://evil.example\"\")\"", $raw, 'the display text is trimmed, then escaped');
        $this->assertStringContainsString("\"'＝SUM(1)\"", $raw, 'a full-width = is escaped (the domain misses it)');
        $this->assertSame(1, $this->activity('export', $this->kOfficer) - $before, 'the domain export audit row is written for the actor');
        $this->assertSame(1, substr_count($raw, $this->respPersona), 'only the full row names the respondent');

        $analysis = $this->csv(['format' => 'analysis']);
        $this->assertStringContainsString("'＝SUM(1)", $analysis);
        $this->assertStringContainsString('"' . $this->respPersona . '"', $analysis);
        $codebook = $this->csv(['format' => 'codebook']);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $codebook);
        $this->assertStringNotContainsString('RESPCANARY', $codebook);

        $gate = $this->csv([], $this->admin, self::ADMIN_KEY, $this->gateOff);
        $this->assertStringNotContainsString('RESPCANARY', $gate, 'gate off: no identity even for an admin');
        $this->assertStringNotContainsString('"' . $this->resp . '"', $gate);

        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/export.csv", [], $this->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/export.csv", ['format' => 'xlsx'], $this->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->get('/v2/surveys/2147000000/export.csv', [], $this->kOfficer), 404, 'not_found');
    }

    public function testExportKeepsEveryRowWithVeryLongCells(): void
    {
        // R-17 review C1: a regex escaper overflowed the PCRE JIT stack on a cell of a few KB and dropped the batch.
        $sf = $this->sf;
        $long = $sf->question($this->survey, $sf->page($this->survey, 1), 'paragraph', str_repeat('問', 3000) . ' LONGPROMPT', ['sort_order' => 0]);
        $ids = $this->pdo->query('SELECT response_id FROM ' . DB_PREFIX . "survey_response WHERE survey_id = {$this->survey} ORDER BY response_id")->fetchAll(PDO::FETCH_COLUMN);
        $sf->answer((int) $ids[0], $long, ['value_text' => str_repeat('語', 3000) . 'CJKEND']);           // 9 KB
        $sf->answer((int) $ids[2], $long, ['value_text' => '=' . str_repeat('x"y', 21000) . 'BIGEND']);   // ~63 KB, the TEXT maximum

        foreach (['raw' => 'Say more', 'analysis' => 'consent'] as $format => $header) {
            $csv = $this->csv(['format' => $format]);
            $this->assertStringContainsString($header, $csv);
            $this->assertStringContainsString('CJKEND"', $csv, "$format: the 9 KB cell is whole");
            $this->assertStringContainsString("\"'=x\"\"y", $csv, "$format: the 63 KB cell is escaped");
            $this->assertStringContainsString('BIGEND"', $csv, "$format: the 63 KB cell is whole");
            foreach (['"1","full"', '"2","partial"', '"3","anonymous"'] as $row) {
                $this->assertStringContainsString($row, $csv, "$format: every response row is present");
            }
            $this->assertStringNotContainsString('ERROR', $csv);
        }
        $codebook = $this->csv(['format' => 'codebook']);
        $this->assertStringContainsString('LONGPROMPT', $codebook, 'a 9 KB prompt survives the codebook');
    }

    public function testCsvSafeRule(): void
    {
        foreach (['=1+1', '+1+1', '-1+1', '@SUM(A1)', "\tx", "\rx", "\nx", '＝x', '＋x', '－x', '＠x', "=x\xFF", "-5\n"] as $v) {
            $this->assertSame("'" . $v, SurveyResultsMapping::csvSafe($v), json_encode($v, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        foreach (['', 'plain', '-5', '3.25', "'=already", 'a=b'] as $v) {
            $this->assertSame($v, SurveyResultsMapping::csvSafe($v));
        }
        $this->assertSame("\xEF\xBB\xBF\"a\",\"'=b\"\"c\"\"\"\r\n", SurveyResultsMapping::escapeCsvChunk("\xEF\xBB\xBF\"a\",\"=b\"\"c\"\"\"\r\n"));
        $this->assertSame("\"\"\r\n\"multi\r\nline\"\r\n", SurveyResultsMapping::escapeCsvChunk("\"\"\r\n\"multi\r\nline\"\r\n"), 'empty cells and embedded CRLF');
        $big = str_repeat('語"', 140000);                                                  // ~560 KB, quotes inside
        $chunk = '"1","=' . str_replace('"', '""', $big) . '"' . "\r\n" . '"2","ok"' . "\r\n";
        $out = SurveyResultsMapping::escapeCsvChunk($chunk);
        $this->assertSame('"1","\'=' . str_replace('"', '""', $big) . '"' . "\r\n" . '"2","ok"' . "\r\n", $out, 'a 400 KB+ cell is escaped and the next row kept');
        $this->expectException(\RuntimeException::class);
        SurveyResultsMapping::escapeCsvChunk('"unterminated');
    }
}
