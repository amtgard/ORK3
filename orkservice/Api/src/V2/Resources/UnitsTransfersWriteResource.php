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
use Ork\Api\V2\Support\ParkWriteSupport;

/**
 * Units family, write side, part 3 (catalog section 6; Phase 3 W-09.3, P3-31c-f): claim a unit that has no manager,
 * hand a unit to another player, merge one unit into another. No route here creates an addressable record.
 *
 * Every call answers a FLAT standard status (0 ok, 4 -> 422, 5 -> 403), so each goes through
 * DomainResult::flat()->orThrow(); MergeUnits answers `['Status' => 1, ...]` when its transaction fails, which stays 500
 * (P3-31f). Domain request keys sent (P3-12):
 *   ClaimUnit          Token, UnitId
 *   TransferOwnership  Token, UnitId, MundaneId. The route's `unit(create)` policy is the gate and bypasses the domain's
 *                      officer branch, which authorizes on the actor's own park and kingdom, never the unit's (P3-31d).
 *   MergeUnits         Token, FromUnitId (the path unit, deleted), ToUnitId (the body's)
 */
final class UnitsTransfersWriteResource
{
    private const UNIT_CREATE = ['name' => 'unit', 'id' => 'path.unit_id', 'role' => 'create'];
    private const MERGE_POLICY = ['all' => [
        ['name' => 'unit', 'id' => 'path.unit_id', 'role' => 'create'],
        ['name' => 'unit', 'id' => 'body.into_unit_id', 'role' => 'create'],
    ]];

    #[OA\Post(
        path: '/v2/units/{unit_id}/claims',
        operationId: 'createUnitClaim',
        summary: 'Claim a unit that has no manager',
        description: 'Makes the signed-in player the unit\'s manager and returns the outcome. A unit can be claimed only while nobody manages it (409 '
            . 'otherwise), and only by one of its active members whose role is `captain`, `lord` or `organizer` (403 otherwise). Takes no body. '
            . 'It gives a unit back to its leaders after its last manager left or was removed.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        responses: [
            new OA\Response(response: 200, description: 'The caller now manages the unit.', content: new OA\JsonContent(ref: '#/components/schemas/UnitClaimEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Unit/ClaimUnit']]
    )]
    public function claim(Request $request, Context $ctx): Result
    {
        $unitId = $request->params['unit_id'];
        Exists::unit($ctx, $unitId);
        if ($ctx->domain(\ApiDataUnits::class)->unit_manager_count($unitId) > 0) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'This unit already has a manager.');
        }
        DomainResult::flat($ctx->domain(\Unit::class)->ClaimUnit(['Token' => $ctx->token(), 'UnitId' => $unitId]))->orThrow();

        return Result::ok(['unit_id' => $unitId, 'player_id' => $ctx->actorId()], 'UnitClaim', Subject::none());
    }

    #[OA\Put(
        path: '/v2/units/{unit_id}/owner',
        operationId: 'setUnitOwner',
        summary: 'Hand a unit to another player',
        description: 'Makes the player a manager of the unit, puts them on the roster if they are not on it (as a `member`; a role they already hold is kept), '
            . 'and removes the caller\'s own manager grant, so the caller stops managing the unit. Handing a unit to oneself changes nothing. The player '
            . 'must exist and must not be a Legend (422 naming `body.player_id`). The transfer is several writes without one transaction: if it is '
            . 'interrupted, repeat the call. Needs manager authority over the unit.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UnitOwnerInput')),
        responses: [
            new OA\Response(response: 204, description: 'The unit has its new manager.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::UNIT_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Unit/TransferOwnership']]
    )]
    public function setOwner(Request $request, Context $ctx): Result
    {
        $unitId = $request->params['unit_id'];
        $playerId = (int) $request->input['body']['player_id'];
        $player = $ctx->playerScope($playerId);
        if ($player === null) {
            throw ParkWriteSupport::invalid('body.player_id', 'not_found', 'There is no player with this id.');
        }
        if (($player['is_legend'] ?? false) === true) {
            throw ParkWriteSupport::invalid('body.player_id', 'invalid', 'A Legend cannot manage a unit.');
        }
        DomainResult::flat($ctx->domain(\Unit::class)->TransferOwnership(['Token' => $ctx->token(), 'UnitId' => $unitId, 'MundaneId' => $playerId]))->orThrow();

        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/units/{unit_id}/merges',
        operationId: 'createUnitMerge',
        summary: 'Merge a unit into another unit',
        description: 'Moves the roster, manager grants, awards, events and participants of the unit in the path to the destination unit, deletes the '
            . 'merged unit and returns the outcome. The caller must manage both units. A player who is on both rosters stops the merge (409): '
            . 'remove them from one first. The domain records what it deletes in the audit log. An `Idempotency-Key` is required, so a retry never '
            . 'merges twice. A merge is not undone by anything except a restore from the audit snapshot.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UnitMergeInput')),
        responses: [
            new OA\Response(response: 200, description: 'The units were merged.', content: new OA\JsonContent(ref: '#/components/schemas/UnitMergeEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::MERGE_POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-replaces' => ['Unit/MergeUnits']]
    )]
    public function merge(Request $request, Context $ctx): Result
    {
        $fromId = $request->params['unit_id'];
        $intoId = (int) $request->input['body']['into_unit_id'];
        if ($intoId === $fromId) {
            throw ParkWriteSupport::invalid('body.into_unit_id', 'conflict', 'A unit cannot be merged into itself.');
        }
        $data = $ctx->domain(\ApiDataUnits::class);
        // Both rosters would collide on the (unit, player) key: the domain's transaction rolls back and answers 500.
        $shared = $data->shared_member_count($fromId, $intoId);
        if ($shared > 0) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', "$shared player(s) belong to both units; remove them from one before merging.");
        }
        $moved = $data->active_member_count($fromId);

        DomainResult::flat($ctx->domain(\Unit::class)->MergeUnits(['Token' => $ctx->token(), 'FromUnitId' => $fromId, 'ToUnitId' => $intoId]))->orThrow();

        return Result::ok(['from_unit_id' => $fromId, 'into_unit_id' => $intoId, 'members_moved' => $moved], 'UnitMerge', Subject::none());
    }
}
