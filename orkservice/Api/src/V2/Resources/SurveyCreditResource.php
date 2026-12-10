<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\SurveyWriteSupport;

/**
 * Surveys family, credit writes (catalog section 16, W-19.2): turn one org's bonus-credit switch on or off, and post owed
 * credits. Policy `domain`: SurveyCredit checks that the survey reaches the grantor and that the actor holds create
 * authority over it (or, for a reconciliation, may read the credit panel). The admin-write mask (U-P3-2) covers that
 * check, so a global admin whose only authority is the grant needs `admin:write`. Every call goes through an
 * `ApiDataSurveys` wrapper that answers the standard flat vocabulary (SurveyCredit's own 1 = bad request, 3 = not
 * authorized; P3-06):
 *
 *   PUT    /surveys/{id}/credit                     SurveyCredit::enable(actor, id, {type, id})       -> 200 SurveyCreditChange
 *   DELETE /surveys/{id}/credit?grantor_type=&grantor_id=   SurveyCredit::disable(actor, id, {type, id})  -> 204
 *   POST   /surveys/{id}/credit/reconciliations     SurveyCredit::reconcileAs(actor, id, {type, id}|null) -> 200 SurveyCreditReconciliation
 * Statuses: unknown survey 404; a grantor the survey does not reach 422 on `grantor_id`; a caller without authority over
 * the grantor 403; a draft or archived survey 403 to a caller who does not manage it; the survey's state (no Any ORK Data
 * choice, archived, not open yet for a lower org, the kingdom has not adopted an Amtgard-wide credit) 409; turning off a
 * switch that was never on 404.
 *
 * The category is never an input (a body naming one is 422): the domain makes or reuses the survey's own category in
 * the kingdom that owns it (or Amtgard-wide), so a survey cannot be pointed at another kingdom's category. Every grant
 * goes through BonusCredit::grantFromSource, whose category rules decide it; a reconciliation never grants outside them.
 * Survey credit grants are rule-driven and positive (one bonus credit per respondent who chose Any ORK Data after the
 * credit line), not a write aimed at one player's standing, so `authority_covered` does not apply; the player-targeted
 * bonus-credit writes are W-22's. The domain busts the player class caches it changes; nothing flushes memcached.
 */
