<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\QualTestMapping;
use Ork\Api\V2\Support\Values;

/**
 * Taking a qualification test (catalog section 17, task W-21, ruling P3-44). A player opens an attempt at a kingdom's Reeve or
 * Corpora test, which binds the questions served to them; then checks answers (when the kingdom offers it) and submits once.
 *
 * `QualTest` checks no authority, so the route policies are the whole gate: `authenticated` to open, and
 * `self({fact: qual_open_attempt, field: player_id})` on an open attempt (a parentless fact, so every refusal is 404: an open
 * attempt id is no oracle). Taking a test is a personal act, so a key that acts as its owner is refused with 403 on every
 * taking route (W-21 ruling); only a signed-in player's own session takes a test.
 *
 * Per-call status map (P3-06; every call goes through ApiDataQualAttempts, flat 0 / -1 / 3 / 4 / 5):
 *   start_attempt    QualTest::getConfig, getRetakeCount, getQuestionsForTest (null when too few) + the open-attempt row:
 *                    0 -> 201; 3 (switched off, attempts used up, too few questions, lock busy) -> 409; 5 (a Legend) -> 403.
 *   submit_attempt   getConfig, getCorrectAnswers, the conditional upsert on qual_retake (affected rows), closing the open
 *                    attempt (affected rows), scoreTest, recordQuestionStats (void), recordAttempt (id or 0), recordResult
 *                    (expiry or null), syncMundaneQual (void): 0 -> 201; -1 (unknown, someone else's, already closed) -> 404;
 *                    3 (expired, switched off, a served question changed, attempts used up, lock busy) -> 409; 4 (not exactly
 *                    the served questions and options, or not the locked pick of a checked question) -> 422 on body.answers; 5 -> 403;
 *                    recordAttempt 0 -> 500 after refunding the attempt spent.
 *   check_answer     getConfig, getCorrectAnswers, scoreTest, the compare-and-set storing the pick (affected rows): 0 -> 200;
 *                    -1 -> 404; 3 (expired, checks not offered, already checked, changed, busy) -> 409; 4 -> 422; 5 -> 403.
 *   report_question  QualTest::reportQuestion (bool): 0 -> 204 (also a repeat since the latest serving, which files nothing); -1 (never served to the reporter, or unknown) -> 404;
 *                    4 (`other` without a comment) -> 422; false -> 500.
 * Domain request keys sent (P3-12): getConfig / getRetakeCount / getQuestionsForTest / recordAttempt / recordResult
 * `kingdom_id`, `test_type` (from the path on open, from the open attempt's own row afterwards, never a body), `player_id` and
 * reportQuestion `$player_id` (the actor, P3-10), `limit` (the stored question count), `score_percent`/`pass_percent`/
 * `valid_days`/`valid_until`/`rules_version` (the stored settings), `submitted` (validated answer ids, served order);
 * getCorrectAnswers the served question ids; reportQuestion `question_id` (path), `reason`, `comment`. None is a fetch-by-URL
 * key or a fixed flag of plan section 1 item 1.
 */
final class QualTakeResource
{
    /** Attempts one player may open per UTC day across every kingdom and test: enough for any honest use, a wall for scripted harvesting. */
    public const OPENS_PER_ACTOR_DAY = 20;

    private const ATTEMPT_POLICY = ['name' => 'self', 'player' => ['fact' => 'qual_open_attempt', 'id' => 'path.qual_open_attempt_id', 'field' => 'player_id']];

    private const IDEMPOTENT_HEADER_DOC = 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.';

