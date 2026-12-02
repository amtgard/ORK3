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
use Ork\Api\V2\Support\PlayerMapping;

/**
 * Players write I, custom milestones (W-01.3, catalog section 3: self(player_id)). The domain methods check the same
 * rule themselves (the token's player must be the path player). A milestone id under another player is 404 from the
 * policy's `milestone` fact with `parent` (P3-13), never resolved here.
 *
 * Domain calls (P3-06): AddCustomMilestone, UpdateCustomMilestone, DeleteCustomMilestone are flat standard
 * (Success | InvalidParameter 4 | NoAuthorization 5) -> orThrow; a profanity refusal (4, Detail `Description`) is 422 on
 * `body.description`. Read-back: ApiDataPlayers::custom_milestone (bound, uncached) through PlayerMapping::customMilestone.
 */
final class PlayerMilestonesWriteResource
{
    private const POLICY = ['name' => 'self', 'player' => 'path.player_id'];
    private const CHILD_POLICY = [
        'name' => 'self',
        'player' => ['fact' => 'milestone', 'id' => 'path.milestone_id', 'field' => 'player_id', 'parent' => 'path.player_id'],
    ];

    #[OA\Post(
        path: '/v2/players/{player_id}/milestones',
        operationId: 'createPlayerMilestone',
        summary: 'Add a custom milestone to my timeline',
        description: 'Adds a custom milestone (a dated line of text with an icon) to the signed-in player\'s profile timeline and returns it as '
            . 'GET …/milestones lists it. Only the player themself may call it. The text is checked for offensive words (422). Send an optional '
            . '`Idempotency-Key` so a retry creates no second milestone.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(
                name: 'Idempotency-Key',
                in: 'header',
                required: false,
                description: 'Optional client-chosen unique key (a UUID is ideal). A retry with the same key and body replays the stored response with `Idempotent-Replayed: true`; a different body under the same key is `422 idempotency_key_reuse`.',
                schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, example: '6f1c2a5e-4b7d-4c1e-9a3f-2d8e7b6c5a41')
            ),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerMilestoneInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The milestone was added.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the new milestone.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/PlayerMilestoneEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => self::POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-max-body' => 4096]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $in = $request->input['body'];
        $r = $ctx->domain(\Player::class)->AddCustomMilestone([
            'Token' => $ctx->token(),
            'MundaneId' => $playerId,
            'Description' => (string) $in['description'],
            'MilestoneDate' => (string) $in['milestone_date'],
            'Icon' => (string) ($in['icon'] ?? 'fa-star'),
        ]);
        $milestoneId = (int) self::unwrap($r)->detail(); // Success($milestone_id)
        return Result::created(
            $this->milestone($ctx, $playerId, $milestoneId),
            'PlayerMilestone',
            "/api/v2/players/$playerId/milestones/$milestoneId",
            Subject::player($playerId)
        );
    }

    #[OA\Patch(
        path: '/v2/players/{player_id}/milestones/{milestone_id}',
        operationId: 'updatePlayerMilestone',
        summary: 'Change a custom milestone',
        description: 'Changes the properties sent of one of the signed-in player\'s custom milestones and returns it. Only the player themself may '
            . 'call it; a milestone id that belongs to another player is 404. The text is checked for offensive words (422).',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/MilestoneId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerMilestonePatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed milestone.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerMilestoneEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => self::CHILD_POLICY, 'ork-cost' => 1, 'ork-max-body' => 4096]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $milestoneId = $request->params['milestone_id'];
        $in = (array) $request->input['body'];
        if ($in !== []) {
            // UpdateCustomMilestone keeps any field sent as '' (not a full replace), so absent properties go as ''.
            self::unwrap($ctx->domain(\Player::class)->UpdateCustomMilestone([
                'Token' => $ctx->token(),
                'MundaneId' => $playerId,
                'MilestoneId' => $milestoneId,
                'Description' => (string) ($in['description'] ?? ''),
                'MilestoneDate' => (string) ($in['milestone_date'] ?? ''),
                'Icon' => (string) ($in['icon'] ?? ''),
            ]));
        }
        return Result::ok($this->milestone($ctx, $playerId, $milestoneId), 'PlayerMilestone', Subject::player($playerId));
    }

    #[OA\Delete(
        path: '/v2/players/{player_id}/milestones/{milestone_id}',
        operationId: 'deletePlayerMilestone',
        summary: 'Delete a custom milestone',
        description: 'Deletes one of the signed-in player\'s custom milestones. Only the player themself may call it; a milestone id that belongs '
            . 'to another player is 404.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/MilestoneId')],
        responses: [
            new OA\Response(response: 204, description: 'The milestone was deleted.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => self::CHILD_POLICY, 'ork-cost' => 1]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        self::unwrap($ctx->domain(\Player::class)->DeleteCustomMilestone([
            'Token' => $ctx->token(),
            'MundaneId' => $request->params['player_id'],
            'MilestoneId' => $request->params['milestone_id'],
        ]));
        return Result::noContent();
    }

    /** Flat standard result; the profanity refusal names the description. */
    private static function unwrap(mixed $r): DomainResult
    {
        if (is_array($r) && (int) ($r['Status'] ?? 0) === 4 && ($r['Detail'] ?? null) === 'Description') {
            $msg = 'This text contains words that are not allowed; change it and try again.';
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', $msg, [['field' => 'body.description', 'code' => 'invalid', 'message' => $msg]]);
        }
        return DomainResult::flat($r)->orThrow();
    }

    private function milestone(Context $ctx, int $playerId, int $milestoneId): array
    {
        $row = $ctx->domain(\ApiDataPlayers::class)->custom_milestone($playerId, $milestoneId);
        if ($row === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'milestone missing after the write');
        }
        return PlayerMapping::customMilestone($row);
    }
}
