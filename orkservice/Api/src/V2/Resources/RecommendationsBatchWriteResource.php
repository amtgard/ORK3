<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\RecommendationWriteSupport;

/**
 * Recommendations write, part 4 (catalog section 10, W-15.4): the Recommendations Manager's bulk actions, and closing
 * the recommendations an award fulfilled.
 *
 * Batches (P3-38e): policy `court.scope` on the body's kingdom and park, the pair the website's Manager route carries
 * (controller.Recommendations.php bulk, Court::canManage). Each id is then handled exactly as its single operation
 * handles it, and answers on its own (per-id `ok` or the error code that operation would give): it must lie in the
 * batch's scope (the recipient homed in the park, or in the kingdom or a principality its lists fold in; stricter
 * than the website, which takes any id), pass the read gate (RecommendationMapping::requireVisible, P3-38a; its
 * private-kingdom answer is asked once per kingdom), and then the same ApiDataRecommendations call. Out of scope,
 * unknown and hidden all read `not_found`. At most 1000 ids (the schema), no repeats.
 *
 * Cluster resolutions (P3-38d): policy any[kingdom create, park create] over the player of `body.player_id`, a
 * fact-derived subject, so every refusal is 404 (P3-21, H-02 RT-27). When the player's kingdom keeps recommendations
 * private, the caller also needs kingdom create there (the read gate's private-kingdom step; 404 otherwise).
 * ApiDataRecommendations::resolve_cluster checks the award is the player's, needs a grant of the honor dated on or
 * after the oldest open recommendation (409), closes only the recommendations the caller may see that the grant
 * fulfilled (made on or before it), and runs under the honor's grant lock.
 *
 * Domain request keys (P3-12): as the single operations (W-15.1, W-15.2) per action, snooze with ScopeKingdomId and
 * ScopeParkId 0 for a kingdom batch or ScopeParkId for a park batch; cluster resolution DeleteAwardRecommendation
 * Token, RecommendationsId, Granted (1, fixed in the wrapper) per closed member.
 */
