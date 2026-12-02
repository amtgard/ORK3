<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\EventVisibility;
use Ork\Api\V2\Support\MediaWriteSupport;

/**
 * Banner copies (W-14.3, catalog section 12): `POST /{entity}/{id}/banner/copies`, five concrete paths on one handler. The path names the TARGET and
 * the policy is the target's banner authority; `Banner::CopyBanner` checks the caller's authority on the source itself (403). The body names the source as
 * `source_<entity>_id`. It creates no addressable record, so it answers 200 with the target's banner (catalog section 0), and takes no idempotency key
 * (a retry copies the same files again).
 *
 * The domain answers Success for several refusals, so `ApiDataMedia::copy_banner` answers them first: an unknown source is 404, the source equal to the
 * target is 422, a source with no banner is 409, a retired target park is 409, and a copy that left the target without a banner is 409. A source event the
 * caller may not see (a hidden draft) is 404 before the call. Domain call (flat vocabulary): `Banner::CopyBanner` with `Token`, `Type`, `SourceId`, `TargetId`.
 */
final class MediaBannerCopyWriteResource
{
    #[OA\Post(
        path: '/v2/players/{player_id}/banner/copies',
        operationId: 'copyPlayerBanner',
        summary: 'Copy a banner onto a player\'s banner',
        description: 'Copies the banner image and settings of another player onto this one, replacing its banner. The source must have a banner (409 otherwise), be a different player, and be one the caller may also edit (403). The path names the target. Allowed on the target for the player, an officer with edit authority over the player\'s home park or kingdom, or an ORK admin acting through a secret key with `admin:write`; a Legend\'s record is refused (403).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerBannerCopyInput')),
        responses: [
            new OA\Response(response: 200, description: 'The target\'s banner after the copy.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['player'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/CopyBanner']]
    )]
    #[OA\Post(
        path: '/v2/parks/{park_id}/banner/copies',
        operationId: 'copyParkBanner',
        summary: 'Copy a banner onto a park\'s banner',
        description: 'Copies the banner image and settings of another park onto this one, replacing its banner. The source must have a banner (409 otherwise), be a different park, and be one the caller may also edit (403). The path names the target. Allowed on the target for officers with edit authority over the park; a retired park is refused (409).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ParkBannerCopyInput')),
        responses: [
            new OA\Response(response: 200, description: 'The target\'s banner after the copy.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['park'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/CopyBanner']]
    )]
    #[OA\Post(
        path: '/v2/kingdoms/{kingdom_id}/banner/copies',
        operationId: 'copyKingdomBanner',
        summary: 'Copy a banner onto a kingdom\'s or principality\'s banner',
        description: 'Copies the banner image and settings of another kingdom onto this one, replacing its banner. The source must have a banner (409 otherwise), be a different kingdom, and be one the caller may also edit (403). The path names the target. Allowed on the target for officers with edit authority over the kingdom or principality.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/KingdomBannerCopyInput')),
        responses: [
            new OA\Response(response: 200, description: 'The target\'s banner after the copy.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['kingdom'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/CopyBanner']]
    )]
    #[OA\Post(
        path: '/v2/units/{unit_id}/banner/copies',
        operationId: 'copyUnitBanner',
        summary: 'Copy a banner onto a unit\'s banner',
        description: 'Copies the banner image and settings of another unit onto this one, replacing its banner. The source must have a banner (409 otherwise), be a different unit, and be one the caller may also edit (403). The path names the target. Allowed on the target for officers with create authority over the unit.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UnitBannerCopyInput')),
        responses: [
            new OA\Response(response: 200, description: 'The target\'s banner after the copy.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['unit'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/CopyBanner']]
    )]
    #[OA\Post(
        path: '/v2/events/{event_id}/banner/copies',
        operationId: 'copyEventBanner',
        summary: 'Copy a banner onto an event\'s banner',
        description: 'Copies the banner image and settings of another event onto this one, replacing its banner. The source must have a banner (409 otherwise), be a different event, and be one the caller may also edit (403). The path names the target. Allowed on the target for officers with edit authority over the event, and event staff who can manage it (a draft event the caller may not see answers 404).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/EventBannerCopyInput')),
        responses: [
            new OA\Response(response: 200, description: 'The target\'s banner after the copy.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['event'], 'ork-cost' => 1, 'ork-replaces' => ['Banner/CopyBanner']]
    )]
    public function copyBanner(Request $request, Context $ctx): Result
    {
        [$entity, $targetId] = MediaWriteSupport::target($request);
        MediaWriteSupport::guard($ctx, $entity, $targetId);
        $sourceId = (int) $request->input['body']['source_' . $entity . '_id'];
        if ($entity === 'event') {
            EventVisibility::visibleEvent($ctx, $sourceId);
        }
        $r = $ctx->domain(\ApiDataMedia::class)->copy_banner($entity, $sourceId, $targetId, $ctx->token());
        DomainResult::flat($r)->orThrow();

        return Result::ok(MediaWriteSupport::banner(MediaWriteSupport::state($ctx, $entity, $targetId)), 'Banner');
    }
}
