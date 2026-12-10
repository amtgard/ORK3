<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;

/**
 * Recommendations read, part 2 (catalog section 10, R-15.2): one recommendation and its seconds.
 *
 * Both answer 404, never 403, for a recommendation the caller may not see, so neither is an existence oracle: the gate
 * is RecommendationMapping::requireVisible (Monarchy Only; a dismissed recommendation or a suspended recipient is not
 * live; the P2-13 private-kingdom gate, without which rec ids, being sequential, would read a private kingdom one by
 * one). Officers list dismissed ones through /recommendations/deleted.
 * Seconds are fetched only after all three, through the in-process reader `seconds_for_recommendations` (the
 * JSON-exposed GetSecondsForRecommendations drops Monarchy Only recommendations the caller already proved it may see).
 */
final class RecommendationsItemResource extends RecommendationMapping
{
    /** One recommendation's seconds: one per player at most; the dev snapshot maximum is far below this. */
    private const MAX_SECONDS = 500;

    #[OA\Get(
        path: '/v2/recommendations/{recommendation_id}',
        operationId: 'getRecommendation',
        summary: 'Get one award recommendation',
        description: 'Returns one live recommendation: the recommended player, the award and rank, the reason, the recommender (null when '
            . 'anonymous, except for admins) and its state. Answers 404 when the recommendation does not exist, is dismissed, or the '
            . 'caller may not see it: Monarchy Only recommendations are for the officers they are meant for and their author, and a '
            . 'kingdom that keeps its recommendations private shows them only to its officers with create authority, admins and the author. '
            . 'Needs a signed-in caller. A recommendation closed as granted is no longer live and answers 404 too; the grant\'s response (`recommendations_resolved`) says which recommendations it closed.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId')],
        responses: [
            new OA\Response(response: 200, description: 'The recommendation.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        self::requireVisible($ctx, $recId);
        $row = self::recommendationRow($ctx, $recId);
        if ($row === null) {
            throw self::recNotFound();
        }
        return Result::ok(self::recommendation($row, self::viewerIsAdmin($ctx)), 'Recommendation', Subject::player((int) $row['MundaneId']));
    }

    #[OA\Get(
        path: '/v2/recommendations/{recommendation_id}/seconds',
        operationId: 'listRecommendationSeconds',
        summary: 'List the seconds on a recommendation',
        description: 'Returns the active seconds (supporting voices) on one live recommendation, oldest first, with each supporter and their '
            . 'notes (at most 500). Answers 404 whenever the recommendation itself would (see getRecommendation): the seconds are read only '
            . 'after the caller is shown to be allowed to see it. Needs a signed-in caller.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId')],
        responses: [
            new OA\Response(response: 200, description: 'The seconds, oldest first.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationSecondListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Player/GetSecondsForRecommendations']]
    )]
    public function seconds(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        self::requireVisible($ctx, $recId);
        // Only now, with the parent proven visible: the unfiltered in-process reader.
        $by = (array) DomainResult::raw($ctx->domain(\Player::class)->seconds_for_recommendations([$recId], $ctx->actorId()))->payload();
        $items = array_map(self::second(...), array_slice((array) ($by[$recId] ?? []), 0, self::MAX_SECONDS));

        return Result::collection($items, 'RecommendationSecond', null, static fn (array $s): Subject => Subject::player((int) $s['supporter_id']), ['count' => count($items)]);
    }
}
