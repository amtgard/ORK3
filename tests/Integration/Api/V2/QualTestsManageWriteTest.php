<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W20QualWriteFixture.php';

/**
 * W-20 (qualification test management writes). Run `php tools/api-spec/build.php` first: assertBoundary reads the built spec.
 *
 * World: W20QualWriteFixture (two kingdoms, a manager, a kingdom editor, a stranger, a far manager, questions and versions
 * in both). Every count is scoped to the fixture's two kingdom ids or to its question and version ids.
 */
final class QualTestsManageWriteTest extends ApiTestCase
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
        return $this->call($method, $path, ($more['key'] ?? ['key' => self::KEY]) + ($body !== null ? ['body' => $body] : []) + ($actor !== null ? ['actor' => $actor] : []) + array_diff_key($more, ['key' => 1]));
    }

    private function configBody(array $over = []): array
    {
        return $over + ['question_count' => 1, 'pass_percent' => 75, 'valid_days' => 90]; // the live version holds 2 active (CL-P3C round 2 guard)
    }

    private function configRow(int $kingdom, string $type = 'reeve'): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'qual_config WHERE kingdom_id = ? AND test_type = ?');
        $st->execute([$kingdom, $type]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function managerIds(int $kingdom): array
    {
        $st = $this->pdo->prepare('SELECT mundane_id FROM ' . DB_PREFIX . 'qual_manager WHERE kingdom_id = ? ORDER BY mundane_id');
        $st->execute([$kingdom]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function questionBody(array $over = []): array
    {
        return $over + [
            'question_text' => "{$this->w->tag} Who measures first?",
            'answers' => [['answer_text' => "{$this->w->tag} A Reeve", 'is_correct' => true], ['answer_text' => "{$this->w->tag} A bystander", 'is_correct' => false], ['answer_text' => "{$this->w->tag} Nobody", 'is_correct' => false]],
        ];
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $this->assertBoundary('setKingdomQualTestConfig', ['kingdom_id' => $w->k, 'type' => 'reeve'], $this->configBody());
        $this->assertBoundary('setKingdomQualTestManager', ['kingdom_id' => $w->k, 'type' => 'reeve', 'player_id' => $w->target]);
        $this->assertBoundary('deleteKingdomQualTestManager', ['kingdom_id' => $w->k, 'type' => 'reeve', 'player_id' => $w->target]);
        $this->assertBoundary('createKingdomQualTestQuestion', ['kingdom_id' => $w->k, 'type' => 'reeve'], $this->questionBody());
        $this->assertBoundary('updateQualQuestion', ['qual_question_id' => $w->q1], ['question_text' => 'x']);
    }

    // ---- config -----------------------------------------------------------------------------------------------------

    public function testManagerSavesTheSettingsAndTheBodyIsTheReadBack(): void
    {
        $w = $this->w;
        $body = $this->configBody(['valid_until' => '2031-06-30', 'max_retakes' => 2, 'share_questions' => true, 'instructions' => '  Open book.  ', 'show_correct_on_incorrect' => true]);
        $r = $this->send('PUT', $this->base() . '/config', $w->mgr, $body);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualTestConfiguration');
        $d = $this->json($r)['data'];
        $this->assertSame(1, $d['question_count']);
        $this->assertSame(75, $d['pass_percent']);
        $this->assertSame('2031-06-30', $d['valid_until']);
        $this->assertSame(365, $d['valid_days'], 'valid_days is ignored (and stored as 365) while valid_until is set');
        $this->assertSame(2, $d['max_retakes']);
        $this->assertTrue($d['share_questions']);
        $this->assertSame('Open book.', $d['instructions']);
        $this->assertTrue($d['show_correct_on_incorrect']);
        $this->assertSame("RV{$w->tag}", $d['rules_version'], 'the rules edition is the version\'s: saving the settings keeps it');
        $this->assertSame($d, $this->json($this->send('GET', $this->base() . '/config', $w->mgr))['data'], 'the same body as the GET');
        $row = $this->configRow($w->k);
        $this->assertSame('1', (string) $row['question_count']);
        $this->assertSame("RV{$w->tag}", $row['rules_version']);
    }

    public function testOmittedOptionalSettingsTakeTheirDefaults(): void
    {
        $w = $this->w;
        $d = $this->json($this->send('PUT', $this->base() . '/config', $w->mgr, $this->configBody()))['data'];
        $this->assertSame(0, $d['max_retakes']);
        $this->assertFalse($d['share_questions']);
        $this->assertNull($d['instructions']);
        $this->assertNull($d['valid_until']);
        $this->assertFalse($d['show_correct_on_incorrect']);
        $this->assertSame(90, $d['valid_days']);
    }

    public function testAKingdomEditorSavesAndAFirstSaveCreatesTheRow(): void
    {
        $w = $this->w;
        $this->assertNull($this->configRow($w->k, 'corpora'));
        $r = $this->send('PUT', $this->base($w->k, 'corpora') . '/config', $w->editor, $this->configBody());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertTrue($this->json($r)['data']['configured']);
        $this->assertSame('75', (string) $this->configRow($w->k, 'corpora')['pass_percent']);
    }

    public function testSharingOnTheCorporaTestIsRefused(): void
    {
        $w = $this->w;
        $r = $this->send('PUT', $this->base($w->k, 'corpora') . '/config', $w->mgr, $this->configBody(['share_questions' => true]));
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.share_questions', array_column($this->json($r)['errors'], 'field'));
        $this->assertNull($this->configRow($w->k, 'corpora'));
    }

    public function testConfigValuesAreRangeChecked(): void
    {
        $w = $this->w;
        foreach ([['question_count' => 0], ['pass_percent' => 101], ['pass_percent' => 0], ['valid_days' => 0], ['max_retakes' => -1], ['valid_until' => '2031-13-45']] as $bad) {
            $this->assertProblem($this->send('PUT', $this->base() . '/config', $w->mgr, $this->configBody($bad)), 422, 'validation_failed');
        }
        $this->assertProblem($this->send('PUT', $this->base() . '/config', $w->mgr, ['pass_percent' => 70]), 422, 'validation_failed');
        $this->assertProblem($this->send('PUT', $this->base($w->k, 'bogus') . '/config', $w->mgr, $this->configBody()), 422, 'validation_failed');
        $this->assertSame('2', (string) $this->configRow($w->k)['question_count'], 'nothing changed');
    }

    /** CL-P3C round 2: the number drawn is never raised above the live version's active questions; a test with no live version may. */
    public function testTheDrawIsNeverRaisedAboveTheLiveVersionsActiveQuestions(): void
    {
        $w = $this->w;
        // Live: q1 and q2 active, the test draws 2.
        $r = $this->send('PUT', $this->base() . '/config', $w->mgr, $this->configBody(['question_count' => 3]));
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('2 active', (string) $r->body, 'the reason reaches the client');
        $this->assertSame('2', (string) $this->configRow($w->k)['question_count'], 'nothing changed');
        // Up to the live count, and any lowering, is fine; re-saving a count a short test already has is not a raise.
        $this->assertSame(200, $this->send('PUT', $this->base() . '/config', $w->mgr, $this->configBody(['question_count' => 2]))->status);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'qual_config SET question_count = 5 WHERE kingdom_id = ? AND test_type = ?')->execute([$w->k, 'reeve']);
        $this->assertSame(200, $this->send('PUT', $this->base() . '/config', $w->mgr, $this->configBody(['question_count' => 5]))->status);
        $this->assertSame(200, $this->send('PUT', $this->base() . '/config', $w->mgr, $this->configBody(['question_count' => 2]))->status);
        // The corpora test has no live version yet: its draw may be set to anything.
        $this->assertSame(200, $this->send('PUT', $this->base($w->k, 'corpora') . '/config', $w->mgr, $this->configBody(['question_count' => 40]))->status);
        $this->assertSame('40', (string) $this->configRow($w->k, 'corpora')['question_count']);
    }

    public function testConfigRefusesAStrangerAndAnotherKingdomsManagerAndChangesNothing(): void
    {
        $w = $this->w;
        $this->assertProblem($this->send('PUT', $this->base() . '/config', $w->stranger, $this->configBody()), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', $this->base() . '/config', $w->farMgr, $this->configBody()), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', $this->base(2147000000) . '/config', $w->mgr, $this->configBody()), 404, 'not_found');
        $row = $this->configRow($w->k);
        $this->assertSame('2', (string) $row['question_count']);
        $this->assertSame('80', (string) $row['pass_percent']);
    }

    // ---- managers ---------------------------------------------------------------------------------------------------

    public function testManagerNamesAndRemovesAManager(): void
    {
        $w = $this->w;
        $path = $this->base() . "/managers/{$w->target}";
        $r = $this->send('PUT', $path, $w->mgr);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualManager');
        $d = $this->json($r)['data'];
        $this->assertSame($w->target, $d['player_id']);
        $this->assertSame("{$w->tag} Target", $d['persona']);
        $this->assertSame([$w->mgr, $w->target], $this->managerIds($w->k));
        $listed = array_column($this->json($this->send('GET', $this->base() . '/managers', $w->mgr))['data'], 'player_id');
        $this->assertContains($w->target, $listed);
        // The manager can now manage: the new manager saves the settings.
        $this->assertSame(200, $this->send('PUT', $this->base() . '/config', $w->target, $this->configBody())->status);
        // Naming twice is a no-op with the same row.
        $again = $this->send('PUT', $path, $w->mgr);
        $this->assertSame(200, $again->status);
        $this->assertSame($d['qual_manager_id'], $this->json($again)['data']['qual_manager_id']);
        $this->assertSame([$w->mgr, $w->target], $this->managerIds($w->k));

        $this->assertSame(204, $this->send('DELETE', $path, $w->mgr)->status);
        $this->assertSame([$w->mgr], $this->managerIds($w->k));
        $this->assertProblem($this->send('DELETE', $path, $w->mgr), 404, 'not_found');
        $this->assertProblem($this->send('PUT', $this->base() . '/config', $w->target, $this->configBody()), 403, 'forbidden');
    }

    public function testManagerRoutesRefuseALegendAndAnUnknownPlayer(): void
    {
        $w = $this->w;
        $this->assertProblem($this->send('PUT', $this->base() . "/managers/{$w->legend}", $w->mgr), 422, 'validation_failed');
        $this->assertProblem($this->send('PUT', $this->base() . '/managers/2147000000', $w->mgr), 404, 'not_found');
        $this->assertSame([$w->mgr], $this->managerIds($w->k));
    }

    public function testManagerRoutesRefuseOutsidersAndLeaveTheListAlone(): void
    {
        $w = $this->w;
        $path = $this->base() . "/managers/{$w->target}";
        $this->assertProblem($this->send('PUT', $path, $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', $path, $w->farMgr), 403, 'forbidden');
        $this->assertSame([$w->mgr], $this->managerIds($w->k));
        $own = $this->base() . "/managers/{$w->mgr}";
        $this->assertProblem($this->send('DELETE', $own, $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->send('DELETE', $own, $w->farMgr), 403, 'forbidden');
        $this->assertSame([$w->mgr], $this->managerIds($w->k));
        // A far manager's own list is untouched by any of it.
        $this->assertSame([$w->farMgr], $this->managerIds($w->k2));
    }

    public function testAKingdomManagerListIsNotReachedThroughAnotherKingdomsPath(): void
    {
        $w = $this->w;
        // The far manager removes "themselves" through THIS kingdom's path: refused, and their own row stays.
        $this->assertProblem($this->send('DELETE', $this->base() . "/managers/{$w->farMgr}", $w->farMgr), 403, 'forbidden');
        $this->assertSame([$w->farMgr], $this->managerIds($w->k2));
        // The manager of K cannot remove the far manager through K's path either: that player is not on K's list.
        $this->assertProblem($this->send('DELETE', $this->base() . "/managers/{$w->farMgr}", $w->mgr), 404, 'not_found');
        $this->assertSame([$w->farMgr], $this->managerIds($w->k2));
    }

    // ---- POST question ----------------------------------------------------------------------------------------------

    public function testManagerWritesAQuestionIntoTheWorkingVersionAndSeesTheKey(): void
    {
        $w = $this->w;
        $r = $this->send('POST', $this->base() . '/questions', $w->mgr, $this->questionBody());
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualQuestionWithKey');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/qual-questions/{$d['qual_question_id']}", $this->header($r, 'Location'));
        $this->assertSame($w->k, $d['kingdom_id']);
        $this->assertSame('reeve', $d['test_type']);
        $this->assertSame('single', $d['answer_mode']);
        $this->assertSame('active', $d['status']);
        $this->assertSame([true, false, false], array_column($d['answers'], 'is_correct'));
        $row = $w->questionRow($d['qual_question_id']);
        $this->assertSame((string) $w->mgr, (string) $row['created_by'], 'the author is the actor');
        $this->assertSame([$w->q1, $d['qual_question_id']], $w->members($w->draft), 'it joins the draft, the version being built');
        $this->assertNotContains($d['qual_question_id'], $w->members($w->live));
        $this->assertSame($d, $this->json($this->send('GET', "/v2/qual-questions/{$d['qual_question_id']}", $w->mgr))['data'], 'the same body as the GET');
    }

    public function testQuestionJoinsTheChosenVersionAndTheLiveOneWhenThereIsNoDraft(): void
    {
        $w = $this->w;
        $r = $this->send('POST', $this->base() . '/questions', $w->mgr, $this->questionBody(['qual_set_id' => $w->live, 'answer_mode' => 'multi', 'answers' => [['answer_text' => "{$w->tag} M1", 'is_correct' => true], ['answer_text' => "{$w->tag} M2", 'is_correct' => true]]]));
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->json($r)['data']['qual_question_id'];
        $this->assertContains($id, $w->members($w->live));
        $this->assertNotContains($id, $w->members($w->draft));
        $this->assertSame('multi', $w->questionRow($id)['answer_mode']);
        // No draft any more: the working version is the live one.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "qual_set_question WHERE qual_question_set_id = {$w->draft}");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "qual_question_set WHERE qual_question_set_id = {$w->draft}");
        $id2 = $this->json($this->send('POST', $this->base() . '/questions', $w->mgr, $this->questionBody(['question_text' => "{$w->tag} Second"])))['data']['qual_question_id'];
        $this->assertContains($id2, $w->members($w->live));
    }

    public function testQuestionIsValidatedBeforeTheDomainSeesIt(): void
    {
        $w = $this->w;
        $before = $w->questionIds($w->k);
        $a = static fn (string $t, bool $c): array => ['answer_text' => $t, 'is_correct' => $c];
        $cases = [
            'no correct answer' => [$this->questionBody(['answers' => [$a('A', false), $a('B', false)]]), 'body.answers'],
            'two correct in single mode' => [$this->questionBody(['answers' => [$a('A', true), $a('B', true)]]), 'body.answers'],
            'same text twice' => [$this->questionBody(['answers' => [$a('A', true), $a('a ', false)]]), 'body.answers'],
            'one answer' => [$this->questionBody(['answers' => [$a('A', true)]]), 'body.answers'],
            'blank text' => [$this->questionBody(['question_text' => '   ']), 'body.question_text'],
            'unknown mode' => [$this->questionBody(['answer_mode' => 'either']), 'body.answer_mode'],
        ];
        foreach ($cases as $name => [$body, $field]) {
            $r = $this->send('POST', $this->base() . '/questions', $w->mgr, $body);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'], 'field'), $name);
        }
        $this->assertSame($before, $w->questionIds($w->k), 'nothing was written');
    }

    public function testQuestionRefusesAVersionOfAnotherKingdomOrTestAndARetiredOne(): void
    {
        $w = $this->w;
        $before = $w->questionIds();
        foreach ([$w->k2live, 2147000000] as $set) {
            $r = $this->send('POST', $this->base() . '/questions', $w->mgr, $this->questionBody(['qual_set_id' => $set]));
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains('body.qual_set_id', array_column($this->json($r)['errors'], 'field'));
        }
        // A corpora question cannot join a reeve version.
        $this->assertProblem($this->send('POST', $this->base($w->k, 'corpora') . '/questions', $w->mgr, $this->questionBody(['qual_set_id' => $w->live])), 422, 'validation_failed');
        $retired = $w->set($w->k, 'reeve', "Old {$w->tag}", 'retired', 'RV0', []);
        $this->assertProblem($this->send('POST', $this->base() . '/questions', $w->mgr, $this->questionBody(['qual_set_id' => $retired])), 409, 'conflict');
        $this->assertSame($before, $w->questionIds());
        $this->assertSame([], $w->members($w->k2live) === [$w->k2q1] ? [] : ['k2 version changed']);
    }

    public function testQuestionCreateRefusesOutsidersAndWritesNothing(): void
    {
        $w = $this->w;
        $before = $w->questionIds();
        $this->assertProblem($this->send('POST', $this->base() . '/questions', $w->stranger, $this->questionBody()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', $this->base() . '/questions', $w->farMgr, $this->questionBody()), 403, 'forbidden');
        $this->assertProblem($this->send('POST', $this->base(2147000000) . '/questions', $w->mgr, $this->questionBody()), 404, 'not_found');
        $this->assertSame($before, $w->questionIds());
    }

    public function testQuestionCreateIdempotencyIsOptionalAndAReplayWritesOne(): void
    {
        $w = $this->w;
        $this->assertSame(201, $this->send('POST', $this->base() . '/questions', $w->mgr, $this->questionBody(['question_text' => "{$w->tag} NoKey"]))->status);
        $idem = 'w20-q-' . bin2hex(random_bytes(8));
        $text = "{$w->tag} Replay";
        $headers = ['headers' => ['Idempotency-Key' => $idem]];
        try {
            $first = $this->send('POST', $this->base() . '/questions', $w->mgr, $this->questionBody(['question_text' => $text]), $headers);
            $second = $this->send('POST', $this->base() . '/questions', $w->mgr, $this->questionBody(['question_text' => $text]), $headers);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
            $this->assertSame($this->json($first)['data']['qual_question_id'], $this->json($second)['data']['qual_question_id']);
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'qual_question WHERE kingdom_id = ? AND question_text = ?');
            $st->execute([$w->k, $text]);
            $this->assertSame(1, (int) $st->fetchColumn());
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    // ---- PATCH question ---------------------------------------------------------------------------------------------

    public function testPatchingTheTextKeepsTheAnswerRowsAndTheirIds(): void
    {
        $w = $this->w;
        $before = $w->answers($w->q1);
        $r = $this->send('PATCH', "/v2/qual-questions/{$w->q1}", $w->mgr, ['question_text' => "{$w->tag} Reworded"]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualQuestionWithKey');
        $d = $this->json($r)['data'];
        $this->assertSame("{$w->tag} Reworded", $d['question_text']);
        $this->assertSame('single', $d['answer_mode']);
        $this->assertSame($before, $w->answers($w->q1), 'the option rows (and their ids) are untouched');
        $this->assertSame($d, $this->json($this->send('GET', "/v2/qual-questions/{$w->q1}", $w->mgr))['data']);
        // Membership and kingdom are unchanged.
        $this->assertSame([$w->q1, $w->q2], $w->members($w->live));
    }

    public function testPatchingTheAnswersReplacesTheListAndTheModeIsRechecked(): void
    {
        $w = $this->w;
        $a = static fn (string $t, bool $c): array => ['answer_text' => $t, 'is_correct' => $c];
        $r = $this->send('PATCH', "/v2/qual-questions/{$w->q1}", $w->mgr, ['answers' => [$a("{$w->tag} N1", false), $a("{$w->tag} N2", true)]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(["{$w->tag} N1", "{$w->tag} N2"], array_column($this->json($r)['data']['answers'], 'answer_text'));
        $this->assertCount(2, $w->answers($w->q1));
        // Switching a multi question to single while it keeps two correct answers is refused and changes nothing.
        $before = $w->answers($w->q2);
        $bad = $this->send('PATCH', "/v2/qual-questions/{$w->q2}", $w->mgr, ['answer_mode' => 'single']);
        $this->assertProblem($bad, 422, 'validation_failed');
        $this->assertContains('body.answers', array_column($this->json($bad)['errors'], 'field'));
        $this->assertSame('multi', $w->questionRow($w->q2)['answer_mode']);
        $this->assertSame($before, $w->answers($w->q2));
        // Answers and mode together are fine.
        $ok = $this->send('PATCH', "/v2/qual-questions/{$w->q2}", $w->mgr, ['answer_mode' => 'single', 'answers' => [$a("{$w->tag} S1", true), $a("{$w->tag} S2", false)]]);
        $this->assertSame(200, $ok->status, (string) $ok->body);
        $this->assertSame('single', $w->questionRow($w->q2)['answer_mode']);
    }

    public function testPatchCannotReachTheFieldsADedicatedRouteGuards(): void
    {
        $w = $this->w;
        foreach (['status' => 'archived', 'kingdom_id' => $w->k2, 'test_type' => 'corpora', 'qual_set_id' => $w->draft, 'created_by' => $w->mgr, 'source_question_id' => 5] as $field => $value) {
            $r = $this->send('PATCH', "/v2/qual-questions/{$w->q1}", $w->mgr, [$field => $value]);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains("body.$field", array_column($this->json($r)['errors'], 'field'));
        }
        $row = $w->questionRow($w->q1);
        $this->assertSame('active', $row['status']);
        $this->assertSame((string) $w->k, (string) $row['kingdom_id']);
        $this->assertProblem($this->send('PATCH', "/v2/qual-questions/{$w->q1}", $w->mgr, []), 422, 'validation_failed');
    }

    public function testPatchOfAnotherKingdomsQuestionIs404AndChangesNothing(): void
    {
        $w = $this->w;
        $text = (string) $w->questionRow($w->k2q1)['question_text'];
        $answers = $w->answers($w->k2q1);
        foreach ([$w->mgr, $w->stranger, $w->editor] as $actor) {
            $this->assertProblem($this->send('PATCH', "/v2/qual-questions/{$w->k2q1}", $actor, ['question_text' => 'hijack']), 404, 'not_found');
        }
        $this->assertProblem($this->send('PATCH', '/v2/qual-questions/2147000000', $w->mgr, ['question_text' => 'x']), 404, 'not_found');
        $this->assertSame($text, $w->questionRow($w->k2q1)['question_text']);
        $this->assertSame($answers, $w->answers($w->k2q1));
        // The 404 is the same body for a question that exists and one that does not: no existence oracle.
        $this->assertSame(404, $this->send('PATCH', "/v2/qual-questions/{$w->q1}", $w->farMgr, ['question_text' => 'x'])->status);
        $this->assertNotSame('x', $w->questionRow($w->q1)['question_text']);
    }

    // ---- keys -------------------------------------------------------------------------------------------------------

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['qualtests:manage'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->mgr];
        $r = $this->call('POST', $this->base() . '/questions', ['key' => $key, 'body' => $this->questionBody()]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->json($r)['data']['qual_question_id'];
        $this->assertSame((string) $w->mgr, (string) $w->questionRow($id)['created_by']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->mgr, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createKingdomQualTestQuestion', $audit[0]['operation']);
        // The same key edits as the owner; the far owner is refused, and 404 for the question of another kingdom.
        $this->assertSame(200, $this->call('PATCH', "/v2/qual-questions/$id", ['key' => $key, 'body' => ['question_text' => "{$w->tag} Acting"]])->status);
        $far = ['key_type' => 'secret', 'scopes' => ['qualtests:manage'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farMgr];
        $this->assertProblem($this->call('PATCH', "/v2/qual-questions/$id", ['key' => $far, 'body' => ['question_text' => 'no']]), 404, 'not_found');
        $this->assertProblem($this->call('PUT', $this->base() . '/config', ['key' => $far, 'body' => $this->configBody()]), 403, 'forbidden');
        // And it writes the settings and names a manager as the owner.
        $this->assertSame(200, $this->call('PUT', $this->base() . '/config', ['key' => $key, 'body' => $this->configBody()])->status);
        $this->assertSame(200, $this->call('PUT', $this->base() . "/managers/{$w->target}", ['key' => $key])->status);
        $this->assertContains($w->target, $this->managerIds($w->k));
    }
}
