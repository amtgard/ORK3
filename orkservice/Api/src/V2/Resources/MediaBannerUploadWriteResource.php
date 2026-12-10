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
use Ork\Api\V2\Support\UploadReader;

/**
 * Banner uploads (W-14.2, catalog section 12): `PUT /{entity}/{id}/banner`, five concrete paths on one handler.
 *
 * `Banner::SetBanner` stores the bytes it is given without re-encoding (P3-37d), so `UploadReader::BANNER` is mandatory here: it
 * sniffs the type, re-encodes (JPEG or PNG; EXIF, GPS and trailing payloads gone; SVG and non-images 415) and enforces the
 * 1,048,576-byte cap on the input and on the re-encoded output. The optional text parts `show_logo`, `vignette`, `offset_x` and
 * `offset_y` set the display settings; a part not sent takes the default (logo on, vignette on, 50/50), so the upload does not depend on
 * the banner it replaces. No address is ever taken.
 *
 * Domain call and status map (flat vocabulary: 4 -> 422, 5 -> 403, 2 -> 401, 3 -> 409): `Banner::SetBanner` with `Token`, `Type`
 * (`Player` | `Park` | `Kingdom` | `Unit` | `Event`), `Id`, `Banner` (base64 of the re-encoded bytes), `BannerMimeType`, `ShowLogo`,
 * `Vignette`, `OffsetX`, `OffsetY`. A retired park is 409 before the call. The wrapper re-reads the flag and answers 500 if the banner is
 * not on file. Authority is the route's policy (the entity's edit authority; events also admit staff who can manage, P3-37d) and the domain's
 * own `canEditBanner`, which refuses a Legend's record.
 */
final class MediaBannerUploadWriteResource
{
    private const FILE_PART = 'The banner image: a JPEG, PNG, GIF or WebP file of at most 1,048,576 bytes. Its type is read from the bytes, not from the name or the part type.';
    private const SHOW_LOGO = 'Draw the heraldry over the banner: `true` (the default) or `false`.';
    private const VIGNETTE = 'Darken the banner edges: `true` (the default) or `false`.';
    private const OFFSET_X = 'Horizontal position of the visible part of the image, a whole number from 0 to 100 (default 50, centred).';
    private const OFFSET_Y = 'Vertical position of the visible part of the image, a whole number from 0 to 100 (default 50, centred).';

    private const UPLOAD = ' Send `multipart/form-data` with one part named `file` (a JPEG, PNG, GIF or WebP image of at most 1,048,576 bytes) and, optionally, the text parts '
        . '`show_logo`, `vignette`, `offset_x` and `offset_y`; settings not sent take their defaults. The server checks the real type and re-encodes the image as JPEG or PNG '
        . '(metadata such as EXIF and GPS is dropped; SVG and other types are 415) and answers 413 when the file or its re-encoded form is too large. The API takes no image address: only an uploaded file.';

    #[OA\Put(
        path: '/v2/players/{player_id}/banner',
        operationId: 'setPlayerBanner',
        summary: 'Upload a player\'s banner',
        description: 'Replaces the banner image and its display settings.' . self::UPLOAD . ' Allowed for the player, an officer with edit authority over the player\'s home park or kingdom, or an ORK admin acting through a secret key with `admin:write`; a Legend\'s record is refused (403).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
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
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['player'], 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::BANNER], 'ork-replaces' => ['Banner/SetBanner']]
    )]
    #[OA\Put(
        path: '/v2/parks/{park_id}/banner',
        operationId: 'setParkBanner',
        summary: 'Upload a park\'s banner',
        description: 'Replaces the banner image and its display settings.' . self::UPLOAD . ' Allowed for officers with edit authority over the park; a retired park is refused (409).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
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
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['park'], 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::BANNER], 'ork-replaces' => ['Banner/SetBanner']]
    )]
    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/banner',
        operationId: 'setKingdomBanner',
        summary: 'Upload a kingdom\'s or principality\'s banner',
        description: 'Replaces the banner image and its display settings.' . self::UPLOAD . ' Allowed for officers with edit authority over the kingdom or principality.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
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
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['kingdom'], 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::BANNER], 'ork-replaces' => ['Banner/SetBanner']]
    )]
    #[OA\Put(
        path: '/v2/units/{unit_id}/banner',
        operationId: 'setUnitBanner',
        summary: 'Upload a unit\'s banner',
        description: 'Replaces the banner image and its display settings.' . self::UPLOAD . ' Allowed for officers with create authority over the unit.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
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
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['unit'], 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::BANNER], 'ork-replaces' => ['Banner/SetBanner']]
    )]
    #[OA\Put(
        path: '/v2/events/{event_id}/banner',
        operationId: 'setEventBanner',
        summary: 'Upload an event\'s banner',
        description: 'Replaces the banner image and its display settings.' . self::UPLOAD . ' Allowed for officers with edit authority over the event, and event staff who can manage it (a draft event the caller may not see answers 404).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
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
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::BANNER_EDIT['event'], 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::BANNER], 'ork-replaces' => ['Banner/SetBanner']]
    )]
    public function setBanner(Request $request, Context $ctx): Result
    {
        [$entity, $id] = MediaWriteSupport::target($request);
        MediaWriteSupport::guard($ctx, $entity, $id);
        // One upload slot for the read and the domain's own decode (H-13 F-6).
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
}
