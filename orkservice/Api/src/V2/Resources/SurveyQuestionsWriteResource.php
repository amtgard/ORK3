<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\SurveyWriteSupport;

/**
 * Surveys family, write side part 3 (catalog section 16, W-18): the questions of a survey page. Same authority rule as
 * `SurveyStructureWriteResource` (P3-41a): the writers check no authority, so a `survey.manage` policy through a PARENTLESS
 * page or question fact is the whole gate (404 on any refusal, CO-4) and every route reads back through `SurveyMapping`.
 *
 * Per-call map (all through `ApiDataSurveys`, standard flat vocabulary):
 *   POST   /survey-pages/{id}/questions         Survey::questionAdd(survey, page, type, after)
 *   PUT    /survey-pages/{id}/questions/order   Survey::questionReorder(page, ids)   (the list must be exactly the page's questions)
 *   PATCH  /survey-questions/{id}               Survey::questionUpdate(question, Type | Prompt | HelpMd | ImageId | Required | Settings | ShowIf*)
 *   DELETE /survey-questions/{id}               Survey::questionDelete(question)
 *   POST   /survey-questions/{id}/duplicate    Survey::questionDuplicate(question)
 *   POST   /survey-questions/{id}/moves        Survey::questionMove(question, page, index)   (the page must be the question's own survey's)
 * `questionUpdate` retypes FIRST and commits before it validates the other fields (P3-41h), so the wrapper validates every field
 * (prompt, image, settings for the resulting type, show-if) before the call: a refusal leaves the question as it was.
 */
