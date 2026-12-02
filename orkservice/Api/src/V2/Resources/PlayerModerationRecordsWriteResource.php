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
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\PlayerModerationState;
use Ork\Api\V2\Support\UploadReader;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Player moderation writes II (W-02.2, catalog sections 3, 4 and 5): the waiver, reconciled class credits and the
 * kingdom and park waiver resets.
 *
 * Waiver files (P3-25c, W-00.1 review): the upload goes through `UploadReader::WAIVER` only (images re-encoded, PDFs
 * checked for `%PDF-` and a trailing `%%EOF` and stored unchanged, 348,000 bytes); `WaiverUrl` is always `''` (no
 * server-side fetch); the response is the `waivered` flag only, never a URL or path. This API has no waiver download
 * route: any future one must check authority first and send `Content-Type: application/pdf`, `Content-Disposition:
 * attachment`, `X-Content-Type-Options: nosniff` and `Content-Security-Policy: sandbox`, and never hand a stored waiver
 * path to a file function a `phar://` wrapper could reach (Phase 6 S-10).
 *
 * Domain calls and the status map (P3-06): `Player::SetWaiver` answers the standard FLAT vocabulary (4 → 422, 5 → 403);
 * `SetPlayerReconciledCredits` and `ResetWaivers` go through `ApiDataPlayerModeration` (class-id check and profile
 * bust; one scope id and the count). Domain request keys sent (P3-12): `Token`, `MundaneId`, `Waivered`, `Waiver`,
 * `WaiverMimeType`, `WaiverUrl` (always ''); `Reconcile` [`ClassId`, `Quantity`]; `KingdomId` | `ParkId` (the other 0).
 */
final class PlayerModerationRecordsWriteResource
{
    private const OFFICER_EDIT = ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'];