final class SurveyCreditResource
{
    #[OA\Put(
        path: '/v2/surveys/{survey_id}/credit',
        operationId: 'setSurveyCredit',
        summary: 'Turn an org\'s bonus credit on for a survey',
        description: 'Turns on the bonus credit the named kingdom or park gives respondents for this survey: from now on a respondent it covers who chooses Any ORK Data '
            . 'after the client showed the credit line gets one bonus credit, dated the day they answered, counting toward their class levels. The first switch '
            . 'makes the survey\'s own bonus-credit category in the kingdom that owns the survey (Amtgard-wide for an Amtgard-wide survey); the category is never '
            . 'chosen by the caller. Respondents already owed a credit are credited now, up to 200 or 10 seconds; the rest post later. Turning on a switch that '
            . 'is already on changes nothing and runs the backfill again. Needs create authority over the org, which the survey must reach: its own org, a kingdom '
            . 'or park below it, or a kingdom an Amtgard-wide survey reaches (422 otherwise). The survey\'s managers may set this up on a draft; for anyone else '
            . 'the survey must be open or closed (403 otherwise). 409 when the survey has no Any ORK Data choice, is archived, is not open yet (for an org below '
            . 'its owner), or, for a park on an Amtgard-wide survey, its kingdom has not turned the credit on. Counts cover only the switches the caller\'s credit '
            . 'panel shows.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyCreditInput')),
        responses: [
            new OA\Response(response: 200, description: 'The switch is on.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyCreditChangeEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 5]
    )]
    public function setSurveyCredit(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $r = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->enable_credit($ctx->actorId(), (int) $request->params['survey_id'], (string) $in['grantor_type'], (int) $in['grantor_id']));
        $cat = (int) ($r['CategoryId'] ?? 0);

        return Result::ok([
            'credit_id' => (int) $r['CreditId'],
            'bonus_credit_category_id' => $cat > 0 ? $cat : null,
            'already' => !empty($r['Already']),
            'granted' => (int) ($r['Granted'] ?? 0),
            'skipped' => (int) ($r['Skipped'] ?? 0),
            'pending' => (int) ($r['Pending'] ?? 0),
            'remaining' => (int) ($r['Remaining'] ?? 0),
        ], 'SurveyCreditChange');
    }

    #[OA\Delete(
        path: '/v2/surveys/{survey_id}/credit',
        operationId: 'deleteSurveyCredit',
        summary: 'Turn an org\'s bonus credit off for a survey',
        description: 'Turns off the bonus credit the named kingdom or park gives for this survey. Responses sent before now are still owed theirs; later ones earn '
            . 'nothing from this org. Credits already given stay (an officer revokes one at a time). Turning off a switch that is already off succeeds; one that '
            . 'was never on is 404. Needs create authority over the org (403), which the survey must reach (422); for a caller who does not manage the survey, it '
            . 'must be open or closed (403).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/SurveyId'),
            new OA\Parameter(name: 'grantor_type', in: 'query', required: true, description: 'The kind of org whose switch to turn off.', schema: new OA\Schema(type: 'string', enum: ['kingdom', 'park'], example: 'park')),
            new OA\Parameter(name: 'grantor_id', in: 'query', required: true, description: 'That kingdom or park.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 210)),
        ],
        responses: [
            new OA\Response(response: 204, description: 'The switch is off.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1]
    )]
    public function deleteSurveyCredit(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->disable_credit($ctx->actorId(), (int) $request->params['survey_id'], (string) $q['grantor_type'], (int) $q['grantor_id']));

        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/surveys/{survey_id}/credit/reconciliations',
        operationId: 'createSurveyCreditReconciliation',
        summary: 'Post the bonus credits a survey still owes',
        description: 'Posts the bonus credits owed to respondents under the survey\'s switches that are on (or were on when they answered), up to 200 or 10 seconds; '
            . 'the rest are counted in `remaining` for the hourly sweep or another call. Re-running changes nothing already posted: a player holds at most one '
            . 'credit per survey. Every credit follows its category\'s rules: none while the category is archived, none to a player whose kingdom declines outside '
            . 'credits or has not adopted an Amtgard-wide one (`skipped`), none to a banned or suspended player until the sanction lifts. For the survey\'s managers, '
            . 'or an officer with create authority over an org the survey reaches, named with `grantor_type` and `grantor_id`, while the survey is open or closed '
            . '(403 otherwise). Counts cover only the switches the caller\'s credit panel shows.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(ref: '#/components/schemas/SurveyCreditReconciliationInput')),
        responses: [
            new OA\Response(response: 200, description: 'The owed credits were posted.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyCreditReconciliationEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 5]
    )]
    public function createSurveyCreditReconciliation(Request $request, Context $ctx): Result
    {
        $in = (array) ($request->input['body'] ?? []);
        $type = array_key_exists('grantor_type', $in);
        if ($type !== array_key_exists('grantor_id', $in)) {
            throw SurveyWriteSupport::invalid('body.' . ($type ? 'grantor_id' : 'grantor_type'), 'required', 'Send grantor_type and grantor_id together, or neither.');
        }
        $grantor = $type ? ['type' => (string) $in['grantor_type'], 'id' => (int) $in['grantor_id']] : null;
        $r = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->reconcile_credit($ctx->actorId(), (int) $request->params['survey_id'], $grantor));

        return Result::ok([
            'granted' => (int) ($r['Granted'] ?? 0),
            'skipped' => (int) ($r['Skipped'] ?? 0),
            'pending' => (int) ($r['Pending'] ?? 0),
            'remaining' => (int) ($r['Remaining'] ?? 0),
        ], 'SurveyCreditReconciliation');
    }
}
