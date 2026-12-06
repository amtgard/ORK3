<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\RecommendationWriteSupport;

/**
 * Recommendations write, part 1 (catalog section 10, W-15.1): recommend, change the reason, dismiss, restore.
 *
 * Every `/{recommendation_id}` write first runs the read gate (RecommendationMapping::requireVisible: Monarchy Only,
 * liveness, a suspended recipient, the private-kingdom gate) and answers 404 for a recommendation the caller may not
 * see (P3-38a). The domain then applies its own rule; ApiDataRecommendations maps its refusals to the standard status
 * (P3-06; the per-call map is in each wrapper's docblock). The 200 and 201 bodies are the Recommendation GET
 * returns, read through the same uncached reader and mapper (P3-14).
 *
 * Domain request keys (P3-12): AddAwardRecommendation Token, MundaneId, KingdomAwardId, AwardId (0), Rank, Reason,
 * Anonymous, MonarchyOnly (never FromProfile); EditAwardRecommendationReason Token, RecommendationsId, Reason;
 * DeleteAwardRecommendation Token, RecommendationsId (never Granted); RestoreAwardRecommendation Token,
 * RecommendationsId.
 */
final class RecommendationsWriteResource extends RecommendationMapping
{
    #[OA\Post(
        path: '/v2/recommendations',
        operationId: 'createRecommendation',
        summary: 'Recommend a player for an award',
        description: 'Records your recommendation of another player for an award of their kingdom (or of its parent kingdom) and returns it. '
            . 'Any signed-in player may recommend; you are always the recommender. A ladder award takes a rank up to the ladder\'s top rank; '
            . 'an award without ranks takes none. `anonymous` hides your name from everyone but ORK admins. `monarchy_only` is for officers '
            . 'of the player\'s park or kingdom only: the level is set by your own authority over the player (park or kingdom). Answers 409 '
            . 'when you already recommended the same award and rank, the player already holds it, or a ladder is complete; 403 for a '
            . 'Legend (In Memoriam), who is honored through their profile page. A player of a kingdom that keeps recommendations private '
            . 'may be recommended; the recommendation is then visible to you and that kingdom\'s officers. Send an optional '
            . '`Idempotency-Key` so a retry records no second recommendation.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(
                name: 'Idempotency-Key',
                in: 'header',
                required: false,
                description: 'Optional client-chosen unique key (a UUID is ideal). A retry with the same key and body replays the stored response with `Idempotent-Replayed: true`; a different body under the same key is `422 idempotency_key_reuse`.',
                schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, example: '6f1c2a5e-4b7d-4c1e-9a3f-2d8e7b6c5a41')
            ),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/RecommendationInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The recommendation was recorded.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the new recommendation.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/RecommendationEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'recommendations:write', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1,
            'ork-idempotent' => 'optional', 'ork-max-body' => 4096, 'ork-replaces' => ['Player/AddAwardRecommendation'],
        ]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $r = RecommendationWriteSupport::unwrap($ctx->domain(\ApiDataRecommendations::class)->add_recommendation($ctx->actorId(), $ctx->token(), [
            'player_id' => (int) $in['player_id'],
            'kingdom_award_id' => (int) $in['kingdom_award_id'],
            'rank' => (int) ($in['rank'] ?? 0),
            'reason' => trim((string) $in['reason']),
            'anonymous' => !empty($in['anonymous']),
            'monarchy_only' => !empty($in['monarchy_only']),
        ]));
        $id = (int) $r['RecommendationId'];
        [$data, $subject] = self::readBack($ctx, $id);
        return Result::created($data, 'Recommendation', "/api/v2/recommendations/$id", $subject);
    }

    #[OA\Patch(
        path: '/v2/recommendations/{recommendation_id}',
        operationId: 'updateRecommendation',
        summary: 'Change the reason of my recommendation',
        description: 'Changes the reason of a live recommendation and returns it. Only its recommender may (403 for anyone else who can see '
            . 'it); 404 when it does not exist, is dismissed, or you may not see it. Nothing else changes here: Monarchy Only, snooze, '
            . 'pass-to-local and dismissal have their own operations.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/RecommendationPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The recommendation.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-max-body' => 4096, 'ork-replaces' => ['Player/EditAwardRecommendationReason']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        self::requireVisible($ctx, $recId);
        $in = (array) $request->input['body'];
        if (array_key_exists('reason', $in)) {
            RecommendationWriteSupport::unwrap($ctx->domain(\ApiDataRecommendations::class)->edit_reason($ctx->actorId(), $ctx->token(), $recId, trim((string) $in['reason'])));
        }
        [$data, $subject] = self::readBack($ctx, $recId);
        return Result::ok($data, 'Recommendation', $subject);
    }

    #[OA\Delete(
        path: '/v2/recommendations/{recommendation_id}',
        operationId: 'deleteRecommendation',
        summary: 'Dismiss a recommendation',
        description: 'Dismisses a live recommendation (a soft delete: officers see it among the dismissed ones and can restore it); its seconds '
            . 'are withdrawn with it. Its recommender, the recommended player, and officers with create authority over the player\'s park may '
            . 'dismiss it (403 for anyone else who can see it). A dismissal here is never recorded as a grant: no "granted" notice is sent. '
            . '404 when it does not exist, is already dismissed, or you may not see it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId')],
        responses: [
            new OA\Response(response: 204, description: 'The recommendation was dismissed.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-replaces' => ['Player/DeleteAwardRecommendation']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        self::requireVisible($ctx, $recId);
        RecommendationWriteSupport::unwrap($ctx->domain(\ApiDataRecommendations::class)->dismiss_rec($ctx->token(), $recId));
        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/recommendations/{recommendation_id}/restore',
        operationId: 'restoreRecommendation',
        summary: 'Restore a dismissed recommendation',
        description: 'Makes a dismissed recommendation live again, with the seconds that were withdrawn together with it, and returns it. '
            . 'Officers with create authority over the recommended player\'s park may. A live recommendation is returned unchanged. For a '
            . 'dismissed recommendation anyone else gets 404, as for one that does not exist; for a live one they can see, 403. Only a '
            . 'dismissal can be undone: a recommendation closed as granted (by a grant, a finalized court line or a cluster resolution), or '
            . 'one whose award and rank the player has been given on or after the day it was made, is 409 and stays closed. A recommendation '
            . 'closed as granted reopens only when a grant of that award at its rank or higher was revoked and none stands; one '
            . 'closed by a grant of a lower rank or another award, or by an undated grant, stays closed.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId')],
        responses: [
            new OA\Response(response: 200, description: 'The recommendation, live.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-replaces' => ['Player/RestoreAwardRecommendation']]
    )]
    public function restore(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        $rec = self::requireVisible($ctx, $recId, 'path.recommendation_id', true);
        RecommendationWriteSupport::unwrap($ctx->domain(\ApiDataRecommendations::class)->restore_rec($ctx->actorId(), $ctx->token(), $recId, (bool) $rec['Deleted']));
        [$data, $subject] = self::readBack($ctx, $recId);
        return Result::ok($data, 'Recommendation', $subject);
    }
}
