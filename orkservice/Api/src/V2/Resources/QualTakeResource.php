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
 *   start_attempt   QualTest::getConfig, getRetakeCount, getQuestionsForTest (null when too few) + the open-attempt row:
 *                   0 -> 201; 3 (switched off, attempts used up, too few questions, lock busy) -> 409; 5 (a Legend) -> 403.
 * Domain request keys sent (P3-12): getConfig / getRetakeCount / getQuestionsForTest `kingdom_id`, `test_type` (path),
 * `player_id` (the actor), `limit` (the kingdom's stored question count). Nothing is taken from a body.
 */
final class QualTakeResource
{
    /** Attempts one player may open per UTC day across every kingdom and test: enough for any honest use, a wall for scripted harvesting. */
    public const OPENS_PER_ACTOR_DAY = 20;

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
