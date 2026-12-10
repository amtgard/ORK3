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
use Ork\Api\V2\Support\WriteSupport;

/**
 * Surveys family, write side part 1 (catalog section 16, W-18): create, change, delete, clone, set the status of and clear the
 * responses of a survey. Every write goes through an `ApiDataSurveys` wrapper that answers the standard flat vocabulary (the
 * Survey domain's own 1 = bad request and 3 = NOT authorized would turn a refusal into 409 under a plain orThrow, P3-06);
 * every route hands the domain the acting player's id (`$ctx->actorId()`, P3-10): an acting key is its owner.
 *
 * Per-call map (domain call, request keys it is sent, result handling):
 *   POST   /surveys                 Survey::create(actor, scope_type, scope_id, title)        -> 0 + SurveyId; 1 -> 422; 3 -> 403
 *   PATCH  /surveys/{id}            Survey::update(id, fields sent)                           -> 1 -> 422 (the state texts -> 409)
 *   DELETE /surveys/{id}            Survey::delete(id)                                        -> 1 "only a draft", "has responses" -> 409
 *   POST   /surveys/{id}/clone      Survey::cloneSurvey(id, actor)                            -> 0 + SurveyId
 *   PUT    /surveys/{id}/status     Survey::setStatus(id, status)                             -> a refused move 409; an opening that fails the
 *                                                                                                definition check 422 with errors[] per question;
 *                                                                                                the status lock held 503 busy (gate F-3)
 * `survey.create` on the body's scope (create) and `survey.manage` on the path survey are the whole authorization; the domain
 * checks no authority on the writers (P3-41a). The lifecycle status and the bonus credit category are NOT reachable through
 * PATCH: they have their own routes (status here, credit in W-19).
 */
final class SurveysWriteResource
{
    /** Evaluated in the handler (`$ctx->authorize`), after the scope_id check below, so a missing id is a 422, not a 404. */
    private const CREATE_POLICY = ['name' => 'survey.create', 'scope_type' => 'body.scope_type', 'scope_id' => 'body.scope_id'];

    /** PATCH property => the domain's key and how an input value becomes the domain's (null clears: '' / 0 / []). */
    private const PATCH_KEYS = [
        'title' => ['Title', 'text'],
        'description' => ['Description', 'text'],
        'welcome_md' => ['WelcomeMd', 'text'],
        'welcome_image_id' => ['WelcomeImageId', 'id'],
        'thanks_md' => ['ThanksMd', 'text'],
        'thanks_image_id' => ['ThanksImageId', 'id'],
        'open_at' => ['OpenAt', 'text'],
        'close_at' => ['CloseAt', 'text'],
        'audience_kingdom_ids' => ['AudienceKingdomIds', 'list'],
        'audience_active_only' => ['AudienceActiveOnly', 'bool'],
        'audience_min_tenure_months' => ['AudienceMinTenureMonths', 'int'],
        'audience_recent_months' => ['AudienceRecentMonths', 'int'],
        'audience_occurrence_id' => ['AudienceEventCalendardetailId', 'id'],
        'data_gate_enabled' => ['DataGateEnabled', 'bool'],
        'results_share' => ['ResultsShare', 'text'],
        'results_share_timing' => ['ResultsShareTiming', 'text'],
        'show_banner' => ['ShowBanner', 'bool'],
        'show_progress' => ['ShowProgress', 'bool'],
        'allow_resume' => ['AllowResume', 'bool'],
        'allow_edit' => ['AllowEdit', 'bool'],
        'accent_color' => ['AccentColor', 'text'],
    ];