final class RecommendationsBatchWriteResource extends RecommendationMapping
{
    #[OA\Post(
        path: '/v2/recommendations/batches',
        operationId: 'createRecommendationBatch',
        summary: 'Apply one action to many recommendations',
        description: 'Applies one triage action (dismiss, restore, snooze, unsnooze, pass to local, take back from local, hide as Monarchy Only, '
            . 'make visible) to up to 1000 recommendations of one kingdom or park, as the Recommendations Manager does. Needs court authority '
            . 'over that kingdom or park. Each recommendation is handled as its single operation would handle it and gets its own outcome, '
            . 'so some may be refused while the rest are applied: one outside the kingdom or park, unknown, not live (except for `restore`) '
            . 'or not visible to you reads `not_found`, and the single operation\'s own authority rule still applies (for example, passing '
            . 'to local needs kingdom authority). A kingdom batch snoozes until the kingdom\'s next Crown, a park batch until the park\'s '
            . 'next monarchy. A kingdom batch reaches its principalities\' recommendations only when the kingdom\'s statistics include them '
            . '(the kingdom setting that rolls principalities into its lists); otherwise they read `not_found`. Send `kingdom_id`, '
            . '`park_id`, or both (the park must lie in the kingdom); neither is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/RecommendationBatchInput')),
        responses: [
            new OA\Response(response: 200, description: 'The outcome for each recommendation.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationBatchResultEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'recommendations:write', 'ork-policy' => ['name' => 'court.scope', 'kingdom' => 'body.kingdom_id', 'park' => 'body.park_id'],
            'ork-cost' => 25, 'ork-max-body' => 32768,
        ]
    )]
    public function batch(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $action = (string) $in['action'];
        $kingdomId = (int) ($in['kingdom_id'] ?? 0);
        $parkId = (int) ($in['park_id'] ?? 0);
        $data = $ctx->domain(\ApiDataRecommendations::class);
        $memo = [];
        $results = [];
        $ok = 0;
        foreach ($in['recommendation_ids'] as $rawId) {
            $recId = (int) $rawId;
            try {
                $row = $data->rec_row($recId);
                if ($row === null || !$data->in_scope($row['kingdom_id'], $row['park_id'], $kingdomId, $parkId)) {
                    throw self::recNotFound();
                }
                $rec = self::requireVisible($ctx, $recId, $recId, $action === 'restore', $memo);
                RecommendationWriteSupport::unwrap($this->apply($ctx, $data, $action, $recId, (bool) $rec['Deleted'], $kingdomId, $parkId));
                $results[] = ['recommendation_id' => $recId, 'ok' => true, 'code' => null, 'detail' => null];
                $ok++;
            } catch (Problem $p) {
                $results[] = ['recommendation_id' => $recId, 'ok' => false, 'code' => $p->errorCode, 'detail' => $p->detail ?? $p->getMessage()];
            } catch (\Throwable $e) {
                error_log('RecommendationsBatchWriteResource: ' . $action . ' of recommendation ' . $recId . ' failed: ' . $e->getMessage());
                $results[] = ['recommendation_id' => $recId, 'ok' => false, 'code' => ErrorCodes::INTERNAL_ERROR, 'detail' => null];
            }
        }
        return Result::ok(['action' => $action, 'ok' => $ok, 'failed' => count($results) - $ok, 'results' => $results], 'RecommendationBatchResult', Subject::none());
    }

    #[OA\Post(
        path: '/v2/recommendations/cluster-resolutions',
        operationId: 'createRecommendationClusterResolution',
        summary: 'Close the recommendations an award fulfilled',
        description: 'After granting an award without naming the recommendation it came from, closes the open recommendations for that honor '
            . '(the player, the kingdom award and the rank) that the grant fulfilled, as granted; their recommenders and seconds are notified. '
            . 'Granting with `recommendation_id` does this already. Needs create authority over the player\'s kingdom or park, and, when the '
            . 'player\'s kingdom keeps recommendations private, over that kingdom; anyone else gets 404. The kingdom award must be one of the '
            . 'player\'s own kingdom or its parent kingdom (422). The player must hold the honor, not revoked, given on or after the oldest '
            . 'open recommendation you can see (409): an older instance of a repeatable award fulfils nothing recommended since, and nobody '
            . 'is told an award was granted that was not. Only recommendations made on or before the newest grant are closed; newer ones, '
            . 'and Monarchy Only ones above your level, stay open (`remaining` counts the newer ones you can see). Running it again closes '
            . 'nothing more.',
        security: [['orkKey' => [], 'bearer' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/RecommendationClusterResolutionInput')),
        responses: [
            new OA\Response(response: 200, description: 'The recommendations closed and left.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationClusterResolutionEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'recommendations:write',
            'ork-policy' => ['any' => [
                ['name' => 'kingdom', 'id' => ['fact' => 'player', 'id' => 'body.player_id', 'field' => 'kingdom_id'], 'role' => 'create'],
                ['name' => 'park', 'id' => ['fact' => 'player', 'id' => 'body.player_id', 'field' => 'park_id'], 'role' => 'create'],
            ]],
            'ork-cost' => 5, 'ork-max-body' => 4096, 'ork-replaces' => ['Player/ResolveRecommendationCluster'],
        ]
    )]
    public function resolveCluster(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $playerId = (int) $in['player_id'];
        $kaId = (int) $in['kingdom_award_id'];
        $rank = (int) ($in['rank'] ?? 0);
        // The read gate's private-kingdom step (requireVisible, P2-13) for the whole cluster: the recipient's kingdom
        // keeps its recommendations private, so only its create officers may close them (404 otherwise, fix round 1 I-3).
        $scope = $ctx->playerScope($playerId);
        if ($scope !== null && !self::recsPublic($ctx, (int) $scope['kingdom_id'])) {
            $ctx->authorize(['name' => 'kingdom', 'id' => ['fact' => 'player', 'id' => 'body.player_id', 'field' => 'kingdom_id'], 'role' => 'create'], true);
        }
        $r = RecommendationWriteSupport::unwrap($ctx->domain(\ApiDataRecommendations::class)->resolve_cluster($ctx->actorId(), $ctx->token(), $playerId, $kaId, $rank), 'Player not found');
        return Result::ok([
            'player_id' => $playerId, 'kingdom_award_id' => $kaId, 'rank' => $rank,
            'resolved' => (int) $r['Resolved'], 'remaining' => (int) $r['Remaining'],
        ], 'RecommendationClusterResolution', Subject::none());
    }

    /** The single operation's ApiDataRecommendations call for one batch member. */
    private function apply(Context $ctx, \ApiDataRecommendations $data, string $action, int $recId, bool $dismissed, int $kingdomId, int $parkId): array
    {
        $token = $ctx->token();
        return match ($action) {
            'dismiss' => $data->dismiss_rec($token, $recId),
            'restore' => $data->restore_rec($ctx->actorId(), $token, $recId, $dismissed),
            'snooze' => $parkId > 0 ? $data->snooze_rec($token, $recId, 0, $parkId) : $data->snooze_rec($token, $recId, $kingdomId, 0),
            'unsnooze' => $data->unsnooze_rec($token, $recId),
            'pass_to_local' => $data->set_passed_to_local($token, $recId, true),
            'unpass_to_local' => $data->set_passed_to_local($token, $recId, false),
            'hide' => $data->set_monarchy_only($token, $recId, true),
            'unhide' => $data->set_monarchy_only($token, $recId, false),
            default => ['Status' => 4, 'Detail' => 'Unknown action.'],
        };
    }
}
