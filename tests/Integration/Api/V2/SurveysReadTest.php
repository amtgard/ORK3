<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/SurveysReadFixture.php';

/**
 * R-17.1: the survey manager reads (list, one survey, scopes, event options, activity) through the real kernel and the
 * compiled routes (run `php tools/api-spec/build.php` first).
 *
 * Fixtures: kingdom K with park P, a principality-free far kingdom F. Officers: kingdom officer of K (create), park
 * officer of P, officer of F, an ORK admin; a plain stranger. Surveys: an open K survey with one page, a rating and a
 * single-choice question; a draft P survey; an open F survey.
 */
final class SurveysReadTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['surveys:read']];
    private const ADMIN_KEY = ['key_type' => 'secret', 'scopes' => ['surveys:read', 'admin:read']];

    private SurveysReadFixture $sf;
    private int $k;
    private int $park;
    private int $far;
    private int $kOfficer;
    private int $parkOfficer;
    private int $farOfficer;
    private int $admin;
    private int $stranger;
    private int $kSurvey;
    private int $parkSurvey;
    private int $farSurvey;
    private int $page;
    private int $rating;
    private int $single;

    protected function setUp(): void
    {
        parent::setUp();
        $sf = $this->sf = new SurveysReadFixture($this->pdo);
        $this->k = $sf->kingdom('Home');
        $this->park = $sf->park($this->k, 'Park');
        $this->far = $sf->kingdom('Far');
        $this->kOfficer = $sf->player('KOfficer', $this->k, $this->park);
        $this->parkOfficer = $sf->player('POfficer', $this->k, $this->park);
        $this->farOfficer = $sf->player('FOfficer', $this->far, 0);
        $this->admin = $sf->player('Admin', $this->far, 0);
        $this->stranger = $sf->player('Stranger', $this->k, $this->park);
        $sf->grant($this->kOfficer, 'kingdom', $this->k);
        $sf->grant($this->parkOfficer, 'park', $this->park);
        $sf->grant($this->farOfficer, 'kingdom', $this->far);
        $sf->grant($this->admin, 'admin');

        $this->kSurvey = $sf->survey($this->kOfficer, ['scope_id' => $this->k, 'title' => "{$sf->tag} Kingdom survey", 'welcome_md' => '**Hello**', 'response_count' => 3]);
        $this->parkSurvey = $sf->survey($this->parkOfficer, ['scope_type' => 'park', 'scope_id' => $this->park, 'status' => 'draft', 'title' => "{$sf->tag} Park draft"]);
        $this->farSurvey = $sf->survey($this->farOfficer, ['scope_id' => $this->far, 'title' => "{$sf->tag} Far survey"]);
        $this->page = $sf->page($this->kSurvey, 0, ['title' => 'Page one', 'description_md' => 'Intro *text*']);
        $this->rating = $sf->question($this->kSurvey, $this->page, 'rating', 'Rate the year', ['sort_order' => 0, 'settings' => '{"min":1,"max":7,"min_label":"Bad","max_label":"Great","icon":"number"}', 'required' => 1]);
        $this->single = $sf->question($this->kSurvey, $this->page, 'single', 'Pick one', ['sort_order' => 1]);
        $sf->option($this->single, 'Yes', 0);
        $sf->option($this->single, 'Other', 1, ['is_other' => 1]);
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

    /** @return list<int> */
    private static function ids(array $body, string $field = 'survey_id'): array
    {
        return array_map(static fn (array $r): int => (int) $r[$field], $body['data']);
    }

    public function testBoundaries(): void
    {
        $this->assertBoundary('listSurveys', []);
        $this->assertBoundary('getSurvey', ['survey_id' => $this->kSurvey]);
        $this->assertBoundary('listSurveyScopes', []);
        $this->assertBoundary('listSurveyEventOptions', ['survey_id' => $this->kSurvey]);
        $this->assertBoundary('listSurveyActivity', ['survey_id' => $this->kSurvey]);
    }

    public function testListSurveysWithoutScopeIsWhatTheCallerManages(): void
    {
        $mine = self::ids($this->ok('/v2/surveys', 'SurveySummary', [], $this->kOfficer));
        $this->assertContains($this->kSurvey, $mine);
        $this->assertContains($this->parkSurvey, $mine, 'a kingdom officer manages the kingdom\'s park surveys');
        $this->assertNotContains($this->farSurvey, $mine);

        $this->assertSame([$this->parkSurvey], array_values(array_intersect(self::ids($this->ok('/v2/surveys', 'SurveySummary', [], $this->parkOfficer)), [$this->kSurvey, $this->parkSurvey, $this->farSurvey])));
        $body = $this->ok('/v2/surveys', 'SurveySummary', [], $this->stranger);
        $this->assertSame([], $body['data']);
        $this->assertFalse($body['meta']['truncated']);

        $row = $this->row($this->ok('/v2/surveys', 'SurveySummary', [], $this->kOfficer), $this->kSurvey);
        $this->assertSame('manage', $row['access']);
        $this->assertSame(3, $row['response_count']);
        $this->assertSame($this->k, $row['scope_id']);
        $this->assertSame("{$this->sf->tag} KOfficer", $row['creator_persona']);
        $this->assertSame('2026-11-01T10:00:00', $row['created_at']);
    }

    public function testListSurveysForAParkPageMarksSharedRows(): void
    {
        $body = $this->ok('/v2/surveys', 'SurveySummary', ['scope_type' => 'park', 'scope_id' => $this->park], $this->parkOfficer);
        $shared = $this->row($body, $this->kSurvey);
        $this->assertSame('shared', $shared['access']);
        $this->assertNull($shared['response_count'], 'a shared row never carries the count unless results are shared with all');
        $this->assertFalse($shared['can_view_results']);
        $this->assertSame('manage', $this->row($body, $this->parkSurvey)['access']);

        $this->assertProblem($this->get('/v2/surveys', ['scope_type' => 'park', 'scope_id' => $this->park], $this->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/surveys', ['scope_type' => 'kingdom', 'scope_id' => 2147000000], $this->kOfficer), 404, 'not_found');
        $this->assertProblem($this->get('/v2/surveys', ['scope_type' => 'kingdom'], $this->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->get('/v2/surveys', ['scope_id' => $this->k], $this->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->get('/v2/surveys', ['scope_type' => 'ork'], $this->kOfficer), 403, 'forbidden');
        $this->assertSame(200, $this->get('/v2/surveys', ['scope_type' => 'ork'], $this->admin, self::ADMIN_KEY)->status);
    }

    public function testGetSurveyForManagers(): void
    {
        $d = $this->ok("/v2/surveys/{$this->kSurvey}", 'Survey', [], $this->kOfficer)['data'];
        $this->assertSame("{$this->sf->tag} Kingdom survey", $d['title']);
        $this->assertSame('<p><strong>Hello</strong></p>', $d['welcome_html']);
        $this->assertCount(1, $d['pages']);
        $this->assertSame('Intro *text*', $d['pages'][0]['description_md']);
        $this->assertSame('<p>Intro <em>text</em></p>', $d['pages'][0]['description_html']);
        [$rating, $single] = $d['pages'][0]['questions'];
        $this->assertSame([$this->rating, 'rating', true], [$rating['survey_question_id'], $rating['type'], $rating['required']]);
        $this->assertSame([1, 7, 'Bad', 'Great', 'number'], [$rating['settings']['scale_min'], $rating['settings']['scale_max'], $rating['settings']['min_label'], $rating['settings']['max_label'], $rating['settings']['icon']]);
        $this->assertNull($rating['settings']['randomize']);
        $this->assertSame(['Yes', 'Other'], array_column($single['options'], 'label'));
        $this->assertTrue($single['options'][1]['is_other']);
        $this->assertFalse($single['settings']['randomize']);
        $this->assertNull($single['pairwise']);
        $this->assertTrue($d['data_gate_enabled']);
        $this->assertSame([], $d['audience_kingdom_ids']);
        $this->assertStringNotContainsString('edit_key', (string) $this->get("/v2/surveys/{$this->kSurvey}", [], $this->kOfficer)->body);

        $this->assertSame(200, $this->get("/v2/surveys/{$this->kSurvey}", [], $this->admin, self::ADMIN_KEY)->status);
        $this->assertProblem($this->get("/v2/surveys/{$this->kSurvey}", [], $this->stranger), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/surveys/{$this->kSurvey}", [], $this->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/surveys/{$this->kSurvey}", [], $this->parkOfficer), 403, 'forbidden', 'a park officer does not manage a kingdom survey');
        $this->assertProblem($this->get('/v2/surveys/2147000000', [], $this->kOfficer), 404, 'not_found');
    }

    public function testSurveyScopes(): void
    {
        $scopes = $this->ok('/v2/survey-scopes', 'SurveyScope', [], $this->kOfficer)['data'];
        $pairs = array_map(static fn (array $s): string => $s['scope_type'] . ':' . $s['scope_id'], $scopes);
        $this->assertContains('kingdom:' . $this->k, $pairs);
        $this->assertContains('park:' . $this->park, $pairs);
        $this->assertNotContains('ork:', $pairs);
        foreach ($scopes as $s) {
            if ($s['scope_type'] === 'park' && $s['scope_id'] === $this->park) {
                $this->assertSame($this->k, $s['kingdom_id']);
            }
        }
        $this->assertSame([], $this->ok('/v2/survey-scopes', 'SurveyScope', [], $this->stranger)['data']);
        $admin = $this->ok('/v2/survey-scopes', 'SurveyScope', [], $this->admin, self::ADMIN_KEY)['data'];
        $this->assertSame(['ork', null], [$admin[0]['scope_type'], $admin[0]['scope_id']]);
    }

    public function testEventOptionsOfferPublishedOccurrencesOnly(): void
    {
        $fx = $this->sf->fx;
        $published = $fx->insert('event', ['kingdom_id' => $this->k, 'park_id' => 0, 'name' => "{$this->sf->tag} Coronation", 'status' => 'published']);
        $draft = $fx->insert('event', ['kingdom_id' => $this->k, 'park_id' => 0, 'name' => "{$this->sf->tag} DRAFTEVENT", 'status' => 'draft']);
        $soon = date('Y-m-d 10:00:00', strtotime('+10 days'));
        $occ = $fx->insert('event_calendardetail', ['event_id' => $published, 'event_start' => $soon, 'event_end' => $soon]);
        $fx->insert('event_calendardetail', ['event_id' => $draft, 'event_start' => $soon, 'event_end' => $soon]);

        $r = $this->get("/v2/surveys/{$this->kSurvey}/event-options", [], $this->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyEventOption');
        $this->assertContains($occ, self::ids($this->json($r), 'occurrence_id'));
        $this->assertStringNotContainsString('DRAFTEVENT', (string) $r->body);
        $this->assertProblem($this->get("/v2/surveys/{$this->kSurvey}/event-options", [], $this->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/surveys/2147000000/event-options', [], $this->kOfficer), 404, 'not_found');
    }

    public function testActivityPagesNewestFirst(): void
    {
        $sf = $this->sf;
        $a1 = $sf->activity($this->kSurvey, $this->kOfficer, 'create', '2026-11-01 10:00:00');
        $a2 = $sf->activity($this->kSurvey, $this->kOfficer, 'status', '2026-11-03 08:00:00', '{"to":"open"}');
        $a3 = $sf->activity($this->kSurvey, $this->kOfficer, 'export', '2026-11-03 08:00:00', '{"consent":"any"}');
        $sf->activity($this->farSurvey, $this->farOfficer, 'export', '2026-11-04 08:00:00');

        $seen = [];
        $cursor = null;
        for ($i = 0; $i < 4; $i++) {
            $q = ['limit' => 1] + ($cursor !== null ? ['cursor' => $cursor] : []);
            $body = $this->ok("/v2/surveys/{$this->kSurvey}/activity", 'SurveyActivity', $q, $this->kOfficer);
            $seen = array_merge($seen, self::ids($body, 'activity_id'));
            $cursor = $body['meta']['next_cursor'] ?? null;
            if ($cursor === null) {
                break;
            }
        }
        $this->assertSame([$a3, $a2, $a1], $seen, 'newest first, ties by id, other surveys left out');

        $all = $this->ok("/v2/surveys/{$this->kSurvey}/activity", 'SurveyActivity', [], $this->kOfficer)['data'];
        $this->assertSame('{"consent":"any"}', $all[0]['detail']);
        $this->assertSame("{$sf->tag} KOfficer", $all[0]['persona']);
        $this->assertSame('2026-11-03T08:00:00', $all[0]['created_at']);

        $first = $this->ok("/v2/surveys/{$this->kSurvey}/activity", 'SurveyActivity', ['limit' => 1], $this->kOfficer);
        $c = (string) $first['meta']['next_cursor'];
        $tampered = substr($c, 0, 5) . ($c[5] === 'A' ? 'B' : 'A') . substr($c, 6);
        $this->assertProblem($this->get("/v2/surveys/{$this->kSurvey}/activity", ['cursor' => $tampered], $this->kOfficer), 400, 'invalid_cursor');
        $this->assertProblem($this->get("/v2/surveys/{$this->farSurvey}/activity", ['cursor' => $c], $this->admin, self::ADMIN_KEY), 400, 'invalid_cursor');
        $this->assertProblem($this->get("/v2/surveys/{$this->kSurvey}/activity", ['limit' => 201], $this->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->get("/v2/surveys/{$this->kSurvey}/activity", [], $this->stranger), 403, 'forbidden');
    }

    private function row(array $body, int $surveyId): array
    {
        foreach ($body['data'] as $r) {
            if ($r['survey_id'] === $surveyId) {
                return $r;
            }
        }
        $this->fail("survey $surveyId not in the list");
    }
}
