<?php

declare(strict_types=1);

use Ork\Api\Kernel\Middleware\Idempotency;

require_once dirname(__DIR__, 3) . '/Support/W19WriteFixture.php';

/**
 * W-19.1: the respondent writes (start, draft, submit) and the respondent's own response (GET and PUT
 * `…/responses/mine`), through the real kernel and the compiled routes (run `php tools/api-spec/build.php` first).
 * World: W19WriteFixture. Every count is scoped to fixture ids.
 */
final class SurveyRespondWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['surveys:respond']];

    private W19WriteFixture $w;
    /** @var list<string> */
    private array $idemKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W19WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        foreach ($this->idemKeys as $k) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $k)]);
            // A respondent record is stored under key id 0 and actor 0, both folded into the key (CL-P3C item 4, round 2 R-2).
            foreach ($this->recordKeyHashes($k) as $h) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([$h]);
            }
        }
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    /** @var array<int,true> key ids the calls of this test used (a respondent record folds the key id into its key) */
    private array $usedKeyIds = [];

    private function req(string $method, string $path, ?array $body, ?int $actor, array $key = self::KEY, array $headers = []): \Ork\Api\Kernel\Response
    {
        $opts = ['key' => $key] + ($body !== null ? ['body' => $body] : []) + ($headers !== [] ? ['headers' => $headers] : []);
        if ($actor !== null) {
            $opts['actor'] = $actor;
        }
        $r = $this->call($method, $path, $opts);
        $kid = $this->lastRequest?->principal?->keyId();
        if ($kid !== null) {
            $this->usedKeyIds[$kid] = true;
        }
        return $r;
    }

    /** The stored key hashes a respondent record of this Idempotency-Key could have, for every key and fixture player. @return list<string> */
    private function recordKeyHashes(string $idemKey, ?int $actor = null): array
    {
        $who = $actor !== null ? [$actor] : (isset($this->w) ? [$this->w->resp, $this->w->resp2, $this->w->farPlayer] : []);
        $out = [];
        foreach (array_keys($this->usedKeyIds) as $kid) {
            foreach ($who as $p) {
                $out[] = hash('sha256', Idempotency::respondentRecordKey($kid, $p, $idemKey));
            }
        }
        return $out;
    }

    private function idem(): array
    {
        $k = 'w19-' . bin2hex(random_bytes(8));
        $this->idemKeys[] = $k;
        return ['Idempotency-Key' => $k];
    }

    /** A POST …/responses with a fresh Idempotency-Key. */
    private function submit(int $sid, array $body, ?int $actor, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->req('POST', "/v2/surveys/$sid/responses", $body, $actor, $key, $this->idem());
    }

    private static function answers(array $map): string
    {
        return (string) json_encode((object) $map);
    }

    private function rowsIn(string $table, int $sid, ?int $player = null): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . DB_PREFIX . $table . ' WHERE survey_id = ?' . ($player !== null ? ' AND mundane_id = ?' : '');
        return (int) $this->w->value($sql, $player !== null ? [$sid, $player] : [$sid]);
    }

    /** @return list<array<string,mixed>> */
    private function responses(int $sid): array
    {
        return $this->w->rows('SELECT * FROM ' . DB_PREFIX . 'survey_response WHERE survey_id = ? ORDER BY response_id', [$sid]);
    }

    /** @return list<array<string,mixed>> */
    private function answerRows(int $responseId): array
    {
        return $this->w->rows('SELECT question_id, option_id, value_text FROM ' . DB_PREFIX . 'survey_answer WHERE response_id = ? ORDER BY question_id', [$responseId]);
    }

    private function full(array $s, array $over = []): array
    {
        return $over + ['answers_json' => self::answers([$s['single'] => $s['yes'], $s['text'] => 'TEXTCANARY first']), 'consent' => 'full'];
    }

    private function actingKey(int $owner): array
    {
        return ['key_type' => 'secret', 'scopes' => ['surveys:respond'], 'acts_as_owner' => 1, 'owner_mundane_id' => $owner, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $s = $this->w->openSurvey(['allow_edit' => 1]);
        $sid = $s['survey'];
        $this->assertBoundary('createSurveyStart', ['survey_id' => $sid]);
        $this->assertBoundary('setSurveyDraft', ['survey_id' => $sid], ['answers_json' => '{}', 'page_index' => 0]);
        $this->assertBoundary('createSurveyResponse', ['survey_id' => $sid], $this->full($s), null, $this->idem());
        $this->assertBoundary('getSurveyResponsesMine', ['survey_id' => $sid]);
        $this->assertBoundary('replaceSurveyResponsesMine', ['survey_id' => $sid], ['answers_json' => self::answers([$s['single'] => $s['no']])]);
        $this->assertSame(0, $this->rowsIn('survey_response', $sid));
        $this->assertSame(0, $this->rowsIn('survey_start', $sid));
    }

    // ---- POST …/starts ----------------------------------------------------------------------------------------------

    public function testAStartRecordsOneMarkerForAnEligibleRespondent(): void
    {
        $w = $this->w;
        $sid = $w->openSurvey()['survey'];
        $r = $this->req('POST', "/v2/surveys/$sid/starts", null, $w->resp);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyEligibility');
        $this->assertSame(['survey_id' => $sid, 'eligible' => true, 'reason' => 'ok', 'editing' => false], $this->json($r)['data']);
        $this->assertSame(1, $this->rowsIn('survey_start', $sid, $w->resp));
        // A reload is a no-op.
        $this->assertSame(200, $this->req('POST', "/v2/surveys/$sid/starts", null, $w->resp)->status);
        $this->assertSame(1, $this->rowsIn('survey_start', $sid));
    }

    public function testRefusedStartsRecordNothing(): void
    {
        $w = $this->w;
        $sid = $w->openSurvey()['survey'];
        // Outside the audience (another kingdom): 403.
        $this->assertProblem($this->req('POST', "/v2/surveys/$sid/starts", null, $w->farPlayer), 403, 'forbidden');
        // A draft is 404 to a non-manager and 409 (not open yet) to its manager.
        $draft = $w->openSurvey(['status' => 'draft', 'opened_at' => null])['survey'];
        $this->assertProblem($this->req('POST', "/v2/surveys/$draft/starts", null, $w->resp), 404, 'not_found');
        $this->assertProblem($this->req('POST', "/v2/surveys/$draft/starts", null, $w->kOfficer), 409, 'conflict');
        // Closed by status or by date: 409.
        $closed = $w->openSurvey(['status' => 'closed'])['survey'];
        $this->assertProblem($this->req('POST', "/v2/surveys/$closed/starts", null, $w->resp), 409, 'conflict');
        $past = $w->openSurvey(['close_at' => '2020-01-01 00:00:00'])['survey'];
        $this->assertProblem($this->req('POST', "/v2/surveys/$past/starts", null, $w->resp), 409, 'conflict');
        $this->assertProblem($this->req('POST', '/v2/surveys/999999999/starts', null, $w->resp), 404, 'not_found');
        foreach ([$sid, $draft, $closed, $past] as $id) {
            $this->assertSame(0, $this->rowsIn('survey_start', $id), "survey $id");
        }
    }

    // ---- PUT …/draft ------------------------------------------------------------------------------------------------

    public function testADraftIsSavedReplacedAndReadBack(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $r = $this->req('PUT', "/v2/surveys/$sid/draft", ['answers_json' => self::answers([$s['single'] => $s['yes']]), 'page_index' => 0], $w->resp);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyDraftSave');
        $d = $this->json($r)['data'];
        $this->assertTrue($d['saved']);
        $this->assertSame([(string) $s['single'] => $s['yes']], json_decode($d['draft']['answers_json'], true));
        $this->assertSame(0, $d['draft']['page_index']);
        $r = $this->req('PUT', "/v2/surveys/$sid/draft", ['answers_json' => self::answers([$s['single'] => $s['no'], $s['text'] => 'x']), 'page_index' => 1], $w->resp);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(1, $this->json($r)['data']['draft']['page_index']);
        $this->assertSame(1, $this->rowsIn('survey_draft', $sid, $w->resp));
        $this->assertSame([(string) $s['single'] => $s['no'], (string) $s['text'] => 'x'], json_decode((string) $w->value('SELECT answers_json FROM ' . DB_PREFIX . 'survey_draft WHERE survey_id = ? AND mundane_id = ?', [$sid, $w->resp]), true));
        // The definition GET now carries it.
        $def = $this->req('GET', "/v2/surveys/$sid/definition", null, $w->resp);
        $this->assertSame(1, $this->json($def)['data']['runner']['draft']['page_index']);
    }

    public function testADraftOnASurveyWithoutResumeIsANoOp(): void
    {
        $w = $this->w;
        $s = $w->openSurvey(['allow_resume' => 0]);
        $r = $this->req('PUT', "/v2/surveys/{$s['survey']}/draft", ['answers_json' => self::answers([$s['single'] => $s['yes']])], $w->resp);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['saved' => false, 'draft' => null], $this->json($r)['data']);
        $this->assertSame(0, $this->rowsIn('survey_draft', $s['survey']));
    }

    public function testRefusedDraftsSaveNothing(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $path = "/v2/surveys/$sid/draft";
        $this->assertProblem($this->req('PUT', $path, ['answers_json' => '{}'], $w->farPlayer), 403, 'forbidden');
        foreach (['[1,2]', '"text"', 'not json', '{"0":1}', '{"abc":1}', self::answers([999999999 => 1])] as $bad) {
            $r = $this->req('PUT', $path, ['answers_json' => $bad], $w->resp);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame('body.answers_json', $this->json($r)['errors'][0]['field'], $bad);
        }
        $this->assertProblem($this->req('PUT', $path, ['answers_json' => '{}', 'page_index' => -1], $w->resp), 422, 'validation_failed');
        $this->assertProblem($this->req('PUT', $path, ['answers_json' => '{}', 'mundane_id' => $w->resp2], $w->resp), 422, 'validation_failed');
        // Another survey's question id is not this survey's.
        $other = $w->openSurvey();
        $this->assertProblem($this->req('PUT', $path, ['answers_json' => self::answers([$other['single'] => $other['yes']])], $w->resp), 422, 'validation_failed');
        $this->assertSame(0, $this->rowsIn('survey_draft', $sid));
    }

    // ---- POST …/responses -------------------------------------------------------------------------------------------

    public function testASubmitStoresOneFullResponseForTheActor(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $this->req('PUT', "/v2/surveys/$sid/draft", ['answers_json' => self::answers([$s['single'] => $s['no']])], $w->resp);
        $r = $this->submit($sid, $this->full($s, ['duration_seconds' => 90]), $w->resp);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveySubmission');
        $this->assertSame("/api/v2/surveys/$sid/responses/mine", $this->header($r, 'Location'));
        $d = $this->json($r)['data'];
        $this->assertSame(['survey_id' => $sid, 'consent' => 'full', 'credit' => 'none', 'edited' => false, 'editable' => false], array_diff_key($d, ['thanks_html' => 1]));
        $this->assertNotSame('', $d['thanks_html']);
        $rows = $this->responses($sid);
        $this->assertCount(1, $rows);
        $this->assertSame((string) $w->resp, (string) $rows[0]['mundane_id'], 'the response is the actor\'s');
        $this->assertSame('full', $rows[0]['consent']);
        $this->assertSame('0', (string) $rows[0]['is_test']);
        $this->assertSame([[(string) $s['single'], (string) $s['yes'], null], [(string) $s['text'], null, 'TEXTCANARY first']], array_map(static fn (array $a): array => [(string) $a['question_id'], $a['option_id'] === null ? null : (string) $a['option_id'], $a['value_text']], $this->answerRows((int) $rows[0]['response_id'])));
        $this->assertSame(1, $this->rowsIn('survey_participation', $sid, $w->resp));
        $this->assertSame(0, $this->rowsIn('survey_draft', $sid), 'the draft is gone');
        $this->assertSame('1', (string) $w->value('SELECT response_count FROM ' . DB_PREFIX . 'survey WHERE survey_id = ?', [$sid]));
    }

    public function testConsentDecidesWhatIsStoredAndNothingIdentifiesAnAnonymousRespondent(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $anon = $this->submit($sid, $this->full($s, ['consent' => 'anonymous', 'credit_notice_acknowledged' => true]), $w->resp);
        $this->assertSame(201, $anon->status, (string) $anon->body);
        $this->assertSame('anonymous', $this->json($anon)['data']['consent']);
        $part = $this->submit($sid, $this->full($s, ['consent' => 'partial', 'duration_seconds' => 50]), $w->resp2);
        $this->assertSame('partial', $this->json($part)['data']['consent']);
        [$a, $p] = $this->responses($sid);
        foreach (['mundane_id', 'kingdom_id', 'park_id', 'started_at', 'duration_seconds', 'tenure_months'] as $col) {
            $this->assertNull($a[$col], "anonymous $col");
        }
        $this->assertStringEndsWith('00:00:00', (string) $a['submitted_at'], 'day only');
        $this->assertSame('0', (string) $a['credit_notice'], 'never a credit line on an anonymous row');
        $this->assertNull($p['mundane_id']);
        $this->assertNull($p['duration_seconds']);
        $this->assertSame((string) $w->k, (string) $p['kingdom_id']);
        // No body names a respondent or a response.
        foreach ([$anon, $part] as $res) {
            $data = $this->json($res)['data'];
            foreach (['response_id', 'player_id', 'mundane_id', 'persona'] as $key) {
                $this->assertArrayNotHasKey($key, $data);
            }
        }
        // The data gate off: every response is anonymous whatever is asked.
        $gate = $w->openSurvey(['data_gate_enabled' => 0]);
        $r = $this->submit($gate['survey'], $this->full($gate), $w->resp);
        $this->assertSame('anonymous', $this->json($r)['data']['consent']);
        $this->assertNull($this->responses($gate['survey'])[0]['mundane_id']);
    }

    public function testSubmitNeedsAnIdempotencyKeyAndAReplayStoresOneResponse(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $this->assertProblem($this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp), 400, 'idempotency_key_required');
        $h = $this->idem();
        $first = $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp, self::KEY, $h);
        $second = $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp, self::KEY, $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $this->assertSame(201, $second->status);
        $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
        // The replay carries the status and Location only: a respondent write keeps no body (fix round 1, C-1).
        $this->assertSame($this->header($first, 'Location'), $this->header($second, 'Location'));
        $this->assertSame('', (string) $second->body);
        $this->assertCount(1, $this->responses($sid));
        $this->assertProblem($this->req('POST', "/v2/surveys/$sid/responses", $this->full($s, ['consent' => 'partial']), $w->resp, self::KEY, $h), 422, 'idempotency_key_reuse');
        $this->assertCount(1, $this->responses($sid));
    }

    public function testASecondSubmitIsAConflictAndChangesNothing(): void
    {
        $w = $this->w;
        foreach ([0, 1] as $edit) {
            $s = $w->openSurvey(['allow_edit' => $edit]);
            $sid = $s['survey'];
            $this->assertSame(201, $this->submit($sid, $this->full($s), $w->resp)->status);
            $again = $this->submit($sid, $this->full($s, ['answers_json' => self::answers([$s['single'] => $s['no']])]), $w->resp);
            $this->assertProblem($again, 409, 'conflict');
            $rows = $this->responses($sid);
            $this->assertCount(1, $rows, "allow_edit=$edit");
            $this->assertSame((string) $s['yes'], (string) $this->answerRows((int) $rows[0]['response_id'])[0]['option_id'], 'a POST never edits');
            $this->assertSame(1, $this->rowsIn('survey_participation', $sid));
        }
    }

    /**
     * Phase 3 gate F-3: a submit or an edit that waits out another submission's lock is 503 `busy` with Retry-After, never
     * 409, and nothing about it is stored under the Idempotency-Key: the same key retried after the lock is free sends the
     * response.
     */
    public function testRespondLockContentionIs503BusyAndIsNotStored(): void
    {
        $w = $this->w;
        $s = $w->openSurvey(['allow_edit' => 1]);
        $sid = $s['survey'];
        $other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $name = ApiDataSurveys::respond_lock_name($sid, $w->resp);
        $h = $this->idem();
        $this->assertSame(1, (int) $other->query('SELECT GET_LOCK(' . $other->quote($name) . ', 0)')->fetchColumn());
        try {
            $busy = $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp, self::KEY, $h);
            $this->assertProblem($busy, 503, 'busy');
            $this->assertSame((string) ApiDataSurveys::BUSY_RETRY_AFTER, $this->header($busy, 'Retry-After'));
            $this->assertSame([], $this->idemRows($h['Idempotency-Key'], $w->resp), 'a busy answer is never stored');
            foreach ($this->writeAudit() as $a) {
                // A respondent 5xx row names no player, key, address or survey (CL-P3D R1).
                $this->assertSame([0, 0, '', ''], [(int) $a['actor_mundane_id'], (int) $a['api_key_id'], (string) $a['ip'], (string) $a['target']]);
            }
            $this->assertCount(0, $this->responses($sid));
        } finally {
            $other->query('SELECT RELEASE_LOCK(' . $other->quote($name) . ')');
        }
        $ok = $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp, self::KEY, $h);
        $this->assertSame(201, $ok->status, (string) $ok->body);
        $this->assertSame('', $this->header($ok, 'Idempotent-Replayed'), 'the retry ran; it was not a replay');
        $this->assertCount(1, $this->responses($sid));

        $this->assertSame(1, (int) $other->query('SELECT GET_LOCK(' . $other->quote($name) . ', 0)')->fetchColumn());
        try {
            $edit = $this->req('PUT', "/v2/surveys/$sid/responses/mine", ['answers_json' => self::answers([$s['single'] => $s['no']])], $w->resp);
            $this->assertProblem($edit, 503, 'busy');
        } finally {
            $other->query('SELECT RELEASE_LOCK(' . $other->quote($name) . ')');
        }
    }

    public function testRefusedSubmitsStoreNothing(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $this->assertProblem($this->submit($sid, $this->full($s), $w->farPlayer), 403, 'forbidden');
        $draft = $w->openSurvey(['status' => 'draft', 'opened_at' => null]);
        $this->assertProblem($this->submit($draft['survey'], $this->full($draft), $w->resp), 404, 'not_found');
        $closed = $w->openSurvey(['status' => 'closed']);
        $this->assertProblem($this->submit($closed['survey'], $this->full($closed), $w->resp), 409, 'conflict');
        // A missing required answer: 422 on the question, and the answer text is not echoed.
        $r = $this->submit($sid, ['answers_json' => self::answers([$s['text'] => 'TEXTCANARY bad']), 'consent' => 'full'], $w->resp);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame("survey_questions.{$s['single']}", $this->json($r)['errors'][0]['field']);
        $this->assertStringNotContainsString('TEXTCANARY', (string) $r->body);
        $wrong = $this->submit($sid, ['answers_json' => self::answers([$s['single'] => $draft['yes']]), 'consent' => 'full'], $w->resp);
        $this->assertProblem($wrong, 422, 'validation_failed');
        // Nobody answers for someone else, and no client sets a test row.
        foreach (['player_id' => $w->resp2, 'mundane_id' => $w->resp2, 'is_test' => true, 'edit_key' => 'x'] as $prop => $v) {
            $this->assertProblem($this->submit($sid, $this->full($s, [$prop => $v]), $w->resp), 422, 'validation_failed');
        }
        $this->assertProblem($this->submit($sid, $this->full($s, ['consent' => 'everything']), $w->resp), 422, 'validation_failed');
        foreach ([$sid, $draft['survey'], $closed['survey']] as $id) {
            $this->assertSame(0, $this->rowsIn('survey_response', $id), "survey $id");
            $this->assertSame(0, $this->rowsIn('survey_participation', $id), "survey $id");
        }
    }

    public function testACreditNoticeIsKeptOnlyWithFullConsent(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $this->submit($sid, $this->full($s, ['credit_notice_acknowledged' => true]), $w->resp);
        $this->submit($sid, $this->full($s), $w->resp2);
        $this->assertSame(['1', '0'], array_map(static fn (array $r): string => (string) $r['credit_notice'], $this->responses($sid)));
    }

    // ---- GET and PUT …/responses/mine -------------------------------------------------------------------------------

    public function testMyResponseIsOnlyTheActorsOwnEditableAnswers(): void
    {
        $w = $this->w;
        $s = $w->openSurvey(['allow_edit' => 1]);
        $sid = $s['survey'];
        $this->assertProblem($this->req('GET', "/v2/surveys/$sid/responses/mine", null, $w->resp), 404, 'not_found');
        $r = $this->submit($sid, $this->full($s, ['consent' => 'anonymous']), $w->resp);
        $this->assertTrue($this->json($r)['data']['editable']);
        $mine = $this->req('GET', "/v2/surveys/$sid/responses/mine", null, $w->resp);
        $this->assertSame(200, $mine->status, (string) $mine->body);
        $this->assertMatchesSchema($mine, 'SurveyMyResponse');
        $d = $this->json($mine)['data'];
        $this->assertSame(['survey_id', 'consent', 'answers_json'], array_keys($d));
        $this->assertSame('anonymous', $d['consent']);
        $this->assertSame([(string) $s['single'] => $s['yes'], (string) $s['text'] => 'TEXTCANARY first'], json_decode($d['answers_json'], true));
        // Another player never reads it, before or after answering themselves.
        $this->assertProblem($this->req('GET', "/v2/surveys/$sid/responses/mine", null, $w->resp2), 404, 'not_found');
        $this->submit($sid, $this->full($s, ['answers_json' => self::answers([$s['single'] => $s['no']])]), $w->resp2);
        $other = $this->json($this->req('GET', "/v2/surveys/$sid/responses/mine", null, $w->resp2))['data'];
        $this->assertSame([(string) $s['single'] => $s['no']], json_decode($other['answers_json'], true));
        $this->assertStringNotContainsString('TEXTCANARY', $other['answers_json']);
        // A survey without editing keeps no answers to read back.
        $plain = $w->openSurvey();
        $this->submit($plain['survey'], $this->full($plain), $w->resp);
        $this->assertProblem($this->req('GET', "/v2/surveys/{$plain['survey']}/responses/mine", null, $w->resp), 404, 'not_found');
    }

    public function testReplacingMyResponseEditsItInPlace(): void
    {
        $w = $this->w;
        $s = $w->openSurvey(['allow_edit' => 1]);
        $sid = $s['survey'];
        $this->submit($sid, $this->full($s, ['consent' => 'partial']), $w->resp);
        [$before] = $this->responses($sid);
        $r = $this->req('PUT', "/v2/surveys/$sid/responses/mine", ['answers_json' => self::answers([$s['single'] => $s['no']])], $w->resp);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveySubmission');
        $d = $this->json($r)['data'];
        $this->assertTrue($d['edited']);
        $this->assertSame('partial', $d['consent'], 'the consent first given stays');
        $this->assertSame('none', $d['credit'], 'an edit never earns a credit');
        $rows = $this->responses($sid);
        $this->assertCount(1, $rows);
        $this->assertSame($before['response_id'], $rows[0]['response_id']);
        $this->assertSame($before['submitted_at'], $rows[0]['submitted_at']);
        $this->assertSame([[(string) $s['single'], (string) $s['no'], null]], array_map(static fn (array $a): array => [(string) $a['question_id'], (string) $a['option_id'], $a['value_text']], $this->answerRows((int) $rows[0]['response_id'])));
        $this->assertSame('1', (string) $w->value('SELECT response_count FROM ' . DB_PREFIX . 'survey WHERE survey_id = ?', [$sid]));
        $this->assertSame([(string) $s['single'] => $s['no']], json_decode($this->json($this->req('GET', "/v2/surveys/$sid/responses/mine", null, $w->resp))['data']['answers_json'], true));
    }

    public function testRefusedEditsChangeNothing(): void
    {
        $w = $this->w;
        $s = $w->openSurvey(['allow_edit' => 1]);
        $sid = $s['survey'];
        $edit = ['answers_json' => self::answers([$s['single'] => $s['no']])];
        // Not answered yet: nothing to change, and a PUT never makes a first response.
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/responses/mine", $edit, $w->resp), 409, 'conflict');
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/responses/mine", $edit, $w->farPlayer), 409, 'conflict');
        $this->assertSame(0, $this->rowsIn('survey_response', $sid));
        $this->submit($sid, $this->full($s), $w->resp);
        [$row] = $this->responses($sid);
        // An invalid edit is 422 and keeps the answers.
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/responses/mine", ['answers_json' => '{}'], $w->resp), 422, 'validation_failed');
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/responses/mine", $edit + ['consent' => 'full'], $w->resp), 422, 'validation_failed');
        // After the survey closes the answers are final: 409, and the read-back is gone.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'survey SET status = \'closed\' WHERE survey_id = ?')->execute([$sid]);
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/responses/mine", $edit, $w->resp), 409, 'conflict');
        $this->assertProblem($this->req('GET', "/v2/surveys/$sid/responses/mine", null, $w->resp), 404, 'not_found');
        $this->assertSame((string) $s['yes'], (string) $this->answerRows((int) $row['response_id'])[0]['option_id']);
        $this->assertNull($w->value('SELECT edit_answers_json FROM ' . DB_PREFIX . 'survey_response WHERE response_id = ?', [$row['response_id']]), 'closing swept the edit link');
    }

    // ---- acting keys ------------------------------------------------------------------------------------------------

    public function testAnActingKeyCannotAnswerASurvey(): void
    {
        $w = $this->w;
        $s = $w->openSurvey(['allow_edit' => 1]);
        $sid = $s['survey'];
        $key = $this->actingKey($w->resp);
        $this->assertProblem($this->req('POST', "/v2/surveys/$sid/starts", null, null, $key), 403, 'forbidden');
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/draft", ['answers_json' => '{}'], null, $key), 403, 'forbidden');
        $this->assertProblem($this->submit($sid, $this->full($s), null, $key), 403, 'forbidden');
        $this->assertSame(0, $this->rowsIn('survey_response', $sid));
        $this->assertSame(0, $this->rowsIn('survey_start', $sid));
        $this->assertSame(0, $this->rowsIn('survey_draft', $sid));
        // Nor read or change the owner's answers.
        $this->submit($sid, $this->full($s, ['consent' => 'anonymous']), $w->resp);
        $this->assertProblem($this->req('GET', "/v2/surveys/$sid/responses/mine", null, null, $key), 403, 'forbidden');
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/responses/mine", ['answers_json' => self::answers([$s['single'] => $s['no']])], null, $key), 403, 'forbidden');
        $this->assertSame((string) $s['yes'], (string) $this->answerRows((int) $this->responses($sid)[0]['response_id'])[0]['option_id']);
        // The refusal is audited as the owner's attempt.
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->resp, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame(403, (int) $audit[0]['status']);
        // I-1: the definition read gives a session the owner's saved edit draft, and an acting key none.
        $edit = $this->req('PUT', "/v2/surveys/$sid/draft", ['answers_json' => self::answers([$s['single'] => $s['no']]), 'editing' => true], $w->resp);
        $this->assertTrue($this->json($edit)['data']['saved'], (string) $edit->body);
        $own = $this->json($this->req('GET', "/v2/surveys/$sid/definition", null, $w->resp))['data']['runner'];
        $this->assertNotNull($own['draft']);
        $acting = $this->req('GET', "/v2/surveys/$sid/definition", null, null, $key);
        $this->assertSame(200, $acting->status, (string) $acting->body);
        $this->assertNull($this->json($acting)['data']['runner']['draft']);
    }

    // ---- fix round 1 ------------------------------------------------------------------------------------------------

    /** A respondent's records for one Idempotency-Key: stored under actor 0, the actor folded into the key (CL-P3C item 4). @return list<array<string,mixed>> */
    private function idemRows(string $key, int $actor): array
    {
        $hashes = $this->recordKeyHashes($key, $actor) ?: [''];
        return $this->w->rows('SELECT * FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash IN (' . implode(',', array_fill(0, count($hashes), '?')) . ')', $hashes);
    }

    /** @return list<array<string,mixed>> */
    private function writeAudit(): array
    {
        return array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
    }

    /**
     * C-1: a respondent write that succeeds leaves no `request.write` row and no idempotency body, so nothing orders or
     * dates players' answering beside the day-stamped anonymous responses; a retry still replays the 201.
     */
    public function testRespondentSuccessesLeaveNoAuditRowAndNoStoredBody(): void
    {
        $w = $this->w;
        $s = $w->openSurvey(['allow_edit' => 1]);
        $sid = $s['survey'];
        foreach ([$w->resp, $w->resp2] as $who) {
            $this->assertSame(200, $this->req('POST', "/v2/surveys/$sid/starts", null, $who)->status);
            $this->assertSame([], $this->writeAudit(), 'start');
            $this->assertSame(200, $this->req('PUT', "/v2/surveys/$sid/draft", ['answers_json' => '{}'], $who)->status);
            $this->assertSame([], $this->writeAudit(), 'draft');
            $h = $this->idem();
            $first = $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s, ['consent' => 'anonymous']), $who, self::KEY, $h);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame([], $this->writeAudit(), 'submit');
            $this->assertSame([], $w->rows('SELECT api_idempotency_id FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?', [hash('sha256', $h['Idempotency-Key'])]), 'the plain key names no record');
            [$rec] = $this->idemRows($h['Idempotency-Key'], $who);
            // Round 2 R-2: no player, no key (whose owner is the player), no survey.
            $this->assertSame(['0', '0'], [(string) $rec['actor_mundane_id'], (string) $rec['api_key_id']], 'the record names no player or key');
            $this->assertSame('', (string) $rec['response_body'], 'no stored body');
            $this->assertSame('201', (string) $rec['response_status']);
            $this->assertStringNotContainsString((string) $sid, (string) $rec['response_headers'], 'no Location naming the survey');
            $this->assertStringNotContainsString('surveys', (string) $rec['response_headers']);
            $retry = $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s, ['consent' => 'anonymous']), $who, self::KEY, $h);
            $this->assertSame(201, $retry->status);
            $this->assertSame('true', $this->header($retry, 'Idempotent-Replayed'));
            $this->assertSame("/api/v2/surveys/$sid/responses/mine", $this->header($retry, 'Location'));
            $this->assertSame(200, $this->req('PUT', "/v2/surveys/$sid/responses/mine", ['answers_json' => self::answers([$s['single'] => $s['no']])], $who)->status);
            $this->assertSame([], $this->writeAudit(), 'edit');
        }
        $this->assertCount(2, $this->responses($sid));
        // The probe's join: no respondent record leads to either player through its key's owner.
        $this->assertSame(0, (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'api_idempotency i JOIN ' . DB_PREFIX . "api_key k ON k.api_key_id = i.api_key_id WHERE i.operation IN ('createSurveyResponse', 'replaceSurveyResponsesMine') AND (k.owner_mundane_id IN (?, ?) OR i.actor_mundane_id IN (?, ?))", [$w->resp, $w->resp2, $w->resp, $w->resp2]));
        // A 403 (outside the audience, an acting key: the scope-abuse trail) still audits.
        $this->assertProblem($this->submit($sid, $this->full($s), $w->farPlayer), 403, 'forbidden');
        $this->assertCount(1, $this->writeAudit());
        $this->assertSame(403, (int) $this->writeAudit()[0]['status']);
        // Fix round 2: other refusals below 500 leave no row: a refused first attempt followed by an anonymous retry would
        // otherwise date the retry. 409 (already answered), 422 (answers the survey cannot take, and the kernel's own body
        // validation) and 404 (a hidden draft).
        $this->assertProblem($this->submit($sid, $this->full($s), $w->resp), 409, 'conflict');
        $this->assertSame([], $this->writeAudit(), '409');
        $fresh = $w->openSurvey();
        $this->assertProblem($this->submit($fresh['survey'], ['answers_json' => self::answers([$fresh['text'] => 'x']), 'consent' => 'anonymous'], $w->resp), 422, 'validation_failed');
        $this->assertSame([], $this->writeAudit(), '422 from the domain');
        $this->assertProblem($this->submit($fresh['survey'], $this->full($fresh, ['consent' => 'everything']), $w->resp), 422, 'validation_failed');
        $this->assertSame([], $this->writeAudit(), '422 from body validation');
        $this->assertProblem($this->req('PUT', "/v2/surveys/{$fresh['survey']}/draft", ['answers_json' => '[1]'], $w->resp), 422, 'validation_failed');
        $this->assertSame([], $this->writeAudit(), '422 on a draft');
        $draft = $w->openSurvey(['status' => 'draft', 'opened_at' => null]);
        $this->assertProblem($this->req('POST', "/v2/surveys/{$draft['survey']}/starts", null, $w->resp), 404, 'not_found');
        $this->assertSame([], $this->writeAudit(), '404');
        $this->assertSame(0, $this->rowsIn('survey_response', $fresh['survey']));
        // Other writes keep their audit rows.
        $this->assertSame(200, $this->req('PUT', "/v2/surveys/$sid/credit", ['grantor_type' => 'kingdom', 'grantor_id' => $w->k], $w->kOfficer, ['key_type' => 'secret', 'scopes' => ['surveys:write']])->status);
        $this->assertCount(1, $this->writeAudit());
    }

    /**
     * C-1 / CL-P3C item 4: a respondent operation's records live about ten minutes, removed by the maintenance job
     * (`bin/api-maintenance.php --only=respondent-idempotency`); a submit no longer scans for them inline.
     */
    public function testRespondentIdempotencyRecordsArePurgedByTheMaintenanceJob(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $old = $this->idem();
        $this->assertSame(201, $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp, self::KEY, $old)->status);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'api_idempotency SET created_at = ? WHERE idem_key_hash = ?')
            ->execute([date('Y-m-d H:i:s', time() - 11 * 60), $this->idemRows($old['Idempotency-Key'], $w->resp)[0]['idem_key_hash']]);
        $fresh = $this->idem();
        $this->assertSame(201, $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp2, self::KEY, $fresh)->status);
        $this->assertCount(1, $this->idemRows($old['Idempotency-Key'], $w->resp), 'no inline purge');
        require_once dirname(__DIR__, 4) . '/bin/api-maintenance.php';
        $run = api_maintenance_run('respondent-idempotency');
        $this->assertSame(0, $run['failed'], $run['line']);
        $this->assertSame([], $this->idemRows($old['Idempotency-Key'], $w->resp), 'the eleven-minute-old record is gone');
        $this->assertCount(1, $this->idemRows($fresh['Idempotency-Key'], $w->resp2));
    }

    /**
     * CL-P3D item 1: a replayed respondent refusal (409 already answered, the domain's 422) keeps its status and problem type,
     * so a retrying client can tell "already answered" from another conflict; the stored body is the bare problem (type,
     * title, status, code): no detail, no field errors (which name the survey's questions), no request id.
     */
    public function testAReplayedRespondentRefusalKeepsItsProblemType(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $this->assertSame(201, $this->submit($sid, $this->full($s), $w->resp)->status);
        $h = $this->idem();
        $first = $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp, self::KEY, $h);
        $this->assertProblem($first, 409, 'conflict');
        $again = $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp, self::KEY, $h);
        $this->assertProblem($again, 409, 'conflict');
        $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
        $body = $this->json($again);
        $this->assertSame(['type', 'title', 'status', 'code', 'request_id'], array_keys($body));
        $this->assertSame((string) $this->lastRequest->requestId, $body['request_id'], 'the replay names its own request');
        [$rec] = $this->idemRows($h['Idempotency-Key'], $w->resp);
        $this->assertSame(['type', 'title', 'status', 'code'], array_keys(json_decode((string) $rec['response_body'], true)));
        $this->assertSame(['0', '0'], [(string) $rec['actor_mundane_id'], (string) $rec['api_key_id']]);

        // The domain's 422 names the survey's question in its field errors: the replay keeps only the type.
        $fresh = $w->openSurvey();
        $bad = ['answers_json' => self::answers([$fresh['text'] => 'TEXTCANARY x']), 'consent' => 'anonymous'];
        $h2 = $this->idem();
        $this->assertProblem($this->req('POST', "/v2/surveys/{$fresh['survey']}/responses", $bad, $w->resp, self::KEY, $h2), 422, 'validation_failed');
        $replay = $this->req('POST', "/v2/surveys/{$fresh['survey']}/responses", $bad, $w->resp, self::KEY, $h2);
        $this->assertProblem($replay, 422, 'validation_failed');
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertArrayNotHasKey('errors', $this->json($replay));
        $this->assertStringNotContainsString((string) $fresh['single'], (string) $this->idemRows($h2['Idempotency-Key'], $w->resp)[0]['response_body']);
    }

    /** CL-P3C item 4: one app key, one Idempotency-Key, two players: each has their own record; neither replays the other's. */
    public function testTwoPlayersUnderOneKeyNeverShareARespondentRecord(): void
    {
        $w = $this->w;
        $s = $w->openSurvey();
        $sid = $s['survey'];
        $h = $this->idem();
        $this->assertSame(201, $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp, self::KEY, $h)->status);
        $other = $this->req('POST', "/v2/surveys/$sid/responses", $this->full($s), $w->resp2, self::KEY, $h);
        $this->assertSame(201, $other->status, (string) $other->body);
        $this->assertSame('', $this->header($other, 'Idempotent-Replayed'), 'a fresh submit, not a replay');
        $this->assertCount(2, $this->responses($sid));
        $this->assertCount(1, $this->idemRows($h['Idempotency-Key'], $w->resp));
        $this->assertCount(1, $this->idemRows($h['Idempotency-Key'], $w->resp2));
    }

    /** M-2: an edit whose response vanished after the check (a results clear) is refused and never becomes a new response. */
    public function testAnEditNeverFallsThroughToAFirstResponse(): void
    {
        $w = $this->w;
        $s = $w->openSurvey(['allow_edit' => 1]);
        $sid = $s['survey'];
        // The pre-check sees an editable response (as just before a clear); the database holds none.
        $data = new class () extends ApiDataSurveys {
            protected function response_domain(): SurveyResponse
            {
                return new class () extends SurveyResponse {
                    public function eligibility(array $surveyRow, int $uid, ?bool $participated = null): array
                    {
                        return ['eligible' => true, 'reason' => 'ok', 'editing' => true];
                    }
                };
            }
        };
        $r = $data->edit_response($w->resp, $sid, [$s['single'] => $s['no']]);
        $this->assertSame(3, $r['Status'], json_encode($r));
        $this->assertSame(ApiDataSurveys::NOT_EDITABLE, $r['Error']);
        $this->assertSame(0, $this->rowsIn('survey_response', $sid));
        $this->assertSame(0, $this->rowsIn('survey_participation', $sid));
        // Through the API after a real clear: 409, nothing re-created.
        $this->submit($sid, $this->full($s), $w->resp);
        $this->pdo->exec('DELETE a FROM ' . DB_PREFIX . 'survey_answer a JOIN ' . DB_PREFIX . 'survey_response r ON r.response_id = a.response_id WHERE r.survey_id = ' . $sid);
        foreach (['survey_response', 'survey_participation'] as $t) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . $t . ' WHERE survey_id = ' . $sid);
        }
        $this->assertProblem($this->req('PUT', "/v2/surveys/$sid/responses/mine", ['answers_json' => self::answers([$s['single'] => $s['no']])], $w->resp), 409, 'conflict');
        $this->assertSame(0, $this->rowsIn('survey_response', $sid));
    }

    /**
     * CL-P3C item 5: the respondent routes' usage rows carry no key and no client label (the no-key, unknown-client bucket),
     * so neither a key's daily rows nor an app's own label dates its user's answer. CL-P3D item 1: the respondent reads too
     * (every `surveys:respond` route is flagged, lint OP-18). A non-respondent read keeps both.
     */
    public function testRespondentUsageRowsCarryNoKeyOrClient(): void
    {
        $w = $this->w;
        $s = $w->openSurvey(['allow_edit' => 1]);
        $sid = $s['survey'];
        $this->assertSame(200, $this->req('GET', "/v2/surveys/$sid/eligibility", null, $w->resp)->status);
        $this->assertSame(200, $this->req('GET', "/v2/surveys/$sid/definition", null, $w->resp)->status);
        $this->assertSame(200, $this->req('POST', "/v2/surveys/$sid/starts", null, $w->resp)->status);
        $this->assertSame(201, $this->submit($sid, $this->full($s), $w->resp)->status);
        $this->assertSame(200, $this->req('GET', "/v2/surveys/$sid/responses/mine", null, $w->resp)->status);
        // Phase 3 gate F-4: no respondent call dated the key row (last_used_at, last_client).
        $respondentKeys = array_keys($this->usedKeyIds);
        $this->assertNotSame([], $respondentKeys);
        foreach ($respondentKeys as $kid) {
            $key = $w->rows('SELECT last_used_at, last_client FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ?', [$kid])[0];
            $this->assertNull($key['last_used_at'], "key $kid");
            $this->assertSame("", (string) $key["last_client"], "key $kid");
        }
        // A manager's read of the survey is not a respondent route: counted under its key and client.
        $this->req('GET', "/v2/surveys/$sid", null, $w->kOfficer, ['key_type' => 'secret', 'scopes' => ['surveys:read']]);

        $rows = $w->rows('SELECT endpoint, api_key_id, SUM(calls) AS calls FROM ' . DB_PREFIX . 'api_usage WHERE client = ? GROUP BY endpoint, api_key_id', [$this->client]);
        $endpoints = array_column($rows, 'endpoint');
        foreach (['getSurveyEligibility', 'getSurveyDefinition', 'createSurveyStart', 'createSurveyResponse', 'getSurveyResponsesMine'] as $respondent) {
            $this->assertNotContains($respondent, $endpoints);
        }
        $this->assertContains('getSurvey', $endpoints);
        $managerKey = (int) $this->lastRequest->principal->keyId();
        $this->assertNotNull($w->rows('SELECT last_used_at FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ?', [$managerKey])[0]['last_used_at'], 'other routes still touch the key');
        foreach ($rows as $row) {
            $this->assertGreaterThan(0, (int) $row['api_key_id'], 'a non-respondent route keeps its key');
        }
        $bucket = (int) $w->value('SELECT COALESCE(SUM(calls), 0) FROM ' . DB_PREFIX . "api_usage WHERE day = UTC_DATE() AND api_key_id = 0 AND client = 'Unknown client' AND endpoint = 'createSurveyResponse'");
        $this->assertGreaterThanOrEqual(1, $bucket, 'the submit is still counted, in the no-key bucket');
    }
}
