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
use Ork\Api\V2\Support\Values;

/**
 * Heraldry uploads (W-14.1, catalog section 12): `PUT /{entity}/{id}/heraldry`, published as five concrete paths, one
 * per entity, each with its own id parameter and operation id; all five attribute blocks sit on the one handler below.
 *
 * Input: one multipart part named `file` and nothing else. No URL is ever taken: the domain's `HeraldryUrl` request key is
 * always sent as '' (the domain would otherwise fetch the address server side). `UploadReader::HERALDRY` sniffs the bytes,
 * re-encodes the image (EXIF and GPS gone, polyglots defeated, SVG and non-images 415) and enforces the 348,000-byte cap on
 * the input and on the re-encoded output (P3-03); the domain receives the result as its base64 `Heraldry` field with the
 * matching `HeraldryMimeType`, never the client's.
 *
 * Domain calls and the status map (P3-06; all answer the flat vocabulary, 4 -> 422, 5 -> 403, -1 -> 404):
 * - player: `Player::SetHeraldry` (carries the media audit, P3-37a), keys `Token`, `MundaneId`, `Heraldry`, `HeraldryMimeType`, `HeraldryUrl` ('');
 * - park / kingdom / unit / event: `Heraldry::SetParkHeraldry` / `SetKingdomHeraldry` / `SetUnitHeraldry` / `SetEventHeraldry`, keys
 *   `Token`, `ParkId` | `KingdomId` | `UnitId` | `EventId`, `Heraldry`, `HeraldryMimeType`, `HeraldryUrl` ('').
 * The domain answers Success when nothing was stored (P3-37b), so the wrapper re-reads the flag and the file through
 * `ApiDataMedia::media_state` and answers 500 when either is missing. Authority is the route's policy and the domain's own check.
 */
final class MediaHeraldryUploadWriteResource
{
    private const FILE_PART = 'The heraldry image: a JPEG, PNG, GIF or WebP file of at most 348,000 bytes. Its type is read from the bytes, not from the name or the part type.';

    private const UPLOAD = ' Send `multipart/form-data` with one part named `file` (a JPEG, PNG, GIF or WebP image of at most 348,000 bytes). '
        . 'The server checks the real type, re-encodes the image (metadata such as EXIF and GPS is dropped; SVG and other types are 415; a transparent PNG, GIF or WebP stays PNG) '
        . 'and answers 413 when the file or its re-encoded form is too large. The API takes no image address: only an uploaded file.';

