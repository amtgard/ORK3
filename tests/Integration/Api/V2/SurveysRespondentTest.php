<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/SurveysReadFixture.php';

/**
 * R-17.2: the respondent and link reads (link preview, definition, eligibility, available surveys) and the credit panel,
 * through the real kernel and the compiled routes (run `php tools/api-spec/build.php` first).
 *
 * Fixtures: kingdom K with park P, far kingdom F. Survey S: open, K-scoped, one page with a randomized single-choice
 * question (four choices, "Other" last) and a paragraph question; a K credit switch. Draft survey D in K. Players: a
 * respondent R homed in P, a far player, the K officer (manager), a P officer, an F officer.
 */
final class SurveysRespondentTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['surveys:respond']];
    private const CREDIT_KEY = ['key_type' => 'secret', 'scopes' => ['surveys:read']];

    private SurveysReadFixture $sf;
    private int $k;
    private int $park;
    private int $far;
    private int $resp;
    private int $farPlayer;
    private int $kOfficer;
    private int $parkOfficer;
    private int $farOfficer;
    private int $survey;
    private int $draft;
    private int $single;
    private string $slug;
    private string $draftSlug;

    protected function setUp(): void
    {
        parent::setUp();
        $sf = $this->sf = new SurveysReadFixture($this->pdo);
        $this->k = $sf->kingdom('Home');
        $this->park = $sf->park($this->k, 'Park');
        $this->far = $sf->kingdom('Far');
        $this->resp = $sf->player('Respondent', $this->k, $this->park);
        $this->farPlayer = $sf->player('FarPlayer', $this->far, 0);
        $this->kOfficer = $sf->player('KOfficer', $this->k, $this->park);
        $this->parkOfficer = $sf->player('POfficer', $this->k, $this->park);
        $this->farOfficer = $sf->player('FOfficer', $this->far, 0);
        $sf->grant($this->kOfficer, 'kingdom', $this->k);
        $sf->grant($this->parkOfficer, 'park', $this->park);
        $sf->grant($this->farOfficer, 'kingdom', $this->far);

        $this->slug = strtolower($sf->tag) . 'open';
        $this->draftSlug = strtolower($sf->tag) . 'draft';
        $this->survey = $sf->survey($this->kOfficer, [
            'scope_id' => $this->k, 'slug' => $this->slug, 'title' => "{$sf->tag} Open survey", 'description' => 'DESCCANARY text',
            'welcome_md' => 'Hi', 'close_at' => '2099-12-31 23:59:00', 'allow_resume' => 1,
        ]);
        $this->draft = $sf->survey($this->kOfficer, ['scope_id' => $this->k, 'slug' => $this->draftSlug, 'status' => 'draft', 'title' => "{$sf->tag} DRAFTTITLE"]);
        $page = $sf->page($this->survey, 0, ['title' => 'Only page']);
        $this->single = $sf->question($this->survey, $page, 'single', 'PROMPTCANARY pick', ['sort_order' => 0, 'settings' => '{"randomize":true}']);
        foreach (['Alpha', 'Bravo', 'Charlie'] as $i => $label) {
            $sf->option($this->single, $label, $i);
        }
        $sf->option($this->single, 'Other', 3, ['is_other' => 1]);
        $sf->question($this->survey, $page, 'paragraph', 'Tell us more', ['sort_order' => 1]);
        $dp = $sf->page($this->draft, 0);
        $sf->question($this->draft, $dp, 'short_text', 'Draft question');
        $sf->fx->insert('survey_credit', ['survey_id' => $this->survey, 'grantor_type' => 'kingdom', 'grantor_id' => $this->k, 'enabled_by' => $this->kOfficer, 'enabled_at' => '2026-11-05 12:00:00']);
    }

    protected function tearDown(): void
    {
        if (isset($this->sf)) {
            $this->sf->cleanup();
            unset($this->sf);
        }
        parent::tearDown();
    }

    private function get(string $path, array $query = [], ?int $actor = null, ?array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        $opts = ['query' => $query, 'key' => $key];
        if ($actor !== null) {
            $opts['actor'] = $actor;
        }
        return $this->call('GET', $path, $opts);
    }

    private function ok(string $path, string $schema, array $query = [], ?int $actor = null, ?array $key = self::KEY): array
    {
        $r = $this->get($path, $query, $actor, $key);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, $schema);
        return $this->json($r);
    }

    public function testBoundaries(): void
    {
        $this->assertBoundary('getSurveysBySlugPreview', ['slug' => $this->slug]);
        $this->assertBoundary('getSurveyDefinition', ['survey_id' => $this->survey]);
        $this->assertBoundary('getSurveyEligibility', ['survey_id' => $this->survey]);
        $this->assertBoundary('listMySurveysAvailable', []);
        $this->assertBoundary('getSurveyCredit', ['survey_id' => $this->survey]);
    }

    public function testLinkPreviewIsPublicAndHidesDrafts(): void
    {
        $r = $this->get("/v2/surveys/by-slug/{$this->slug}/preview", [], null, null);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyLinkPreview');
        $this->assertStringStartsWith('public', $this->header($r, 'Cache-Control'));
        $this->assertSame([
            'title' => "{$this->sf->tag} Open survey",
            'audience' => "players of {$this->sf->tag} Home",
            'offers_credit' => true,
            'close_at' => '2099-12-31T23:59:00',
        ], $this->json($r)['data']);
        $this->assertStringNotContainsString('PROMPTCANARY', (string) $r->body);
        $this->assertStringNotContainsString('DESCCANARY', (string) $r->body);

        $this->assertProblem($this->get("/v2/surveys/by-slug/{$this->draftSlug}/preview", [], null, null), 404, 'not_found');
        $this->assertProblem($this->get('/v2/surveys/by-slug/nosuchslug000/preview', [], null, null), 404, 'not_found');

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "survey SET status = 'closed' WHERE survey_id = {$this->survey}");
        $closed = $this->ok("/v2/surveys/by-slug/{$this->slug}/preview", 'SurveyLinkPreview', [], null, null)['data'];
        $this->assertSame([false, null], [$closed['offers_credit'], $closed['close_at']], 'a closed survey promises no credit and names no close date');
    }

    public function testDefinitionForAnEligibleRespondentIsPure(): void
    {
        $this->sf->draft($this->survey, $this->resp, '{"' . $this->single . '":7}', 0);
        $startsBefore = $this->sf->count('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_start WHERE survey_id = ?', [$this->survey]);
        $d = $this->ok("/v2/surveys/{$this->survey}/definition", 'SurveyDefinition', [], $this->resp)['data'];
        $this->assertSame(0, $startsBefore);
        $this->assertSame(0, $this->sf->count('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_start WHERE survey_id = ?', [$this->survey]), 'a GET records no start (P2-25)');

        $this->assertSame([true, 'ok', false], [$d['eligible'], $d['reason'], $d['editing']]);
        $runner = $d['runner'];
        $this->assertSame('<p>Hi</p>', $runner['welcome_html']);
        $this->assertSame('<p>Thank you — your response has been recorded.</p>', $runner['thanks_html']);
        $this->assertTrue($runner['credit_available'], 'a K player is covered by the K switch');
        $this->assertSame(['answers_json' => '{"' . $this->single . '":7}', 'page_index' => 0, 'started_at' => '2026-11-20T09:00:00'], $runner['draft']);
        $q = $runner['pages'][0]['questions'][0];
        $this->assertSame('PROMPTCANARY pick', $q['prompt']);
        $labels = array_column($q['options'], 'label');
        $this->assertSame('Other', end($labels), '"Other" stays last');
        $expected = array_column(\SurveyResponse::shuffleOptions(
            array_map(static fn (string $l): array => ['label' => $l, 'is_other' => $l === 'Other'], ['Alpha', 'Bravo', 'Charlie', 'Other']),
            (int) crc32($this->survey . '-' . $this->resp) ^ $this->single
        ), 'label');
        $this->assertSame($expected, $labels, 'the website runner\'s per-respondent order');
    }

    public function testDefinitionWithheldWhenNotEligible(): void
    {
        $r = $this->get("/v2/surveys/{$this->survey}/definition", [], $this->farPlayer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyDefinition');
        $d = $this->json($r)['data'];
        $this->assertSame([false, 'scope', null], [$d['eligible'], $d['reason'], $d['runner']]);
        $this->assertStringNotContainsString('PROMPTCANARY', (string) $r->body);
        $this->assertStringNotContainsString('DESCCANARY', (string) $r->body);
    }

    public function testDraftSurveyIsHiddenExceptToManagersPreviewing(): void
    {
        foreach ([$this->resp, $this->farOfficer] as $actor) {
            $this->assertProblem($this->get("/v2/surveys/{$this->draft}/definition", [], $actor), 404, 'not_found');
            $this->assertProblem($this->get("/v2/surveys/{$this->draft}/eligibility", [], $actor), 404, 'not_found');
        }
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/definition", ['preview' => 'true'], $this->resp), 403, 'forbidden');
        $d = $this->ok("/v2/surveys/{$this->draft}/definition", 'SurveyDefinition', ['preview' => 'true'], $this->kOfficer)['data'];
        $this->assertSame([true, 'preview'], [$d['eligible'], $d['reason']]);
        $this->assertNull($d['runner']['draft']);
        $this->assertSame('Draft question', $d['runner']['pages'][0]['questions'][0]['prompt']);
        $this->assertProblem($this->get('/v2/surveys/2147000000/definition', [], $this->resp), 404, 'not_found');
    }

    public function testEligibility(): void
    {
        $this->assertSame(['survey_id' => $this->survey, 'eligible' => true, 'reason' => 'ok', 'editing' => false], $this->ok("/v2/surveys/{$this->survey}/eligibility", 'SurveyEligibility', [], $this->resp)['data']);
        $this->assertSame('scope', $this->ok("/v2/surveys/{$this->survey}/eligibility", 'SurveyEligibility', [], $this->farPlayer)['data']['reason']);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'survey_participation (survey_id, mundane_id) VALUES (?, ?)')->execute([$this->survey, $this->resp]);
        $this->assertSame('completed', $this->ok("/v2/surveys/{$this->survey}/eligibility", 'SurveyEligibility', [], $this->resp)['data']['reason']);
        $this->assertProblem($this->get('/v2/surveys/2147000000/eligibility', [], $this->resp), 404, 'not_found');
    }

    public function testAvailableSurveys(): void
    {
        $body = $this->ok('/v2/me/surveys/available', 'SurveyAvailable', [], $this->resp);
        $mine = array_values(array_filter($body['data'], fn (array $r): bool => $r['survey_id'] === $this->survey));
        $this->assertCount(1, $mine);
        $this->assertSame([$this->slug, 'kingdom', $this->k, true, false], [$mine[0]['slug'], $mine[0]['scope_type'], $mine[0]['scope_id'], $mine[0]['credit_available'], $mine[0]['in_progress']]);
        $this->assertFalse($body['meta']['truncated']);
        $ids = array_column($this->ok('/v2/me/surveys/available', 'SurveyAvailable', [], $this->farPlayer)['data'], 'survey_id');
        $this->assertNotContains($this->survey, $ids);
        $this->assertNotContains($this->draft, $ids);
    }

    public function testCreditPanel(): void
    {
        $c = $this->ok("/v2/surveys/{$this->survey}/credit", 'SurveyCredit', [], $this->kOfficer, self::CREDIT_KEY)['data'];
        $this->assertSame([$this->k], array_column($c['configs'], 'grantor_id'));
        $this->assertTrue($c['configs'][0]['enabled']);
        $this->assertSame('2026-11-05T12:00:00', $c['configs'][0]['enabled_at']);
        $this->assertNull($c['mine']);

        $p = $this->ok("/v2/surveys/{$this->survey}/credit", 'SurveyCredit', ['grantor_type' => 'park', 'grantor_id' => $this->park], $this->parkOfficer, self::CREDIT_KEY)['data'];
        $this->assertSame(['park', $this->park, false], [$p['mine']['grantor_type'], $p['mine']['grantor_id'], $p['mine']['enabled']]);
        $this->assertSame($this->k, $p['configs'][0]['grantor_id'], 'the owner\'s switch is related to every grantor');

        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/credit", [], $this->resp, self::CREDIT_KEY), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/credit", ['grantor_type' => 'kingdom', 'grantor_id' => $this->far], $this->farOfficer, self::CREDIT_KEY), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/surveys/{$this->draft}/credit", ['grantor_type' => 'park', 'grantor_id' => $this->park], $this->parkOfficer, self::CREDIT_KEY), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/surveys/2147000000/credit', [], $this->kOfficer, self::CREDIT_KEY), 404, 'not_found');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/credit", [], $this->kOfficer, ['key_type' => 'secret', 'scopes' => ['surveys:write']]), 403, 'insufficient_scope');
        $this->assertProblem($this->get("/v2/surveys/{$this->survey}/credit", ['grantor_type' => 'park'], $this->parkOfficer, self::CREDIT_KEY), 422, 'validation_failed');
    }
}
