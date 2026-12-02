<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\ParkMapping;
use Ork\Api\V2\Support\ParkWriteSupport;

/**
 * Parks family, write side, part 2 (Phase 3 W-07.2): the two cross-kingdom operations, merging a park into another and
 * moving a park to another kingdom. Both are global-admin only in the domain (HasAuthority AUTH_ADMIN), so both routes
 * use policy `admin` and scope `admin:write`; the path park is checked for existence by the handler because the admin
 * policy resolves no row.
 *
 * Domain calls (P3-06 map): Park::MergeParks answers a FLAT standard status (0, 4 -> 422, 5 -> 403, 3 -> 409).
 * Park::TransferPark goes through ApiDataParks::transfer_park (name collision check, int ids, read-back; 3 -> 409).
 * Domain request keys sent (P3-12): MergeParks Token, FromParkId, ToParkId; TransferPark Token, ParkId (int),
 * KingdomId (int), Abbreviation. Nothing else is forwarded. Neither call runs in a transaction (accepted, P3-29e).
 */
final class ParksAdminWriteResource
{
    #[OA\Post(
        path: '/v2/parks/{park_id}/merges',
        operationId: 'createParkMerge',
        summary: 'Merge a park into another park',
        description: 'Moves every player of the park in the path to the destination park (and its kingdom), removes the merged park\'s '
            . 'officers and grants, and returns the outcome. The merged park itself stays, empty; retire it with `PUT /parks/{park_id}/active`. '
            . 'The domain records what it removes in the audit log. Only ORK administrators may merge parks: the key must be a secret key '
            . 'that holds `admin:write`. An `Idempotency-Key` is required, so a retry never merges twice. The merge is not undone by '
            . 'anything except a restore from the audit snapshot.',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ParkMergeInput')),
        responses: [
            new OA\Response(response: 200, description: 'The parks were merged.', content: new OA\JsonContent(ref: '#/components/schemas/ParkMergeEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'admin:write', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-replaces' => ['Park/MergeParks']]
    )]
    public function merge(Request $request, Context $ctx): Result
    {
        $fromId = $request->params['park_id'];
        Exists::park($ctx, $fromId);
        $intoId = (int) $request->input['body']['into_park_id'];
        if ($intoId === $fromId) {
            throw ParkWriteSupport::invalid('body.into_park_id', 'conflict', 'A park cannot be merged into itself.');
        }
        $into = $ctx->domain(\ApiFacts::class)->park_scope($intoId);
        if ($into === null) {
            throw ParkWriteSupport::invalid('body.into_park_id', 'not_found', 'There is no park with this id.');
        }
        $moved = $ctx->domain(\ApiDataParks::class)->park_player_count($fromId);

        DomainResult::flat($ctx->domain(\Park::class)->MergeParks([
            'Token' => $ctx->token(),
            'FromParkId' => $fromId,
            'ToParkId' => $intoId,
        ]))->orThrow();

        return Result::ok([
            'from_park_id' => $fromId,
            'into_park_id' => $intoId,
            'into_kingdom_id' => (int) $into['kingdom_id'],
            'players_moved' => $moved,
        ], 'ParkMerge', Subject::none());
    }

    #[OA\Post(
        path: '/v2/parks/{park_id}/transfers',
        operationId: 'createParkTransfer',
        summary: 'Move a park to another kingdom',
        description: 'Moves the park, its players and its officer seats to the destination kingdom and returns the park. The abbreviation '
            . 'may change at the same time; it (or the current one, when none is sent) must be unused in the destination kingdom, and the '
            . 'destination must not already have a park of the same name. The park keeps its current park title, which belongs to the old '
            . 'kingdom: set one of the new kingdom\'s titles afterwards with `PATCH /parks/{park_id}`. Only ORK administrators may move a '
            . 'park: the key must be a secret key that holds `admin:write`. The move is not wrapped in a transaction.',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ParkTransferInput')),
        responses: [
            new OA\Response(response: 200, description: 'The park, in its new kingdom.', content: new OA\JsonContent(ref: '#/components/schemas/ParkEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'admin:write', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 1, 'ork-replaces' => ['Park/TransferPark']]
    )]
    public function transfer(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        Exists::park($ctx, $parkId);
        $in = $request->input['body'];
        $kingdomId = (int) $in['kingdom_id'];
        $current = $ctx->domain(\ApiDataParks::class)->park_identity($parkId);
        if ($ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId) === null) {
            throw ParkWriteSupport::invalid('body.kingdom_id', 'not_found', 'There is no kingdom with this id.');
        }
        if ($current !== null && $current['kingdom_id'] === $kingdomId) {
            throw ParkWriteSupport::invalid('body.kingdom_id', 'conflict', 'The park already belongs to this kingdom.');
        }
        $sent = isset($in['abbreviation']) ? strtoupper((string) $in['abbreviation']) : '';
        $abbreviation = $sent !== '' ? $sent : strtoupper((string) ($current['abbreviation'] ?? ''));
        if ($abbreviation !== '' && $ctx->domain(\ParkProfile::class)->CheckParkAbbreviationTaken($kingdomId, $abbreviation, $parkId)) {
            throw ParkWriteSupport::invalid('body.abbreviation', 'conflict', 'This abbreviation is already used by another park of the destination kingdom; send a different one.');
        }

        DomainResult::flat($ctx->domain(\ApiDataParks::class)->transfer_park([
            'Token' => $ctx->token(),
            'ParkId' => $parkId,
            'KingdomId' => $kingdomId,
            'Abbreviation' => $sent,
        ]))->orThrow();

        return Result::ok(ParkMapping::park($ctx, $parkId), 'Park', Subject::park($parkId));
    }
}
