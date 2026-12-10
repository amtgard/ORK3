<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\RecommendationWriteSupport;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Recommendations write, part 2 (catalog section 10, W-15.2): the officer's triage state of one recommendation:
 * snooze, Monarchy Only, pass to local. Policy `domain`: the read gate (RecommendationMapping::requireVisible, 404 for
 * a recommendation the caller may not see, P3-38a) runs first, then the domain's own authority rule (snooze: edit over
 * the recipient's park; Monarchy Only: an officer over the recipient, at the stored level to lift it; pass to local:
 * create over the recipient's kingdom). ApiDataRecommendations maps its refusals (P3-06).
 *
 * Domain request keys (P3-12): SnoozeAwardRecommendation Token, RecommendationsId, and ScopeKingdomId with ScopeParkId 0,
 * or ScopeParkId; UnsnoozeAwardRecommendation Token, RecommendationsId; SetRecommendationMonarchyOnly Token,
 * RecommendationsId, Hidden; SetRecommendationPassedToLocal Token, RecommendationsId, Passed.
 */
final class RecommendationsStateWriteResource extends RecommendationMapping
{
    #[OA\Put(
        path: '/v2/recommendations/{recommendation_id}/snooze',
        operationId: 'setRecommendationSnooze',
        summary: 'Snooze a recommendation until the next reign',
        description: 'Hides a live recommendation from the officers\' working list until the Monarch or Regent of the chosen scope changes: '
            . 'a kingdom (the recommended player\'s, or its parent kingdom\'s) or the player\'s park; with neither, the player\'s park. Officers '
            . 'with edit authority over the player\'s park may (403 otherwise). 409 when the scope has no Monarch or Regent recorded, since '
            . 'such a snooze could never lift; 422 for a scope that is not the player\'s. Snoozing again replaces the snooze. 404 when the '
            . 'recommendation does not exist, is dismissed, or you may not see it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/RecommendationSnoozeInput')),
        responses: [
            new OA\Response(response: 204, description: 'The recommendation is snoozed.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-replaces' => ['Player/SnoozeAwardRecommendation']]
    )]
    public function snooze(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        $in = (array) $request->input['body'];
        $kingdomId = 0;
        $parkId = 0;
        if (isset($in['kingdom_id']) || isset($in['park_id'])) {
            $which = WriteSupport::exactlyOne($in, ['kingdom_id', 'park_id']);
            $which === 'kingdom_id' ? $kingdomId = (int) $in['kingdom_id'] : $parkId = (int) $in['park_id'];
        }
        self::requireVisible($ctx, $recId);
        RecommendationWriteSupport::unwrap($ctx->domain(\ApiDataRecommendations::class)->snooze_rec($ctx->token(), $recId, $kingdomId, $parkId));
        return Result::noContent();
    }

    #[OA\Delete(
        path: '/v2/recommendations/{recommendation_id}/snooze',
        operationId: 'deleteRecommendationSnooze',
        summary: 'Wake a snoozed recommendation',
        description: 'Ends the snooze of a live recommendation now, so it is back on the officers\' working list. Officers with edit authority '
            . 'over the recommended player\'s park may (403 otherwise). A recommendation that is not snoozed is left as it is (204). 404 when '
            . 'the recommendation does not exist, is dismissed, or you may not see it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId')],
        responses: [
            new OA\Response(response: 204, description: 'The recommendation is not snoozed.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-replaces' => ['Player/UnsnoozeAwardRecommendation']]
    )]
    public function unsnooze(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        self::requireVisible($ctx, $recId);
        RecommendationWriteSupport::unwrap($ctx->domain(\ApiDataRecommendations::class)->unsnooze_rec($ctx->token(), $recId));
        return Result::noContent();
    }

    #[OA\Put(
        path: '/v2/recommendations/{recommendation_id}/visibility',
        operationId: 'setRecommendationVisibility',
        summary: 'Make a recommendation Monarchy Only, or visible again',
        description: 'Sets whether a live recommendation is Monarchy Only. Hiding uses your own level (a park officer of the recommended '
            . 'player hides it for park and kingdom officers, a kingdom officer for kingdom officers only) and never lowers a higher hide '
            . 'already set. Making it visible again needs an officer at its stored level. Only officers of the player\'s park or kingdom '
            . '(and ORK admins) may (403 for anyone else who can see it; the recommended player never sees a hidden one). Setting the '
            . 'state it already has changes nothing. 404 when the recommendation does not exist, is dismissed, or you may not see it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/RecommendationVisibilityInput')),
        responses: [
            new OA\Response(response: 204, description: 'The visibility is set.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-replaces' => ['Player/SetRecommendationMonarchyOnly']]
    )]
    public function visibility(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        self::requireVisible($ctx, $recId);
        $hidden = (bool) $request->input['body']['monarchy_only'];
        RecommendationWriteSupport::unwrap($ctx->domain(\ApiDataRecommendations::class)->set_monarchy_only($ctx->token(), $recId, $hidden));
        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/recommendations/{recommendation_id}/pass-to-local',
        operationId: 'passRecommendationToLocal',
        summary: 'Pass a recommendation to the player\'s park, or take it back',
        description: 'Hands a live recommendation from the kingdom to the recommended player\'s park to award (`passed: true`; the park\'s '
            . 'officers are notified the first time), or takes it back (`passed: false`), and returns it. A kingdom-level Monarchy Only '
            . 'recommendation passed down is seen by the park\'s officers too, until taken back. Officers with create authority over the '
            . 'player\'s kingdom (or its parent kingdom) may (403 otherwise). 404 when the recommendation does not exist, is dismissed, or '
            . 'you may not see it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/RecommendationPassToLocalInput')),
        responses: [
            new OA\Response(response: 200, description: 'The recommendation.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-replaces' => ['Player/SetRecommendationPassedToLocal']]
    )]
    public function passToLocal(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        self::requireVisible($ctx, $recId);
        $passed = (bool) $request->input['body']['passed'];
        RecommendationWriteSupport::unwrap($ctx->domain(\ApiDataRecommendations::class)->set_passed_to_local($ctx->token(), $recId, $passed));
        [$data, $subject] = self::readBack($ctx, $recId);
        return Result::ok($data, 'Recommendation', $subject);
    }
}
