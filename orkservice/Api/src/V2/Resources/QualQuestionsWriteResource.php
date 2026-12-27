<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\QualTestMapping;

/**
 * Qualification test question writes (catalog section 17, task W-20, ruling P3-43): create, edit, duplicate, bulk status,
 * import, reset statistics and copy from the Global Question Library.
 *
 * `QualTest` checks no authority, so the policy is the whole gate: `qualtest.manage` on the kingdom in the path for the
 * routes under `/kingdoms/{kingdom_id}/qual-tests/{type}` (a refused caller gets 403), and on the kingdom resolved from the
 * question's own row for `/qual-questions/{qual_question_id}...` (a parentless fact: every refusal is 404, so the route is no
 * oracle for a question of another kingdom; CO-4). A manager sees the answer key of a question of their own kingdom
 * (QualQuestionWithKey, the shape `GET /qual-questions/{id}` already returns); no other caller reaches these responses.
 *
 * Per-call status map (P3-06; the domain returns raw ids and booleans, so every call goes through ApiDataQualTests):
 *   create_question  QualTest::saveQuestion(0, ...) (new id, or 0): 0 -> 201 with the re-read question; 4 (a rule the wrapper
 *                    recomputes: text, answer count, a correct answer, mode, version) -> 422 naming the field; 3 (retired version) -> 409.
 *   update_question  QualTest::saveQuestion(id, ...) or a bound write of the text and mode alone: 0 -> 200; -1 -> 404; 4 -> 422.
 *   duplicate_question  QualTest::duplicateQuestion (new id, or 0): 0 -> 201 with the re-read clone; -1 -> 404; 3 (fewer than two stored answers) -> 409.
 *                    The clone's mode and author are set by a bound follow-up (the domain drops both).
 *   set_question_statuses  QualTest::setQuestionStatusBatch (count, or false): 0 -> 200 with the outcome; 4 (an id that is not this
 *                    kingdom's question of this test, checked by the wrapper because the domain checks only the kingdom) -> 422; 3 (the
 *                    live version would be left fewer active questions than the test draws, CL-P3C) -> 409.
 * Domain request keys sent (P3-12): saveQuestion `KingdomId` and `TestType` (path, or the question's own row), `QuestionText`,
 * `AnswerMode`, `Answers[].AnswerText`/`IsCorrect`, `CreatedBy` (the actor, never an input) and `SetId`;
 * duplicateQuestion `question_id`, `kingdom_id` (the question's own row); setQuestionStatusBatch `kingdom_id` (path), `question_ids`, `status`.
 */
final class QualQuestionsWriteResource
{
    private const KINGDOM_POLICY = ['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'];
    private const QUESTION_POLICY = ['name' => 'qualtest.manage', 'kingdom' => ['fact' => 'qual_question', 'id' => 'path.qual_question_id', 'field' => 'kingdom_id']];

    private const MANAGE_DOC = 'A kingdom\'s test managers are its editors, its Monarch, Regent, Prime Minister and GMR, the players named as '
        . 'test managers, and ORK admins; only they may call it.';