    #[OA\Post(
        path: '/v2/surveys',
        operationId: 'createSurvey',
        summary: 'Create a survey',
        description: 'Creates a draft survey with its first page for a scope the caller may create surveys in, and returns it as `GET /surveys/{survey_id}` shows it. '
            . 'The caller becomes its creator. Needs create authority over the named org: all of Amtgard (ORK admins), a kingdom or principality, or a park; '
            . '`GET /survey-scopes` lists them. A missing `scope_id` for a kingdom or park is 422 (`required`); an unknown one is 404. Everything else (copy, schedule, audience) is set '
            . 'afterwards with `PATCH`, the questions with the page and question routes, and the survey opens with `PUT /surveys/{survey_id}/status`. '
            . 'An Idempotency-Key is optional: without one, a retried request creates a second survey. The Location header names the new survey. The new survey already has its first page (`pages[0]`): add questions to it straight away.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The survey was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new survey.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/SurveyEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-idempotent' => 'optional']
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $type = (string) $in['scope_type'];
        $scopeId = isset($in['scope_id']) ? (int) $in['scope_id'] : 0;
        if ($type === 'ork' && $scopeId !== 0) {
            throw SurveyWriteSupport::invalid('body.scope_id', 'invalid', 'The Amtgard-wide scope takes no scope_id.');
        }
        if ($type !== 'ork' && $scopeId < 1) {
            throw SurveyWriteSupport::invalid('body.scope_id', 'required', 'A kingdom or park scope needs scope_id.');
        }
        // survey.create on the named org: 404 for an unknown kingdom or park, 403 for a caller without create authority.
        $ctx->authorize(self::CREATE_POLICY);
        $r = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->create_survey($ctx->actorId(), $type, $scopeId, (string) $in['title']));
        $id = (int) ($r['SurveyId'] ?? 0);
        if ($id < 1) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created(SurveyWriteSupport::present($ctx, $id), 'Survey', "/api/v2/surveys/$id");
    }

    #[OA\Patch(
        path: '/v2/surveys/{survey_id}',
        operationId: 'updateSurvey',
        summary: 'Change a survey\'s settings',
        description: 'Changes the copy, schedule, audience, sharing and runner options sent and leaves the rest as they are (`null` clears a nullable one), then returns the survey. '
            . 'Copy and options stay editable after the survey has opened; the structure does not (see the page and question routes). The lifecycle status is `PUT /surveys/{survey_id}/status` and the '
            . 'bonus credit is its own route, so neither is a property here. Refusals: 422 for a value the survey cannot hold (an image or event that is not the survey\'s, a close before the open, '
            . 'sharing on a park survey); 409 when the survey\'s state forbids it (moving an opened survey to another org, turning off the ORK-data choice while the survey gives credit, turning on '
            . 'answer editing on an ORK without the edit secret). For the survey\'s managers. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed survey.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyEnvelope')),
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
    public function update(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $in = (array) $request->input['body'];
        foreach (['welcome_md', 'thanks_md'] as $md) {
            SurveyWriteSupport::requireShallowMarkdown('body.' . $md, $in[$md] ?? null);
        }
        $f = [];
        foreach (self::PATCH_KEYS as $key => [$domainKey, $kind]) {
            if (!array_key_exists($key, $in)) {
                continue;
            }
            $v = $in[$key];
            $f[$domainKey] = match ($kind) {
                'text' => $v === null ? '' : (string) $v,
                'id' => $v === null ? 0 : (int) $v,
                'list' => array_values(array_map('intval', (array) $v)),
                'int' => (int) $v,
                default => (bool) $v,
            };
        }
        if (array_key_exists('scope_id', $in) && !array_key_exists('scope_type', $in)) {
            throw SurveyWriteSupport::invalid('body.scope_type', 'required', 'Send scope_type together with scope_id.');
        }
        if (array_key_exists('scope_type', $in)) {
            $scopeId = isset($in['scope_id']) ? (int) $in['scope_id'] : 0;
            if (($in['scope_type'] === 'ork') !== ($scopeId === 0)) {
                throw SurveyWriteSupport::invalid('body.scope_id', 'invalid', $in['scope_type'] === 'ork' ? 'The Amtgard-wide scope takes no scope_id.' : 'A kingdom or park scope needs scope_id.');
            }
            $f['ScopeType'] = (string) $in['scope_type'];
            $f['ScopeId'] = $scopeId;
        }
        if ($f !== []) {
            SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->update_survey($ctx->actorId(), $surveyId, $f));
        }

        return Result::ok(SurveyWriteSupport::present($ctx, $surveyId), 'Survey');
    }

    #[OA\Delete(
        path: '/v2/surveys/{survey_id}',
        operationId: 'deleteSurvey',
        summary: 'Delete a draft survey',
        description: 'Deletes a survey that is still a draft and has collected no real responses, with its pages, questions, options, images and bonus credit switches; the builder\'s own test '
            . 'responses go with it. The activity log stays as the record that the survey existed. A survey that has been opened, or has a response, is 409: archive it instead '
            . '(`PUT /surveys/{survey_id}/status`). For the survey\'s managers. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        responses: [
            new OA\Response(response: 204, description: 'The survey is deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_SURVEY, 'ork-cost' => 1]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->delete_survey($ctx->actorId(), (int) $request->params['survey_id']));

        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/surveys/{survey_id}/clone',
        operationId: 'cloneSurvey',
        summary: 'Clone a survey into a new draft',
        description: 'Copies the survey\'s definition (settings, pages, questions, options and images) into a new draft owned by the caller, titled "Copy of ...", and returns the copy. '
            . 'No response, draft or credit setting is copied. The copy is a separate survey: later changes to either do not reach the other. For the original\'s managers. '
            . 'An Idempotency-Key is optional: without one, a retried request makes a second copy. The Location header names the new survey. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        responses: [
            new OA\Response(
                response: 201,
                description: 'The copy was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new survey.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/SurveyEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_SURVEY, 'ork-cost' => 5, 'ork-idempotent' => 'optional']
    )]
    public function clone(Request $request, Context $ctx): Result
    {
        $r = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->clone_survey($ctx->actorId(), (int) $request->params['survey_id']));
        $id = (int) ($r['SurveyId'] ?? 0);
        if ($id < 1) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created(SurveyWriteSupport::present($ctx, $id), 'Survey', "/api/v2/surveys/$id");
    }

    #[OA\Put(
        path: '/v2/surveys/{survey_id}/status',
        operationId: 'setSurveyStatus',
        summary: 'Set a survey\'s status',
        description: 'Moves the survey along its lifecycle and returns it: draft to open or archived, open to closed or archived, closed to open or archived, archived to open. '
            . 'Setting the status it already has changes nothing and returns the survey (200), so a retried request is safe. A move the lifecycle does not allow is 409. A change made while another change of this survey\'s status is still running is 503 `busy` with `Retry-After`: send the same request again. Opening checks the whole definition first: every answerable survey needs at least '
            . 'one question that records an answer, each question its prompt, settings and enough options, and each show-if condition a valid earlier source; a survey that fails is 422 with one `errors[]` '
            . 'entry per problem, `survey_questions.<id>` or `survey_pages.<id>`. The first opening locks the structure for good. Opening past a close date that has already passed is 409. '
            . 'Leaving `open` deletes the saved half-finished answers and the respondents\' edit links; archiving archives the survey\'s bonus credit category (credit already given stays). For the survey\'s managers. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyStatusInput')),
        responses: [
            new OA\Response(response: 200, description: 'The survey with its new status.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_SURVEY, 'ork-cost' => 1]
    )]
    public function setStatus(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->set_status($ctx->actorId(), $surveyId, (string) $request->input['body']['status']));

        return Result::ok(SurveyWriteSupport::present($ctx, $surveyId), 'Survey');
    }

    #[OA\Delete(
        path: '/v2/surveys/{survey_id}/responses',
        operationId: 'deleteSurveyResponses',
        summary: 'Delete every response to a survey',
        description: 'Permanently deletes every response to the survey (the builder\'s test responses too) with its answers, completion markers, start markers and saved drafts, resets the response count and returns how many were deleted. '
            . 'It cannot be undone and changes a whole survey\'s results at once, so it needs `?confirm=true` (422 without it); `?dry_run=true` counts what would be deleted and deletes nothing. '
            . 'Credit survives the clear: bonus credit already given for a response stays, and so does its ledger entry, so a respondent who answers again cannot earn it twice '
            . '(the credit panel still counts it as granted, with no response left behind it). The structure stays locked. The response never names a respondent. For the survey\'s managers; the activity log records who cleared the results. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/SurveyId'),
            new OA\Parameter(name: 'confirm', in: 'query', required: false, description: 'Must be `true` to delete (unless `dry_run` is `true`); anything else, or absent, is 422.', schema: new OA\Schema(type: 'boolean', example: true)),
            new OA\Parameter(name: 'dry_run', in: 'query', required: false, description: 'Send `true` to count the responses a delete would remove without deleting any.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'How many responses were (or, for a dry run, would be) deleted.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyResponsesClearedEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_SURVEY, 'ork-cost' => 5]
    )]
    public function deleteResponses(Request $request, Context $ctx): Result
    {
        $q = (array) ($request->input['query'] ?? []);
        $dry = ($q['dry_run'] ?? false) === true || ($q['dry_run'] ?? null) === 'true';
        if (!$dry) {
            WriteSupport::requireConfirm($request);
        }
        $r = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->clear_results($ctx->actorId(), (int) $request->params['survey_id'], $dry));

        return Result::ok(['count' => (int) ($dry ? ($r['Count'] ?? 0) : ($r['Cleared'] ?? 0)), 'dry_run' => $dry], 'SurveyResponsesCleared');
    }
}
