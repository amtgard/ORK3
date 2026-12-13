<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W20QualWriteFixture.php';

/**
 * W-20.3 and W-20.4 (test versions: create, edit, discard, membership, publish; the retake and report clears live in
 * QualTestsResetsWriteTest). Run `php tools/api-spec/build.php` first. The world is W20QualWriteFixture; counts are scoped
 * to its kingdoms or its own version and question ids.
 */
final class QualSetsWriteTest extends ApiTestCase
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

    /** @return array<string,mixed>|null */
    private function setRow(int $id): ?array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "qual_question_set WHERE qual_question_set_id = $id")->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function dropDraft(): void
    {
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "qual_set_question WHERE qual_question_set_id = {$this->w->draft}");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "qual_question_set WHERE qual_question_set_id = {$this->w->draft}");
    }

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $this->assertBoundary('createKingdomQualTestSet', ['kingdom_id' => $w->k, 'type' => 'reeve'], ['name' => 'x']);
        $this->assertBoundary('updateQualSet', ['qual_set_id' => $w->draft], ['name' => 'x']);
        $this->assertBoundary('deleteQualSet', ['qual_set_id' => $w->draft]);
        $this->assertBoundary('setQualSetQuestion', ['qual_set_id' => $w->draft, 'qual_question_id' => $w->q2]);
        $this->assertBoundary('deleteQualSetQuestion', ['qual_set_id' => $w->draft, 'qual_question_id' => $w->q1]);
        $this->assertBoundary('publishQualSet', ['qual_set_id' => $w->draft]);
    }

    // ---- create -----------------------------------------------------------------------------------------------------

    public function testStartingTheNextVersionClonesTheLiveQuestionsIntoANewDraft(): void
    {
        $w = $this->w;
        $this->dropDraft();
        $r = $this->send('POST', $this->base() . '/sets', $w->mgr, ['name' => "{$w->tag} Next", 'rules_version' => 'RoP 9']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualSet');
        $d = $this->json($r)['data'];
        // CL-P3C: the Location is the version list (a single version has no GET), and it lists the new draft.
        $this->assertSame("/api/v2/kingdoms/{$w->k}/qual-tests/reeve/sets", $this->header($r, 'Location'));
        $listed = $this->json($this->send('GET', "/v2/kingdoms/{$w->k}/qual-tests/reeve/sets", $w->mgr))['data'] ?? [];
        $this->assertContains($d['qual_set_id'], array_column($listed, 'qual_set_id'));
        $this->assertSame("{$w->tag} Next", $d['name']);
        $this->assertSame('RoP 9', $d['rules_version']);
        $this->assertSame('draft', $d['status']);
        $this->assertSame(2, $d['member_count'], 'it starts as a copy of the live version');
        $this->assertSame([$w->q1, $w->q2], $w->members($d['qual_set_id']));
        $this->assertSame((string) $w->mgr, (string) $this->setRow($d['qual_set_id'])['created_by']);
        $list = $this->json($this->send('GET', $this->base() . '/sets', $w->mgr))['data'];
        $this->assertContains($d, $list, 'the same body as the list entry');
        // The live version is untouched.
        $this->assertSame('published', $this->setRow($w->live)['status']);
        $this->assertSame([$w->q1, $w->q2], $w->members($w->live));
    }

    public function testANameDefaultsToTheNextNumber(): void
    {
        $w = $this->w;
        $this->dropDraft();
        $d = $this->json($this->send('POST', $this->base() . '/sets', $w->mgr, []))['data'];
        $this->assertMatchesRegularExpression('/^Version \d+$/', $d['name']);
        $this->assertSame('', $d['rules_version']);
    }

    public function testASecondDraftAndAFirstDraftWithNoLiveVersionAreRefused(): void
    {
        $w = $this->w;
        $before = $w->setIds($w->k);
        $this->assertProblem($this->send('POST', $this->base() . '/sets', $w->mgr, ['name' => 'Another']), 409, 'conflict');
        $this->assertProblem($this->send('POST', $this->base($w->k, 'corpora') . '/sets', $w->mgr, ['name' => 'First']), 409, 'conflict');
        $this->assertSame($before, $w->setIds($w->k));
    }

    public function testCreateRefusesOutsidersAndWritesNothing(): void
    {
        $w = $this->w;
        $this->dropDraft();
        $before = $w->setIds($w->k);
        $this->assertProblem($this->send('POST', $this->base() . '/sets', $w->stranger, ['name' => 'x']), 403, 'forbidden');
        $this->assertProblem($this->send('POST', $this->base() . '/sets', $w->farMgr, ['name' => 'x']), 403, 'forbidden');
        $this->assertProblem($this->send('POST', $this->base(2147000000) . '/sets', $w->mgr, ['name' => 'x']), 404, 'not_found');
        $this->assertProblem($this->send('POST', $this->base() . '/sets', $w->mgr, ['name' => str_repeat('n', 101)]), 422, 'validation_failed');
        $this->assertSame($before, $w->setIds($w->k));
    }

    public function testCreateIdempotencyIsOptionalAndAReplayCreatesOneDraft(): void
    {
        $w = $this->w;
        $this->dropDraft();
        $idem = 'w20-set-' . bin2hex(random_bytes(8));
        $opts = ['headers' => ['Idempotency-Key' => $idem]];
        try {
            $first = $this->send('POST', $this->base() . '/sets', $w->mgr, ['name' => "{$w->tag} Replay"], $opts);
            $second = $this->send('POST', $this->base() . '/sets', $w->mgr, ['name' => "{$w->tag} Replay"], $opts);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
            $this->assertSame($this->json($first)['data']['qual_set_id'], $this->json($second)['data']['qual_set_id']);
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "qual_question_set WHERE kingdom_id = ? AND status = 'draft'");
            $st->execute([$w->k]);
            $this->assertSame(1, (int) $st->fetchColumn());
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    // ---- PATCH ------------------------------------------------------------------------------------------------------

    public function testPatchRenamesAndReEditionsTheDraftKeepingTheRest(): void
    {
        $w = $this->w;
        $r = $this->send('PATCH', "/v2/qual-sets/{$w->draft}", $w->mgr, ['name' => "{$w->tag} Renamed"]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualSet');
        $d = $this->json($r)['data'];
        $this->assertSame("{$w->tag} Renamed", $d['name']);
        $this->assertSame("RV2{$w->tag}", $d['rules_version'], 'a name-only patch keeps the rules edition');
        $this->assertSame('draft', $d['status']);
        $r2 = $this->send('PATCH', "/v2/qual-sets/{$w->draft}", $w->mgr, ['rules_version' => 'RoP 10']);
        $d2 = $this->json($r2)['data'];
        $this->assertSame("{$w->tag} Renamed", $d2['name'], 'a rules-only patch keeps the name');
        $this->assertSame('RoP 10', $d2['rules_version']);
        // A draft may be blanked until it is published.
        $this->assertSame('', $this->json($this->send('PATCH', "/v2/qual-sets/{$w->draft}", $w->mgr, ['rules_version' => '']))['data']['rules_version']);
    }

    public function testPatchCannotUndoThePublishGuardOrChangeTheStatus(): void
    {
        $w = $this->w;
        $r = $this->send('PATCH', "/v2/qual-sets/{$w->live}", $w->mgr, ['rules_version' => '  ']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.rules_version', array_column($this->json($r)['errors'], 'field'));
        $this->assertSame("RV{$w->tag}", $this->setRow($w->live)['rules_version']);
        $this->assertSame(200, $this->send('PATCH', "/v2/qual-sets/{$w->live}", $w->mgr, ['name' => "{$w->tag} Liver"])->status);
        foreach (['status' => 'published', 'kingdom_id' => $w->k2, 'test_type' => 'corpora', 'published_at' => '2020-01-01'] as $field => $value) {
            $e = $this->send('PATCH', "/v2/qual-sets/{$w->draft}", $w->mgr, [$field => $value]);
            $this->assertProblem($e, 422, 'validation_failed');
            $this->assertContains("body.$field", array_column($this->json($e)['errors'], 'field'));
        }
        $this->assertSame('draft', $this->setRow($w->draft)['status']);
        $this->assertProblem($this->send('PATCH', "/v2/qual-sets/{$w->draft}", $w->mgr, []), 422, 'validation_failed');
        $this->assertProblem($this->send('PATCH', "/v2/qual-sets/{$w->draft}", $w->mgr, ['name' => '   ']), 422, 'validation_failed');
    }

    public function testPatchOfARetiredVersionIs409AndOfAnotherKingdomsIs404(): void
    {
        $w = $this->w;
        $retired = $w->set($w->k, 'reeve', "Old {$w->tag}", 'retired', 'RV0', []);
        $this->assertProblem($this->send('PATCH', "/v2/qual-sets/$retired", $w->mgr, ['name' => 'x']), 409, 'conflict');
        $this->assertSame("Old {$w->tag}", $this->setRow($retired)['name']);
        foreach ([$w->mgr, $w->stranger, $w->editor] as $actor) {
            $this->assertProblem($this->send('PATCH', "/v2/qual-sets/{$w->k2live}", $actor, ['name' => 'hijack']), 404, 'not_found');
        }
        $this->assertProblem($this->send('PATCH', "/v2/qual-sets/{$w->live}", $w->farMgr, ['name' => 'hijack']), 404, 'not_found');
        $this->assertProblem($this->send('PATCH', '/v2/qual-sets/2147000000', $w->mgr, ['name' => 'x']), 404, 'not_found');
        $this->assertSame("K2 live {$w->tag}", $this->setRow($w->k2live)['name']);
        $this->assertSame("Live {$w->tag}", $this->setRow($w->live)['name']);
    }

    // ---- DELETE -----------------------------------------------------------------------------------------------------

    public function testDeleteDiscardsADraftAndKeepsItsQuestions(): void
    {
        $w = $this->w;
        $this->assertSame(204, $this->send('DELETE', "/v2/qual-sets/{$w->draft}", $w->mgr)->status);
        $this->assertNull($this->setRow($w->draft));
        $this->assertSame([], $w->members($w->draft));
        $this->assertNotNull($w->questionRow($w->q1), 'the questions survive');
        $this->assertSame([$w->q1, $w->q2], $w->members($w->live));
        $this->assertProblem($this->send('DELETE', "/v2/qual-sets/{$w->draft}", $w->mgr), 404, 'not_found');
    }

    public function testOnlyADraftCanBeDiscarded(): void
    {
        $w = $this->w;
        $retired = $w->set($w->k, 'reeve', "Old {$w->tag}", 'retired', 'RV0', [$w->q1]);
        $this->assertProblem($this->send('DELETE', "/v2/qual-sets/{$w->live}", $w->mgr), 409, 'conflict');
        $this->assertProblem($this->send('DELETE', "/v2/qual-sets/$retired", $w->mgr), 409, 'conflict');
        $this->assertSame('published', $this->setRow($w->live)['status']);
        $this->assertSame([$w->q1], $w->members($retired));
    }

    public function testDiscardRefusesOutsidersWith404AndChangesNothing(): void
    {
        $w = $this->w;
        foreach ([$w->stranger, $w->mgr, $w->editor] as $actor) {
            // $w->editor holds edit authority of K: the draft of K2 is still not theirs, and the draft of K is not K2's.
            $this->assertProblem($this->send('DELETE', "/v2/qual-sets/{$w->k2draft}", $actor), 404, 'not_found');
        }
        $this->assertProblem($this->send('DELETE', "/v2/qual-sets/{$w->draft}", $w->farMgr), 404, 'not_found');
        $this->assertNotNull($this->setRow($w->k2draft));
        $this->assertNotNull($this->setRow($w->draft));
        $this->assertSame([$w->k2q2], $w->members($w->k2draft));
    }

    // ---- membership -------------------------------------------------------------------------------------------------

    public function testAQuestionIsPutInAndTakenOutOfADraft(): void
    {
        $w = $this->w;
        $path = "/v2/qual-sets/{$w->draft}/questions/{$w->q2}";
        $this->assertSame(204, $this->send('PUT', $path, $w->mgr)->status);
        $this->assertSame([$w->q1, $w->q2], $w->members($w->draft));
        $this->assertSame(204, $this->send('PUT', $path, $w->mgr)->status, 'putting in a member again is fine');
        $this->assertSame([$w->q1, $w->q2], $w->members($w->draft));
        $this->assertSame([$w->q1, $w->q2], $w->members($w->live), 'the live version is untouched');
        $this->assertSame(204, $this->send('DELETE', $path, $w->mgr)->status);
        $this->assertSame([$w->q1], $w->members($w->draft));
        $this->assertNotNull($w->questionRow($w->q2), 'taking a question out does not delete it');
        $this->assertProblem($this->send('DELETE', $path, $w->mgr), 404, 'not_found');
        $this->assertSame('active', $w->questionRow($w->q2)['status']);
    }

    /** CL-P3C item 6: taking a question out of the live version may not leave it with fewer active questions than the test draws. */
    public function testTheLiveVersionKeepsEnoughQuestionsForItsDraw(): void
    {
        $w = $this->w;
        // Live: q1 and q2, the test draws 2.
        $r = $this->send('DELETE', "/v2/qual-sets/{$w->live}/questions/{$w->q1}", $w->mgr);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringNotContainsString('KEY', (string) $r->body);
        $this->assertSame([$w->q1, $w->q2], $w->members($w->live));
        // An archived member does not count toward the draw: taking it out is fine.
        $gone = $w->question($w->k, 'reeve', "ARCH {$w->tag}", 'single', 'archived', ["AKEY {$w->tag}" => true, "AWRONG {$w->tag}" => false]);
        $w->fx->insert('qual_set_question', ['qual_question_set_id' => $w->live, 'qual_question_id' => $gone]);
        $this->assertSame(204, $this->send('DELETE', "/v2/qual-sets/{$w->live}/questions/$gone", $w->mgr)->status);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'qual_config SET question_count = 1 WHERE kingdom_id = ? AND test_type = ?')->execute([$w->k, 'reeve']);
        $this->assertSame(204, $this->send('DELETE', "/v2/qual-sets/{$w->live}/questions/{$w->q1}", $w->mgr)->status);
        $this->assertProblem($this->send('DELETE', "/v2/qual-sets/{$w->live}/questions/{$w->q2}", $w->mgr), 409, 'conflict');
        $this->assertSame([$w->q2], $w->members($w->live));
        // A draft is not live: its members come and go freely.
        $this->assertSame(204, $this->send('DELETE', "/v2/qual-sets/{$w->draft}/questions/{$w->q1}", $w->mgr)->status);
    }

    /**
     * CL-P3D (wave 3C re-review): the live-draw guard counts only questions the draw can serve. A legacy question with fewer
     * than two answers or no correct one is dropped by the draw (QualTest::getQuestionsForTest), so it never makes up the count.
     */
    public function testTheLiveDrawGuardCountsOnlyQuestionsTheDrawCanServe(): void
    {
        $w = $this->w;
        $oneAnswer = $w->question($w->k, 'reeve', "ONE {$w->tag}", 'single', 'active', ["ONEKEY {$w->tag}" => true]);
        $noKey = $w->question($w->k, 'reeve', "NOKEY {$w->tag}", 'single', 'active', ["NK1 {$w->tag}" => false, "NK2 {$w->tag}" => false]);
        foreach ([$oneAnswer, $noKey] as $q) {
            $w->fx->insert('qual_set_question', ['qual_question_set_id' => $w->live, 'qual_question_id' => $q]);
        }
        // Live: q1, q2 and two broken questions; the test draws 2. Only q1 and q2 can be drawn, so neither may leave.
        $this->assertProblem($this->send('DELETE', "/v2/qual-sets/{$w->live}/questions/{$w->q1}", $w->mgr), 409, 'conflict');
        $this->assertProblem($this->send('PATCH', $this->base() . '/questions/status', $w->mgr, ['qual_question_ids' => [$w->q2], 'status' => 'archived']), 409, 'conflict');
        $this->assertSame('active', $w->questionRow($w->q2)['status']);
        // The broken ones leave freely.
        $this->assertSame(204, $this->send('DELETE', "/v2/qual-sets/{$w->live}/questions/$oneAnswer", $w->mgr)->status);
        $this->assertSame([$w->q1, $w->q2, $noKey], $w->members($w->live));
    }

    /** CL-P3D: publishing runs under the kingdom test's `qual-live` lock, like every write that changes the live draw. */
    public function testPublishWaitsForTheLiveTestLock(): void
    {
        $w = $this->w;
        $w->fx->insert('qual_set_question', ['qual_question_set_id' => $w->draft, 'qual_question_id' => $w->q2]); // enough for the draw of 2
        $other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $name = ApiNamedLock::lock_name('qual-live:' . $w->k . ':reeve');
        $this->assertSame(1, (int) $other->query('SELECT GET_LOCK(' . $other->quote($name) . ', 0)')->fetchColumn());
        try {
            $r = $this->send('POST', "/v2/qual-sets/{$w->draft}/publish", $w->mgr);
            $this->assertProblem($r, 409, 'conflict');
            $this->assertSame('draft', $this->setRow($w->draft)['status'], 'nothing published while another change holds the test');
            $this->assertSame('published', $this->setRow($w->live)['status']);
        } finally {
            $other->query('SELECT RELEASE_LOCK(' . $other->quote($name) . ')');
        }
        $this->assertSame(200, $this->send('POST', "/v2/qual-sets/{$w->draft}/publish", $w->mgr)->status);
    }

    public function testMembershipStaysInsideTheVersionsKingdomAndTest(): void
    {
        $w = $this->w;
        // A corpora question and another kingdom's question cannot join this reeve version; the answer is the same 404 as for an unknown question.
        foreach ([$w->qc, $w->k2q1, 2147000000] as $q) {
            $this->assertProblem($this->send('PUT', "/v2/qual-sets/{$w->draft}/questions/$q", $w->mgr), 404, 'not_found');
        }
        $this->assertSame([$w->q1], $w->members($w->draft));
        // Nor can this kingdom's question go into another kingdom's version, whoever asks.
        foreach ([$w->mgr, $w->farMgr] as $actor) {
            $this->assertProblem($this->send('PUT', "/v2/qual-sets/{$w->k2draft}/questions/{$w->q1}", $actor), 404, 'not_found');
        }
        $this->assertSame([$w->k2q2], $w->members($w->k2draft));
        // Removing through another kingdom's version is 404 as well.
        $this->assertProblem($this->send('DELETE', "/v2/qual-sets/{$w->k2live}/questions/{$w->k2q1}", $w->mgr), 404, 'not_found');
        $this->assertSame([$w->k2q1], $w->members($w->k2live));
    }

    public function testARetiredVersionCannotBeEditedAndOutsidersAreTurnedAway(): void
    {
        $w = $this->w;
        $retired = $w->set($w->k, 'reeve', "Old {$w->tag}", 'retired', 'RV0', [$w->q1]);
        $this->assertProblem($this->send('PUT', "/v2/qual-sets/$retired/questions/{$w->q2}", $w->mgr), 409, 'conflict');
        $this->assertProblem($this->send('DELETE', "/v2/qual-sets/$retired/questions/{$w->q1}", $w->mgr), 409, 'conflict');
        $this->assertSame([$w->q1], $w->members($retired));
        foreach ([$w->stranger, $w->farMgr] as $actor) {
            $this->assertProblem($this->send('PUT', "/v2/qual-sets/{$w->draft}/questions/{$w->q2}", $actor), 404, 'not_found');
            $this->assertProblem($this->send('DELETE', "/v2/qual-sets/{$w->draft}/questions/{$w->q1}", $actor), 404, 'not_found');
        }
        $this->assertSame([$w->q1], $w->members($w->draft));
    }

    // ---- publish ----------------------------------------------------------------------------------------------------

    public function testPublishingTheDraftMakesItLiveAndRetiresTheOldOne(): void
    {
        $w = $this->w;
        $this->assertSame(204, $this->send('PUT', "/v2/qual-sets/{$w->draft}/questions/{$w->q2}", $w->mgr)->status);
        $r = $this->send('POST', "/v2/qual-sets/{$w->draft}/publish", $w->mgr);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualSet');
        $d = $this->json($r)['data'];
        $this->assertSame('published', $d['status']);
        $this->assertNotNull($d['published_at']);
        $this->assertSame(2, $d['member_count']);
        $this->assertSame('published', $this->setRow($w->draft)['status']);
        $this->assertSame('retired', $this->setRow($w->live)['status'], 'the previous live version is retired');
        $this->assertSame([$w->q1, $w->q2], $w->members($w->live), 'a retired version keeps its questions');
        $this->assertSame("RV2{$w->tag}", $this->pdo->query('SELECT rules_version FROM ' . DB_PREFIX . "qual_config WHERE kingdom_id = {$w->k} AND test_type = 'reeve'")->fetchColumn(), 'publishing syncs the settings label');
        $list = $this->json($this->send('GET', $this->base() . '/sets', $w->mgr))['data'];
        $this->assertSame($d, array_values(array_filter($list, static fn (array $s): bool => $s['qual_set_id'] === $d['qual_set_id']))[0]);
        $this->assertSame('published', $list[0]['status']);
        // Publishing again is refused: it is no longer a draft. The retired version cannot be published either.
        $this->assertProblem($this->send('POST', "/v2/qual-sets/{$w->draft}/publish", $w->mgr), 409, 'conflict');
        $this->assertProblem($this->send('POST', "/v2/qual-sets/{$w->live}/publish", $w->mgr), 409, 'conflict');
        // Another kingdom's versions are untouched.
        $this->assertSame('published', $this->setRow($w->k2live)['status']);
    }

    public function testPublishRefusesADraftThatCannotMakeAValidTest(): void
    {
        $w = $this->w;
        // The test draws 2 questions and the draft has 1 active one.
        $r = $this->send('POST', "/v2/qual-sets/{$w->draft}/publish", $w->mgr);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('more', (string) $this->json($r)['detail']);
        $this->assertSame('draft', $this->setRow($w->draft)['status']);
        $this->assertSame('published', $this->setRow($w->live)['status']);
        // A member question with a single answer cannot be drawn: refused.
        $broken = $w->question($w->k, 'reeve', "Broken {$w->tag}", 'single', 'active', ["Only {$w->tag}" => true]);
        $this->assertSame(204, $this->send('PUT', "/v2/qual-sets/{$w->draft}/questions/$broken", $w->mgr)->status);
        $this->assertProblem($this->send('POST', "/v2/qual-sets/{$w->draft}/publish", $w->mgr), 409, 'conflict');
        $this->assertSame('draft', $this->setRow($w->draft)['status']);
        $this->assertSame('published', $this->setRow($w->live)['status']);
    }

    public function testPublishNeedsARulesEdition(): void
    {
        $w = $this->w;
        $this->assertSame(204, $this->send('PUT', "/v2/qual-sets/{$w->draft}/questions/{$w->q2}", $w->mgr)->status);
        $this->assertSame(200, $this->send('PATCH', "/v2/qual-sets/{$w->draft}", $w->mgr, ['rules_version' => ''])->status);
        $this->assertProblem($this->send('POST', "/v2/qual-sets/{$w->draft}/publish", $w->mgr), 422, 'validation_failed');
        $this->assertSame('draft', $this->setRow($w->draft)['status']);
        $this->assertSame('published', $this->setRow($w->live)['status']);
    }

    public function testPublishRefusesOutsidersWith404AndChangesNothing(): void
    {
        $w = $this->w;
        $this->assertSame(204, $this->send('PUT', "/v2/qual-sets/{$w->draft}/questions/{$w->q2}", $w->mgr)->status);
        foreach ([$w->stranger, $w->farMgr, null] as $actor) {
            $r = $actor === null ? $this->send('POST', "/v2/qual-sets/{$w->draft}/publish", null) : $this->send('POST', "/v2/qual-sets/{$w->draft}/publish", $actor);
            $this->assertContains($r->status, [401, 404], (string) $r->body);
        }
        $this->assertProblem($this->send('POST', "/v2/qual-sets/{$w->k2draft}/publish", $w->mgr), 404, 'not_found');
        $this->assertProblem($this->send('POST', '/v2/qual-sets/2147000000/publish', $w->mgr), 404, 'not_found');
        $this->assertSame('draft', $this->setRow($w->draft)['status']);
        $this->assertSame('draft', $this->setRow($w->k2draft)['status']);
        $this->assertSame('published', $this->setRow($w->live)['status']);
    }

    // ---- keys -------------------------------------------------------------------------------------------------------

    public function testAnActingKeyWritesVersionsAsItsOwner(): void
    {
        $w = $this->w;
        $this->dropDraft();
        $key = ['key_type' => 'secret', 'scopes' => ['qualtests:manage'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->mgr];
        $r = $this->call('POST', $this->base() . '/sets', ['key' => $key, 'body' => ['name' => "{$w->tag} Acting"]]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->json($r)['data']['qual_set_id'];
        $this->assertSame((string) $w->mgr, (string) $this->setRow($id)['created_by']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->mgr, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createKingdomQualTestSet', $audit[0]['operation']);
        $far = ['key_type' => 'secret', 'scopes' => ['qualtests:manage'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farMgr];
        $this->assertProblem($this->call('PATCH', "/v2/qual-sets/$id", ['key' => $far, 'body' => ['name' => 'no']]), 404, 'not_found');
        $this->assertProblem($this->call('DELETE', "/v2/qual-sets/$id", ['key' => $far]), 404, 'not_found');
        $this->assertSame(204, $this->call('DELETE', "/v2/qual-sets/$id", ['key' => $key])->status);
        $this->assertNull($this->setRow($id));
    }
}
