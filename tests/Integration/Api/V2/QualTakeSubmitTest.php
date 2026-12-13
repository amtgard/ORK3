<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W21QualTakeFixture.php';

/**
 * W-21.2: answering an open attempt (POST /v2/qual-open-attempts/{qual_open_attempt_id}/answers) and checking one answer
 * (POST …/checks). Run `php tools/api-spec/build.php` first. The world is W21QualTakeFixture; every count is scoped to its
 * kingdoms and players.
 */
final class QualTakeSubmitTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['qualtests:take']];

    private ApiFactsFixture $fx;
    private W21QualTakeFixture $t;
    private W20QualWriteFixture $w;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->t = new W21QualTakeFixture($this->fx, $this->pdo);
        $this->w = $this->t->w;
    }

    protected function tearDown(): void
    {
        if (isset($this->t)) {
            $this->t->cleanup();
            unset($this->t, $this->w, $this->fx);
        }
        parent::tearDown();
    }

    /** Opens an attempt for $actor at $w->k's reeve test; returns its data. @return array<string,mixed> */
    private function open(int $actor): array
    {
        $r = $this->call('POST', "/v2/kingdoms/{$this->w->k}/qual-tests/reeve/attempts", ['key' => self::KEY, 'actor' => $actor]);
        $this->assertSame(201, $r->status, (string) $r->body);
        return $this->json($r)['data'];
    }

    /**
     * Answers for every served question: right ones pick the full key, wrong ones the first wrong option.
     *
     * @param list<int> $wrongOn question ids to answer wrongly
     * @return list<array{qual_question_id:int,qual_answer_ids:list<int>}>
     */
    private function answers(array $attempt, array $wrongOn = []): array
    {
        $out = [];
        foreach ($attempt['questions'] as $q) {
            $qid = $q['qual_question_id'];
            $out[] = ['qual_question_id' => $qid, 'qual_answer_ids' => in_array($qid, $wrongOn, true) ? [$this->t->wrong($qid)[0]] : $this->t->key($qid)];
        }
        return $out;
    }

    private function submit(int $actor, int $attemptId, array $answers, ?string $idem = null, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        $idem ??= 'w21-' . bin2hex(random_bytes(6)) . '-' . (++$this->seq);
        $opts = ['key' => $key, 'body' => ['answers' => $answers], 'headers' => ['Idempotency-Key' => $idem]];
        if ($actor > 0) {
            $opts['actor'] = $actor;
        }
        return $this->call('POST', "/v2/qual-open-attempts/$attemptId/answers", $opts);
    }

    private function check(int $actor, int $attemptId, int $question, array $answerIds, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        $opts = ['key' => $key, 'body' => ['qual_question_id' => $question, 'qual_answer_ids' => $answerIds]];
        if ($actor > 0) {
            $opts['actor'] = $actor;
        }
        return $this->call('POST', "/v2/qual-open-attempts/$attemptId/checks", $opts);
    }

    /** Nothing recorded for $player: no completed attempt, no result, no attempt spent, flag unchanged. */
    private function assertNothingRecorded(int $player): void
    {
        $this->assertSame([], $this->t->attempts($player));
        $this->assertNull($this->t->result($player));
        $this->assertSame(0, $this->t->retakes($player));
        $this->assertSame(0, $this->t->qualification($player)['reeve_qualified']);
    }

    // ---- boundaries -------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $a = $this->open($this->w->target);
        $id = $a['qual_open_attempt_id'];
        $this->assertBoundary('createQualOpenAttemptAnswer', ['qual_open_attempt_id' => $id], ['answers' => $this->answers($a)], null, ['Idempotency-Key' => 'w21-boundary-' . bin2hex(random_bytes(4))]);
        $q = $a['questions'][0];
        $this->assertBoundary('createQualOpenAttemptCheck', ['qual_open_attempt_id' => $id], ['qual_question_id' => $q['qual_question_id'], 'qual_answer_ids' => [$q['answers'][0]['qual_answer_id']]]);
        $this->assertCount(1, $this->t->openRows($this->w->target), 'no boundary case touched the attempt');
        $this->assertNothingRecorded($this->w->target);
    }

    public function testSubmittingWithoutAnIdempotencyKeyIsRefused(): void
    {
        $a = $this->open($this->w->target);
        $r = $this->call('POST', "/v2/qual-open-attempts/{$a['qual_open_attempt_id']}/answers", ['key' => self::KEY, 'actor' => $this->w->target, 'body' => ['answers' => $this->answers($a)]]);
        $this->assertProblem($r, 400, 'idempotency_key_required');
        $this->assertNothingRecorded($this->w->target);
    }

    // ---- submit: the happy paths -------------------------------------------------------------------------------------

    public function testAPassIsRecordedAndSetsTheQualification(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $r = $this->submit($w->target, $a['qual_open_attempt_id'], $this->answers($a));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualSubmission');
        $d = $this->json($r)['data'];
        $attempts = $this->t->attempts($w->target);
        $this->assertCount(1, $attempts);
        $this->assertSame((int) $attempts[0]['qual_attempt_id'], $d['qual_attempt_id']);
        $this->assertSame('/api/v2/qual-attempts/' . $d['qual_attempt_id'], $this->header($r, 'Location'));
        $this->assertSame([true, 100, 2, 2, 80, true], [$d['passed'], $d['score_percent'], $d['correct'], $d['total'], $d['pass_percent'], $d['qualification_updated']]);
        $this->assertSame('1', (string) $attempts[0]['passed']);
        $this->assertSame(1, $this->t->retakes($w->target), 'one attempt spent');
        $this->assertNotNull($this->t->result($w->target));
        $q = $this->t->qualification($w->target);
        $this->assertSame(1, $q['reeve_qualified']);
        $this->assertSame($d['qualified_until'], $q['reeve_qualified_until']);
        $this->assertSame([], $this->t->openRows($w->target), 'the open attempt is closed');
        $this->assertStringNotContainsString('is_correct', (string) $r->body);
        // The snapshot holds exactly the served questions, in the order served.
        $snap = $this->pdo->query('SELECT DISTINCT qual_question_id FROM ' . DB_PREFIX . "qual_attempt_answer WHERE qual_attempt_id = {$d['qual_attempt_id']} ORDER BY question_order")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(array_column($a['questions'], 'qual_question_id'), array_map('intval', $snap));
        // The completed attempt reads back through the existing route.
        $this->assertSame(200, $this->call('GET', '/v2/qual-attempts/' . $d['qual_attempt_id'], ['key' => self::KEY, 'actor' => $w->target])->status);
    }

    public function testAFailIsRecordedAndSpendsAnAttemptButQualifiesNothing(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $r = $this->submit($w->target, $a['qual_open_attempt_id'], $this->answers($a, [$w->q2]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame([false, 50, 1, 2, false, null], [$d['passed'], $d['score_percent'], $d['correct'], $d['total'], $d['qualification_updated'], $d['qualified_until']]);
        $this->assertCount(1, $this->t->attempts($w->target));
        $this->assertSame(1, $this->t->retakes($w->target));
        $this->assertNull($this->t->result($w->target));
        $this->assertSame(0, $this->t->qualification($w->target)['reeve_qualified']);
    }

    public function testAMultiQuestionIsAllOrNothing(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $answers = $this->answers($a);
        foreach ($answers as &$x) {
            if ($x['qual_question_id'] === $w->q2) {
                $x['qual_answer_ids'] = [$this->t->key($w->q2)[0]];  // one of the two correct options only
            }
        }
        unset($x);
        $d = $this->json($this->submit($w->target, $a['qual_open_attempt_id'], $answers))['data'];
        $this->assertSame([1, false], [$d['correct'], $d['passed']]);
    }

    // ---- the family rule for the qualification flag ------------------------------------------------------------------

    public function testAPrincipalitysPlayerIsQualifiedByTheParentKingdomsTest(): void
    {
        $p = $this->t->prince;
        $a = $this->open($p);
        $d = $this->json($this->submit($p, $a['qual_open_attempt_id'], $this->answers($a)))['data'];
        $this->assertTrue($d['passed']);
        $this->assertTrue($d['qualification_updated']);
        $this->assertSame(1, $this->t->qualification($p)['reeve_qualified']);
    }

    public function testAnotherKingdomsTestNeverSetsTheQualificationFlag(): void
    {
        $o = $this->w->outsider;
        $before = $this->t->qualification($o);
        $a = $this->open($o);
        $r = $this->submit($o, $a['qual_open_attempt_id'], $this->answers($a));
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertTrue($d['passed'], 'the pass is recorded against the kingdom whose test it is');
        $this->assertFalse($d['qualification_updated']);
        $this->assertNull($d['qualified_until']);
        $this->assertNotNull($this->t->result($o), 'the kingdom keeps its own result');
        $this->assertSame(0, $before['reeve_qualified']);
        $this->assertSame($before, $this->t->qualification($o), 'the player\'s own flag is untouched');
    }

    // ---- submit: what a cheating player would try --------------------------------------------------------------------

    public function testSomeoneElsesAttemptIs404AndUntouched(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $id = $a['qual_open_attempt_id'];
        foreach ([$w->outsider, $w->mgr, $w->stranger] as $other) {
            $this->assertProblem($this->submit($other, $id, $this->answers($a)), 404, 'not_found');
            $this->assertProblem($this->check($other, $id, $w->q1, [$this->t->key($w->q1)[0]]), 404, 'not_found');
        }
        $this->assertProblem($this->submit($w->target, 2147000000, $this->answers($a)), 404, 'not_found');
        $this->assertCount(1, $this->t->openRows($w->target));
        $this->assertSame(0, (int) $this->t->openRows($w->target)[0]['checks_used']);
        $this->assertNothingRecorded($w->target);
        foreach ([$w->outsider, $w->mgr, $w->stranger] as $other) {
            $this->assertSame([], $this->t->attempts($other));
        }
    }

    public function testOnlyTheServedQuestionsAndAllOfThemAreAccepted(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $id = $a['qual_open_attempt_id'];
        $full = $this->answers($a);
        $cases = [
            'a partial set' => [$full[0]],
            'a question not served' => [...$full, ['qual_question_id' => $w->qc, 'qual_answer_ids' => $this->t->key($w->qc)]],
            'a question swapped for an unserved one' => [$full[0], ['qual_question_id' => $w->k2q1, 'qual_answer_ids' => $this->t->key($w->k2q1)]],
            'a question twice' => [$full[0], $full[0], $full[1]],
            'an option of another question' => [$full[0], ['qual_question_id' => $full[1]['qual_question_id'], 'qual_answer_ids' => $full[0]['qual_answer_ids']]],
            'two options on a single question' => array_map(fn (array $x): array => $x['qual_question_id'] === $w->q1 ? ['qual_question_id' => $w->q1, 'qual_answer_ids' => [$this->t->key($w->q1)[0], $this->t->wrong($w->q1)[0]]] : $x, $full),
        ];
        foreach ($cases as $what => $answers) {
            $r = $this->submit($w->target, $id, $answers);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertStringNotContainsString('Q1KEY', (string) $r->body, "$what: a refusal never names an option");
        }
        $this->assertProblem($this->submit($w->target, $id, []), 422, 'validation_failed');
        $this->assertNothingRecorded($w->target);
        $this->assertCount(1, $this->t->openRows($w->target), 'a refused submission leaves the attempt open');
        $this->assertSame(201, $this->submit($w->target, $id, $full)->status, 'and the honest answer still goes in');
    }

    public function testAReplayReturnsTheFirstOutcomeAndASecondSubmissionIsGone(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $id = $a['qual_open_attempt_id'];
        $first = $this->submit($w->target, $id, $this->answers($a, [$w->q1]), 'w21-replay-' . $this->w->tag);
        $this->assertSame(201, $first->status, (string) $first->body);
        $again = $this->submit($w->target, $id, $this->answers($a, [$w->q1]), 'w21-replay-' . $this->w->tag);
        $this->assertSame(201, $again->status);
        $this->assertSame($this->json($first)['data'], $this->json($again)['data']);
        $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
        // A different submission under a new key (a pass, say) finds the attempt closed.
        $this->assertProblem($this->submit($w->target, $id, $this->answers($a)), 404, 'not_found');
        $this->assertCount(1, $this->t->attempts($w->target), 'one attempt recorded');
        $this->assertSame(1, $this->t->retakes($w->target), 'one attempt spent');
        $this->assertNull($this->t->result($w->target), 'the failed attempt cannot be turned into a pass');
    }

    public function testTwoSubmissionsOfOneAttemptRecordOnce(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $data = new ApiDataQualAttempts();
        $answers = array_map(static fn (array $x): array => ['qual_question_id' => $x['qual_question_id'], 'qual_answer_ids' => $x['qual_answer_ids']], $this->answers($a));
        $one = $data->submit_attempt($w->target, $a['qual_open_attempt_id'], $answers);
        $two = $data->submit_attempt($w->target, $a['qual_open_attempt_id'], $answers);
        $this->assertSame(0, $one['Status']);
        $this->assertSame(-1, $two['Status'], 'the second finds the attempt already closed');
        $this->assertCount(1, $this->t->attempts($w->target));
        $this->assertSame(1, $this->t->retakes($w->target));
    }

    public function testASubmissionWhileAnotherHoldsThePlayersLockIsRefused(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $name = ApiNamedLock::lock_name('qual-take:' . $w->target);
        $this->assertSame(1, (int) $other->query("SELECT GET_LOCK('$name', 0)")->fetchColumn());
        try {
            $data = new class () extends ApiDataQualAttempts {
                protected function lock_wait(): int
                {
                    return 0;
                }
            };
            $r = $data->submit_attempt($w->target, $a['qual_open_attempt_id'], $this->answers($a));
            $this->assertSame(3, $r['Status']);
        } finally {
            $other->query("SELECT RELEASE_LOCK('$name')");
            $other = null;
        }
        $this->assertNothingRecorded($w->target);
        $this->assertCount(1, $this->t->openRows($w->target));
    }

    public function testTheAttemptLimitIsConsumedAtomically(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        // Attempts spent elsewhere (another tab, the website) after this one opened: the submit's own conditional upsert refuses it.
        $this->fx->insert('qual_retake', ['player_id' => $w->target, 'kingdom_id' => $w->k, 'test_type' => 'reeve', 'retake_count' => 3]);
        $r = $this->submit($w->target, $a['qual_open_attempt_id'], $this->answers($a));
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame(3, $this->t->retakes($w->target), 'never pushed past the limit');
        $this->assertSame([], $this->t->attempts($w->target));
        $this->assertNull($this->t->result($w->target));
    }

    public function testAnExpiredAttemptIsRefused(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "qual_open_attempt SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE qual_open_attempt_id = {$a['qual_open_attempt_id']}");
        $this->assertProblem($this->submit($w->target, $a['qual_open_attempt_id'], $this->answers($a)), 409, 'conflict');
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $this->assertProblem($this->check($w->target, $a['qual_open_attempt_id'], $w->q1, [$this->t->key($w->q1)[0]]), 409, 'conflict');
        $this->assertNothingRecorded($w->target);
    }

    public function testATestSwitchedOffMidAttemptIsRefused(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "configuration WHERE type = 'Kingdom' AND id = {$w->k} AND `key` = 'QualTestReeveEnabled'");
        $this->assertProblem($this->submit($w->target, $a['qual_open_attempt_id'], $this->answers($a)), 409, 'conflict');
        $this->assertNothingRecorded($w->target);
    }

    public function testAQuestionWhoseOptionsChangedAfterServingVoidsTheSubmission(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $answers = $this->answers($a);
        // A manager's edit that sends `answers` replaces the option rows (new ids), as QualTest::saveQuestion does.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "qual_answer WHERE qual_question_id = {$w->q1}");
        $this->fx->insert('qual_answer', ['qual_question_id' => $w->q1, 'answer_text' => 'new key', 'is_correct' => 1]);
        $this->fx->insert('qual_answer', ['qual_question_id' => $w->q1, 'answer_text' => 'new wrong', 'is_correct' => 0]);
        $r = $this->submit($w->target, $a['qual_open_attempt_id'], $answers);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringNotContainsString('new key', (string) $r->body);
        $this->assertNothingRecorded($w->target);
        // A text-only edit keeps the option ids, so the attempt still grades.
        $b = $this->open($w->target);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "qual_question SET question_text = CONCAT(question_text, ' (reworded)') WHERE qual_question_id = {$w->q2}");
        $this->assertSame(201, $this->submit($w->target, $b['qual_open_attempt_id'], $this->answers($b))->status);
    }

    public function testAQuestionWhoseModeChangedAfterServingVoidsTheSubmission(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "qual_question SET answer_mode = 'multi' WHERE qual_question_id = {$w->q1}");
        $this->assertProblem($this->submit($w->target, $a['qual_open_attempt_id'], $this->answers($a)), 409, 'conflict');
        $this->assertNothingRecorded($w->target);
    }

    public function testAnActingKeyCannotSubmitOrCheckForItsOwner(): void
    {
        $w = $this->w;
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $a = $this->open($w->target);
        $acting = ['key_type' => 'secret', 'scopes' => ['qualtests:take'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->target];
        $this->assertProblem($this->submit(0, $a['qual_open_attempt_id'], $this->answers($a), null, $acting), 403, 'forbidden');
        $this->assertProblem($this->check(0, $a['qual_open_attempt_id'], $w->q1, [$this->t->key($w->q1)[0]], $acting), 403, 'forbidden');
        $this->assertNothingRecorded($w->target);
        $this->assertSame(0, (int) $this->t->openRows($w->target)[0]['checks_used']);
    }

    // ---- checks ------------------------------------------------------------------------------------------------------

    public function testChecksAreOffUnlessTheKingdomShowsCorrectAnswers(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $r = $this->check($w->target, $a['qual_open_attempt_id'], $w->q1, [$this->t->wrong($w->q1)[0]]);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringNotContainsString('correct_answer_ids', (string) $r->body);
        $this->assertSame(0, (int) $this->t->openRows($w->target)[0]['checks_used']);
    }

    public function testAChecksSaysWhetherAnAnswerIsRightAndLocksItIn(): void
    {
        $w = $this->w;
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $a = $this->open($w->target);
        $id = $a['qual_open_attempt_id'];
        $wrong = $this->t->wrong($w->q1)[0];
        $r = $this->check($w->target, $id, $w->q1, [$wrong]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualAnswerCheck');
        $d = $this->json($r)['data'];
        $this->assertSame([$w->q1, false, $this->t->key($w->q1), 1], [$d['qual_question_id'], $d['correct'], $d['correct_answer_ids'], $d['checks_remaining']]);
        $this->assertSame([(string) $w->q1 => [$wrong]], json_decode((string) $this->t->openRows($w->target)[0]['checked_answers'], true), 'the pick is stored');
        // A second check of the same question is refused: the first one locked the answer in.
        $again = $this->check($w->target, $id, $w->q1, [$this->t->key($w->q1)[0]]);
        $this->assertProblem($again, 409, 'conflict');
        $this->assertStringNotContainsString('correct_answer_ids', (string) $again->body);
        $d = $this->json($this->check($w->target, $id, $w->q2, $this->t->key($w->q2)))['data'];
        $this->assertSame([true, 0], [$d['correct'], $d['checks_remaining']]);
        $this->assertSame(2, (int) $this->t->openRows($w->target)[0]['checks_used'], 'one check per question, never more');
        $this->assertNothingRecorded($w->target);
        // Checks do not close the attempt; the locked picks are what gets submitted and graded.
        $r = $this->submit($w->target, $id, $this->answers($a, [$w->q1]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame([1, false], [$this->json($r)['data']['correct'], $this->json($r)['data']['passed']]);
    }

    public function testACheckedWrongAnswerCannotBeSwappedForTheRevealedKey(): void
    {
        $w = $this->w;
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $a = $this->open($w->target);
        $id = $a['qual_open_attempt_id'];
        // Check every question wrongly: each check reveals the key ...
        foreach ([$w->q1, $w->q2] as $q) {
            $this->assertSame(200, $this->check($w->target, $id, $q, [$this->t->wrong($q)[0]])->status);
        }
        // ... and submitting the revealed keys is refused, with nothing recorded or spent.
        $r = $this->submit($w->target, $id, $this->answers($a));
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.answers', array_column($this->json($r)['errors'] ?? [], 'field'));
        $this->assertNothingRecorded($w->target);
        $this->assertCount(1, $this->t->openRows($w->target), 'the attempt stays open with its locks');
        // Submitting the locked picks grades them as missed, and qualifies nothing.
        $r = $this->submit($w->target, $id, $this->answers($a, [$w->q1, $w->q2]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame([0, 0, false, false, null], [$d['correct'], $d['score_percent'], $d['passed'], $d['qualification_updated'], $d['qualified_until']]);
        $this->assertNull($this->t->result($w->target));
        $this->assertSame(0, $this->t->qualification($w->target)['reeve_qualified']);
    }

    public function testACheckedAnswerStaysLockedWhenTheTestIsStartedAgain(): void
    {
        $w = $this->w;
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $a = $this->open($w->target);
        $this->assertSame(200, $this->check($w->target, $a['qual_open_attempt_id'], $w->q1, [$this->t->wrong($w->q1)[0]])->status);
        // Starting again draws afresh (here the same two questions: the bank holds two), but the lock and its spent check carry over.
        $b = $this->open($w->target);
        $this->assertSame(1, $b['checks_remaining']);
        $this->assertProblem($this->check($w->target, $b['qual_open_attempt_id'], $w->q1, [$this->t->key($w->q1)[0]]), 409, 'conflict');
        $this->assertProblem($this->submit($w->target, $b['qual_open_attempt_id'], $this->answers($b)), 422, 'validation_failed');
        $this->assertNothingRecorded($w->target);
        $r = $this->submit($w->target, $b['qual_open_attempt_id'], $this->answers($b, [$w->q1]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertFalse($this->json($r)['data']['passed']);
        // A submission clears the locks: the next attempt starts with none.
        $c = $this->open($w->target);
        $this->assertSame(2, $c['checks_remaining']);
    }

    public function testALockOnOptionsThatNoLongerExistIsReleased(): void
    {
        $w = $this->w;
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $a = $this->open($w->target);
        $this->assertSame(200, $this->check($w->target, $a['qual_open_attempt_id'], $w->q1, [$this->t->wrong($w->q1)[0]])->status);
        // A manager replaces q1's options (new ids). The old pick names options that no longer exist, so it cannot stay locked.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "qual_answer WHERE qual_question_id = {$w->q1}");
        $this->fx->insert('qual_answer', ['qual_question_id' => $w->q1, 'answer_text' => 'new key', 'is_correct' => 1]);
        $this->fx->insert('qual_answer', ['qual_question_id' => $w->q1, 'answer_text' => 'new wrong', 'is_correct' => 0]);
        $b = $this->open($w->target);
        $this->assertSame(2, $b['checks_remaining'], 'the stale lock is gone');
        $this->assertSame([], json_decode((string) $this->t->openRows($w->target)[0]['checked_answers'], true) ?: []);
        $r = $this->check($w->target, $b['qual_open_attempt_id'], $w->q1, $this->t->key($w->q1));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertTrue($this->json($r)['data']['correct']);
        $r = $this->submit($w->target, $b['qual_open_attempt_id'], $this->answers($b));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertTrue($this->json($r)['data']['passed']);
    }

    public function testALockThatNoLongerFitsTheModeIsReleased(): void
    {
        $w = $this->w;
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $a = $this->open($w->target);
        $this->assertSame(200, $this->check($w->target, $a['qual_open_attempt_id'], $w->q2, $this->t->key($w->q2))->status, 'two options picked on the multi question');
        // q2 becomes a single-answer question (one correct option): a two-option pick cannot be submitted on it.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "qual_question SET answer_mode = 'single' WHERE qual_question_id = {$w->q2}");
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'qual_answer SET is_correct = 0 WHERE qual_answer_id = ' . $this->t->key($w->q2)[1]);
        $b = $this->open($w->target);
        $this->assertSame(2, $b['checks_remaining']);
        $this->assertSame(200, $this->check($w->target, $b['qual_open_attempt_id'], $w->q2, [$this->t->key($w->q2)[0]])->status);
        $this->assertSame(201, $this->submit($w->target, $b['qual_open_attempt_id'], $this->answers($b))->status);
    }

    public function testARefusedRetakeKeepsTheAttemptAndItsLocks(): void
    {
        $w = $this->w;
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $a = $this->open($w->target);
        $this->assertSame(200, $this->check($w->target, $a['qual_open_attempt_id'], $w->q1, [$this->t->wrong($w->q1)[0]])->status);
        $before = $this->t->openRows($w->target);
        $this->fx->insert('qual_retake', ['player_id' => $w->target, 'kingdom_id' => $w->k, 'test_type' => 'reeve', 'retake_count' => 3]);
        $this->assertProblem($this->submit($w->target, $a['qual_open_attempt_id'], $this->answers($a, [$w->q1])), 409, 'conflict');
        $this->assertSame($before, $this->t->openRows($w->target), 'the attempt is put back exactly, locks included');
        $this->assertSame(3, $this->t->retakes($w->target));
        $this->assertSame([], $this->t->attempts($w->target));
    }

    public function testAFailedRecordRefundsTheAttempt(): void
    {
        $w = $this->w;
        $this->fx->insert('qual_retake', ['player_id' => $w->target, 'kingdom_id' => $w->k, 'test_type' => 'reeve', 'retake_count' => 1]);
        $a = $this->open($w->target);
        $data = new class () extends ApiDataQualAttempts {
            protected function record_attempt(QualTest $qt, int $player_id, int $kingdom_id, string $type, int $score, int $pass, bool $passed, array $submitted, string $rules): int
            {
                return 0;
            }
        };
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $this->assertSame(200, $this->check($w->target, $a['qual_open_attempt_id'], $w->q1, [$this->t->wrong($w->q1)[0]])->status);
        $before = $this->t->openRows($w->target);
        $r = $data->submit_attempt($w->target, $a['qual_open_attempt_id'], $this->answers($a, [$w->q1]));
        $this->assertSame(1, $r['Status']);
        $this->assertSame($before, $this->t->openRows($w->target), 'the attempt and its locks are put back');
        $this->assertSame(1, $this->t->retakes($w->target), 'the attempt spent for the failed record is refunded');
        $this->assertSame([], $this->t->attempts($w->target));
        $this->assertNull($this->t->result($w->target));
        $this->assertSame(0, $this->t->qualification($w->target)['reeve_qualified']);
    }

    public function testACheckOnlyCoversTheServedQuestionsAndOptions(): void
    {
        $w = $this->w;
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $a = $this->open($w->target);
        $id = $a['qual_open_attempt_id'];
        foreach ([
            [$w->qc, $this->t->key($w->qc)],             // this kingdom's corpora question, never served
            [$w->k2q1, $this->t->key($w->k2q1)],         // another kingdom's question
            [$w->q1, $this->t->key($w->q2)],             // a served question with another question's options
            [$w->q2, []],                               // no option
        ] as [$q, $ids]) {
            $r = $this->check($w->target, $id, $q, $ids);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertStringNotContainsString('correct_answer_ids', (string) $r->body);
        }
        $this->assertSame(0, (int) $this->t->openRows($w->target)[0]['checks_used'], 'a refused check spends nothing');
    }

    public function testChecksAreNotOfferedOutsideAnOpenAttempt(): void
    {
        $w = $this->w;
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $a = $this->open($w->target);
        $this->assertSame(201, $this->submit($w->target, $a['qual_open_attempt_id'], $this->answers($a))->status);
        $this->assertProblem($this->check($w->target, $a['qual_open_attempt_id'], $w->q1, [$this->t->key($w->q1)[0]]), 404, 'not_found');
    }
}
