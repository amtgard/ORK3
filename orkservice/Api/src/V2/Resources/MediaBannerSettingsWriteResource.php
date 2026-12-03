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
use Ork\Api\V2\Support\MediaWriteSupport;

/**
 * Banner settings (W-14.2, catalog section 12): `PATCH /{entity}/{id}/banner`, five concrete paths on one handler.
 *
 * A merge (P3-11): `Banner::UpdateBannerConfig` turns any key not sent into 0 or 50 and rejects a missing banner with a generic 422, so
 * `ApiDataMedia::merge_banner_settings` reads the current settings, overlays the keys that were sent and sends the whole set. A body naming
 * no setting is 422; a missing banner or a retired park is 409. Domain call and status map (flat vocabulary): `Banner::UpdateBannerConfig`
 * with `Token`, `Type`, `Id`, `ShowLogo`, `Vignette`, `OffsetX`, `OffsetY` (4 -> 422, 5 -> 403). The image is never touched.
 */
final class MediaBannerSettingsWriteResource
{
    #[OA\Patch(
        path: '/v2/players/{player_id}/banner',
        operationId: 'updatePlayerBanner',
        summary: 'Change a player\'s banner settings',
        description: 'Changes the banner\'s display settings and leaves the image alone. Send only the settings to change; the others keep their value. A banner must be on file (409 otherwise). Allowed for the player, an officer with edit authority over the player\'s home park or kingdom, or an ORK admin acting through a secret key with `admin:write`; a Legend\'s record is refused (403).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BannerSettingsInput')),
        responses: [
            new OA\Response(response: 200, description: 'The banner after the change.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['player'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/UpdateBannerConfig']]
    )]
    #[OA\Patch(
        path: '/v2/parks/{park_id}/banner',
        operationId: 'updateParkBanner',
        summary: 'Change a park\'s banner settings',
        description: 'Changes the banner\'s display settings and leaves the image alone. Send only the settings to change; the others keep their value. A banner must be on file (409 otherwise). Allowed for officers with edit authority over the park; a retired park is refused (409).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BannerSettingsInput')),
        responses: [
            new OA\Response(response: 200, description: 'The banner after the change.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['park'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/UpdateBannerConfig']]
    )]
    #[OA\Patch(
        path: '/v2/kingdoms/{kingdom_id}/banner',
        operationId: 'updateKingdomBanner',
        summary: 'Change a kingdom\'s or principality\'s banner settings',
        description: 'Changes the banner\'s display settings and leaves the image alone. Send only the settings to change; the others keep their value. A banner must be on file (409 otherwise). Allowed for officers with edit authority over the kingdom or principality.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BannerSettingsInput')),
        responses: [
            new OA\Response(response: 200, description: 'The banner after the change.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['kingdom'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/UpdateBannerConfig']]
    )]
    #[OA\Patch(
        path: '/v2/units/{unit_id}/banner',
        operationId: 'updateUnitBanner',
        summary: 'Change a unit\'s banner settings',
        description: 'Changes the banner\'s display settings and leaves the image alone. Send only the settings to change; the others keep their value. A banner must be on file (409 otherwise). Allowed for officers with create authority over the unit.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BannerSettingsInput')),
        responses: [
            new OA\Response(response: 200, description: 'The banner after the change.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['unit'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/UpdateBannerConfig']]
    )]
    #[OA\Patch(
        path: '/v2/events/{event_id}/banner',
        operationId: 'updateEventBanner',
        summary: 'Change an event\'s banner settings',
        description: 'Changes the banner\'s display settings and leaves the image alone. Send only the settings to change; the others keep their value. A banner must be on file (409 otherwise). Allowed for officers with edit authority over the event, and event staff who can manage it (a draft event the caller may not see answers 404).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BannerSettingsInput')),
        responses: [
            new OA\Response(response: 200, description: 'The banner after the change.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['event'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/UpdateBannerConfig']]
    )]
    public function updateBanner(Request $request, Context $ctx): Result
    {
        [$entity, $id] = MediaWriteSupport::target($request);
        MediaWriteSupport::guard($ctx, $entity, $id);
        $body = (array) ($request->input['body'] ?? []);
        $changes = array_intersect_key($body, array_flip(['show_logo', 'vignette', 'offset_x', 'offset_y']));
        if ($changes === []) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', '1 field failed validation.', [
                ['field' => 'body', 'code' => 'required', 'message' => 'Send at least one of show_logo, vignette, offset_x and offset_y.'],
            ]);
        }
        $r = $ctx->domain(\ApiDataMedia::class)->merge_banner_settings($entity, $id, $changes, $ctx->token());
        DomainResult::flat($r)->orThrow();

        return Result::ok(MediaWriteSupport::banner(MediaWriteSupport::state($ctx, $entity, $id)), 'Banner');
    }
}
