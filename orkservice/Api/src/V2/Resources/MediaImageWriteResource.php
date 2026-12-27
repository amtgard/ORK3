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
 * The player photo (catalog section 12): `PUT` and `DELETE /players/{player_id}/image`.
 *
 * Upload: `UploadReader::PLAYER_IMAGE` sniffs the bytes, re-encodes (EXIF and GPS gone, polyglots defeated, SVG and non-images 415) and enforces
 * 1,000,000 bytes on the input and on the re-encoded output (the domain's 1,365,334 base64 characters). No address is ever taken: the domain's
 * `ImageUrl` request key is always ''. `Player::SetImage` answers a real flat status (4 -> 422, 5 -> 403) but writes its media audit even when the
 * write fails (accepted); the wrapper re-reads `has_image` and answers 500 if the photo is not on file.
 * Domain keys: `Token`, `MundaneId`, `Image` (base64), `ImageMimeType`, `ImageUrl` ('').
 *
 * Remove: `Player::RemoveImage` with `Token` and `MundaneId`; it deletes only the `.jpg`, so `ApiDataMedia::remove_player_image_files` deletes the
 * rest. Removing a photo that is not there succeeds. A Legend's record is refused by the domain (403).
 */
final class MediaImageWriteResource
{
    private const POLICY = ['any' => [
        ['name' => 'self', 'player' => 'path.player_id'],
        ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'],
    ]];

    #[OA\Put(
        path: '/v2/players/{player_id}/image',
        operationId: 'setPlayerImage',
        summary: 'Upload a player\'s photo',
        description: 'Replaces the player\'s profile photo with the uploaded file. Send `multipart/form-data` with one part named `file` (a JPEG, PNG, GIF or WebP image of at most 1,000,000 bytes). '
            . 'The server checks the real type, re-encodes the image (metadata such as EXIF and GPS is dropped; SVG and other types are 415) and answers 413 when the file or its re-encoded form is too large. '
            . 'The API takes no image address: only an uploaded file. Allowed for the player, an officer with edit authority over the player\'s home park or kingdom, or an ORK admin acting through a secret key with `admin:write`; a Legend\'s record is refused (403).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['file'], additionalProperties: false, properties: [
            new OA\Property(property: 'file', type: 'string', format: 'binary', description: 'The photo: a JPEG, PNG, GIF or WebP file of at most 1,000,000 bytes. Its type is read from the bytes, not from the name or the part type.'),
        ]))),
        responses: [
            new OA\Response(response: 200, description: 'The photo after the upload.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerImageEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'), new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'), new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'), new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => self::POLICY, 'ork-cost' => 1, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::PLAYER_IMAGE], 'ork-replaces' => ['Player/SetImage']]
    )]
    public function setImage(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        MediaWriteSupport::guard($ctx, 'player', $playerId);
        // One upload slot for the read and the domain's own decode.
        $r = UploadReader::withSlot(static function () use ($request, $ctx, $playerId): mixed {
            $upload = UploadReader::read($request, UploadReader::PLAYER_IMAGE);
            return $ctx->domain(\Player::class)->SetImage([
                'Token' => $ctx->token(),
                'MundaneId' => $playerId,
                'Image' => $upload['base64'],
                'ImageMimeType' => $upload['mime'],
                'ImageUrl' => '',
            ]);
        });
        DomainResult::flat($ctx->domain(\ApiDataMedia::class)->server_fault($r))->orThrow(); // 3 (could not write) is a server fault
        if (!MediaWriteSupport::state($ctx, 'player', $playerId)['has_image']) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::ok(['has_image' => true], 'PlayerImage');
    }

    #[OA\Delete(
        path: '/v2/players/{player_id}/image',
        operationId: 'deletePlayerImage',
        summary: 'Remove a player\'s photo',
        description: 'Deletes the player\'s profile photo (of either format, JPEG or PNG). Removing a photo that is not there succeeds. Allowed for the player, an officer with edit authority over the player\'s home park or kingdom, or an ORK admin acting through a secret key with `admin:write`; a Legend\'s record is refused (403).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 204, description: 'The photo is removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'), new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'), new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'media:write', 'ork-policy' => self::POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Player/RemoveImage']]
    )]
    public function deleteImage(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        MediaWriteSupport::guard($ctx, 'player', $playerId);
        DomainResult::flat($ctx->domain(\ApiDataMedia::class)->remove_player_image($playerId, $ctx->token()))->orThrow();

        return Result::noContent();
    }
}
