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
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\MediaWriteSupport;
use Ork\Api\V2\Support\UploadReader;
use Ork\Api\V2\Support\Values;

/**
 * Heraldry (catalog section 12) of players, parks, kingdoms, units and events: one path, `/v2/heraldry/{owner_type}/{owner_id}`.
 * The read is public; the writes use the edit authority of the type named in the path (`MediaWriteSupport::EDIT`).
 */
final class MediaHeraldryResource
{
    private const FILE_PART = 'The heraldry image: a JPEG, PNG, GIF or WebP file of at most 348,000 bytes. Its type is read from the bytes, not from the name or the part type.';

    private const UPLOAD = ' Send `multipart/form-data` with one part named `file` (a JPEG, PNG, GIF or WebP image of at most 348,000 bytes). '
        . 'The server checks the real type, re-encodes the image (metadata such as EXIF and GPS is dropped; SVG and other types are 415; a transparent PNG, GIF or WebP stays PNG) '
        . 'and answers 413 when the file or its re-encoded form is too large. The API takes no image address: only an uploaded file.';

    /** An unknown entity is 404 (never `{has_heraldry: false}`, which would make every integer look like a valid id). */
    #[OA\Get(
        path: '/v2/heraldry/{owner_type}/{owner_id}',
        operationId: 'getHeraldry',
        summary: 'Get the heraldry of a player, park, kingdom, unit or event',
        description: 'Says whether the player, park, kingdom or principality, unit or event has heraldry on file and, if so, the address of the image. Anyone may call it, with or without a key. '
            . 'An id that matches nothing is 404, and so is a draft event unless the caller may see it. The same address is `heraldry_url` on the entity itself.',
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OwnerType'), new OA\Parameter(ref: '#/components/parameters/OwnerId')],
        responses: [
            new OA\Response(response: 200, description: 'The heraldry.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-actor-adds' => 'the heraldry of a draft event, when the caller may see that draft (its creator, managers, staff and admins)',
            'ork-replaces' => ['Heraldry/GetHeraldryUrl'],
        ]
    )]
    public function getHeraldry(Request $request, Context $ctx): Result
    {
        [$entity, $id] = MediaWriteSupport::target($request);
        // The public policy has no fact reference, so the handler answers its own 404 (README step 4).
        match ($entity) {
            'player' => Exists::player($ctx, $id),
            'park' => Exists::park($ctx, $id),
            'kingdom' => Exists::kingdom($ctx, $id),
            'unit' => Exists::unit($ctx, $id),
            'event' => EventVisibility::visibleEvent($ctx, $id),
        };
        $url = self::url($ctx, $entity, $id);
        // The domain returns the default `.jpg` address when no file exists; only a real file carries the `?v=` cache-buster.
        $has = $url !== null && str_contains($url, '?v=');

        return Result::ok(['has_heraldry' => $has, 'url' => $has ? $url : null], 'HeraldryInfo');
    }

    /**
     * Input: one multipart part named `file` and nothing else. No URL is ever taken: the domain's `HeraldryUrl` request key is
     * always sent as '' (the domain would otherwise fetch the address server side). `UploadReader::HERALDRY` sniffs the bytes,
     * re-encodes the image (EXIF and GPS gone, polyglots defeated, SVG and non-images 415) and enforces the 348,000-byte cap on
     * the input and on the re-encoded output; the domain receives the result as its base64 `Heraldry` field with the
     * matching `HeraldryMimeType`, never the client's.
     *
     * Domain calls and the status map (all answer the flat vocabulary, 4 -> 422, 5 -> 403, -1 -> 404):
     * - player: `Player::SetHeraldry` (carries the media audit), keys `Token`, `MundaneId`, `Heraldry`, `HeraldryMimeType`, `HeraldryUrl` ('');
     * - park / kingdom / unit / event: `Heraldry::SetParkHeraldry` / `SetKingdomHeraldry` / `SetUnitHeraldry` / `SetEventHeraldry`, keys
     *   `Token`, `ParkId` | `KingdomId` | `UnitId` | `EventId`, `Heraldry`, `HeraldryMimeType`, `HeraldryUrl` ('').
     * The domain answers Success when nothing was stored, so the wrapper re-reads the flag and the file through
     * `ApiDataMedia::media_state` and answers 500 when either is missing. Authority is the route's policy and the domain's own check.
     */
    #[OA\Put(
        path: '/v2/heraldry/{owner_type}/{owner_id}',
        operationId: 'setHeraldry',
        summary: 'Upload heraldry',
        description: 'Replaces the heraldry image with the uploaded file.' . self::UPLOAD . ' Allowed for' . MediaWriteSupport::WHO,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OwnerType'), new OA\Parameter(ref: '#/components/parameters/OwnerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['file'], additionalProperties: false, properties: [
            new OA\Property(property: 'file', type: 'string', format: 'binary', description: self::FILE_PART),
        ]))),
        responses: [
            new OA\Response(response: 200, description: 'The heraldry after the upload.', content: new OA\JsonContent(ref: '#/components/schemas/HeraldryInfoEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'), new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'), new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT, 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::HERALDRY], 'ork-replaces' => ['Player/SetHeraldry', 'Heraldry/SetParkHeraldry', 'Heraldry/SetKingdomHeraldry', 'Heraldry/SetUnitHeraldry', 'Heraldry/SetEventHeraldry']]
    )]
    public function setHeraldry(Request $request, Context $ctx): Result
    {
        [$entity, $id] = MediaWriteSupport::target($request);
        MediaWriteSupport::guard($ctx, $entity, $id);
        // One upload slot for the read and the domain's own decode.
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
        // Success does not prove a file was stored: read the flag and the file back.
        if (!MediaWriteSupport::state($ctx, $entity, $id)['heraldry_stored']) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::ok(['has_heraldry' => true, 'url' => self::url($ctx, $entity, $id)], 'HeraldryInfo');
    }

    /**
     * Domain calls (flat vocabulary, 4 -> 422, 5 -> 403): `Player::RemoveHeraldry` (carries the media audit) with `Token`,
     * `MundaneId`; `Heraldry::RemoveParkHeraldry` | `RemoveKingdomHeraldry` | `RemoveUnitHeraldry` | `RemoveEventHeraldry` with `Token` and
     * `ParkId` | `KingdomId` | `UnitId` | `EventId`. The player remover deletes only the `.jpg`, so after it succeeds the wrapper
     * calls `ApiDataMedia::remove_player_heraldry_files`: an uploaded PNG would otherwise stay on disk and keep answering the
     * heraldry read.
     */
    #[OA\Delete(
        path: '/v2/heraldry/{owner_type}/{owner_id}',
        operationId: 'deleteHeraldry',
        summary: 'Remove heraldry',
        description: 'Deletes the heraldry image. Removing heraldry that is not there succeeds. A player\'s heraldry of either format (JPEG or PNG) is deleted. Allowed for' . MediaWriteSupport::WHO,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OwnerType'), new OA\Parameter(ref: '#/components/parameters/OwnerId')],
        responses: [
            new OA\Response(response: 204, description: 'The heraldry is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 409, ref: '#/components/responses/Problem409'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => MediaWriteSupport::EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Player/RemoveHeraldry', 'Heraldry/RemoveParkHeraldry', 'Heraldry/RemoveKingdomHeraldry', 'Heraldry/RemoveUnitHeraldry', 'Heraldry/RemoveEventHeraldry']]
    )]
    public function deleteHeraldry(Request $request, Context $ctx): Result
    {
        [$entity, $id] = MediaWriteSupport::target($request);
        MediaWriteSupport::guard($ctx, $entity, $id);
        DomainResult::flat($ctx->domain(\ApiDataMedia::class)->remove_heraldry($entity, $id, $ctx->token()))->orThrow();

        return Result::noContent();
    }

    private static function url(Context $ctx, string $entity, int $id): ?string
    {
        return Values::text($ctx->domain(\Heraldry::class)->GetHeraldryUrl(['Type' => MediaWriteSupport::type($entity), 'Id' => $id])['Url'] ?? null);
    }
}
