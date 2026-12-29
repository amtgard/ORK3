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
use Ork\Api\V2\Support\EventVisibility;
use Ork\Api\V2\Support\MediaWriteSupport;
use Ork\Api\V2\Support\UploadReader;

/**
 * Banners (catalog section 12) of players, parks, kingdoms, units and events: one path, `/v2/banners/{owner_type}/{owner_id}`,
 * whose policy is the banner authority of the type named in it (`MediaWriteSupport::BANNER_EDIT`).
 */
final class MediaBannersWriteResource
{
    private const FILE_PART = 'The banner image: a JPEG, PNG, GIF or WebP file of at most 1,048,576 bytes. Its type is read from the bytes, not from the name or the part type.';
    private const SHOW_LOGO = 'Draw the heraldry over the banner: `true` (the default) or `false`.';
    private const VIGNETTE = 'Darken the banner edges: `true` (the default) or `false`.';
    private const OFFSET_X = 'Horizontal position of the visible part of the image, a whole number from 0 to 100 (default 50, centred).';
    private const OFFSET_Y = 'Vertical position of the visible part of the image, a whole number from 0 to 100 (default 50, centred).';

    private const UPLOAD = ' Send `multipart/form-data` with one part named `file` (a JPEG, PNG, GIF or WebP image of at most 1,048,576 bytes) and, optionally, the text parts '
        . '`show_logo`, `vignette`, `offset_x` and `offset_y`; settings not sent take their defaults. The server checks the real type and re-encodes the image as JPEG or PNG '
        . '(metadata such as EXIF and GPS is dropped; SVG and other types are 415) and answers 413 when the file or its re-encoded form is too large. The API takes no image address: only an uploaded file.';