final class SurveyQuestionsWriteResource
{
    #[OA\Post(
        path: '/v2/survey-pages/{survey_page_id}/questions',
        operationId: 'createSurveyQuestion',
        summary: 'Add a question to a survey page',
        description: 'Adds a question of the given type to the page, at its end or right after `after_survey_question_id`, and returns it. It starts with a placeholder prompt, the type\'s default settings and starter options; '
            . 'change them with `PATCH /survey-questions/{survey_question_id}` and `PUT /survey-questions/{survey_question_id}/options/{option_role}`. The structure of a survey that has been opened is locked (409). '
            . 'A page of a survey the caller does not manage answers 404. An Idempotency-Key is optional: without one, a retried request adds a second question. The Location header names the new question. For the survey\'s managers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyPageId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyQuestionInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The question was added.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new question.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/SurveyQuestionEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_PAGE, 'ork-cost' => 1, 'ork-idempotent' => 'optional']
    )]
    public function createQuestion(Request $request, Context $ctx): Result
    {
        $pageId = (int) $request->params['survey_page_id'];
        $in = (array) $request->input['body'];
        $data = $ctx->domain(\ApiDataSurveys::class);
        $page = $data->page_row($pageId) ?? throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey page not found');
        $r = SurveyWriteSupport::done($data->add_question($ctx->actorId(), $pageId, (string) $in['type'], (int) ($in['after_survey_question_id'] ?? 0)));
        $id = (int) ($r['Question']['question_id'] ?? 0);
        if ($id < 1) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created(SurveyWriteSupport::question($ctx, (int) $page['survey_id'], $id), 'SurveyQuestion', "/api/v2/survey-questions/$id");
    }

    #[OA\Put(
        path: '/v2/survey-pages/{survey_page_id}/questions/order',
        operationId: 'setSurveyQuestionOrder',
        summary: 'Reorder the questions of a survey page',
        description: 'Sets the order of the page\'s questions and returns them in the new order. The list must hold every question on the page exactly once (a missing, repeated or foreign question id is 422 naming `body.survey_question_ids`); '
            . 'to put a question on another page use `POST /survey-questions/{survey_question_id}/moves`. The structure of a survey that has been opened is locked (409). A page of a survey the caller does not manage answers 404. For the survey\'s managers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyPageId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyQuestionOrder')),
        responses: [
            new OA\Response(response: 200, description: 'The page\'s questions in their new order.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyQuestionListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_PAGE, 'ork-cost' => 1]
    )]
    public function setQuestionOrder(Request $request, Context $ctx): Result
    {
        $pageId = (int) $request->params['survey_page_id'];
        $ids = array_values(array_map('intval', (array) $request->input['body']['survey_question_ids']));
        $data = $ctx->domain(\ApiDataSurveys::class);
        $page = $data->page_row($pageId) ?? throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey page not found');
        SurveyWriteSupport::done($data->order_questions($ctx->actorId(), $pageId, $ids));
        $questions = SurveyWriteSupport::page($ctx, (int) $page['survey_id'], $pageId)['questions'];

        return Result::collection($questions, 'SurveyQuestion', null, null, ['count' => count($questions)]);
    }

    #[OA\Patch(
        path: '/v2/survey-questions/{survey_question_id}',
        operationId: 'updateSurveyQuestion',
        summary: 'Change a survey question',
        description: 'Changes the question properties sent and returns the question; absent properties are left as they are and `null` clears a nullable one. Changing the `type` retypes the question in place (the prompt, help text and image survive, '
            . 'options survive where the new type owns their role, settings reset to the new type\'s defaults). Every value is checked before anything is written, so a refused change leaves the question as it was. '
            . 'The prompt, help text and image stay editable after the survey has opened; the type, `required`, the settings and the show-if condition are then locked (409). A prompt of only spaces, an image or condition of another survey, '
            . 'settings the type does not take, or a show-if rule the survey refuses (the source must be an earlier, unconditional choice question) is 422 naming the field. A question of a survey the caller does not manage answers 404. For the survey\'s managers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyQuestionId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyQuestionPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed question.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyQuestionEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_QUESTION, 'ork-cost' => 1]
    )]
    public function updateQuestion(Request $request, Context $ctx): Result
    {
        $id = (int) $request->params['survey_question_id'];
        $in = (array) $request->input['body'];
        SurveyWriteSupport::requireShallowMarkdown('body.help_md', $in['help_md'] ?? null);
        $data = $ctx->domain(\ApiDataSurveys::class);
        $q = $data->question_row($id) ?? throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey question not found');
        $retyped = array_key_exists('type', $in) && (string) $in['type'] !== (string) $q['type'];
        $type = $retyped ? (string) $in['type'] : (string) $q['type'];

        $f = [];
        if (array_key_exists('type', $in)) {
            $f['Type'] = (string) $in['type'];
        }
        if (array_key_exists('prompt', $in)) {
            $f['Prompt'] = (string) $in['prompt'];
        }
        if (array_key_exists('help_md', $in)) {
            $f['HelpMd'] = (string) ($in['help_md'] ?? '');
        }
        if (array_key_exists('survey_image_id', $in)) {
            $f['ImageId'] = (int) ($in['survey_image_id'] ?? 0);
        }
        if (array_key_exists('required', $in)) {
            $f['Required'] = (bool) $in['required'];
        }
        if (array_key_exists('settings', $in)) {
            $f['Settings'] = SurveyWriteSupport::settings($type, $retyped, $q['settings'], (array) $in['settings']);
        }
        $f += SurveyWriteSupport::showIf($in);
        if ($f !== []) {
            SurveyWriteSupport::done($data->update_question($ctx->actorId(), $id, $f));
        }

        return Result::ok(SurveyWriteSupport::question($ctx, (int) $q['survey_id'], $id), 'SurveyQuestion');
    }

    #[OA\Delete(
        path: '/v2/survey-questions/{survey_question_id}',
        operationId: 'deleteSurveyQuestion',
        summary: 'Delete a survey question',
        description: 'Deletes the question and its options; any show-if condition that pointed at it is cleared. The structure of a survey that has been opened is locked (409). '
            . 'A question of a survey the caller does not manage answers 404. For the survey\'s managers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyQuestionId')],
        responses: [
            new OA\Response(response: 204, description: 'The question is deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_QUESTION, 'ork-cost' => 1]
    )]
    public function deleteQuestion(Request $request, Context $ctx): Result
    {
        SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->delete_question($ctx->actorId(), (int) $request->params['survey_question_id']));

        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/survey-questions/{survey_question_id}/duplicate',
        operationId: 'duplicateSurveyQuestion',
        summary: 'Duplicate a survey question',
        description: 'Copies the question (prompt, help text, image, settings, show-if condition and every option) into the slot right after it on the same page and returns the copy. '
            . 'The structure of a survey that has been opened is locked (409). A question of a survey the caller does not manage answers 404. An Idempotency-Key is optional: without one, a retried request makes a second copy. The Location header names the copy. For the survey\'s managers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyQuestionId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        responses: [
            new OA\Response(
                response: 201,
                description: 'The copy was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the copy.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/SurveyQuestionEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_QUESTION, 'ork-cost' => 1, 'ork-idempotent' => 'optional']
    )]
    public function duplicateQuestion(Request $request, Context $ctx): Result
    {
        $id = (int) $request->params['survey_question_id'];
        $data = $ctx->domain(\ApiDataSurveys::class);
        $q = $data->question_row($id) ?? throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey question not found');
        $r = SurveyWriteSupport::done($data->duplicate_question($ctx->actorId(), $id));
        $copy = (int) ($r['Question']['question_id'] ?? 0);
        if ($copy < 1) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created(SurveyWriteSupport::question($ctx, (int) $q['survey_id'], $copy), 'SurveyQuestion', "/api/v2/survey-questions/$copy");
    }

    #[OA\Post(
        path: '/v2/survey-questions/{survey_question_id}/moves',
        operationId: 'moveSurveyQuestion',
        summary: 'Move a question to another page',
        description: 'Puts the question on a page of the same survey at the given place (the other questions on that page keep their order around it) and returns the target page with its questions. '
            . 'A page of another survey is 422 naming `body.survey_page_id`. The structure of a survey that has been opened is locked (409). A question of a survey the caller does not manage answers 404. '
            . 'To reorder within a page use `PUT /survey-pages/{survey_page_id}/questions/order`. For the survey\'s managers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyQuestionId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyQuestionMove')),
        responses: [
            new OA\Response(response: 200, description: 'The target page after the move.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyPageEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_QUESTION, 'ork-cost' => 1]
    )]
    public function moveQuestion(Request $request, Context $ctx): Result
    {
        $id = (int) $request->params['survey_question_id'];
        $in = (array) $request->input['body'];
        $data = $ctx->domain(\ApiDataSurveys::class);
        $q = $data->question_row($id) ?? throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey question not found');
        $pageId = (int) $in['survey_page_id'];
        SurveyWriteSupport::done($data->move_question($ctx->actorId(), $id, $pageId, (int) ($in['index'] ?? 1000)));

        return Result::ok(SurveyWriteSupport::page($ctx, (int) $q['survey_id'], $pageId), 'SurveyPage');
    }
}
