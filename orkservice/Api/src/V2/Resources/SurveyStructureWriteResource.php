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
 * Surveys family, write side part 2 (catalog section 16, W-18): the pages and questions of a survey's structure. Images, options
 * and the Markdown preview are in `SurveyStructureMediaWriteResource`.
 *
 * Authority (P3-41a): the Survey structure writers check NONE. The route's `survey.manage` policy is the whole gate:
 * `/surveys/{survey_id}/...` routes name the survey in the path (403 to a refused caller of an existing survey, 404 for an
 * unknown one), and a page or question id is resolved to its survey through a PARENTLESS fact (404 on any refusal, CO-4), so
 * another kingdom's page answers exactly as a missing one. Every route sends the domain only the keys it validated, hands it
 * `$ctx->actorId()` through the wrapper (`setActor`, so the activity log names the actor, CO-8) and reads the result back
 * through `SurveyMapping` (the same mapper as `GET /surveys/{survey_id}`).
 *
 * Per-call map (all through `ApiDataSurveys`, standard flat vocabulary; the structure lock text and `A survey needs at least one
 * page` are 409, every other bad request is 422):
 *   POST   /surveys/{id}/pages           Survey::pageAdd(survey)
 *   PUT    /surveys/{id}/pages/order     Survey::pageReorder(survey, ids)   (the list must be exactly the survey's pages)
 *   PATCH  /survey-pages/{id}            Survey::pageUpdate(page, Title | DescriptionMd | ShowIfQuestionId + ShowIfOptionId)
 *   DELETE /survey-pages/{id}            Survey::pageDelete(page)
 */
final class SurveyStructureWriteResource
{
    #[OA\Post(
        path: '/v2/surveys/{survey_id}/pages',
        operationId: 'createSurveyPage',
        summary: 'Add a page to a survey',
        description: 'Appends an empty page after the survey\'s last page and returns it. The structure of a survey that has been opened is locked (409). '
            . 'An Idempotency-Key is optional: without one, a retried request adds a second page. The Location header names the new page. For the survey\'s managers. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        responses: [
            new OA\Response(
                response: 201,
                description: 'The page was added.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new page.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/SurveyPageEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_SURVEY, 'ork-cost' => 1, 'ork-idempotent' => 'optional']
    )]
    public function createPage(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $r = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->add_page($ctx->actorId(), $surveyId));
        $pageId = (int) ($r['Page']['page_id'] ?? 0);
        if ($pageId < 1) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created(SurveyWriteSupport::page($ctx, $surveyId, $pageId), 'SurveyPage', "/api/v2/survey-pages/$pageId");
    }

    #[OA\Put(
        path: '/v2/surveys/{survey_id}/pages/order',
        operationId: 'setSurveyPageOrder',
        summary: 'Reorder a survey\'s pages',
        description: 'Sets the order of the survey\'s pages and returns them, with their questions, in the new order. The list must hold every page of the survey exactly once '
            . '(a missing, repeated or foreign page id is 422 naming `body.survey_page_ids`). The structure of a survey that has been opened is locked (409). For the survey\'s managers. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyPageOrder')),
        responses: [
            new OA\Response(response: 200, description: 'The pages in their new order.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyPageListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_SURVEY, 'ork-cost' => 1]
    )]
    public function setPageOrder(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $ids = array_values(array_map('intval', (array) $request->input['body']['survey_page_ids']));
        SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->order_pages($ctx->actorId(), $surveyId, $ids));
        $pages = SurveyWriteSupport::pages($ctx, $surveyId);

        return Result::collection($pages, 'SurveyPage', null, null, ['count' => count($pages)]);
    }

    #[OA\Patch(
        path: '/v2/survey-pages/{survey_page_id}',
        operationId: 'updateSurveyPage',
        summary: 'Change a survey page',
        description: 'Changes the page\'s heading, introduction or show-if condition and returns the page. Absent properties are left as they are; `null` clears one. '
            . 'The heading and introduction stay editable after the survey has opened; changing the condition then is 409. The condition names a question of the same survey on an earlier page and one of its choices '
            . '(a question or option of another survey, or one the rules refuse, is 422 naming the field). Page ids of surveys the caller does not manage answer 404. For the survey\'s managers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyPageId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyPagePatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed page.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyPageEnvelope')),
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
    public function updatePage(Request $request, Context $ctx): Result
    {
        $pageId = (int) $request->params['survey_page_id'];
        $in = (array) $request->input['body'];
        SurveyWriteSupport::requireShallowMarkdown('body.description_md', $in['description_md'] ?? null);
        $f = [];
        if (array_key_exists('title', $in)) {
            $f['Title'] = (string) ($in['title'] ?? '');
        }
        if (array_key_exists('description_md', $in)) {
            $f['DescriptionMd'] = (string) ($in['description_md'] ?? '');
        }
        $f += SurveyWriteSupport::showIf($in);
        $data = $ctx->domain(\ApiDataSurveys::class);
        $page = $data->page_row($pageId) ?? throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey page not found');
        if ($f !== []) {
            SurveyWriteSupport::done($data->update_page($ctx->actorId(), $pageId, $f));
        }

        return Result::ok(SurveyWriteSupport::page($ctx, (int) $page['survey_id'], $pageId), 'SurveyPage');
    }

    #[OA\Delete(
        path: '/v2/survey-pages/{survey_page_id}',
        operationId: 'deleteSurveyPage',
        summary: 'Delete a survey page',
        description: 'Deletes the page; its questions move to the page before it (to the next page when it is the first). A survey always keeps at least one page (409), and the structure of a survey '
            . 'that has been opened is locked (409). Page ids of surveys the caller does not manage answer 404. For the survey\'s managers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyPageId')],
        responses: [
            new OA\Response(response: 204, description: 'The page is deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_PAGE, 'ork-cost' => 1]
    )]
    public function deletePage(Request $request, Context $ctx): Result
    {
        SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->delete_page($ctx->actorId(), (int) $request->params['survey_page_id']));

        return Result::noContent();
    }
}