    #[OA\Put(
        path: '/v2/players/{player_id}/heraldry',
        operationId: 'setPlayerHeraldry',
        summary: 'Upload a player\'s heraldry',
        description: 'Replaces the heraldry image with the uploaded file.' . self::UPLOAD . ' Allowed for the player, an officer with edit authority over the player\'s home park or kingdom, or an ORK admin acting through a secret key with `admin:write`; a Legend\'s record is refused (403).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['file'], additionalProperties: false, properties: [
            new OA\Property(property: 'file', type: 'string', format: 'binary', description: self::FILE_PART),
        ]))),
        responses: [
            new OA\Response(response: 200, description: 'The heraldry after the upload.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'), new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'), new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT['player'], 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::HERALDRY], 'ork-replaces' => ['Player/SetHeraldry']]
    )]
    #[OA\Put(
        path: '/v2/parks/{park_id}/heraldry',
        operationId: 'setParkHeraldry',
        summary: 'Upload a park\'s heraldry',
        description: 'Replaces the heraldry image with the uploaded file.' . self::UPLOAD . ' Allowed for officers with edit authority over the park.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['file'], additionalProperties: false, properties: [
            new OA\Property(property: 'file', type: 'string', format: 'binary', description: self::FILE_PART),
        ]))),
        responses: [
            new OA\Response(response: 200, description: 'The heraldry after the upload.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'), new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'), new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT['park'], 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::HERALDRY], 'ork-replaces' => ['Heraldry/SetParkHeraldry']]
    )]
    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/heraldry',
        operationId: 'setKingdomHeraldry',
        summary: 'Upload a kingdom\'s or principality\'s heraldry',
        description: 'Replaces the heraldry image with the uploaded file.' . self::UPLOAD . ' Allowed for officers with edit authority over the kingdom or principality.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['file'], additionalProperties: false, properties: [
            new OA\Property(property: 'file', type: 'string', format: 'binary', description: self::FILE_PART),
        ]))),
        responses: [
            new OA\Response(response: 200, description: 'The heraldry after the upload.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'), new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'), new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT['kingdom'], 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::HERALDRY], 'ork-replaces' => ['Heraldry/SetKingdomHeraldry']]
    )]
    #[OA\Put(
        path: '/v2/units/{unit_id}/heraldry',
        operationId: 'setUnitHeraldry',
        summary: 'Upload a unit\'s heraldry',
        description: 'Replaces the heraldry image with the uploaded file.' . self::UPLOAD . ' Allowed for officers with create authority over the unit.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['file'], additionalProperties: false, properties: [
            new OA\Property(property: 'file', type: 'string', format: 'binary', description: self::FILE_PART),
        ]))),
        responses: [
            new OA\Response(response: 200, description: 'The heraldry after the upload.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'), new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'), new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT['unit'], 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::HERALDRY], 'ork-replaces' => ['Heraldry/SetUnitHeraldry']]
    )]
    #[OA\Put(
        path: '/v2/events/{event_id}/heraldry',
        operationId: 'setEventHeraldry',
        summary: 'Upload an event\'s heraldry',
        description: 'Replaces the heraldry image with the uploaded file.' . self::UPLOAD . ' Allowed for officers with edit authority over the event (a draft event the caller may not see answers 404).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['file'], additionalProperties: false, properties: [
            new OA\Property(property: 'file', type: 'string', format: 'binary', description: self::FILE_PART),
        ]))),
        responses: [
            new OA\Response(response: 200, description: 'The heraldry after the upload.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'), new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'), new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT['event'], 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::HERALDRY], 'ork-replaces' => ['Heraldry/SetEventHeraldry']]
    )]
    public function setHeraldry(Request $request, Context $ctx): Result
    {
        [$entity, $id] = MediaWriteSupport::target($request);
        MediaWriteSupport::guard($ctx, $entity, $id);
        // One upload slot for the read and the domain's own decode (H-13 F-6).
        $r = UploadReader::withSlot(static function () use ($request, $ctx, $entity, $id): mixed {
            $upload = UploadReader::read($request, UploadReader::HERALDRY);
            $keys = ['Token' => $ctx->token(), 'Heraldry' => $upload['base64'], 'HeraldryMimeType' => $upload['mime'], 'HeraldryUrl' => ''];
            return match ($entity) {
                'player' => $ctx->domain(\Player::class)->SetHeraldry($keys + ['MundaneId' => $id]),
                'park' => $ctx->domain(\Heraldry::class)->SetParkHeraldry($keys + ['ParkId' => $id]),
                'kingdom' => $ctx->domain(\Heraldry::class)->SetKingdomHeraldry($keys + ['KingdomId' => $id]),
                'unit' => $ctx->domain(\Heraldry::class)->SetUnitHeraldry($keys + ['UnitId' => $id]),
                'event' => $ctx->domain(\Heraldry::class)->SetEventHeraldry($keys + ['EventId' => $id]),
            };
        });
        DomainResult::flat($r)->orThrow();
        // Success does not prove a file was stored (P3-37b): read the flag and the file back.
        if (!MediaWriteSupport::state($ctx, $entity, $id)['heraldry_stored']) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }
        $url = Values::text($ctx->domain(\Heraldry::class)->GetHeraldryUrl(['Type' => MediaWriteSupport::type($entity), 'Id' => $id])['Url'] ?? null);

        return Result::ok(['has_heraldry' => true, 'url' => $url], 'HeraldryInfo');
    }
}
