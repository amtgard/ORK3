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
 * Banner removal (W-14.3, catalog section 12): `DELETE /{entity}/{id}/banner`, five concrete paths on one handler.
 *
 * Domain call (flat vocabulary, 4 -> 422, 5 -> 403): `Banner::RemoveBanner` with `Token`, `Type` (`Player` | `Park` | `Kingdom` | `Unit` | `Event`) and
 * `Id`. It deletes the `.jpg` and the `.png`, resets the flag and the settings (logo on, vignette on, 50/50), busts the event search cache for an event
 * and writes its own audit row, so the wrapper adds none. Removing a banner that is not there succeeds. Authority is the route's policy (the entity's edit
 * authority; events also admit staff who can manage, P3-37d) and the domain's `canEditBanner`, which refuses a Legend's record.
 */
final class MediaBannerRemoveWriteResource
{
    #[OA\Delete(
        path: '/v2/players/{player_id}/banner',
        operationId: 'deletePlayerBanner',
        summary: 'Remove a player\'s banner',
        description: 'Deletes the banner image and puts the display settings back to their defaults. Removing a banner that is not there succeeds. Allowed for the player, an officer with edit authority over the player\'s home park or kingdom, or an ORK admin acting through a secret key with `admin:write`; a Legend\'s record is refused (403).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 204, description: 'The banner is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['player'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/RemoveBanner']]
    )]
    #[OA\Delete(
        path: '/v2/parks/{park_id}/banner',
        operationId: 'deleteParkBanner',
        summary: 'Remove a park\'s banner',
        description: 'Deletes the banner image and puts the display settings back to their defaults. Removing a banner that is not there succeeds. Allowed for officers with edit authority over the park; a retired park is refused (409).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(response: 204, description: 'The banner is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['park'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/RemoveBanner']]
    )]
    #[OA\Delete(
        path: '/v2/kingdoms/{kingdom_id}/banner',
        operationId: 'deleteKingdomBanner',
        summary: 'Remove a kingdom\'s or principality\'s banner',
        description: 'Deletes the banner image and puts the display settings back to their defaults. Removing a banner that is not there succeeds. Allowed for officers with edit authority over the kingdom or principality.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 204, description: 'The banner is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['kingdom'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/RemoveBanner']]
    )]
    #[OA\Delete(
        path: '/v2/units/{unit_id}/banner',
        operationId: 'deleteUnitBanner',
        summary: 'Remove a unit\'s banner',
        description: 'Deletes the banner image and puts the display settings back to their defaults. Removing a banner that is not there succeeds. Allowed for officers with create authority over the unit.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        responses: [
            new OA\Response(response: 204, description: 'The banner is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['unit'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/RemoveBanner']]
    )]
    #[OA\Delete(
        path: '/v2/events/{event_id}/banner',
        operationId: 'deleteEventBanner',
        summary: 'Remove an event\'s banner',
        description: 'Deletes the banner image and puts the display settings back to their defaults. Removing a banner that is not there succeeds. Allowed for officers with edit authority over the event, and event staff who can manage it (a draft event the caller may not see answers 404).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        responses: [
            new OA\Response(response: 204, description: 'The banner is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['event'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/RemoveBanner']]
    )]
    public function deleteBanner(Request $request, Context $ctx): Result
    {
        [$entity, $id] = MediaWriteSupport::target($request);
        MediaWriteSupport::guard($ctx, $entity, $id);
        $r = $ctx->domain(\Banner::class)->RemoveBanner(['Token' => $ctx->token(), 'Type' => MediaWriteSupport::type($entity), 'Id' => $id]);
        DomainResult::flat($ctx->domain(\ApiDataMedia::class)->server_fault($r))->orThrow(); // 3 (could not clear the flag) is a server fault

        return Result::noContent();
    }
}