    #[OA\Post(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/attempts',
        operationId: 'createKingdomQualTestAttempt',
        summary: 'Start a qualification test',
        description: 'Draws the questions of the kingdom\'s live test and binds them to a new open attempt for you: the questions, each option\'s id and text, '
            . 'the pass mark and when the attempt expires. The answer key is never included. Answer the attempt with '
            . '`POST /qual-open-attempts/{qual_open_attempt_id}/answers`; only the questions served here are accepted, and every one must be answered. '
            . 'Starting spends none of your attempts (submitting does). You have one open attempt per kingdom and test: starting again replaces it with a new draw. '
            . 'Any signed-in player may take any kingdom\'s test the kingdom has switched on; a test that is off, has too few questions, or whose attempt '
            . 'limit you have reached is 409, and a Legend\'s record cannot take a test. Only your own session may take a test: a key that acts as its owner gets 403. '
            . 'At most ' . self::OPENS_PER_ACTOR_DAY . ' starts per day (429 after that).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type')],
        responses: [
            new OA\Response(
                response: 201,
                description: 'The attempt is open.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the open attempt.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/QualOpenAttemptEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'qualtests:take', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['QualTest/getQuestionsForTest']]
    )]
    public function open(Request $request, Context $ctx): Result
    {
        self::refuseActingKey($ctx);
        $kingdomId = (int) $request->params['kingdom_id'];
        Exists::kingdom($ctx, $kingdomId);
        $day = $ctx->limiter()->hitDay('qual_open', (string) $ctx->actorId(), self::OPENS_PER_ACTOR_DAY);
        if (!$day['allowed']) {
            throw new Problem(429, ErrorCodes::RATE_LIMITED, 'Daily test allowance spent', 'You have started as many tests as one day allows; try again tomorrow.', [], ['Retry-After' => (string) max(1, (int) $day['reset'])]);
        }
        $d = (array) QualTestMapping::result($ctx->domain(\ApiDataQualAttempts::class)->start_attempt($ctx->actorId(), $kingdomId, (string) $request->params['type']))->detail();
        $id = (int) $d['qual_open_attempt_id'];

        return Result::created([
            'qual_open_attempt_id' => $id,
            'kingdom_id' => (int) $d['kingdom_id'],
            'test_type' => (string) $d['test_type'],
            'question_count' => (int) $d['question_count'],
            'pass_percent' => (int) $d['pass_percent'],
            'instructions' => isset($d['instructions']) && trim((string) $d['instructions']) !== '' ? (string) $d['instructions'] : null,
            'expires_at' => (string) $d['expires_at'],
            'checks_remaining' => (int) $d['checks_remaining'],
            'questions' => array_map(static fn (array $q): array => [
                'qual_question_id' => (int) $q['QualQuestionId'],
                'question_text' => (string) $q['QuestionText'],
                'answer_mode' => $q['AnswerMode'] === 'multi' ? 'multi' : 'single',
                // Only the id and text of an option: the domain's player draw carries no key, and nothing here adds one.
                'answers' => array_map(static fn (array $a): array => ['qual_answer_id' => (int) $a['QualAnswerId'], 'answer_text' => (string) $a['AnswerText']], array_values((array) $q['Answers'])),
            ], array_values((array) $d['questions'])),
        ], 'QualOpenAttempt', "/api/v2/qual-open-attempts/$id");
    }

    #[OA\Post(
        path: '/v2/qual-open-attempts/{qual_open_attempt_id}/answers',
        operationId: 'createQualOpenAttemptAnswer',
        summary: 'Submit my answers to a test',
        description: 'Grades your open attempt and records it. Send one entry for every question the attempt served, and no other, picking only that question\'s '
            . 'served options (exactly one for `single`, one or more for `multi`, all or nothing), and for a question you checked exactly the options you checked '
            . '(a check locks the answer in); anything else is 422 and spends nothing. Submitting spends one of '
            . 'the attempts the kingdom allows (409 once they are used up), closes the open attempt and returns the score and the new `qual_attempt_id`; '
            . 'read it with `GET /qual-attempts/{qual_attempt_id}`. A pass records the kingdom\'s result and sets your qualification when the test is your own '
            . 'kingdom\'s, its parent kingdom\'s, or a principality\'s of the same kingdom; another kingdom\'s test leaves your qualification as it was. '
            . 'An expired attempt, a test switched off since, or a question the test\'s managers changed after it was served is 409, and nothing is spent: start a new attempt. '
            . 'An Idempotency-Key is required; a retry with the same key returns the first outcome, and the attempt cannot be submitted twice. '
            . 'Only the player who opened the attempt, with their own session, may submit it; anyone else, and a closed or unknown attempt, gets 404, and a key that acts as its owner gets 403.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualOpenAttemptId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/QualAttemptAnswersInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The attempt was graded and recorded.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the recorded attempt.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: self::IDEMPOTENT_HEADER_DOC, schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/QualSubmissionEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'qualtests:take', 'ork-policy' => self::ATTEMPT_POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-replaces' => ['QualTest/recordAttempt']]
    )]
    public function submit(Request $request, Context $ctx): Result
    {
        self::refuseActingKey($ctx);
        $answers = array_map(static fn (array $a): array => [
            'qual_question_id' => (int) $a['qual_question_id'],
            'qual_answer_ids' => array_map('intval', (array) $a['qual_answer_ids']),
        ], array_values((array) $request->input['body']['answers']));
        $d = (array) QualTestMapping::result($ctx->domain(\ApiDataQualAttempts::class)->submit_attempt($ctx->actorId(), (int) $request->params['qual_open_attempt_id'], $answers))->detail();
        $id = (int) $d['qual_attempt_id'];

        return Result::created([
            'qual_attempt_id' => $id,
            'kingdom_id' => (int) $d['kingdom_id'],
            'test_type' => (string) $d['test_type'],
            'passed' => (bool) $d['passed'],
            'score_percent' => (int) $d['score_percent'],
            'correct' => (int) $d['correct'],
            'total' => (int) $d['total'],
            'pass_percent' => (int) $d['pass_percent'],
            'qualification_updated' => (bool) $d['qualification_updated'],
            'qualified_until' => Values::date($d['qualified_until'] ?? null),
        ], 'QualSubmission', "/api/v2/qual-attempts/$id");
    }

    #[OA\Post(
        path: '/v2/qual-open-attempts/{qual_open_attempt_id}/checks',
        operationId: 'createQualOpenAttemptCheck',
        summary: 'Lock in and check one answer',
        description: 'Locks in your answer to one question of your open attempt and says whether it is right, and which options are correct. A check IS your answer, '
            . 'as on the website ("Answer locked in"): each question can be checked once (409 for a second check), and when you submit, that question must carry '
            . 'exactly the options you checked (422 otherwise) and is graded on them. Starting the test again keeps the lock until you submit. '
            . 'Offered only when the kingdom\'s test shows the correct answers on a missed question (409 otherwise), for a question served in this attempt and its '
            . 'served options (422 otherwise), while the attempt is open (409 once expired, 404 once submitted). `checks_remaining` counts the served questions '
            . 'not yet locked in. A check does not close the attempt and counts no statistics. '
            . 'Only the player who opened the attempt, with their own session, may check it; anyone else gets 404, and a key that acts as its owner gets 403.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualOpenAttemptId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionAnswerInput')),
        responses: [
            new OA\Response(response: 200, description: 'The verdict.', content: new OA\JsonContent(ref: '#/components/schemas/QualAnswerCheckEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'qualtests:take', 'ork-policy' => self::ATTEMPT_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/getCorrectAnswers']]
    )]
    public function check(Request $request, Context $ctx): Result
    {
        self::refuseActingKey($ctx);
        $in = $request->input['body'];
        $d = (array) QualTestMapping::result($ctx->domain(\ApiDataQualAttempts::class)->check_answer(
            $ctx->actorId(),
            (int) $request->params['qual_open_attempt_id'],
            (int) $in['qual_question_id'],
            array_map('intval', (array) $in['qual_answer_ids'])
        ))->detail();

        return Result::ok([
            'qual_question_id' => (int) $d['qual_question_id'],
            'correct' => (bool) $d['correct'],
            'correct_answer_ids' => array_map('intval', (array) $d['correct_answer_ids']),
            'checks_remaining' => (int) $d['checks_remaining'],
        ], 'QualAnswerCheck');
    }

    #[OA\Post(
        path: '/v2/qual-questions/{qual_question_id}/reports',
        operationId: 'createQualQuestionReport',
        summary: 'Report a problem with a test question',
        description: 'Tells the kingdom\'s test managers that a question you were asked is unclear, marked wrong or out of date. You may report a question served to you, '
            . 'in your open attempt or in an attempt you submitted; any other question, and an unknown id, is 404. Reason `other` needs a `comment`. One report per question each time it is served: '
            . 'a repeat answers 204 and files nothing. The report is '
            . 'filed under your name and shown to the managers; it is not shown back to you. Any signed-in player may report; a key that acts as its owner files it '
            . 'as the owner. An Idempotency-Key is optional and makes a retry file once.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualQuestionId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionReportInput')),
        responses: [
            new OA\Response(response: 204, description: 'The report was filed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:take', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['QualTest/reportQuestion']]
    )]
    public function report(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        QualTestMapping::result($ctx->domain(\ApiDataQualAttempts::class)->report_question(
            $ctx->actorId(),
            (int) $request->params['qual_question_id'],
            (string) $in['reason'],
            (string) ($in['comment'] ?? '')
        ));

        return Result::noContent();
    }

    /**
     * W-21 ruling: taking a test is a personal act, so only a Bearer session (`actorVia` session) may do it. A key that acts as
     * its owner (service_key), and any actor source added later, is refused (fails closed).
     *
     * @throws Problem 403
     */
    private static function refuseActingKey(Context $ctx): void
    {
        if ($ctx->principal->actorVia !== 'session') {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', 'A qualification test is taken by the player in person: sign in and use your own session, not a key that acts for you.');
        }
    }
}
