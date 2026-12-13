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
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\PlayerModerationState;

/**
 * Player moderation writes III (W-02.3, catalog section 3): merges and moves. Both are actions that create no
 * addressable record, so they answer 200 with the outcome (catalog section 0). Each has two policy entries:
 *   - merge, under `all`: officer (edit) of the surviving player and of the merged one; the domain then applies its own
 *     rule (park edit within a park, kingdom edit across parks, ORK admin across kingdoms);
 *   - move, under `any`: park create over the player's current park (a parentless player fact, so a refusal is 404,
 *     P3-21) or over the destination park. Either end is enough, exactly as `Player::MovePlayer` and the website
 *     (the user's decision of 2026-10-04 recorded there; orchestrator ruling on W-02).
 *
 * Both go through `ApiDataPlayerModeration` (merge: the source-authority refusal of P3-25d: grants, officer seats, owned events and the status map; move: the
 * `Waivered` reset and the roster busts). Domain request keys sent (P3-12): `Token`, `FromMundaneId`, `ToMundaneId`;
 * `Token`, `MundaneId`, `ParkId`, `Waivered` (always 0).
 */
final class PlayerModerationTransfersWriteResource
{
    private const MERGE_POLICY = ['all' => [
        ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'],
        ['name' => 'player.officer', 'player' => 'body.from_player_id', 'role' => 'edit'],
    ]];

    private const MOVE_POLICY = ['any' => [
        ['name' => 'park', 'id' => ['fact' => 'player', 'id' => 'path.player_id', 'field' => 'park_id'], 'role' => 'create'],
        ['name' => 'park', 'id' => 'body.park_id', 'role' => 'create'],
    ]];

    #[OA\Post(
        path: '/v2/players/{player_id}/merges',
        operationId: 'mergePlayer',
        summary: 'Merge a duplicate player record into this player',
        description: 'Moves every record of `from_player_id` (attendance, awards, notes, dues, units, recommendations, grants and the '
            . 'rest) to the path player and deletes the duplicate, then returns both ids. Officers with edit authority over both '
            . 'players may call it; the ORK then requires park edit authority when both share a park, kingdom edit authority '
            . 'when they share a kingdom, and an ORK admin across kingdoms (403 otherwise). A duplicate that holds any authorization '
            . 'grant or officer seat, or owns an event, is refused with 409 unless the caller is an ORK admin (stricter than the website). '
            . 'Two Legends merge only for someone who may manage both; a Legend and a non-Legend never (403). Not transactional: '
            . 'the ORK rewrites about thirty tables in turn. Requires an `Idempotency-Key`, so a retry sent while the first request '
            . 'still runs is `409 idempotency_in_progress`; once the merge went through, a retry with the same key and body replays '
            . 'the stored answer, and any other request for the duplicate is 404 because it no longer exists. An ORK admin acts through a secret key '
            . 'with `admin:write`.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerMergeInput')),
        responses: [
            new OA\Response(response: 200, description: 'The merge went through.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerMergeOutcomeEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => self::MERGE_POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-replaces' => ['Player/MergePlayer']]
    )]
    public function merge(Request $request, Context $ctx): Result
    {
        $toId = $request->params['player_id'];
        $fromId = $request->input['body']['from_player_id'];
        if ($fromId === $toId) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', '1 field failed validation.', [
                ['field' => 'body.from_player_id', 'code' => 'conflict', 'message' => 'A player cannot be merged into themselves.'],
            ]);
        }
        DomainResult::flat($ctx->domain(\ApiDataPlayerModeration::class)->merge_player($toId, $fromId, $ctx->actorId(), $ctx->token()))->orThrow();

        return Result::ok(['player_id' => $toId, 'merged_player_id' => $fromId], 'PlayerMergeOutcome', Subject::player($toId));
    }

    #[OA\Post(
        path: '/v2/players/{player_id}/moves',
        operationId: 'movePlayer',
        summary: 'Move a player to another home park',
        description: 'Moves the player to `park_id` (and that park\'s kingdom), sets their park membership date to today and clears '
            . 'their waiver flag, as the website does, then returns the new home. The caller needs park create authority over '
            . 'either the player\'s current park or the destination, as on the website (a kingdom officer with create authority '
            . 'covers its parks); any other caller gets 404. A Legend moves only by an ORK admin (403). Moving a '
            . 'player to the park they already live at is 422, so a retry after a move that went through is 422 too; an unknown destination park is 404. A player who holds a grant or officer seat the caller does not hold or cover is 403 (a global admin only by an admin). An ORK admin acts through a secret key with `admin:write`. An officer with authority over either the source or the destination park may move an ordinary player and then set that player\'s credentials, as on the website; players who hold grants or officer seats are protected. Report '
            . 'aggregates pick the move up when their server cache expires (up to 10 minutes).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerMoveInput')),
        responses: [
            new OA\Response(response: 200, description: 'The player\'s new home.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerMoveOutcomeEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => self::MOVE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Player/MovePlayer']]
    )]
    public function move(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $parkId = $request->input['body']['park_id'];
        // under `any`, an officer of the current park passes without the destination being read: 404 for an unknown one
        Exists::park($ctx, $parkId);
        if (PlayerModerationState::read($ctx, $playerId)['park_id'] === $parkId) {
            // the domain would still clear the waiver and reset the membership date
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', '1 field failed validation.', [
                ['field' => 'body.park_id', 'code' => 'conflict', 'message' => 'The player already lives at this park.'],
            ]);
        }
        DomainResult::flat($ctx->domain(\ApiDataPlayerModeration::class)->move_player($playerId, $parkId, $ctx->actorId(), $ctx->token()))->orThrow();

        $s = PlayerModerationState::read($ctx, $playerId);
        return Result::ok([
            'player_id' => $playerId,
            'park_id' => $s['park_id'],
            'kingdom_id' => $s['kingdom_id'],
            'waivered' => $s['waivered'],
        ], 'PlayerMoveOutcome', Subject::player($playerId));
    }
}