    #[OA\Put(
        path: '/v2/players/{player_id}/waiver',
        operationId: 'setPlayerWaiver',
        summary: 'Upload a player\'s waiver or set the waiver flag',
        description: 'Either uploads the signed waiver as `multipart/form-data` with one part named `file` (a JPEG, PNG, GIF or WebP '
            . 'image, re-encoded on the server, or a PDF stored as sent; at most 348,000 bytes) and marks the waiver on file, or, '
            . 'as JSON `{"waivered": true|false}` without a file, sets the flag alone (the website\'s "waiver on file" checkbox; '
            . 'clearing the flag keeps any stored file). Returns only the `waivered` flag: the waiver file is never exposed by '
            . 'this API. Officers with edit authority over the player\'s home park may call it; a Legend\'s record only by '
            . 'those who may manage it (403). An ORK admin acts through a secret key with `admin:write`. Rosters show the '
            . 'flag after their cache expires (up to 20 minutes).',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: [
            new OA\JsonContent(ref: '#/components/schemas/PlayerWaiverInput'),
            new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(
                type: 'object',
                required: ['file'],
                additionalProperties: false,
                properties: [
                    new OA\Property(property: 'file', type: 'string', format: 'binary', description: 'The signed waiver: a JPEG, PNG, GIF or WebP image, or a PDF; at most 348,000 bytes.'),
                ]
            )),
        ]),
        responses: [
            new OA\Response(response: 200, description: 'The waiver flag after the change.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerWaiverStateEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:write',
            'ork-policy' => self::OFFICER_EDIT,
            'ork-cost' => 1,
            'ork-max-body' => UploadReader::MAX_BODY[UploadReader::WAIVER],
            'ork-replaces' => ['Player/SetWaiver'],
        ]
    )]
    public function setWaiver(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        if (UploadReader::isMultipart($request)) {
            $upload = UploadReader::read($request, UploadReader::WAIVER);
            $fields = ['Waivered' => 1, 'Waiver' => $upload['base64'], 'WaiverMimeType' => $upload['mime']];
        } else {
            $body = $request->input['body'];
            if (!array_key_exists('waivered', $body)) {
                throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', '1 field failed validation.', [
                    ['field' => 'body.waivered', 'code' => 'required', 'message' => 'Send `waivered`, or upload the waiver as multipart/form-data.'],
                ]);
            }
            $fields = ['Waivered' => $body['waivered'] ? 1 : 0, 'Waiver' => '', 'WaiverMimeType' => ''];
        }
        // FLAT. The bytes are base64 here and only written to the waiver directory under the player's numeric id.
        DomainResult::flat($ctx->domain(\Player::class)->SetWaiver([
            'Token' => $ctx->token(),
            'MundaneId' => $playerId,
            'WaiverUrl' => '',
        ] + $fields))->orThrow();

        return Result::ok(['waivered' => PlayerModerationState::read($ctx, $playerId)['waivered']], 'PlayerWaiverState', Subject::player($playerId));
    }

    #[OA\Put(
        path: '/v2/players/{player_id}/classes/reconciled-credits',
        operationId: 'setPlayerClassesReconciledCredits',
        summary: 'Set a player\'s reconciled class credits',
        description: 'Sets the credits an officer reconciled for the listed classes (whole credits, 0 to 9999; classes not listed keep '
            . 'their value) and returns every class the player has reconciled credits for. Class ids must be active classes from '
            . '`GET /reference/attendance-classes`, each at most once. Officers with edit authority over the player\'s home park '
            . 'may call it; a Legend\'s record only by those who may manage it (403). An ORK admin acts through a secret key '
            . 'with `admin:write`.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerReconciledCreditsInput')),
        responses: [
            new OA\Response(response: 200, description: 'The player\'s reconciled credits after the change.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerReconciledCreditListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => self::OFFICER_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Player/SetPlayerReconciledCredits']]
    )]
    public function setReconciledCredits(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $rows = [];
        $seen = [];
        $errors = [];
        foreach ($request->input['body']['credits'] as $i => $c) {
            if (isset($seen[$c['class_id']])) {
                $errors[] = ['field' => "body.credits[$i].class_id", 'code' => 'conflict', 'message' => 'This class is listed more than once.'];
            }
            $seen[$c['class_id']] = true;
            $rows[] = ['class_id' => $c['class_id'], 'reconciled' => $c['reconciled_credits']];
        }
        $this->refuse($errors);
        $r = $ctx->domain(\ApiDataPlayerModeration::class)->set_reconciled_credits($playerId, $rows, $ctx->token());
        foreach ((array) ($r['UnknownClassIds'] ?? []) as $i => $classId) {
            $errors[] = ['field' => "body.credits[$i].class_id", 'code' => 'enum', 'message' => 'Not an active attendance class.'];
        }
        $this->refuse($errors);
        DomainResult::flat($r)->orThrow();

        $items = array_map(static fn (array $row): array => [
            'class_id' => $row['class_id'],
            'reconciled_credits' => $row['reconciled'],
        ], $ctx->domain(\ApiDataPlayerModeration::class)->reconciled_credits($playerId));
        return Result::collection($items, 'PlayerReconciledCredit', null, static fn (): Subject => Subject::player($playerId), ['count' => count($items)]);
    }

    #[OA\Post(
        path: '/v2/kingdoms/{kingdom_id}/waiver-resets',
        operationId: 'resetKingdomWaivers',
        summary: 'Clear the waiver flag of every player in a kingdom',
        description: 'Clears the waiver flag of every player whose home is this kingdom (Legends excepted; a principality\'s players '
            . 'are not included) and returns how many were cleared. Requires `?confirm=true`: one call changes every player of '
            . 'the kingdom. The cleared players are recorded in the ORK audit log. Kingdom officers with edit authority may call '
            . 'it; an ORK admin through a secret key with `admin:write`. Rosters show the change after their cache expires (up '
            . 'to 20 minutes).',
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Confirm')],
        responses: [
            new OA\Response(response: 200, description: 'How many waivers were cleared.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerWaiverResetEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => ['name' => 'kingdom', 'id' => 'path.kingdom_id', 'role' => 'edit'], 'ork-cost' => 1, 'ork-replaces' => ['Player/ResetWaivers']]
    )]
    public function resetKingdomWaivers(Request $request, Context $ctx): Result
    {
        return $this->reset($request, $ctx, 'kingdom', $request->params['kingdom_id']);
    }

    #[OA\Post(
        path: '/v2/parks/{park_id}/waiver-resets',
        operationId: 'resetParkWaivers',
        summary: 'Clear the waiver flag of every player in a park',
        description: 'Clears the waiver flag of every player whose home is this park (Legends excepted) and returns how many were '
            . 'cleared. Requires `?confirm=true`: one call changes every player of the park. The cleared players are recorded in '
            . 'the ORK audit log. Park officers with edit authority (or officers of its kingdom) may call it; an ORK admin '
            . 'through a secret key with `admin:write`. Rosters show the change after their cache expires (up to 20 minutes).',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId'), new OA\Parameter(ref: '#/components/parameters/Confirm')],
        responses: [
            new OA\Response(response: 200, description: 'How many waivers were cleared.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerWaiverResetEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => ['name' => 'park', 'id' => 'path.park_id', 'role' => 'edit'], 'ork-cost' => 1, 'ork-replaces' => ['Player/ResetWaivers']]
    )]
    public function resetParkWaivers(Request $request, Context $ctx): Result
    {
        return $this->reset($request, $ctx, 'park', $request->params['park_id']);
    }

    private function reset(Request $request, Context $ctx, string $scope, int $id): Result
    {
        WriteSupport::requireConfirm($request);
        $r = DomainResult::flat($ctx->domain(\ApiDataPlayerModeration::class)->reset_waivers($scope, $id, $ctx->token()))->orThrow();
        $subject = $scope === 'kingdom' ? Subject::kingdom($id) : Subject::park($id);
        return Result::ok(['waivers_reset' => (int) ($r->payload()['Reset'] ?? 0)], 'PlayerWaiverReset', $subject);
    }

    /** @param list<array{field: string, code: string, message: string}> $errors */
    private function refuse(array $errors): void
    {
        if ($errors !== []) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', count($errors) === 1 ? '1 field failed validation.' : count($errors) . ' fields failed validation.', $errors);
        }
    }
}
