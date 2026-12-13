<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W21QualTakeFixture.php';

/**
 * W-21.2: a player reports a question they were served (POST /v2/qual-questions/{qual_question_id}/reports). Run
 * `php tools/api-spec/build.php` first. The world is W21QualTakeFixture; counts are scoped to its questions and players.
 */
final class QualTakeReportTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['qualtests:take']];

    private ApiFactsFixture $fx;
    private W21QualTakeFixture $t;
    private W20QualWriteFixture $w;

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

    private function open(int $actor): array
    {
        $r = $this->call('POST', "/v2/kingdoms/{$this->w->k}/qual-tests/reeve/attempts", ['key' => self::KEY, 'actor' => $actor]);
        $this->assertSame(201, $r->status, (string) $r->body);
        return $this->json($r)['data'];
    }

    private function report(?int $actor, int $question, array $body, array $more = [], array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/qual-questions/$question/reports", ['key' => $key, 'body' => $body] + ($actor !== null ? ['actor' => $actor] : []) + $more);
    }

    /** @return list<array<string,mixed>> */
    private function reports(int $question): array
    {
        return $this->pdo->query('SELECT player_id, reason, comment FROM ' . DB_PREFIX . "qual_report WHERE qual_question_id = $question ORDER BY qual_report_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testBoundaryCases(): void
    {
        $this->open($this->w->target);
        $this->assertBoundary('createQualQuestionReport', ['qual_question_id' => $this->w->q1], ['reason' => 'wording']);
        $this->assertSame([], $this->reports($this->w->q1));
    }

    public function testAPlayerReportsAQuestionInTheirOpenAttempt(): void
    {
        $w = $this->w;
        $this->open($w->target);
        $r = $this->report($w->target, $w->q1, ['reason' => 'outdated', 'comment' => "  The 7.0 rules changed this.\r\nSee 4.2.  "]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertEquals([['player_id' => $w->target, 'reason' => 'outdated', 'comment' => "The 7.0 rules changed this.\nSee 4.2."]], $this->reports($w->q1));
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->target, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createQualQuestionReport', $audit[0]['operation']);
    }

    public function testAPlayerReportsAQuestionOfACompletedAttempt(): void
    {
        $w = $this->w;
        $a = $this->open($w->target);
        $answers = array_map(fn (array $q): array => ['qual_question_id' => $q['qual_question_id'], 'qual_answer_ids' => $this->t->key($q['qual_question_id'])], $a['questions']);
        $this->assertSame(201, $this->call('POST', "/v2/qual-open-attempts/{$a['qual_open_attempt_id']}/answers", [
            'key' => self::KEY, 'actor' => $w->target, 'body' => ['answers' => $answers], 'headers' => ['Idempotency-Key' => 'w21-rep-' . $w->tag],
        ])->status);
        $this->assertSame([], $this->t->openRows($w->target));
        $this->assertSame(204, $this->report($w->target, $w->q2, ['reason' => 'correct'])->status);
        $this->assertCount(1, $this->reports($w->q2));
    }

    public function testAQuestionTheReporterWasNeverServedIs404(): void
    {
        $w = $this->w;
        $this->open($w->target);
        // Never served to this player: a draft-only question of another kingdom, this kingdom's corpora question, an unknown id;
        // and a question served only to someone else. All answer the same 404, and nothing is filed.
        foreach ([$w->k2q2, $w->qc, 2147000000] as $q) {
            $this->assertProblem($this->report($w->target, $q, ['reason' => 'wording']), 404, 'not_found');
        }
        $this->assertProblem($this->report($w->outsider, $w->q1, ['reason' => 'wording']), 404, 'not_found');
        foreach ([$w->k2q2, $w->qc, $w->q1] as $q) {
            $this->assertSame([], $this->reports($q));
        }
    }

    public function testInvalidReportsAreRefused(): void
    {
        $w = $this->w;
        $this->open($w->target);
        $this->assertProblem($this->report($w->target, $w->q1, ['reason' => 'other']), 422, 'validation_failed');
        $this->assertProblem($this->report($w->target, $w->q1, ['reason' => 'other', 'comment' => '   ']), 422, 'validation_failed');
        $this->assertProblem($this->report($w->target, $w->q1, ['reason' => 'boring']), 422, 'validation_failed');
        $this->assertProblem($this->report($w->target, $w->q1, ['reason' => 'wording', 'comment' => str_repeat('x', 501)]), 422, 'validation_failed');
        $this->assertProblem($this->report($w->target, $w->q1, ['reason' => 'wording', 'player_id' => $w->mgr]), 422, 'validation_failed');
        $this->assertSame([], $this->reports($w->q1));
        $this->assertSame(204, $this->report($w->target, $w->q1, ['reason' => 'other', 'comment' => 'Two answers are both right.'])->status);
    }

    public function testAReplayFilesOneReport(): void
    {
        $w = $this->w;
        $this->open($w->target);
        $idem = ['headers' => ['Idempotency-Key' => 'w21-report-' . $w->tag]];
        $this->assertSame(204, $this->report($w->target, $w->q1, ['reason' => 'wording'], $idem)->status);
        $this->assertSame(204, $this->report($w->target, $w->q1, ['reason' => 'wording'], $idem)->status);
        $this->assertCount(1, $this->reports($w->q1));
    }

    public function testOneReportPerQuestionEachTimeItIsServed(): void
    {
        $w = $this->w;
        $this->open($w->target);
        $this->assertSame(204, $this->report($w->target, $w->q1, ['reason' => 'wording'])->status);
        // A repeat (any reason) against the same serving answers 204 and files nothing.
        $this->assertSame(204, $this->report($w->target, $w->q1, ['reason' => 'outdated'])->status);
        $this->assertSame(204, $this->report($w->target, $w->q1, ['reason' => 'other', 'comment' => 'again'])->status);
        $this->assertCount(1, $this->reports($w->q1));
        $this->assertSame(204, $this->report($w->target, $w->q2, ['reason' => 'wording'])->status, 'another question is its own report');
        $this->assertCount(1, $this->reports($w->q2));
        // Served again later (a new attempt after the report), the player may report it once more.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "qual_report SET created_at = NOW() - INTERVAL 1 HOUR WHERE player_id = {$w->target}");
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "qual_open_attempt SET created_at = NOW() - INTERVAL 2 HOUR WHERE player_id = {$w->target}");
        $this->assertSame(204, $this->report($w->target, $w->q1, ['reason' => 'wording'])->status);
        $this->assertCount(1, $this->reports($w->q1), 'the same serving still allows one');
        $this->open($w->target);
        $this->assertSame(204, $this->report($w->target, $w->q1, ['reason' => 'correct'])->status);
        $this->assertCount(2, $this->reports($w->q1));
    }

    public function testAnActingKeyReportsAsItsOwner(): void
    {
        $w = $this->w;
        $this->open($w->target);
        $acting = ['key_type' => 'secret', 'scopes' => ['qualtests:take'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->target];
        $r = $this->report(null, $w->q1, ['reason' => 'wording'], [], $acting);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame($w->target, (int) $this->reports($w->q1)[0]['player_id'], 'the reporter is the owner');
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->target, (string) $audit[0]['actor_mundane_id'], 'the audit row names the owner');
        // The owner of a key of another player cannot file on a question that player was never served.
        $far = ['key_type' => 'secret', 'scopes' => ['qualtests:take'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->outsider];
        $this->assertProblem($this->report(null, $w->q2, ['reason' => 'wording'], [], $far), 404, 'not_found');
        $this->assertSame([], $this->reports($w->q2));
    }
}
