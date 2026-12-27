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
 * Qualification test version (set) writes (catalog section 17, task W-20, ruling P3-43): start the next version, rename or re-edition it,
 * discard a draft, put questions in and take them out, and publish.
 *
 * `QualTest` checks no authority, so the policy is the whole gate. Creating a version uses `qualtest.manage` on the kingdom in the path
 * (a refused caller gets 403). Every route under `/qual-sets/{qual_set_id}` resolves the kingdom from the version's own row, a parentless
 * fact, so every refusal there is 404 and the route is no oracle for another kingdom's versions (CO-4).
 *
 * Per-call status map (P3-06; the domain returns raw ids, booleans and `['ok', 'error']`, so every call goes through ApiDataQualTests):
 *   create_draft         QualTest::createDraft (new id, or 0): 0 -> 201 with the re-read version; 3 (no live version yet, or a draft already exists) -> 409.
 *   update_set           QualTest::updateSet (always true): 0 -> 200 with the re-read version; -1 -> 404; 3 (retired) -> 409; 4 (blank name, or a blank
 *                        rules edition on the live version) -> 422.
 *   discard_draft        QualTest::discardDraft (bool): 0 -> 204; -1 -> 404; 3 (not a draft) -> 409.
 *   add_set_question     QualTest::addQuestionToSet (always true): 0 -> 204; -1 (no such version, or a question of another kingdom or test) -> 404; 3 (retired) -> 409.
 *   remove_set_question  QualTest::removeQuestionFromSet (always true): 0 -> 204; -1 (also a question that is not in the version) -> 404; 3 (retired,
 *                        or the live version would be left fewer active questions than the test draws, CL-P3C) -> 409.
 *   publish_set          QualTest::publishSet (['ok', 'error']): 0 -> 200 with the published version; -1 -> 404; 3 (not a draft, too few active questions,
 *                        a question without a correct answer) -> 409 with the domain's message; 4 (blank rules edition) -> 422.
 * Domain request keys sent (P3-12): createDraft `kingdom_id`, `test_type` (path), `name`, `rules_version`, `created_by` (the actor); updateSet `set_id`,
 * `name`, `rules_version`; discardDraft/publishSet `set_id`; addQuestionToSet/removeQuestionFromSet `set_id`, `question_id`. The kingdom and
 * test type of a version and of its questions always come from their own rows.
 */
final class QualSetsWriteResource
{
    private const KINGDOM_POLICY = ['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'];
    private const SET_POLICY = ['name' => 'qualtest.manage', 'kingdom' => ['fact' => 'qual_set', 'id' => 'path.qual_set_id', 'field' => 'kingdom_id']];

    private const MANAGE_DOC = 'A kingdom\'s test managers are its editors, its Monarch, Regent, Prime Minister and GMR, the players named as '
        . 'test managers, and ORK admins; only they may call it.';

