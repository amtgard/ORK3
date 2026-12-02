<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W18WriteFixture.php';

/**
 * W-18.2 to W-18.4: the pages, questions, options, images and Markdown preview of a survey's structure (run
 * `php tools/api-spec/build.php` first: assertBoundary reads the built spec). World: W18WriteFixture; every count is scoped
 * to fixture survey ids.
 */
final class SurveyStructureWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['surveys:write']];

    private W18WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W18WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function req(string $method, string $path, ?array $body, ?int $actor, array $key = self::KEY, array $headers = []): \Ork\Api\Kernel\Response
    {
        $opts = ['key' => $key] + ($body !== null ? ['body' => $body] : []) + ($headers !== [] ? ['headers' => $headers] : []);
        if ($actor !== null) {
            $opts['actor'] = $actor;
        }
        return $this->call($method, $path, $opts);
    }

    /** A draft survey of $k with two pages; page 1 holds a single-choice question with two options. @return array<string,int> */
    private function world(array $over = []): array
    {
        $w = $this->w;
        $sid = $w->survey($over);
        $p1 = $w->page($sid, 0);
        $p2 = $w->page($sid, 1);
        $q1 = $w->question($sid, $p1, 'single', 'Pick one', 0);
        $o1 = $w->option($q1, 'Yes', 0);
        $o2 = $w->option($q1, 'No', 1);
        $q2 = $w->question($sid, $p1, 'short_text', 'Why?', 1);
        return ['survey' => $sid, 'p1' => $p1, 'p2' => $p2, 'q1' => $q1, 'o1' => $o1, 'o2' => $o2, 'q2' => $q2];
    }

    private function pageIds(int $sid): array
    {
        $st = $this->pdo->prepare('SELECT page_id FROM ' . DB_PREFIX . 'survey_page WHERE survey_id = ? ORDER BY sort_order, page_id');
        $st->execute([$sid]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function activity(int $sid, string $action): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'survey_activity WHERE survey_id = ? AND action = ? ORDER BY activity_id');
        $st->execute([$sid, $action]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testPageBoundaryCases(): void
    {
        $x = $this->world();
        $this->assertBoundary('createSurveyPage', ['survey_id' => $x['survey']]);
        $this->assertBoundary('setSurveyPageOrder', ['survey_id' => $x['survey']], ['survey_page_ids' => [$x['p1'], $x['p2']]]);
        $this->assertBoundary('updateSurveyPage', ['survey_page_id' => $x['p2']], ['title' => 'x']);
        $this->assertBoundary('deleteSurveyPage', ['survey_page_id' => $x['p2']]);
    }

    // ---- POST /surveys/{id}/pages -----------------------------------------------------------------------------------

    public function testAddingAPageAppendsItAndLogsTheActor(): void
    {
        $w = $this->w;
        $x = $this->world();
        $r = $this->req('POST', "/v2/surveys/{$x['survey']}/pages", null, $w->kOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyPage');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/survey-pages/{$d['survey_page_id']}", $this->header($r, 'Location'));
        $this->assertSame([], $d['questions']);
        $this->assertNull($d['title']);
        $this->assertSame([$x['p1'], $x['p2'], $d['survey_page_id']], $this->pageIds($x['survey']));
        $log = $this->activity($x['survey'], 'structure');
        $this->assertSame((string) $w->kOfficer, (string) $log[0]['mundane_id'], 'setActor on every write (CO-8)');
        $this->assertSame((string) $w->kOfficer, (string) $w->row('survey', 'survey_id', $x['survey'])['updated_by']);
    }

    public function testAddingAPageToAnOpenedSurveyIs409AndForeignCallersAreRefused(): void
    {
        $w = $this->w;
        $x = $this->world();
        $before = count($this->pageIds($x['survey']));
        $this->assertProblem($this->req('POST', "/v2/surveys/{$x['survey']}/pages", null, $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->req('POST', "/v2/surveys/{$x['survey']}/pages", null, $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->req('POST', '/v2/surveys/2147000000/pages', null, $w->kOfficer), 404, 'not_found');
        $w->lock($x['survey']);
        $this->assertProblem($this->req('POST', "/v2/surveys/{$x['survey']}/pages", null, $w->kOfficer), 409, 'conflict');
        $this->assertCount($before, $this->pageIds($x['survey']));
    }

    public function testAddingAPageReplaysOnTheSameIdempotencyKey(): void
    {
        $w = $this->w;
        $x = $this->world();
        $idem = 'w18p-' . bin2hex(random_bytes(8));
        $h = ['Idempotency-Key' => $idem];
        try {
            $a = $this->req('POST', "/v2/surveys/{$x['survey']}/pages", null, $w->kOfficer, self::KEY, $h);
            $b = $this->req('POST', "/v2/surveys/{$x['survey']}/pages", null, $w->kOfficer, self::KEY, $h);
            $this->assertSame(201, $a->status, (string) $a->body);
            $this->assertSame('true', $this->header($b, 'Idempotent-Replayed'));
            $this->assertSame($this->json($a)['data']['survey_page_id'], $this->json($b)['data']['survey_page_id']);
            $this->assertCount(3, $this->pageIds($x['survey']));
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    // ---- PUT /surveys/{id}/pages/order ------------------------------------------------------------------------------

    public function testPagesAreReordered(): void
    {
        $w = $this->w;
        $x = $this->world();
        $r = $this->req('PUT', "/v2/surveys/{$x['survey']}/pages/order", ['survey_page_ids' => [$x['p2'], $x['p1']]], $w->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyPage', null);
        $this->assertSame([$x['p2'], $x['p1']], array_column($this->json($r)['data'], 'survey_page_id'));
        $this->assertSame([$x['p2'], $x['p1']], $this->pageIds($x['survey']));
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'structure')[0]['mundane_id']);
    }

    public function testAnOrderThatIsNotExactlyTheSurveysPagesIs422AndChangesNothing(): void
    {
        $w = $this->w;
        $x = $this->world();
        $other = $this->world();
        foreach ([[$x['p1']], [$x['p1'], $x['p2'], $x['p2']], [$x['p1'], $other['p1']], [$x['p2'], $x['p1'], $other['p1']], [$x['p1'], 2147000000]] as $ids) {
            $r = $this->req('PUT', "/v2/surveys/{$x['survey']}/pages/order", ['survey_page_ids' => $ids], $w->kOfficer);
            $this->assertProblem($r, 422, 'validation_failed');
        }
        $this->assertSame([$x['p1'], $x['p2']], $this->pageIds($x['survey']));
        $this->assertSame([$other['p1'], $other['p2']], $this->pageIds($other['survey']));
        $this->assertProblem($this->req('PUT', "/v2/surveys/{$x['survey']}/pages/order", ['survey_page_ids' => [$x['p2'], $x['p1']]], $w->farOfficer), 403, 'forbidden');
        $w->lock($x['survey']);
        $this->assertProblem($this->req('PUT', "/v2/surveys/{$x['survey']}/pages/order", ['survey_page_ids' => [$x['p2'], $x['p1']]], $w->kOfficer), 409, 'conflict');
        $this->assertSame([$x['p1'], $x['p2']], $this->pageIds($x['survey']));
    }

    // ---- PATCH /survey-pages/{id} -----------------------------------------------------------------------------------

    public function testAPageTakesATitleADescriptionAndAShowIfCondition(): void
    {
        $w = $this->w;
        $x = $this->world();
        $r = $this->req('PATCH', "/v2/survey-pages/{$x['p2']}", ['title' => 'Follow-up', 'description_md' => '**Only if yes**', 'show_if_question_id' => $x['q1'], 'show_if_option_id' => $x['o1']], $w->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyPage');
        $d = $this->json($r)['data'];
        $this->assertSame(['Follow-up', '**Only if yes**', $x['q1'], $x['o1']], [$d['title'], $d['description_md'], $d['show_if_question_id'], $d['show_if_option_id']]);
        $this->assertStringContainsString('<strong>', $d['description_html']);
        // The same page the survey GET nests.
        $get = $this->json($this->req('GET', "/v2/surveys/{$x['survey']}", null, $w->kOfficer, ['key_type' => 'secret', 'scopes' => ['surveys:read']]))['data'];
        $this->assertSame($d, $get['pages'][1]);
        // A title-only patch leaves the condition; null clears each.
        $this->assertSame($x['q1'], $this->json($this->req('PATCH', "/v2/survey-pages/{$x['p2']}", ['title' => null], $w->kOfficer))['data']['show_if_question_id']);
        $c = $this->json($this->req('PATCH', "/v2/survey-pages/{$x['p2']}", ['show_if_question_id' => null, 'show_if_option_id' => null], $w->kOfficer))['data'];
        $this->assertNull($c['show_if_question_id']);
        $this->assertNull($c['title']);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'structure')[0]['mundane_id']);
    }

    public function testBadShowIfReferencesAre422OnTheirFieldAndChangeNothing(): void
    {
        $w = $this->w;
        $x = $this->world();
        $other = $this->world();
        $field = fn (array $body): string => $this->json($this->req('PATCH', "/v2/survey-pages/{$x['p2']}", $body, $w->kOfficer))['errors'][0]['field'] ?? '';
        $this->assertSame('body.show_if_question_id', $field(['show_if_question_id' => $other['q1'], 'show_if_option_id' => $other['o1']]));
        $this->assertSame('body.show_if_question_id', $field(['show_if_question_id' => 2147000000, 'show_if_option_id' => $x['o1']]));
        $this->assertSame('body.show_if_option_id', $field(['show_if_question_id' => $x['q1'], 'show_if_option_id' => $other['o1']]));
        $this->assertSame('body.show_if_option_id', $field(['show_if_question_id' => $x['q1']]));
        $this->assertSame('body.show_if_option_id', $field(['show_if_question_id' => $x['q1'], 'show_if_option_id' => null]));
        // A question on the SAME page cannot be the source (it must come earlier).
        $this->assertProblem($this->req('PATCH', "/v2/survey-pages/{$x['p1']}", ['show_if_question_id' => $x['q1'], 'show_if_option_id' => $x['o1']], $w->kOfficer), 422, 'validation_failed');
        $this->assertNull($w->row('survey_page', 'page_id', $x['p2'])['show_if_question_id']);
        $this->assertNull($w->row('survey_page', 'page_id', $x['p1'])['show_if_question_id']);
    }

    public function testAnotherSurveysPageAnswers404AndChangesNothing(): void
    {
        $w = $this->w;
        $x = $this->world();
        foreach ([$w->farOfficer, $w->stranger] as $who) {
            $this->assertProblem($this->req('PATCH', "/v2/survey-pages/{$x['p2']}", ['title' => 'Hijack'], $who), 404, 'not_found');
            $this->assertProblem($this->req('DELETE', "/v2/survey-pages/{$x['p2']}", null, $who), 404, 'not_found');
        }
        $this->assertProblem($this->req('PATCH', '/v2/survey-pages/2147000000', ['title' => 'x'], $w->kOfficer), 404, 'not_found');
        $this->assertNull($w->row('survey_page', 'page_id', $x['p2'])['title']);
        $this->assertCount(2, $this->pageIds($x['survey']));
    }

    public function testAnOpenedSurveyStillTakesWordingButNotAConditionOrADelete(): void
    {
        $w = $this->w;
        $x = $this->world();
        $w->lock($x['survey']);
        $this->assertSame(200, $this->req('PATCH', "/v2/survey-pages/{$x['p2']}", ['title' => 'Reworded'], $w->kOfficer)->status);
        $this->assertProblem($this->req('PATCH', "/v2/survey-pages/{$x['p2']}", ['show_if_question_id' => $x['q1'], 'show_if_option_id' => $x['o1']], $w->kOfficer), 409, 'conflict');
        $this->assertProblem($this->req('DELETE', "/v2/survey-pages/{$x['p2']}", null, $w->kOfficer), 409, 'conflict');
        $this->assertSame('Reworded', $w->row('survey_page', 'page_id', $x['p2'])['title']);
        $this->assertNull($w->row('survey_page', 'page_id', $x['p2'])['show_if_question_id']);
        $this->assertCount(2, $this->pageIds($x['survey']));
    }

    // ---- DELETE /survey-pages/{id} ----------------------------------------------------------------------------------

    public function testDeletingAPageMovesItsQuestionsAndTheLastPageStays(): void
    {
        $w = $this->w;
        $x = $this->world();
        $this->assertSame(204, $this->req('DELETE', "/v2/survey-pages/{$x['p1']}", null, $w->kOfficer)->status);
        $this->assertSame([$x['p2']], $this->pageIds($x['survey']));
        $this->assertSame((string) $x['p2'], (string) $w->row('survey_question', 'question_id', $x['q1'])['page_id'], 'the questions land on the neighbouring page');
        $this->assertProblem($this->req('DELETE', "/v2/survey-pages/{$x['p2']}", null, $w->kOfficer), 409, 'conflict');
        $this->assertSame([$x['p2']], $this->pageIds($x['survey']));
    }

    // ---- questions --------------------------------------------------------------------------------------------------

    private function questionIds(int $pageId): array
    {
        $st = $this->pdo->prepare('SELECT question_id FROM ' . DB_PREFIX . 'survey_question WHERE page_id = ? ORDER BY sort_order, question_id');
        $st->execute([$pageId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function optionCount(int $questionId): int
    {
        return (int) $this->w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_option WHERE question_id = ?', [$questionId]);
    }

    public function testQuestionBoundaryCases(): void
    {
        $x = $this->world();
        $this->assertBoundary('createSurveyQuestion', ['survey_page_id' => $x['p1']], ['type' => 'single']);
        $this->assertBoundary('setSurveyQuestionOrder', ['survey_page_id' => $x['p1']], ['survey_question_ids' => [$x['q2'], $x['q1']]]);
        $this->assertBoundary('updateSurveyQuestion', ['survey_question_id' => $x['q2']], ['prompt' => 'Why not?']);
        $this->assertBoundary('duplicateSurveyQuestion', ['survey_question_id' => $x['q2']]);
        $this->assertBoundary('deleteSurveyQuestion', ['survey_question_id' => $x['q2']]);
    }

    public function testAQuestionIsAddedAtTheEndOrAfterAnother(): void
    {
        $w = $this->w;
        $x = $this->world();
        $r = $this->req('POST', "/v2/survey-pages/{$x['p1']}/questions", ['type' => 'single'], $w->kOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyQuestion');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/survey-questions/{$d['survey_question_id']}", $this->header($r, 'Location'));
        $this->assertSame('single', $d['type']);
        $this->assertSame('Untitled question', $d['prompt']);
        $this->assertFalse($d['required']);
        $this->assertGreaterThanOrEqual(2, count($d['options']), 'the type\'s starter options');
        $this->assertSame([$x['q1'], $x['q2'], $d['survey_question_id']], $this->questionIds($x['p1']));
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'structure')[0]['mundane_id']);
        $after = $this->req('POST', "/v2/survey-pages/{$x['p1']}/questions", ['type' => 'rating', 'after_survey_question_id' => $x['q1']], $w->kOfficer);
        $this->assertSame(201, $after->status, (string) $after->body);
        $this->assertSame([$x['q1'], $this->json($after)['data']['survey_question_id'], $x['q2'], $d['survey_question_id']], $this->questionIds($x['p1']));
        $this->assertSame(1, $this->json($after)['data']['settings']['scale_min']);
        // The same question the survey GET nests.
        $get = $this->json($this->req('GET', "/v2/surveys/{$x['survey']}", null, $w->kOfficer, ['key_type' => 'secret', 'scopes' => ['surveys:read']]))['data'];
        $this->assertSame($this->json($after)['data'], $get['pages'][0]['questions'][1]);
    }

    public function testRefusedQuestionAddsChangeNothing(): void
    {
        $w = $this->w;
        $x = $this->world();
        $other = $this->world();
        $url = "/v2/survey-pages/{$x['p1']}/questions";
        $this->assertProblem($this->req('POST', $url, ['type' => 'single'], $w->farOfficer), 404, 'not_found');
        $this->assertProblem($this->req('POST', $url, ['type' => 'single'], $w->stranger), 404, 'not_found');
        $this->assertProblem($this->req('POST', '/v2/survey-pages/2147000000/questions', ['type' => 'single'], $w->kOfficer), 404, 'not_found');
        $this->assertProblem($this->req('POST', $url, ['type' => 'nonsense'], $w->kOfficer), 422, 'validation_failed');
        $r = $this->req('POST', $url, ['type' => 'single', 'after_survey_question_id' => $other['q1']], $w->kOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.after_survey_question_id', $this->json($r)['errors'][0]['field']);
        $this->assertCount(2, $this->questionIds($x['p1']));
        $this->assertCount(2, $this->questionIds($other['p1']));
    }

    public function testAQuestionAddToAnOpenedSurveyIs409(): void
    {
        $w = $this->w;
        $x = $this->world();
        $w->lock($x['survey']);
        $this->assertProblem($this->req('POST', "/v2/survey-pages/{$x['p1']}/questions", ['type' => 'single'], $w->kOfficer), 409, 'conflict');
        $this->assertSame([$x['q1'], $x['q2']], $this->questionIds($x['p1']));
    }

    public function testAddingAQuestionReplaysOnTheSameIdempotencyKey(): void
    {
        $w = $this->w;
        $x = $this->world();
        $idem = 'w18q-' . bin2hex(random_bytes(8));
        $h = ['Idempotency-Key' => $idem];
        try {
            $a = $this->req('POST', "/v2/survey-pages/{$x['p1']}/questions", ['type' => 'paragraph'], $w->kOfficer, self::KEY, $h);
            $b = $this->req('POST', "/v2/survey-pages/{$x['p1']}/questions", ['type' => 'paragraph'], $w->kOfficer, self::KEY, $h);
            $this->assertSame(201, $a->status, (string) $a->body);
            $this->assertSame('true', $this->header($b, 'Idempotent-Replayed'));
            $this->assertCount(3, $this->questionIds($x['p1']));
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    public function testQuestionsAreReorderedWithinTheirPageOnly(): void
    {
        $w = $this->w;
        $x = $this->world();
        $other = $this->world();
        $url = "/v2/survey-pages/{$x['p1']}/questions/order";
        $r = $this->req('PUT', $url, ['survey_question_ids' => [$x['q2'], $x['q1']]], $w->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([$x['q2'], $x['q1']], array_column($this->json($r)['data'], 'survey_question_id'));
        $this->assertSame([$x['q2'], $x['q1']], $this->questionIds($x['p1']));
        foreach ([[$x['q1']], [$x['q1'], $x['q1']], [$x['q1'], $x['q2'], $other['q1']], [$x['q1'], $other['q1']]] as $ids) {
            $this->assertProblem($this->req('PUT', $url, ['survey_question_ids' => $ids], $w->kOfficer), 422, 'validation_failed');
        }
        $this->assertSame([$x['q2'], $x['q1']], $this->questionIds($x['p1']));
        $this->assertSame([$other['q1'], $other['q2']], $this->questionIds($other['p1']));
        $this->assertProblem($this->req('PUT', $url, ['survey_question_ids' => [$x['q1'], $x['q2']]], $w->farOfficer), 404, 'not_found');
        $w->lock($x['survey']);
        $this->assertProblem($this->req('PUT', $url, ['survey_question_ids' => [$x['q1'], $x['q2']]], $w->kOfficer), 409, 'conflict');
    }

    public function testAQuestionTakesPromptHelpRequiredAndMergedSettings(): void
    {
        $w = $this->w;
        $x = $this->world();
        $rating = $w->question($x['survey'], $x['p2'], 'rating', 'Rate it', 0);
        $r = $this->req('PATCH', "/v2/survey-questions/$rating", ['prompt' => 'How was it?', 'help_md' => '*Be honest*', 'required' => true, 'settings' => ['scale_max' => 7, 'icon' => 'number']], $w->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyQuestion');
        $d = $this->json($r)['data'];
        $this->assertSame(['How was it?', '*Be honest*', true], [$d['prompt'], $d['help_md'], $d['required']]);
        $this->assertStringContainsString('<em>', $d['help_html']);
        $this->assertSame([1, 7, 'number'], [$d['settings']['scale_min'], $d['settings']['scale_max'], $d['settings']['icon']], 'sent keys change, the rest stay');
        // Another settings patch keeps what the last one set.
        $d2 = $this->json($this->req('PATCH', "/v2/survey-questions/$rating", ['settings' => ['min_label' => 'Poor'], 'help_md' => null], $w->kOfficer))['data'];
        $this->assertSame([7, 'number', 'Poor', null], [$d2['settings']['scale_max'], $d2['settings']['icon'], $d2['settings']['min_label'], $d2['help_md']]);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'structure')[0]['mundane_id']);
        // The same body as the survey GET.
        $get = $this->json($this->req('GET', "/v2/surveys/{$x['survey']}", null, $w->kOfficer, ['key_type' => 'secret', 'scopes' => ['surveys:read']]))['data'];
        $this->assertSame($d2, $get['pages'][1]['questions'][0]);
    }

    public function testBadQuestionValuesAre422OnTheirFieldAndChangeNothing(): void
    {
        $w = $this->w;
        $x = $this->world();
        $other = $this->world();
        $rating = $w->question($x['survey'], $x['p2'], 'rating', 'Rate it', 0);
        $foreignImage = $w->image($other['survey']);
        $field = fn (int $id, array $body): string => $this->json($this->req('PATCH', "/v2/survey-questions/$id", $body, $w->kOfficer))['errors'][0]['field'] ?? '(none)';
        $this->assertSame('body.settings.min_select', $field($rating, ['settings' => ['min_select' => 2]]));
        $this->assertSame('body.settings', $field($rating, ['settings' => ['scale_min' => 5, 'scale_max' => 3]]));
        $this->assertSame('body.prompt', $field($rating, ['prompt' => '   ']));
        $this->assertSame('body.survey_image_id', $field($rating, ['survey_image_id' => $foreignImage]));
        $this->assertSame('body.show_if_question_id', $field($rating, ['show_if_question_id' => $other['q1'], 'show_if_option_id' => $other['o1']]));
        $this->assertSame('body.show_if_question_id', $field($x['q1'], ['show_if_question_id' => $x['q1'], 'show_if_option_id' => $x['o1']]), 'a question cannot depend on itself');
        $this->assertSame('body.show_if_question_id', $field($x['q1'], ['show_if_question_id' => $x['q2'], 'show_if_option_id' => $x['o1']]));
        $stored = $w->row('survey_question', 'question_id', $rating);
        $this->assertSame('Rate it', $stored['prompt']);
        $this->assertNull($stored['image_id']);
        $this->assertSame(json_encode(\SurveyTypes::defaultSettings('rating')), $stored['settings']);
    }

    public function testARetypeIsAllOrNothing(): void
    {
        $w = $this->w;
        $x = $this->world();
        $before = $this->optionCount($x['q1']);
        // The retype would commit before the prompt check in the domain: the wrapper refuses first, so the type stays.
        $this->assertProblem($this->req('PATCH', "/v2/survey-questions/{$x['q1']}", ['type' => 'rating', 'prompt' => '  '], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('PATCH', "/v2/survey-questions/{$x['q1']}", ['type' => 'rating', 'settings' => ['scale_min' => 9, 'scale_max' => 3]], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('PATCH', "/v2/survey-questions/{$x['q1']}", ['type' => 'rating', 'settings' => ['randomize' => true]], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('PATCH', "/v2/survey-questions/{$x['q2']}", ['type' => 'multi', 'show_if_question_id' => $x['q2'], 'show_if_option_id' => $x['o1']], $w->kOfficer), 422, 'validation_failed');
        $stored = $w->row('survey_question', 'question_id', $x['q1']);
        $this->assertSame('single', $stored['type']);
        $this->assertSame($before, $this->optionCount($x['q1']));
        $this->assertSame('short_text', $w->row('survey_question', 'question_id', $x['q2'])['type']);
        // A clean retype goes through: settings reset to the new type's defaults, then the settings sent apply.
        $r = $this->req('PATCH', "/v2/survey-questions/{$x['q1']}", ['type' => 'multi', 'prompt' => 'Pick any', 'settings' => ['max_select' => 2]], $w->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame(['multi', 'Pick any', 2, 0], [$d['type'], $d['prompt'], $d['settings']['max_select'], $d['settings']['min_select']]);
    }

    public function testAShowIfConditionIsSetAndCleared(): void
    {
        $w = $this->w;
        $x = $this->world();
        $set = $this->req('PATCH', "/v2/survey-questions/{$x['q2']}", ['show_if_question_id' => $x['q1'], 'show_if_option_id' => $x['o1']], $w->kOfficer);
        $this->assertSame(200, $set->status, (string) $set->body);
        $this->assertSame([$x['q1'], $x['o1']], [$this->json($set)['data']['show_if_question_id'], $this->json($set)['data']['show_if_option_id']]);
        $this->assertProblem($this->req('PATCH', "/v2/survey-questions/{$x['q2']}", ['show_if_question_id' => $x['q1']], $w->kOfficer), 422, 'validation_failed');
        $clear = $this->json($this->req('PATCH', "/v2/survey-questions/{$x['q2']}", ['show_if_question_id' => null, 'show_if_option_id' => null], $w->kOfficer))['data'];
        $this->assertNull($clear['show_if_question_id']);
    }

    public function testAnOpenedSurveyLocksTheStructuralFieldsOfAQuestion(): void
    {
        $w = $this->w;
        $x = $this->world();
        $w->lock($x['survey']);
        $url = "/v2/survey-questions/{$x['q1']}";
        $this->assertSame(200, $this->req('PATCH', $url, ['prompt' => 'Reworded', 'help_md' => 'More'], $w->kOfficer)->status);
        $this->assertProblem($this->req('PATCH', $url, ['required' => true], $w->kOfficer), 409, 'conflict');
        $this->assertProblem($this->req('PATCH', $url, ['type' => 'multi'], $w->kOfficer), 409, 'conflict');
        $this->assertProblem($this->req('DELETE', $url, null, $w->kOfficer), 409, 'conflict');
        $this->assertProblem($this->req('POST', "$url/duplicate", null, $w->kOfficer), 409, 'conflict');
        $stored = $w->row('survey_question', 'question_id', $x['q1']);
        $this->assertSame(['Reworded', 'single', '0'], [$stored['prompt'], $stored['type'], (string) $stored['required']]);
    }

    public function testAnotherSurveysQuestionAnswers404ForEveryWrite(): void
    {
        $w = $this->w;
        $x = $this->world();
        $q = $x['q1'];
        foreach ([$w->farOfficer, $w->stranger] as $who) {
            $this->assertProblem($this->req('PATCH', "/v2/survey-questions/$q", ['prompt' => 'Hijack'], $who), 404, 'not_found');
            $this->assertProblem($this->req('DELETE', "/v2/survey-questions/$q", null, $who), 404, 'not_found');
            $this->assertProblem($this->req('POST', "/v2/survey-questions/$q/duplicate", null, $who), 404, 'not_found');
        }
        $this->assertProblem($this->req('DELETE', '/v2/survey-questions/2147000000', null, $w->kOfficer), 404, 'not_found');
        $this->assertSame('Pick one', $w->row('survey_question', 'question_id', $q)['prompt']);
        $this->assertSame([$q, $x['q2']], $this->questionIds($x['p1']));
    }

    public function testDeletingAQuestionClearsTheConditionsThatPointedAtIt(): void
    {
        $w = $this->w;
        $x = $this->world();
        $this->assertSame(200, $this->req('PATCH', "/v2/survey-questions/{$x['q2']}", ['show_if_question_id' => $x['q1'], 'show_if_option_id' => $x['o1']], $w->kOfficer)->status);
        $this->assertSame(204, $this->req('DELETE', "/v2/survey-questions/{$x['q1']}", null, $w->kOfficer)->status);
        $this->assertNull($w->row('survey_question', 'question_id', $x['q1']));
        $this->assertSame(0, $this->optionCount($x['q1']));
        $this->assertNull($w->row('survey_question', 'question_id', $x['q2'])['show_if_question_id']);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'structure')[0]['mundane_id']);
    }

    public function testDuplicatingAQuestionCopiesItsOptionsRightAfterIt(): void
    {
        $w = $this->w;
        $x = $this->world();
        $r = $this->req('POST', "/v2/survey-questions/{$x['q1']}/duplicate", null, $w->kOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyQuestion');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/survey-questions/{$d['survey_question_id']}", $this->header($r, 'Location'));
        $this->assertSame([$x['q1'], $d['survey_question_id'], $x['q2']], $this->questionIds($x['p1']));
        $this->assertSame('Pick one', $d['prompt']);
        $this->assertSame(['Yes', 'No'], array_column($d['options'], 'label'));
        $this->assertNotContains($x['o1'], array_column($d['options'], 'option_id'));
        $this->assertSame(2, $this->optionCount($x['q1']), 'the original keeps its own options');
        $idem = 'w18d-' . bin2hex(random_bytes(8));
        try {
            $a = $this->req('POST', "/v2/survey-questions/{$x['q2']}/duplicate", null, $w->kOfficer, self::KEY, ['Idempotency-Key' => $idem]);
            $b = $this->req('POST', "/v2/survey-questions/{$x['q2']}/duplicate", null, $w->kOfficer, self::KEY, ['Idempotency-Key' => $idem]);
            $this->assertSame($this->json($a)['data']['survey_question_id'], $this->json($b)['data']['survey_question_id']);
            $this->assertCount(4, $this->questionIds($x['p1']));
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    // ---- acting key -------------------------------------------------------------------------------------------------

    public function testAnActingKeyChangesPagesAsItsOwner(): void
    {
        $w = $this->w;
        $x = $this->world();
        $key = ['key_type' => 'secret', 'scopes' => ['surveys:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->kOfficer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->req('POST', "/v2/surveys/{$x['survey']}/pages", null, null, $key);
        $this->assertSame(201, $r->status, (string) $r->body);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->kOfficer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createSurveyPage', $audit[0]['operation']);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'structure')[0]['mundane_id']);
        $this->assertSame((string) $w->kOfficer, (string) $w->row('survey', 'survey_id', $x['survey'])['updated_by']);
        $far = ['key_type' => 'secret', 'scopes' => ['surveys:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $this->assertProblem($this->req('PATCH', "/v2/survey-pages/{$x['p1']}", ['title' => 'x'], null, $far), 404, 'not_found');
        // Questions: the same key adds one as the owner and the activity row names the owner.
        $q = $this->req('POST', "/v2/survey-pages/{$x['p1']}/questions", ['type' => 'nps'], null, $key);
        $this->assertSame(201, $q->status, (string) $q->body);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'structure')[1]['mundane_id']);
        $this->assertProblem($this->req('DELETE', "/v2/survey-questions/{$x['q1']}", null, null, $far), 404, 'not_found');
    }
}
