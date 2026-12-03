<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\RecommendationWriteSupport;

/**
 * Recommendations write, part 3 (catalog section 10, W-15.3): seconds (supporting voices) on a recommendation.
 *
 * The parent recommendation passes the read gate first (RecommendationMapping::requireVisible, 404, P3-38a). A
 * `second_id` under another recommendation is 404 from the policy: its `rec_second` fact is nested, with `parent`
 * on the path recommendation, inside the `recommendation` fact that names the park, and a nested fact checks its
 * parent when it is read, so every caller gets 404 for it (item 7). PATCH and DELETE admit the supporter (`self` on
 * the second's supporter) or an officer with create over the recommended player's park (the domain's WithdrawSecond
 * rule); PATCH is then the supporter's alone (ApiDataRecommendations::edit_second, 403). Anyone else gets 404: the
 * `self` leaf reads a parentless fact (G-05).
 *
 * One second per player per recommendation (the domain, the table's unique key, and a named lock so a concurrent pair
 * answers 409): one player cannot stack seconds. The recommended player cannot second (403).
 *
 * Domain request keys (P3-12): AddSecondToRecommendation Token, RecommendationsId, Notes; EditSecondNotes Token,
 * RecommendationSecondsId, Notes; WithdrawSecond Token, RecommendationSecondsId. The read-back is
 * Player::seconds_for_recommendations through the Phase 2 mapper (P3-14).
 */
final class RecommendationsSecondsWriteResource extends RecommendationMapping
{
    private const CHILD_POLICY = ['any' => [
        ['name' => 'self', 'player' => ['fact' => 'rec_second', 'id' => 'path.second_id', 'field' => 'author_id']],
        [
            'name' => 'park',
            'id' => [
                'fact' => 'recommendation',
                'id' => ['fact' => 'rec_second', 'id' => 'path.second_id', 'field' => 'rec_id', 'parent' => 'path.recommendation_id'],
                'field' => 'park_id',
            ],
            'role' => 'create',
        ],
    ]];

    #[OA\Post(
        path: '/v2/recommendations/{recommendation_id}/seconds',
        operationId: 'createRecommendationSecond',
        summary: 'Second a recommendation',
        description: 'Adds your second (a supporting voice, with optional notes) to a live recommendation and returns it. Any signed-in player '
            . 'who can see the recommendation may, once: 409 when you already seconded it, wrote it (change its reason instead), or have your '
            . 'own recommendation for the same award and rank; 403 for the recommended player. A second you withdrew comes back with the new '
            . 'notes. 404 when the recommendation does not exist, is dismissed, or you may not see it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/RecommendationSecondInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The second was recorded.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the new second.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/RecommendationSecondEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'recommendations:write', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-max-body' => 4096, 'ork-replaces' => ['Player/AddSecondToRecommendation']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        self::requireVisible($ctx, $recId);
        $notes = trim((string) ($request->input['body']['notes'] ?? ''));
        $r = RecommendationWriteSupport::unwrap($ctx->domain(\ApiDataRecommendations::class)->add_second($ctx->actorId(), $ctx->token(), $recId, $notes));
        $secondId = (int) $r['SecondId'];
        $data = $this->secondOf($ctx, $recId, $secondId);
        return Result::created($data, 'RecommendationSecond', "/api/v2/recommendations/$recId/seconds/$secondId", Subject::player($data['supporter_id']));
    }

    #[OA\Patch(
        path: '/v2/recommendations/{recommendation_id}/seconds/{second_id}',
        operationId: 'updateRecommendationSecond',
        summary: 'Change the notes of my second',
        description: 'Changes the notes of your own second on a live recommendation and returns it. Only its supporter may (403 for the '
            . 'recommended player\'s park officers, who may withdraw it but not reword it). 404 for a second that does not exist, is withdrawn, '
            . 'belongs to another recommendation or someone else, or whose recommendation you may not see.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId'), new OA\Parameter(ref: '#/components/parameters/SecondId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/RecommendationSecondPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The second.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationSecondEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:write', 'ork-policy' => self::CHILD_POLICY, 'ork-cost' => 1, 'ork-max-body' => 4096, 'ork-replaces' => ['Player/EditSecondNotes']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        $secondId = (int) $request->params['second_id'];
        self::requireVisible($ctx, $recId);
        $in = (array) $request->input['body'];
        if (array_key_exists('notes', $in)) {
            RecommendationWriteSupport::unwrap(
                $ctx->domain(\ApiDataRecommendations::class)->edit_second($ctx->actorId(), $ctx->token(), $secondId, trim((string) ($in['notes'] ?? ''))),
                'Second not found'
            );
        }
        $data = $this->secondOf($ctx, $recId, $secondId);
        return Result::ok($data, 'RecommendationSecond', Subject::player($data['supporter_id']));
    }

    #[OA\Delete(
        path: '/v2/recommendations/{recommendation_id}/seconds/{second_id}',
        operationId: 'deleteRecommendationSecond',
        summary: 'Withdraw a second',
        description: 'Withdraws a second on a live recommendation. Its supporter, and officers with create authority over the recommended '
            . 'player\'s park, may. 404 for a second that does not exist, is already withdrawn, belongs to another recommendation, or whose '
            . 'recommendation you may not see, and for anyone else.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/RecommendationId'), new OA\Parameter(ref: '#/components/parameters/SecondId')],
        responses: [
            new OA\Response(response: 204, description: 'The second was withdrawn.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:write', 'ork-policy' => self::CHILD_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Player/WithdrawSecond']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        $recId = (int) $request->params['recommendation_id'];
        self::requireVisible($ctx, $recId);
        RecommendationWriteSupport::unwrap(
            $ctx->domain(\ApiDataRecommendations::class)->withdraw_second($ctx->token(), (int) $request->params['second_id']),
            'Second not found'
        );
        return Result::noContent();
    }

    /** One active second as GET …/seconds lists it (the uncached in-process reader, after the gate). */
    private function secondOf(Context $ctx, int $recId, int $secondId): array
    {
        $by = (array) DomainResult::raw($ctx->domain(\Player::class)->seconds_for_recommendations([$recId], $ctx->actorId()))->payload();
        foreach ((array) ($by[$recId] ?? []) as $s) {
            if ((int) $s['RecommendationSecondsId'] === $secondId) {
                return self::second($s);
            }
        }
        throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'second missing after the write');
    }
}
