<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W20QualWriteFixture.php';

/**
 * W-20.2 (question duplicate, bulk status, import, statistics reset, library copy). Run `php tools/api-spec/build.php` first.
 * The world is W20QualWriteFixture; every count is scoped to its two kingdoms or its own question ids.
 */
final class QualQuestionsBulkWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['qualtests:manage']];

    private ApiFactsFixture $fx;
    private W20QualWriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->w = new W20QualWriteFixture($this->fx, $this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w, $this->fx);
        }
        parent::tearDown();
    }

    private function base(?int $kingdom = null, string $type = 'reeve'): string
    {
        return '/v2/kingdoms/' . ($kingdom ?? $this->w->k) . "/qual-tests/$type";
    }

    private function send(string $method, string $path, ?int $actor, ?array $body = null, array $more = []): \Ork\Api\Kernel\Response
    {
        return $this->call($method, $path, ($more['key'] ?? ['key' => self::KEY]) + ($body !== null ? ['body' => $body] : []) + ($actor !== null ? ['actor' => $actor] : []) + array_diff_key($more, ['key' => 1, 'headers' => 1]) + (isset($more['headers']) ? ['headers' => $more['headers']] : []));
    }

    private function q(string $text, array $answers = null, array $over = []): array
    {
        return $over + ['question_text' => $text, 'answers' => $answers ?? [['answer_text' => "$text A", 'is_correct' => true], ['answer_text' => "$text B", 'is_correct' => false]]];
    }

    private function qstatus(int $id): string
    {
        return (string) $this->w->questionRow($id)['status'];
    }

    private function share(int $kingdom, int $on): void
    {
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "qual_config WHERE kingdom_id = $kingdom AND test_type = 'reeve'");
        $this->fx->insert('qual_config', ['kingdom_id' => $kingdom, 'test_type' => 'reeve', 'question_count' => 2, 'share_questions' => $on]);
    }

    private function assertNoKeyLeak(\Ork\Api\Kernel\Response $r): void
    {
        $this->assertStringNotContainsString('KEY', (string) $r->body, 'a refusal never carries an answer key');
        $this->assertStringNotContainsString('is_correct', (string) $r->body);
    }

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $idem = ['Idempotency-Key' => 'w20-boundary-' . bin2hex(random_bytes(6))];
        $this->assertBoundary('createQualQuestionDuplicate', ['qual_question_id' => $w->q1]);
        $this->assertBoundary('updateKingdomQualTestQuestionStatuses', ['kingdom_id' => $w->k, 'type' => 'reeve'], ['qual_question_ids' => [$w->q1], 'status' => 'archived']);
        $this->assertBoundary('createKingdomQualTestQuestionImport', ['kingdom_id' => $w->k, 'type' => 'reeve'], ['questions' => [$this->q('B')]], null, $idem);
        $this->assertBoundary('createQualQuestionStatsReset', ['qual_question_id' => $w->q1], null, ['confirm' => 'true']);
        $this->assertBoundary('createKingdomQualTestLibraryCopy', ['kingdom_id' => $w->k, 'type' => 'reeve', 'qual_question_id' => $w->k2q1], []);
    }

    // ---- duplicate --------------------------------------------------------------------------------------------------

    public function testDuplicateClonesInTheSameKingdomKeepingTheMode(): void
    {
        $w = $this->w;
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "qual_question SET status = 'archived' WHERE qual_question_id = {$w->q2}");
        $r = $this->send('POST', "/v2/qual-questions/{$w->q2}/duplicate", $w->mgr);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualQuestionWithKey');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/qual-questions/{$d['qual_question_id']}", $this->header($r, 'Location'));
        $this->assertSame("Copy of Q2 {$w->tag}", $d['question_text']);
        $this->assertSame('multi', $d['answer_mode'], 'the domain drops the mode; the wrapper restores it');
        $this->assertSame('active', $d['status'], 'a copy of an archived question is active');
        $this->assertSame($w->k, $d['kingdom_id']);
        $this->assertSame([true, true, false], array_column($d['answers'], 'is_correct'));
        $this->assertSame((string) $w->mgr, (string) $w->questionRow($d['qual_question_id'])['created_by']);
        foreach ([$w->live, $w->draft] as $set) {
            $this->assertNotContains($d['qual_question_id'], $w->members($set), 'a copy is in no version');
        }
        $this->assertSame($d, $this->json($this->send('GET', "/v2/qual-questions/{$d['qual_question_id']}", $w->mgr))['data']);
    }

    public function testDuplicateRefusesOutsidersWithA404AndLeaksNoKey(): void
    {
        $w = $this->w;
        $before = $w->questionIds();
        foreach ([$w->stranger, $w->mgr, $w->editor] as $actor) {
            $r = $this->send('POST', "/v2/qual-questions/{$w->k2q1}/duplicate", $actor);
            $this->assertProblem($r, 404, 'not_found');
            $this->assertNoKeyLeak($r);
        }
        $r = $this->send('POST', "/v2/qual-questions/{$w->q1}/duplicate", $w->farMgr);
        $this->assertProblem($r, 404, 'not_found');
        $this->assertNoKeyLeak($r);
        $this->assertProblem($this->send('POST', '/v2/qual-questions/2147000000/duplicate', $w->mgr), 404, 'not_found');
        $this->assertSame($before, $w->questionIds());
    }

    // ---- bulk status ------------------------------------------------------------------------------------------------

    public function testBulkStatusArchivesAndRestores(): void
    {
        $w = $this->w;
        $path = $this->base() . '/questions/status';
        // Two more live questions, so archiving q1 and q2 still leaves the live test its two-question draw (CL-P3C guard).
        foreach (['Q3', 'Q4'] as $n) {
            $id = $w->question($w->k, 'reeve', "$n {$w->tag}", 'single', 'active', ["{$n}KEY {$w->tag}" => true, "{$n}WRONG {$w->tag}" => false]);
            $w->fx->insert('qual_set_question', ['qual_question_set_id' => $w->live, 'qual_question_id' => $id]);
        }
        $r = $this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$w->q1, $w->q2], 'status' => 'archived']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualQuestionStatusChange');
        $d = $this->json($r)['data'];
        $this->assertSame(['status' => 'archived', 'updated' => 2, 'qual_question_ids' => [$w->q1, $w->q2]], $d);
        $this->assertSame(['archived', 'archived'], [$this->qstatus($w->q1), $this->qstatus($w->q2)]);
        $this->assertSame('active', $this->qstatus($w->qc), 'the corpora question is untouched');
        $list = $this->json($this->send('GET', $this->base() . '/questions', $w->mgr))['data'];
        $this->assertSame('archived', array_values(array_filter($list, static fn (array $q): bool => $q['qual_question_id'] === $w->q1))[0]['status']);
        $this->assertSame(200, $this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$w->q1], 'status' => 'active'])->status);
        $this->assertSame('active', $this->qstatus($w->q1));
        // Setting the status a question already has is fine.
        $this->assertSame(200, $this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$w->q1], 'status' => 'active'])->status);
    }

    /** CL-P3C item 6: archiving may not leave the live version with fewer active questions than the test draws. */
    public function testBulkStatusNeverLeavesTheLiveTestShortOfItsDraw(): void
    {
        $w = $this->w;
        $path = $this->base() . '/questions/status';
        // Live: q1 and q2, the test draws 2.
        $r = $this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$w->q1], 'status' => 'archived']);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertNoKeyLeak($r);
        $this->assertSame(['active', 'active'], [$this->qstatus($w->q1), $this->qstatus($w->q2)]);
        // A bank question outside the live version may be archived.
        $spare = $w->question($w->k, 'reeve', "SPARE {$w->tag}", 'single', 'active', ["SPKEY {$w->tag}" => true, "SPWRONG {$w->tag}" => false]);
        $this->assertSame(200, $this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$spare], 'status' => 'archived'])->status);
        // A batch that takes a live question below the draw is refused whole.
        $this->assertSame(200, $this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$spare], 'status' => 'active'])->status);
        $this->assertProblem($this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$spare, $w->q2], 'status' => 'archived']), 409, 'conflict');
        $this->assertSame(['active', 'active'], [$this->qstatus($spare), $this->qstatus($w->q2)]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'qual_config SET question_count = 1 WHERE kingdom_id = ? AND test_type = ?')->execute([$w->k, 'reeve']);
        $this->assertSame(200, $this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$w->q1], 'status' => 'archived'])->status);
        $this->assertProblem($this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$w->q2], 'status' => 'archived']), 409, 'conflict');
        $this->assertSame('active', $this->qstatus($w->q2));
        // Bringing questions back is never refused, even when the live test is already short.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'qual_config SET question_count = 5 WHERE kingdom_id = ? AND test_type = ?')->execute([$w->k, 'reeve']);
        $this->assertSame(200, $this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$w->q1], 'status' => 'active'])->status);
        // Already short: archiving a live question is refused, a question outside it is not.
        $this->assertProblem($this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$w->q1], 'status' => 'archived']), 409, 'conflict');
        $this->assertSame(200, $this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$spare], 'status' => 'archived'])->status);
    }

    public function testBulkStatusIsAllOrNothingAndStaysInsideTheKingdomAndTest(): void
    {
        $w = $this->w;
        $path = $this->base() . '/questions/status';
        foreach ([[$w->q1, $w->k2q1], [$w->q1, $w->qc], [$w->q1, 2147000000]] as $ids) {
            $r = $this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => $ids, 'status' => 'archived']);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains('body.qual_question_ids', array_column($this->json($r)['errors'], 'field'));
        }
        $this->assertSame(['active', 'active', 'active', 'active'], [$this->qstatus($w->q1), $this->qstatus($w->qc), $this->qstatus($w->k2q1), $this->qstatus($w->k2q2)]);
        // A caller of another kingdom cannot archive this kingdom's questions through their own path or this one.
        $this->assertProblem($this->send('PATCH', $path, $w->farMgr, ['qual_question_ids' => [$w->q1], 'status' => 'archived']), 403, 'forbidden');
        $this->assertProblem($this->send('PATCH', $this->base($w->k2) . '/questions/status', $w->farMgr, ['qual_question_ids' => [$w->q1], 'status' => 'archived']), 422, 'validation_failed');
        $this->assertProblem($this->send('PATCH', $path, $w->stranger, ['qual_question_ids' => [$w->q1], 'status' => 'archived']), 403, 'forbidden');
        $this->assertSame('active', $this->qstatus($w->q1));
    }

    public function testBulkStatusInputLimits(): void
    {
        $w = $this->w;
        $path = $this->base() . '/questions/status';
        $this->assertProblem($this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [], 'status' => 'archived']), 422, 'validation_failed');
        $this->assertProblem($this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => range(1, 201), 'status' => 'archived']), 422, 'validation_failed');
        $this->assertProblem($this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$w->q1, $w->q1], 'status' => 'archived']), 422, 'validation_failed');
        $this->assertProblem($this->send('PATCH', $path, $w->mgr, ['qual_question_ids' => [$w->q1], 'status' => 'deleted']), 422, 'validation_failed');
        $this->assertSame('active', $this->qstatus($w->q1));
    }

    // ---- imports ----------------------------------------------------------------------------------------------------

    public function testImportWritesTheGoodQuestionsAndRejectsTheBadOnesByPosition(): void
    {
        $w = $this->w;
        $t = $w->tag;
        $idem = ['Idempotency-Key' => 'w20-imp-' . bin2hex(random_bytes(8))];
        $body = ['questions' => [
            $this->q("{$t} Imp0"),
            $this->q("{$t} Imp1", [['answer_text' => 'x', 'is_correct' => false], ['answer_text' => 'y', 'is_correct' => false]]),
            $this->q("{$t} Imp2", [['answer_text' => 'a', 'is_correct' => true], ['answer_text' => 'b', 'is_correct' => true]], ['answer_mode' => 'multi']),
            $this->q("{$t} Imp3", [['answer_text' => 'a', 'is_correct' => true], ['answer_text' => 'b', 'is_correct' => true]]),
            $this->q("{$t} Imp4"),
        ]];
        try {
            $r = $this->send('POST', $this->base() . '/questions/imports', $w->mgr, $body, ['headers' => $idem]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'QualQuestionImportResult');
            $d = $this->json($r)['data'];
            $this->assertSame(3, $d['imported']);
            $this->assertSame([1, 3], array_column($d['rejected'], 'index'));
            $this->assertStringContainsString('correct', $d['rejected'][0]['message']);
            $st = $this->pdo->prepare('SELECT qual_question_id, answer_mode, created_by FROM ' . DB_PREFIX . 'qual_question WHERE kingdom_id = ? AND question_text LIKE ? ORDER BY qual_question_id');
            $st->execute([$w->k, "{$t} Imp%"]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $this->assertCount(3, $rows);
            $this->assertSame(['single', 'multi', 'single'], array_column($rows, 'answer_mode'));
            $this->assertSame([(string) $w->mgr], array_values(array_unique(array_map('strval', array_column($rows, 'created_by')))));
            foreach ($rows as $row) {
                $this->assertContains((int) $row['qual_question_id'], $w->members($w->draft), 'imported questions join the draft');
            }
            // A replay with the same key and body writes nothing more.
            $again = $this->send('POST', $this->base() . '/questions/imports', $w->mgr, $body, ['headers' => $idem]);
            $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
            $st->execute([$w->k, "{$t} Imp%"]);
            $this->assertCount(3, $st->fetchAll());
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem['Idempotency-Key'])]);
        }
    }

    public function testImportRequiresAnIdempotencyKey(): void
    {
        $w = $this->w;
        $before = $w->questionIds();
        $this->assertProblem($this->send('POST', $this->base() . '/questions/imports', $w->mgr, ['questions' => [$this->q("{$w->tag} NoKey")]]), 400, 'idempotency_key_required');
        $this->assertSame($before, $w->questionIds());
    }

    public function testImportInputLimitsAndTypes(): void
    {
        $w = $this->w;
        $h = ['headers' => ['Idempotency-Key' => 'w20-lim-' . bin2hex(random_bytes(8))]];
        $before = $w->questionIds();
        $path = $this->base() . '/questions/imports';
        $this->assertProblem($this->send('POST', $path, $w->mgr, ['questions' => []], $h), 422, 'validation_failed');
        $many = array_map(fn (int $i): array => $this->q("{$w->tag} M$i"), range(1, 201));
        $this->assertProblem($this->send('POST', $path, $w->mgr, ['questions' => $many], $h), 422, 'validation_failed');
        // A non-string answer text is refused by the schema, before the domain (where it would raise a TypeError).
        $bad = ['questions' => [['question_text' => 'T', 'answers' => [['answer_text' => 5, 'is_correct' => true], ['answer_text' => 'b', 'is_correct' => false]]]]];
        $this->assertProblem($this->send('POST', $path, $w->mgr, $bad, $h), 422, 'validation_failed');
        $bad2 = ['questions' => [['question_text' => ['x'], 'answers' => []]]];
        $this->assertProblem($this->send('POST', $path, $w->mgr, $bad2, $h), 422, 'validation_failed');
        $this->assertSame($before, $w->questionIds());
        // Exactly 200 is accepted.
        $max = array_map(fn (int $i): array => $this->q("{$w->tag} Max$i"), range(1, 200));
        $r = $this->send('POST', $path, $w->mgr, ['questions' => $max], ['headers' => ['Idempotency-Key' => 'w20-max-' . bin2hex(random_bytes(8))]]);
        $this->assertSame(200, $r->status, substr((string) $r->body, 0, 300));
        $this->assertSame(200, $this->json($r)['data']['imported']);
    }

    public function testImportRefusesForeignVersionsAndOutsidersAndWritesNothing(): void
    {
        $w = $this->w;
        $path = $this->base() . '/questions/imports';
        $before = $w->questionIds();
        $h = static fn (): array => ['headers' => ['Idempotency-Key' => 'w20-imp-' . bin2hex(random_bytes(8))]];
        $body = ['questions' => [$this->q("{$w->tag} Foreign")]];
        $r = $this->send('POST', $path, $w->mgr, $body + ['qual_set_id' => $w->k2live], $h());
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.qual_set_id', array_column($this->json($r)['errors'], 'field'));
        $retired = $w->set($w->k, 'reeve', "Old {$w->tag}", 'retired', 'RV0', []);
        $this->assertProblem($this->send('POST', $path, $w->mgr, $body + ['qual_set_id' => $retired], $h()), 409, 'conflict');
        $this->assertProblem($this->send('POST', $path, $w->stranger, $body, $h()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', $path, $w->farMgr, $body, $h()), 403, 'forbidden');
        $this->assertSame($before, $w->questionIds());
        $this->assertSame([$w->k2q1], $w->members($w->k2live));
    }

    // ---- stats reset ------------------------------------------------------------------------------------------------

    public function testStatsResetNeedsConfirmAndClearsTheCounters(): void
    {
        $w = $this->w;
        $this->fx->insert('qual_question_stat', ['qual_question_id' => $w->q1, 'times_answered' => 10, 'times_correct' => 7]);
        $path = "/v2/qual-questions/{$w->q1}/stats-resets";
        $this->assertProblem($this->send('POST', $path, $w->mgr), 422, 'validation_failed');
        $this->assertProblem($this->send('POST', $path, $w->mgr, null, ['query' => ['confirm' => 'false']]), 422, 'validation_failed');
        $this->assertSame(['times_answered' => 10, 'times_correct' => 7], $this->stats($w->q1));
        $r = $this->send('POST', $path, $w->mgr, null, ['query' => ['confirm' => 'true']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualQuestionStatsReset');
        $this->assertSame(['qual_question_id' => $w->q1, 'times_answered' => 0, 'times_correct' => 0], $this->json($r)['data']);
        $this->assertSame(['times_answered' => 0, 'times_correct' => 0], $this->stats($w->q1));
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit, 'the reset is audited');
        $this->assertSame((string) $w->mgr, (string) $audit[0]['actor_mundane_id']);
    }

    public function testStatsResetRefusesOutsidersWith404AndChangesNothing(): void
    {
        $w = $this->w;
        $this->fx->insert('qual_question_stat', ['qual_question_id' => $w->k2q1, 'times_answered' => 4, 'times_correct' => 3]);
        $this->fx->insert('qual_question_stat', ['qual_question_id' => $w->q1, 'times_answered' => 10, 'times_correct' => 7]);
        $confirm = ['query' => ['confirm' => 'true']];
        foreach ([$w->mgr, $w->stranger, $w->editor] as $actor) {
            $this->assertProblem($this->send('POST', "/v2/qual-questions/{$w->k2q1}/stats-resets", $actor, null, $confirm), 404, 'not_found');
        }
        $this->assertProblem($this->send('POST', "/v2/qual-questions/{$w->q1}/stats-resets", $w->farMgr, null, $confirm), 404, 'not_found');
        $this->assertProblem($this->send('POST', '/v2/qual-questions/2147000000/stats-resets', $w->mgr, null, $confirm), 404, 'not_found');
        $this->assertSame(['times_answered' => 4, 'times_correct' => 3], $this->stats($w->k2q1));
        $this->assertSame(['times_answered' => 10, 'times_correct' => 7], $this->stats($w->q1));
    }

    private function stats(int $id): array
    {
        $r = $this->pdo->query('SELECT times_answered, times_correct FROM ' . DB_PREFIX . "qual_question_stat WHERE qual_question_id = $id")->fetch(PDO::FETCH_ASSOC);
        return $r ? array_map('intval', $r) : ['times_answered' => 0, 'times_correct' => 0];
    }

    // ---- library copy -----------------------------------------------------------------------------------------------

    private function copyPath(int $qid, ?int $kingdom = null, string $type = 'reeve'): string
    {
        return $this->base($kingdom, $type) . "/library/$qid/copies";
    }

    public function testCopyBringsALibraryQuestionIntoTheKingdomWithItsMode(): void
    {
        $w = $this->w;
        $this->share($w->k, 1);
        $r = $this->send('POST', $this->copyPath($w->k2q1), $w->mgr);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualQuestionWithKey');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/qual-questions/{$d['qual_question_id']}", $this->header($r, 'Location'));
        $this->assertSame($w->k, $d['kingdom_id']);
        $this->assertSame('multi', $d['answer_mode'], 'the copy drops the mode in the domain; the wrapper restores it');
        $this->assertSame("K2Q1 {$w->tag}", $d['question_text']);
        $this->assertSame([true, true, false], array_column($d['answers'], 'is_correct'));
        $row = $w->questionRow($d['qual_question_id']);
        $this->assertSame((string) $w->k2q1, (string) $row['source_question_id']);
        $this->assertSame((string) $w->mgr, (string) $row['created_by']);
        $this->assertContains($d['qual_question_id'], $w->members($w->draft));
        // The source is untouched, and the library now hides it from this kingdom.
        $this->assertSame([$w->k2q1], $w->members($w->k2live));
        $lib = $this->json($this->send('GET', $this->base() . '/library', $w->mgr))['data'];
        $this->assertNotContains($w->k2q1, array_column($lib, 'qual_question_id'));
        // Copying it again is refused.
        $this->assertProblem($this->send('POST', $this->copyPath($w->k2q1), $w->mgr), 409, 'conflict');
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'qual_question WHERE kingdom_id = ? AND source_question_id = ?');
        $st->execute([$w->k, $w->k2q1]);
        $this->assertSame(1, (int) $st->fetchColumn());
    }

    public function testCopyTakesOnlyWhatTheLibraryOffers(): void
    {
        $w = $this->w;
        $this->share($w->k, 1);
        $before = $w->questionIds($w->k);
        // A draft-only question of a sharing kingdom, an archived one, a corpora one, and an unknown id: one answer for all.
        $archived = $w->question($w->k2, 'reeve', "K2ARCH {$w->tag}", 'single', 'archived', ["K2ARCHKEY {$w->tag}" => true, 'w' => false]);
        $w->set($w->k2, 'reeve', "K2 older {$w->tag}", 'retired', 'old', [$archived]);
        $corpora = $w->question($w->k2, 'corpora', "K2CORP {$w->tag}", 'single', 'active', ["K2CORPKEY {$w->tag}" => true, 'w' => false]);
        foreach ([$w->k2q2, $archived, $corpora, 2147000000] as $id) {
            $r = $this->send('POST', $this->copyPath($id), $w->mgr);
            $this->assertProblem($r, 404, 'not_found');
            $this->assertNoKeyLeak($r);
        }
        // A question of a kingdom that does not share is not offered either.
        $this->share($w->k2, 0);
        $r = $this->send('POST', $this->copyPath($w->k2q1), $w->mgr);
        $this->assertProblem($r, 404, 'not_found');
        $this->assertNoKeyLeak($r);
        $this->assertSame($before, $w->questionIds($w->k));
    }

    public function testCopyRulesOutOwnQuestionsTheCorporaTestAndAnUnopenedKingdom(): void
    {
        $w = $this->w;
        $before = $w->questionIds();
        // Not opted in: 403 (the kingdom must share to take from the library, as the listing requires).
        $r = $this->send('POST', $this->copyPath($w->k2q1), $w->mgr);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertNoKeyLeak($r);
        $this->share($w->k, 1);
        $this->assertProblem($this->send('POST', $this->copyPath($w->q1), $w->mgr), 409, 'conflict');
        $this->assertProblem($this->send('POST', $this->copyPath($w->k2q1, $w->k, 'corpora'), $w->mgr), 404, 'not_found');
        $this->assertSame($before, $w->questionIds());
    }

    public function testCopyRefusesOutsidersAndAnInvalidVersion(): void
    {
        $w = $this->w;
        $this->share($w->k, 1);
        $before = $w->questionIds();
        $this->assertProblem($this->send('POST', $this->copyPath($w->k2q1), $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->send('POST', $this->copyPath($w->k2q1), $w->farMgr), 403, 'forbidden');
        $r = $this->send('POST', $this->copyPath($w->k2q1), $w->mgr, ['qual_set_id' => $w->k2draft]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.qual_set_id', array_column($this->json($r)['errors'], 'field'));
        $this->assertSame($before, $w->questionIds());
        $ok = $this->send('POST', $this->copyPath($w->k2q1), $w->mgr, ['qual_set_id' => $w->live]);
        $this->assertSame(201, $ok->status, (string) $ok->body);
        $this->assertContains($this->json($ok)['data']['qual_question_id'], $w->members($w->live));
    }

    public function testAnActingKeyDuplicatesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['qualtests:manage'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->mgr];
        $r = $this->call('POST', "/v2/qual-questions/{$w->q1}/duplicate", ['key' => $key]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->json($r)['data']['qual_question_id'];
        $this->assertSame((string) $w->mgr, (string) $w->questionRow($id)['created_by']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame((string) $w->mgr, (string) $audit[0]['actor_mundane_id']);
        $far = ['key_type' => 'secret', 'scopes' => ['qualtests:manage'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farMgr];
        $this->assertProblem($this->call('POST', "/v2/qual-questions/{$w->q1}/duplicate", ['key' => $far]), 404, 'not_found');
        $this->assertProblem($this->call('PATCH', $this->base() . '/questions/status', ['key' => $far, 'body' => ['qual_question_ids' => [$w->q1], 'status' => 'archived']]), 403, 'forbidden');
        $this->assertSame('active', $this->qstatus($w->q1));
    }
}
