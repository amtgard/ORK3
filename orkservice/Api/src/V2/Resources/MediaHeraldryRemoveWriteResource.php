<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\MediaWriteSupport;

/**
 * Heraldry removal (W-14.1, catalog section 12): `DELETE /{entity}/{id}/heraldry`, five concrete paths on one handler.
 *
 * Domain calls (flat vocabulary, 4 -> 422, 5 -> 403): `Player::RemoveHeraldry` (carries the media audit, P3-37a) with `Token`,
 * `MundaneId`; `Heraldry::RemoveParkHeraldry` | `RemoveKingdomHeraldry` | `RemoveUnitHeraldry` | `RemoveEventHeraldry` with `Token` and
 * `ParkId` | `KingdomId` | `UnitId` | `EventId`. The player remover deletes only the `.jpg`, so after it succeeds the wrapper
 * calls `ApiDataMedia::remove_player_heraldry_files` (P3-37c): an uploaded PNG would otherwise stay on disk and keep answering the
 * heraldry read.
 */
final class MediaHeraldryRemoveWriteResource
{
    private const NOTE = ' A player\'s heraldry of either format (JPEG or PNG) is deleted.';

    #[OA\Delete(
        path: '/v2/players/{player_id}/heraldry',
        operationId: 'deletePlayerHeraldry',
        summary: 'Remove a player\'s heraldry',
        description: 'Deletes the heraldry image. Removing heraldry that is not there succeeds.' . self::NOTE . ' Allowed for the player, an officer with edit authority over the player\'s home park or kingdom, or an ORK admin acting through a secret key with `admin:write`; a Legend\'s record is refused (403).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 204, description: 'The heraldry is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT['player'], 'ork-cost' => 1, 'ork-replaces' => ['Player/RemoveHeraldry']]
    )]
    #[OA\Delete(
        path: '/v2/parks/{park_id}/heraldry',
        operationId: 'deleteParkHeraldry',
        summary: 'Remove a park\'s heraldry',
        description: 'Deletes the heraldry image. Removing heraldry that is not there succeeds.' . self::NOTE . ' Allowed for officers with edit authority over the park.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(response: 204, description: 'The heraldry is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT['park'], 'ork-cost' => 1, 'ork-replaces' => ['Heraldry/RemoveParkHeraldry']]
    )]
    #[OA\Delete(
        path: '/v2/kingdoms/{kingdom_id}/heraldry',
        operationId: 'deleteKingdomHeraldry',
        summary: 'Remove a kingdom\'s or principality\'s heraldry',
        description: 'Deletes the heraldry image. Removing heraldry that is not there succeeds.' . self::NOTE . ' Allowed for officers with edit authority over the kingdom or principality.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 204, description: 'The heraldry is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT['kingdom'], 'ork-cost' => 1, 'ork-replaces' => ['Heraldry/RemoveKingdomHeraldry']]
    )]
    #[OA\Delete(
        path: '/v2/units/{unit_id}/heraldry',
        operationId: 'deleteUnitHeraldry',
        summary: 'Remove a unit\'s heraldry',
        description: 'Deletes the heraldry image. Removing heraldry that is not there succeeds.' . self::NOTE . ' Allowed for officers with create authority over the unit.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        responses: [
            new OA\Response(response: 204, description: 'The heraldry is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT['unit'], 'ork-cost' => 1, 'ork-replaces' => ['Heraldry/RemoveUnitHeraldry']]
    )]
    #[OA\Delete(
        path: '/v2/events/{event_id}/heraldry',
        operationId: 'deleteEventHeraldry',
        summary: 'Remove an event\'s heraldry',
        description: 'Deletes the heraldry image. Removing heraldry that is not there succeeds.' . self::NOTE . ' Allowed for officers with edit authority over the event (a draft event the caller may not see answers 404).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        responses: [
            new OA\Response(response: 204, description: 'The heraldry is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT['event'], 'ork-cost' => 1, 'ork-replaces' => ['Heraldry/RemoveEventHeraldry']]
    )]
    public function deleteHeraldry(Request $request, Context $ctx): Result
    {
        [$entity, $id] = MediaWriteSupport::target($request);
        $keys = ['Token' => $ctx->token()];
        $r = match ($entity) {
            'player' => $ctx->domain(\Player::class)->RemoveHeraldry($keys + ['MundaneId' => $id]),
            'park' => $ctx->domain(\Heraldry::class)->RemoveParkHeraldry($keys + ['ParkId' => $id]),
            'kingdom' => $ctx->domain(\Heraldry::class)->RemoveKingdomHeraldry($keys + ['KingdomId' => $id]),
            'unit' => $ctx->domain(\Heraldry::class)->RemoveUnitHeraldry($keys + ['UnitId' => $id]),
            'event' => $ctx->domain(\Heraldry::class)->RemoveEventHeraldry($keys + ['EventId' => $id]),
        };
        DomainResult::flat($r)->orThrow();
        if ($entity === 'player') {
            $ctx->domain(\ApiDataMedia::class)->remove_player_heraldry_files($id);
        }

        return Result::noContent();
    }
}
