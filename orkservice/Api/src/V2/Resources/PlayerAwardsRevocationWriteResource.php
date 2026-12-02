<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * Player award revocations (catalog section 3, task W-03; split from PlayerAwardsWriteResource by the 400-line rule):
 * revoke one award, reactivate it, revoke them all. Each call goes through ApiDataAwards, which answers the standard
 * flat status (P3-06); the domain re-checks authority with the actor's token, including the Legend rule (403).
 */
final class PlayerAwardsRevocationWriteResource
{
    /** An award id under the path player: 404 unless the award row is held by that player (P3 item 7). */
    private const AWARD_CREATE = [
        'name' => 'player.officer',
        'player' => ['fact' => 'award_row', 'id' => 'path.player_award_id', 'field' => 'player_id', 'parent' => 'path.player_id'],
        'role' => 'create',
    ];
    private const OFFICER_CREATE = ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'create'];

    #[OA\Put(
        path: '/v2/players/{player_id}/awards/{player_award_id}/revocation',
        operationId: 'setPlayerAwardRevocation',
        summary: 'Revoke an award from a player',
        description: 'Takes the award away from the player and keeps the record, with the reason, among the player\'s revoked awards '
            . '(GET /v2/players/{player_id}/awards/revoked). It no longer appears on the player\'s awards. Undo it with DELETE on the same '
            . 'path. Only officers with create authority over the player\'s home park (or its kingdom) and ORK admins may call this; a '
            . 'Legend\'s awards only kingdom officers and admins (403). An award id that is not one this player holds is 404.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/PlayerAwardId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AwardRevocationInput')),
        responses: [
            new OA\Response(response: 204, description: 'The award was revoked.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'awards:write', 'ork-policy' => self::AWARD_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Player/RevokeAward']]
    )]
    public function setRevocation(Request $request, Context $ctx): Result
    {
        $reason = trim((string) $request->input['body']['revocation']);
        DomainResult::flat($ctx->domain(\ApiDataAwards::class)->revoke_award($request->params['player_award_id'], $reason, $ctx->token()))->orThrow();
        return Result::noContent();
    }

    #[OA\Delete(
        path: '/v2/players/{player_id}/awards/{player_award_id}/revocation',
        operationId: 'deletePlayerAwardRevocation',
        summary: 'Reactivate a revoked award',
        description: 'Gives a revoked award back to the player it was taken from and clears the revocation reason and date. The id is one '
            . 'of the player\'s revoked awards (GET /v2/players/{player_id}/awards/revoked): an award that was never this player\'s is 404, '
            . 'one they hold that is not revoked is 409. Only officers with create authority over the player\'s home park (or its kingdom) '
            . 'and ORK admins may call this; a Legend\'s awards only kingdom officers and admins (403).',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/PlayerAwardId')],
        responses: [
            new OA\Response(response: 204, description: 'The award was given back.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        // A revoked award is held by nobody, so the award_row fact cannot tie it to the path player: the policy proves
        // authority over the path player and ApiDataAwards::reactivate_award answers 404 unless it was stripped from them.
        x: ['ork-scope' => 'awards:write', 'ork-policy' => self::OFFICER_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Player/ReactivateAward']]
    )]
    public function deleteRevocation(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataAwards::class)->reactivate_award(
            $request->params['player_award_id'],
            $request->params['player_id'],
            $ctx->token()
        ))->orThrow();
        return Result::noContent();
    }
}