    #[OA\Post(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/questions',
        operationId: 'createKingdomQualTestQuestion',
        summary: 'Write a new test question',
        description: 'Adds a question to the kingdom\'s question bank for the test and returns it with its answer key. The question starts active, is credited '
            . 'to the caller, and joins the version being built: the draft, else the live version (a kingdom with no version yet gets a first draft). '
            . 'Pass `qual_set_id` to put it in a particular version of this kingdom\'s test instead; a version that is not this test\'s, or does not exist, is 422, '
            . 'and a retired one 409. Give at least two answers, all with different text, at least one correct (exactly one for `single`). '
            . 'An Idempotency-Key is optional: without one, a retried request writes the question twice. The Location header names the question. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionCreateInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The question was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new question.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionWithKeyEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::KINGDOM_POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['QualTest/saveQuestion']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $created = QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->create_question(
            $ctx->actorId(),
            $request->params['kingdom_id'],
            (string) $request->params['type'],
            [
                'question_text' => $in['question_text'],
                'answer_mode' => $in['answer_mode'] ?? 'single',
                'answers' => $in['answers'],
                'qual_set_id' => $in['qual_set_id'] ?? 0,
            ]
        ));
        $id = (int) $created->detail();

        return Result::created($this->readBack($ctx, $id), 'QualQuestionWithKey', "/api/v2/qual-questions/$id");
    }

    #[OA\Patch(
        path: '/v2/qual-questions/{qual_question_id}',
        operationId: 'updateQualQuestion',
        summary: 'Change a test question',
        description: 'Changes a question and returns it with its answer key; only the properties you send change. Sending `answers` replaces the whole option list, '
            . 'and the result must still be a valid question (at least two distinct answers, a correct one, exactly one for `single`). Sending only the text or '
            . 'the mode keeps the existing options. An edit applies wherever the question already lives, including the live test. The question\'s kingdom, '
            . 'test and version membership never change here, and neither does its status (use the bulk status route). Only managers of the kingdom that owns '
            . 'the question may call it; anyone else, and an unknown id, gets 404. There is no If-Match: two simultaneous edits of one question can overwrite one another. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualQuestionId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionPatchInput')),
        responses: [
            new OA\Response(response: 200, description: 'The question as it now stands.', content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionWithKeyEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::QUESTION_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/saveQuestion']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $id = $request->params['qual_question_id'];
        $in = $request->input['body'];
        if ($in === []) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'body', 'code' => 'required', 'message' => 'Send at least one property to change.'],
            ]);
        }
        $changes = [];
        foreach (['question_text', 'answer_mode', 'answers'] as $k) {
            if (array_key_exists($k, $in)) {
                $changes[$k] = $in[$k];
            }
        }
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->update_question($id, $changes));

        return Result::ok($this->readBack($ctx, $id), 'QualQuestionWithKey');
    }

    #[OA\Post(
        path: '/v2/qual-questions/{qual_question_id}/duplicate',
        operationId: 'createQualQuestionDuplicate',
        summary: 'Duplicate a test question',
        description: 'Copies a question and its options inside the same kingdom and returns the copy with its answer key. The copy\'s text starts "Copy of ", '
            . 'it keeps the answer mode, is active even when the original is archived, is credited to the caller, and is in no version: add it to one '
            . 'from the version routes, or edit it first. Only managers of the kingdom that owns the question may call it; anyone else, and an unknown id, '
            . 'gets 404. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualQuestionId')],
        responses: [
            new OA\Response(
                response: 201,
                description: 'The copy was created.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the new question.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionWithKeyEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::QUESTION_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/duplicateQuestion']]
    )]
    public function duplicate(Request $request, Context $ctx): Result
    {
        $created = QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->duplicate_question($ctx->actorId(), $request->params['qual_question_id']));
        $id = (int) $created->detail();

        return Result::created($this->readBack($ctx, $id), 'QualQuestionWithKey', "/api/v2/qual-questions/$id");
    }

    #[OA\Patch(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/questions/status',
        operationId: 'updateKingdomQualTestQuestionStatuses',
        summary: 'Archive or restore test questions',
        description: 'Sets the status of up to 200 of the kingdom\'s questions at once: `archived` takes them out of every draw, in every version, and `active` '
            . 'puts them back. Archiving does not remove a question from a version, so a draft can end up with fewer active questions than the test draws; '
            . 'the live version cannot: a change that would leave it fewer than the test draws is 409 and changes nothing (bringing questions back is never refused). '
            . 'Every question must belong to this kingdom\'s question bank for this test: if any does not (or does not exist), nothing changes and the answer is '
            . '422. Setting a question to the status it already has is fine. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionStatusInput')),
        responses: [
            new OA\Response(response: 200, description: 'The questions were set.', content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionStatusChangeEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::KINGDOM_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/setQuestionStatusBatch']]
    )]
    public function setStatuses(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $done = QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->set_question_statuses(
            $request->params['kingdom_id'],
            (string) $request->params['type'],
            $in['qual_question_ids'],
            (string) $in['status']
        ));
        $ids = array_map('intval', (array) $done->detail());

        return Result::ok(['status' => (string) $in['status'], 'updated' => count($ids), 'qual_question_ids' => $ids], 'QualQuestionStatusChange');
    }

    /**
     * The question as `GET /qual-questions/{id}` presents it, through the uncached domain getter (never `cached()`; P3-14).
     *
     * @return array<string,mixed>
     */
    private function readBack(Context $ctx, int $id): array
    {
        $q = $ctx->domain(\QualTest::class)->getQuestion($id);
        if ($q === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return QualTestMapping::questionWithKey($q);
    }
}