    /**
     * `Banner::SetBanner` stores the bytes it is given without re-encoding, so `UploadReader::BANNER` is mandatory here: it
     * sniffs the type, re-encodes (JPEG or PNG; EXIF, GPS and trailing payloads gone; SVG and non-images 415) and enforces the
     * 1,048,576-byte cap on the input and on the re-encoded output. The optional text parts `show_logo`, `vignette`, `offset_x` and
     * `offset_y` set the display settings; a part not sent takes the default (logo on, vignette on, 50/50), so the upload does not depend on
     * the banner it replaces. No address is ever taken.
     *
     * Domain call and status map (flat vocabulary: 4 -> 422, 5 -> 403, 2 -> 401, 3 -> 409): `Banner::SetBanner` with `Token`, `Type`
     * (`Player` | `Park` | `Kingdom` | `Unit` | `Event`), `Id`, `Banner` (base64 of the re-encoded bytes), `BannerMimeType`, `ShowLogo`,
     * `Vignette`, `OffsetX`, `OffsetY`. A retired park is 409 before the call. The wrapper re-reads the flag and answers 500 if the banner is
     * not on file. Authority is the route's policy (the entity's edit authority; events also admit staff who can manage) and the domain's
     * own `canEditBanner`, which refuses a Legend's record.
     */
    #[OA\Put(
        path: '/v2/banners/{owner_type}/{owner_id}',
        operationId: 'setBanner',
        summary: 'Upload a banner',
        description: 'Replaces the banner image and its display settings.' . self::UPLOAD . ' Allowed for' . MediaWriteSupport::BANNER_WHO,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OwnerType'), new OA\Parameter(ref: '#/components/parameters/OwnerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['file'], additionalProperties: false, properties: [
            new OA\Property(property: 'file', type: 'string', format: 'binary', description: self::FILE_PART),
            new OA\Property(property: 'show_logo', type: 'string', enum: ['true', 'false'], description: self::SHOW_LOGO),
            new OA\Property(property: 'vignette', type: 'string', enum: ['true', 'false'], description: self::VIGNETTE),
            new OA\Property(property: 'offset_x', type: 'string', pattern: '^(100|[1-9]?[0-9])$', description: self::OFFSET_X),
            new OA\Property(property: 'offset_y', type: 'string', pattern: '^(100|[1-9]?[0-9])$', description: self::OFFSET_Y),
        ]))),
        responses: [
            new OA\Response(response: 200, description: 'The banner after the upload.', content: new OA\JsonContent(ref: '#/components/schemas/BannerEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT, 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::BANNER], 'ork-replaces' => ['Banner/SetBanner']]
    )]
    public function setBanner(Request $request, Context $ctx): Result
    {
        [$entity, $id] = MediaWriteSupport::target($request);
        MediaWriteSupport::guard($ctx, $entity, $id);
        // One upload slot for the read and the domain's own decode.
        $r = UploadReader::withSlot(static function () use ($request, $ctx, $entity, $id): mixed {
            $upload = UploadReader::read($request, UploadReader::BANNER, ['show_logo', 'vignette', 'offset_x', 'offset_y']);
            $settings = MediaWriteSupport::bannerFields($upload['fields']);
            MediaWriteSupport::refuseRetiredPark($entity, MediaWriteSupport::state($ctx, $entity, $id));

            return $ctx->domain(\Banner::class)->SetBanner([
                'Token' => $ctx->token(),
                'Type' => MediaWriteSupport::type($entity),
                'Id' => $id,
                'Banner' => $upload['base64'],
                'BannerMimeType' => $upload['mime'],
                'ShowLogo' => $settings['show_logo'] ? 1 : 0,
                'Vignette' => $settings['vignette'] ? 1 : 0,
                'OffsetX' => $settings['offset_x'],
                'OffsetY' => $settings['offset_y'],
            ]);
        });
        DomainResult::flat($ctx->domain(\ApiDataMedia::class)->server_fault($r))->orThrow(); // 3 (could not save) is a server fault
        $after = MediaWriteSupport::state($ctx, $entity, $id);
        if (!$after['has_banner']) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::ok(MediaWriteSupport::banner($after), 'Banner');
    }

    /**
     * Domain call (flat vocabulary, 4 -> 422, 5 -> 403): `Banner::RemoveBanner` with `Token`, `Type` (`Player` | `Park` | `Kingdom` | `Unit` | `Event`) and
     * `Id`. It deletes the `.jpg` and the `.png`, resets the flag and the settings (logo on, vignette on, 50/50), busts the event search cache for an event
     * and writes its own audit row, so the wrapper adds none. Removing a banner that is not there succeeds. Authority is the route's policy (the entity's edit
     * authority; events also admit staff who can manage) and the domain's `canEditBanner`, which refuses a Legend's record.
     */
    #[OA\Delete(
        path: '/v2/banners/{owner_type}/{owner_id}',
        operationId: 'deleteBanner',
        summary: 'Remove a banner',
        description: 'Deletes the banner image and puts the display settings back to their defaults. Removing a banner that is not there succeeds. Allowed for' . MediaWriteSupport::BANNER_WHO,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OwnerType'), new OA\Parameter(ref: '#/components/parameters/OwnerId')],
        responses: [
            new OA\Response(response: 204, description: 'The banner is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Banner/RemoveBanner']]
    )]
    public function deleteBanner(Request $request, Context $ctx): Result
    {
        [$entity, $id] = MediaWriteSupport::target($request);
        MediaWriteSupport::guard($ctx, $entity, $id);
        $r = $ctx->domain(\Banner::class)->RemoveBanner(['Token' => $ctx->token(), 'Type' => MediaWriteSupport::type($entity), 'Id' => $id]);
        DomainResult::flat($ctx->domain(\ApiDataMedia::class)->server_fault($r))->orThrow(); // 3 (could not clear the flag) is a server fault

        return Result::noContent();
    }

    /**
     * A merge: `Banner::UpdateBannerConfig` turns any key not sent into 0 or 50 and rejects a missing banner with a generic 422, so
     * `ApiDataMedia::merge_banner_settings` reads the current settings, overlays the keys that were sent and sends the whole set. A body naming
     * no setting is 422; a missing banner or a retired park is 409. Domain call and status map (flat vocabulary): `Banner::UpdateBannerConfig`
     * with `Token`, `Type`, `Id`, `ShowLogo`, `Vignette`, `OffsetX`, `OffsetY` (4 -> 422, 5 -> 403). The image is never touched.
     */
    #[OA\Patch(
        path: '/v2/banners/{owner_type}/{owner_id}',
        operationId: 'updateBanner',
        summary: 'Change the settings of a banner',
        description: 'Changes the banner\'s display settings and leaves the image alone. Send only the settings to change; the others keep their value. A banner must be on file (409 otherwise). Allowed for' . MediaWriteSupport::BANNER_WHO,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OwnerType'), new OA\Parameter(ref: '#/components/parameters/OwnerId')],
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
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Banner/UpdateBannerConfig']]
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

    /**
     * The domain answers Success for several refusals, so `ApiDataMedia::copy_banner` answers them first: an unknown source is 404, the source equal to the
     * target is 422, a source with no banner is 409, a retired target park is 409, and a copy that left the target without a banner is 409. A source event the
     * caller may not see (a hidden draft) is 404 before the call. Domain call (flat vocabulary): `Banner::CopyBanner` with `Token`, `Type`, `SourceId`, `TargetId`.
     */
    #[OA\Post(
        path: '/v2/banners/{owner_type}/{owner_id}/copies',
        operationId: 'copyBanner',
        summary: 'Copy a banner from another owner of the same type',
        description: 'Copies the banner image and settings of another entity of the same type onto this one, replacing its banner. The source must have a banner (409 otherwise), be a different one, and be one the caller may also edit (403). The path names the target. Allowed on the target for' . MediaWriteSupport::BANNER_WHO,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OwnerType'), new OA\Parameter(ref: '#/components/parameters/OwnerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BannerCopyInput')),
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
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Banner/CopyBanner']]
    )]
    public function copyBanner(Request $request, Context $ctx): Result
    {
        [$entity, $targetId] = MediaWriteSupport::target($request);
        MediaWriteSupport::guard($ctx, $entity, $targetId);
        $sourceId = (int) $request->input['body']['source_id'];
        if ($entity === 'event') {
            EventVisibility::visibleEvent($ctx, $sourceId);
        }
        $r = $ctx->domain(\ApiDataMedia::class)->copy_banner($entity, $sourceId, $targetId, $ctx->token());
        DomainResult::flat($r)->orThrow();

        return Result::ok(MediaWriteSupport::banner(MediaWriteSupport::state($ctx, $entity, $targetId)), 'Banner');
    }
}