    #[OA\Post(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/sets',
        operationId: 'createKingdomQualTestSet',
        summary: 'Start the next test version',
        description: 'Creates the draft version of the kingdom\'s test and returns it. The draft starts with the live version\'s questions, so unchanged '
            . 'questions carry over without being copied; changes to the draft do not touch the live test until you publish it. A test has at most one '
            . 'draft (a second is 409) and a draft needs a live version to follow (a test with none is 409: its first question creates the first version). '
            . 'The name defaults to the next number; the rules edition may be left blank until you publish. An Idempotency-Key is optional: without one, '
            . 'a retried request fails with 409 once the draft exists. The Location header names the kingdom\'s version list (`GET …/qual-tests/{type}/sets`, '
            . 'which lists the new draft by its `qual_set_id`): a single version has no read of its own. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/QualSetInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The draft was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the kingdom\'s version list, which holds the new version.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/QualSetEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::KINGDOM_POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['QualTest/createDraft']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $created = QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->create_draft(
            $ctx->actorId(),
            $request->params['kingdom_id'],
            (string) $request->params['type'],
            ['name' => $in['name'] ?? '', 'rules_version' => $in['rules_version'] ?? '']
        ));
        $id = (int) $created->detail();
        $kingdomId = (int) $request->params['kingdom_id'];
        $type = (string) $request->params['type'];

        // CL-P3C: /qual-sets/{id} has no GET, so the Location names the version list that lists it.
        return Result::created($this->readBack($ctx, $id), 'QualSet', "/api/v2/kingdoms/$kingdomId/qual-tests/$type/sets");
    }

    #[OA\Patch(
        path: '/v2/qual-sets/{qual_set_id}',
        operationId: 'updateQualSet',
        summary: 'Rename a test version or set its rules edition',
        description: 'Changes a version\'s name or rules edition and returns it; only the properties you send change. Allowed on the draft and on the live version; a '
            . 'retired version is history and answers 409. The live version\'s rules edition cannot be blanked (422), because publishing requires one. Its status '
            . 'never changes here: publish or discard it. Only managers of the kingdom that owns the version may call it; anyone else, and an unknown id, gets 404. '
            . 'There is no If-Match: two simultaneous edits of one version can overwrite one another. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualSetId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/QualSetPatchInput')),
        responses: [
            new OA\Response(response: 200, description: 'The version as it now stands.', content: new OA\JsonContent(ref: '#/components/schemas/QualSetEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::SET_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/updateSet']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $id = $request->params['qual_set_id'];
        $in = $request->input['body'];
        if ($in === []) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'body', 'code' => 'required', 'message' => 'Send at least one property to change.'],
            ]);
        }
        $changes = [];
        foreach (['name', 'rules_version'] as $k) {
            if (array_key_exists($k, $in)) {
                $changes[$k] = $in[$k];
            }
        }
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->update_set($id, $changes));

        return Result::ok($this->readBack($ctx, $id), 'QualSet');
    }

    #[OA\Delete(
        path: '/v2/qual-sets/{qual_set_id}',
        operationId: 'deleteQualSet',
        summary: 'Discard a draft test version',
        description: 'Throws away the draft version. The questions in it stay in the bank and in any other version they belong to; a question that was in no other version '
            . 'simply becomes unused. Only a draft can be discarded: the live version and retired versions answer 409 (publish a replacement to retire the live one). '
            . 'Only managers of the kingdom that owns the version may call it; anyone else, and an unknown or already discarded id, gets 404. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualSetId')],
        responses: [
            new OA\Response(response: 204, description: 'The draft was discarded.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::SET_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/discardDraft']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->discard_draft($request->params['qual_set_id']));

        return Result::noContent();
    }

    #[OA\Put(
        path: '/v2/qual-sets/{qual_set_id}/questions/{qual_question_id}',
        operationId: 'setQualSetQuestion',
        summary: 'Put a question in a test version',
        description: 'Makes the question a member of the version; putting in a question that is already a member is fine. The question must belong to the same kingdom and the same '
            . 'test (Reeve or Corpora) as the version, or the answer is 404, exactly as for an unknown question. A retired version cannot be edited (409). Adding to the live version '
            . 'changes the live test at once. Only managers of the kingdom that owns the version may call it; anyone else, and an unknown version, gets 404. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualSetId'), new OA\Parameter(ref: '#/components/parameters/QualQuestionId')],
        responses: [
            new OA\Response(response: 204, description: 'The question is in the version.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::SET_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/addQuestionToSet']]
    )]
    public function addQuestion(Request $request, Context $ctx): Result
    {
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->add_set_question($request->params['qual_set_id'], $request->params['qual_question_id']));

        return Result::noContent();
    }

    #[OA\Delete(
        path: '/v2/qual-sets/{qual_set_id}/questions/{qual_question_id}',
        operationId: 'deleteQualSetQuestion',
        summary: 'Take a question out of a test version',
        description: 'Removes the question from the version. The question is not archived or deleted: it stays in the bank and in every other version, including the live one. '
            . 'A question that is not in the version, or does not belong to its kingdom and test, is 404. A retired version cannot be edited (409). Removing from the live version '
            . 'changes the live test at once, and is 409 when it would leave the live version fewer active questions than the test draws. Only managers of the kingdom that owns the version may call it; anyone else, and an unknown version, gets 404. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualSetId'), new OA\Parameter(ref: '#/components/parameters/QualQuestionId')],
        responses: [
            new OA\Response(response: 204, description: 'The question is out of the version.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::SET_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/removeQuestionFromSet']]
    )]
    public function removeQuestion(Request $request, Context $ctx): Result
    {
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->remove_set_question($request->params['qual_set_id'], $request->params['qual_question_id']));

        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/qual-sets/{qual_set_id}/publish',
        operationId: 'publishQualSet',
        summary: 'Publish a draft test version',
        description: 'Makes the draft the live version of the test and retires the one it replaces, in one step, then returns it. From that moment players are drawn '
            . 'questions from it. It refuses (409, with the reason) when the version is not a draft, when it has fewer active questions than the test draws, or when '
            . 'an active question in it lacks answers or a correct answer, and with 422 when its rules edition is blank. Publishing also copies the rules edition to the '
            . 'test settings. Only managers of the kingdom that owns the version may call it; anyone else, and an unknown id, gets 404. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualSetId')],
        responses: [
            new OA\Response(response: 200, description: 'The version, now published.', content: new OA\JsonContent(ref: '#/components/schemas/QualSetEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::SET_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/publishSet']]
    )]
    public function publish(Request $request, Context $ctx): Result
    {
        $id = $request->params['qual_set_id'];
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->publish_set($id));

        return Result::ok($this->readBack($ctx, $id), 'QualSet');
    }

    /**
     * The version as `GET .../sets` presents it, through the uncached domain reader (never `cached()`; P3-14).
     *
     * @return array<string,mixed>
     */
    private function readBack(Context $ctx, int $id): array
    {
        $row = $ctx->domain(\ApiDataQualTests::class)->set_summary($id);
        if ($row === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return QualTestMapping::set($row);
    }
}
