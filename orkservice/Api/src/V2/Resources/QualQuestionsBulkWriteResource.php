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
use Ork\Api\V2\Support\WriteSupport;

/**
 * Qualification test question writes that move many questions or other kingdoms' questions (catalog section 17, task W-20,
 * ruling P3-43): import, reset a question's statistics, and copy from the Global Question Library.
 *
 * `QualTest` checks no authority, so the policy is the whole gate (see QualQuestionsWriteResource): `qualtest.manage` on the kingdom in
 * the path for import and library copy (a refused caller gets 403), and on the kingdom resolved from the question's own row for the
 * statistics reset (a parentless fact: every refusal is 404).
 *
 * Library copy is the one route that reads another kingdom's rows. It copies only what the library offers (a live, active Reeve
 * question of a kingdom that shares, in that kingdom's published version), never an arbitrary id: see ApiDataQualTests::copy_from_library.
 *
 * Per-call status map (P3-06):
 *   import_questions    QualTest::saveQuestionBatch (['imported', 'errors']): 0 -> 200 with the outcome (an invalid element is rejected by
 *                       position, the rest imported); 4 (a version that is not this test's) -> 422; 3 (retired version) -> 409.
 *   reset_question_stats QualTest::resetQuestionStats (always true): 0 -> 200 with the zeroed counters; -1 (wrapper) -> 404.
 *   copy_from_library   QualTest::copyQuestionToKingdom (new id, or 0): 0 -> 201 with the re-read copy; -1 (not offered, or unknown) -> 404;
 *                       5 (this kingdom does not share) -> 403; 3 (already held, an own question, or a retired version) -> 409.
 * Domain request keys sent (P3-12): saveQuestionBatch `kingdom_id`, `test_type` (path), `questions[].QuestionText`/`AnswerMode`/`Answers`,
 * `created_by` (the actor), `set_id`; resetQuestionStats `question_id`; copyQuestionToKingdom `source_question_id` (path), `dest_kingdom_id`
 * (path), `created_by` (the actor), `set_id`.
 */
final class QualQuestionsBulkWriteResource
{
    private const KINGDOM_POLICY = ['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'];
    private const QUESTION_POLICY = ['name' => 'qualtest.manage', 'kingdom' => ['fact' => 'qual_question', 'id' => 'path.qual_question_id', 'field' => 'kingdom_id']];

    private const MANAGE_DOC = 'A kingdom\'s test managers are its editors, its Monarch, Regent, Prime Minister and GMR, the players named as '
        . 'test managers, and ORK admins; only they may call it.';

    #[OA\Post(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/questions/imports',
        operationId: 'createKingdomQualTestQuestionImport',
        summary: 'Import test questions in bulk',
        description: 'Writes up to 200 questions into the kingdom\'s question bank in one call, each checked exactly as a single new question is (at least two distinct '
            . 'answers, a correct one, exactly one for `single`). A question that fails is rejected by its position and the others still import, so read `rejected`: '
            . 'a call can answer 200 with `imported` 0. The questions join the version being built (the draft, else the live one), or the version named by '
            . '`qual_set_id`, and are credited to the caller. An Idempotency-Key is required, and a replay with the same key returns the first outcome without '
            . 'writing again. Importing is additive: nothing already in the bank changes. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionImportInput')),
        responses: [
            new OA\Response(response: 200, description: 'The import ran.', content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionImportResultEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::KINGDOM_POLICY, 'ork-cost' => 5, 'ork-idempotent' => 'required', 'ork-replaces' => ['QualTest/saveQuestionBatch']]
    )]
    public function import(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $r = QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->import_questions(
            $ctx->actorId(),
            $request->params['kingdom_id'],
            (string) $request->params['type'],
            $in['questions'],
            (int) ($in['qual_set_id'] ?? 0)
        ));
        $d = (array) $r->detail();

        return Result::ok(['imported' => (int) $d['imported'], 'rejected' => $d['rejected']], 'QualQuestionImportResult');
    }

    #[OA\Post(
        path: '/v2/qual-questions/{qual_question_id}/stats-resets',
        operationId: 'createQualQuestionStatsReset',
        summary: 'Reset a question\'s success rate',
        description: 'Clears how many times the question has been asked and answered correctly, so its success rate starts again (after a rewrite, for example). '
            . 'The attempts players already took keep their own record. Because the old figures cannot be recovered, `?confirm=true` is required (422 without it). '
            . 'Only managers of the kingdom that owns the question may call it; anyone else, and an unknown id, gets 404. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualQuestionId'), new OA\Parameter(ref: '#/components/parameters/Confirm')],
        responses: [
            new OA\Response(response: 200, description: 'The counters were cleared.', content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionStatsResetEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::QUESTION_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/resetQuestionStats']]
    )]
    public function resetStats(Request $request, Context $ctx): Result
    {
        WriteSupport::requireConfirm($request);
        $id = $request->params['qual_question_id'];
        $data = $ctx->domain(\ApiDataQualTests::class);
        QualTestMapping::result($data->reset_question_stats($id));

        return Result::ok(['qual_question_id' => $id] + $data->question_stats($id), 'QualQuestionStatsReset');
    }

    #[OA\Post(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/library/{qual_question_id}/copies',
        operationId: 'createKingdomQualTestLibraryCopy',
        summary: 'Copy a library question into a kingdom',
        description: 'Copies a question from the Global Question Library into this kingdom\'s question bank and returns the copy with its answer key; the copy remembers '
            . 'where it came from, keeps its answer mode, is credited to the caller, and joins the version being built (the draft, else the live one) or the version named '
            . 'by `qual_set_id`. The library exists for the `reeve` test only (`corpora` is 404), and only for a kingdom that has itself opted in to sharing (otherwise 403). '
            . 'Only a question the library offers can be copied: a live, active Reeve question of another kingdom that shares, in that kingdom\'s published version. '
            . 'Any other id, a draft-only or archived question, and an unknown id all answer the same 404. A question this kingdom already holds (copied before, or the same '
            . 'text) is 409. The Location header names the copy. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type'), new OA\Parameter(ref: '#/components/parameters/QualQuestionId')],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(ref: '#/components/schemas/QualLibraryCopyInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The question was copied.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the copy.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionWithKeyEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::KINGDOM_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/copyQuestionToKingdom']]
    )]
    public function copyFromLibrary(Request $request, Context $ctx): Result
    {
        if ($request->params['type'] !== 'reeve') {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'The question library exists for the reeve test only');
        }
        $created = QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->copy_from_library(
            $ctx->actorId(),
            $request->params['kingdom_id'],
            $request->params['qual_question_id'],
            (int) (($request->input['body'] ?? [])['qual_set_id'] ?? 0)
        ));
        $id = (int) $created->detail();
        $q = $ctx->domain(\QualTest::class)->getQuestion($id);
        if ($q === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created(QualTestMapping::questionWithKey($q), 'QualQuestionWithKey', "/api/v2/qual-questions/$id");
    }
}
