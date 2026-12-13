<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W21QualTakeFixture.php';

/**
 * W-21.1: opening a qualification test attempt (POST /v2/kingdoms/{kingdom_id}/qual-tests/{type}/attempts) and the
 * `qual_open_attempt` fact. Run `php tools/api-spec/build.php` first. The world is W21QualTakeFixture; every count is
 * scoped to its kingdoms and players.
 */
final class QualTakeOpenAttemptTest extends ApiTestCase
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

    private function path(?int $kingdom = null, string $type = 'reeve'): string
    {
        return '/v2/kingdoms/' . ($kingdom ?? $this->w->k) . "/qual-tests/$type/attempts";
    }

    private function open(int $actor, ?int $kingdom = null, string $type = 'reeve'): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', $this->path($kingdom, $type), ['key' => self::KEY, 'actor' => $actor]);
    }

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('createKingdomQualTestAttempt', ['kingdom_id' => $this->w->k, 'type' => 'reeve']);
        // The route takes no body: any body (an unknown property, a smuggled question list) is refused before anything runs.
        $r = $this->call('POST', $this->path(), ['key' => self::KEY, 'actor' => $this->w->target, 'body' => ['question_ids' => [$this->w->q1]]]);
        $this->assertProblem($r, 415, 'unsupported_media_type');
        $this->assertSame([], $this->t->openRows($this->w->target));
    }

    public function testOpeningServesTheLiveQuestionsWithoutTheKey(): void
    {
        $w = $this->w;
        $r = $this->open($w->target);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualOpenAttempt');
        $d = $this->json($r)['data'];
        $rows = $this->t->openRows($w->target);
        $this->assertCount(1, $rows);
        $this->assertSame((int) $rows[0]['qual_open_attempt_id'], $d['qual_open_attempt_id']);
        $this->assertSame('/api/v2/qual-open-attempts/' . $d['qual_open_attempt_id'], $this->header($r, 'Location'));
        $this->assertSame([$w->k, 'reeve'], [(int) $rows[0]['kingdom_id'], $rows[0]['test_type']]);
        $this->assertSame($w->k, $d['kingdom_id']);
        $this->assertSame('reeve', $d['test_type']);
        $this->assertSame(2, $d['question_count']);
        $this->assertSame(80, $d['pass_percent']);
        $this->assertSame(0, $d['checks_remaining'], 'checks are off unless the kingdom shows correct answers');

        $served = array_column($d['questions'], 'qual_question_id');
        $this->assertEqualsCanonicalizing([$w->q1, $w->q2], $served);
        $this->assertSame($served, array_map('intval', json_decode((string) $rows[0]['question_ids'], true)), 'the row binds the served ids in order');
        foreach ($d['questions'] as $q) {
            $ids = array_column($q['answers'], 'qual_answer_id');
            $this->assertEqualsCanonicalizing(array_merge($this->t->key($q['qual_question_id']), $this->t->wrong($q['qual_question_id'])), $ids);
            foreach ($q['answers'] as $a) {
                $this->assertSame(['qual_answer_id', 'answer_text'], array_keys($a), 'an option carries no key');
            }
        }
        $this->assertSame($w->q1 === $served[0] ? 'single' : 'multi', $d['questions'][0]['answer_mode']);
        $this->assertStringNotContainsString('is_correct', (string) $r->body);
        $this->assertStringNotContainsString('correct', strtolower((string) json_encode(array_keys($d))), 'no key-bearing property at the top level');
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $d['expires_at']);
        $this->assertGreaterThan(time() + 3600, strtotime($d['expires_at']));
        $this->assertSame(0, $this->t->retakes($w->target), 'opening spends no attempt');
    }

    public function testChecksAreBudgetedOnlyWhenTheKingdomShowsCorrectAnswers(): void
    {
        $this->t->settings(['show_correct_on_incorrect' => 1]);
        $r = $this->open($this->w->target);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame(2, $this->json($r)['data']['checks_remaining'], 'one check per served question');
    }

    public function testOpeningAgainReplacesTheOldAttempt(): void
    {
        $w = $this->w;
        $first = $this->json($this->open($w->target))['data']['qual_open_attempt_id'];
        $r = $this->open($w->target);
        $this->assertSame(201, $r->status, (string) $r->body);
        $second = $this->json($r)['data']['qual_open_attempt_id'];
        $this->assertNotSame($first, $second);
        $this->assertSame([$second], array_map('intval', array_column($this->t->openRows($w->target), 'qual_open_attempt_id')), 'one open attempt per player, kingdom and test');
        $this->assertNull((new ApiFacts())->qual_scope('open_attempt', $first), 'the replaced attempt is gone');
    }

    public function testEachPlayerKeepsTheirOwnAttempt(): void
    {
        $w = $this->w;
        $mine = $this->json($this->open($w->target))['data']['qual_open_attempt_id'];
        // Another kingdom's player may take this kingdom's test (as on the website); it never touches anyone else's attempt.
        $r = $this->open($w->outsider);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame([$mine], array_map('intval', array_column($this->t->openRows($w->target), 'qual_open_attempt_id')));
        $this->assertCount(1, $this->t->openRows($w->outsider));
    }

    public function testTheFactNamesTheOwnerAndKingdom(): void
    {
        $id = $this->json($this->open($this->w->target))['data']['qual_open_attempt_id'];
        $this->assertSame(['kingdom_id' => $this->w->k, 'player_id' => $this->w->target], (new ApiFacts())->qual_scope('open_attempt', $id));
        $this->assertNull((new ApiFacts())->qual_scope('open_attempt', 2147000000));
    }

    public function testATestThatIsNotSwitchedOnCannotBeOpened(): void
    {
        $w = $this->w;
        $this->assertProblem($this->open($w->target, null, 'corpora'), 409, 'conflict');
        $this->assertProblem($this->open($w->outsider, $w->k2), 409, 'conflict');
        $this->assertSame([], $this->t->openRows($w->target));
        $this->assertSame([], $this->t->openRows($w->outsider));
    }

    public function testATestWithTooFewQuestionsCannotBeOpened(): void
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "qual_question SET status = 'archived' WHERE qual_question_id = {$this->w->q2}");
        $this->assertProblem($this->open($this->w->target), 409, 'conflict');
        $this->assertSame([], $this->t->openRows($this->w->target));
    }

    public function testAPlayerAtTheAttemptLimitCannotOpen(): void
    {
        $w = $this->w;
        $this->fx->insert('qual_retake', ['player_id' => $w->target, 'kingdom_id' => $w->k, 'test_type' => 'reeve', 'retake_count' => 3]);
        $r = $this->open($w->target);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame([], $this->t->openRows($w->target));
        $this->assertSame(3, $this->t->retakes($w->target));
        $this->t->settings(['max_retakes' => 0]);
        $this->assertSame(201, $this->open($w->target)->status, 'no limit when the kingdom sets none');
    }

    public function testALegendIsRefused(): void
    {
        // A Legend's record holds no session (401 at the door); the wrapper refuses it too, for any other caller path.
        $this->assertProblem($this->open($this->w->legend), 401, 'invalid_token');
        $r = (new ApiDataQualAttempts())->start_attempt($this->w->legend, $this->w->k, 'reeve');
        $this->assertSame(5, $r['Status']);
        $this->assertSame([], $this->t->openRows($this->w->legend));
    }

    public function testAnActingKeyCannotTakeATestForItsOwner(): void
    {
        $key = ['key_type' => 'secret', 'scopes' => ['qualtests:take'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->target];
        $r = $this->call('POST', $this->path(), ['key' => $key]);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertSame([], $this->t->openRows($this->w->target));
    }

    public function testAnUnknownKingdomIs404(): void
    {
        $this->assertProblem($this->open($this->w->target, 2147000000), 404, 'not_found');
        $this->assertSame([], $this->t->openRows($this->w->target));
    }

    public function testOpeningIsCappedPerDay(): void
    {
        $w = $this->w;
        $cap = \Ork\Api\V2\Resources\QualTakeResource::OPENS_PER_ACTOR_DAY;
        for ($i = 0; $i < $cap; $i++) {
            $this->assertSame(201, $this->open($w->target)->status);
        }
        $last = $this->t->openRows($w->target);
        $r = $this->open($w->target);
        $this->assertProblem($r, 429, 'rate_limited');
        $this->assertNotSame('', $this->header($r, 'Retry-After'));
        $this->assertSame($last, $this->t->openRows($w->target), 'a refused open leaves the current attempt alone');
    }
}
