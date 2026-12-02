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
use Ork\Api\V2\Support\ParkMapping;
use Ork\Api\V2\Support\ParkWriteSupport;

/**
 * Parks family, write side, part 3b (Phase 3 W-07.3): the park's officer seats. Seating a Monarch, Regent or Prime Minister
 * moves that seat's `create` grant to the new holder, so both routes need `create` over the park, which is stricter than the
 * website (P3-28b, P3-29d). The new holder must exist, must not be a Legend and must have a home kingdom in the park's
 * kingdom family (the park's own kingdom, its parent when that is a principality, or one of its principalities): the domain
 * checks none of this beyond the Legend refusal.
 *
 * Domain calls (P3-06 map): Park::SetOfficer and VacateOfficer answer `[]` on success and do nothing, silently, for a missing
 * seat, so both go through ApiDataParks::set_park_officer / vacate_park_officer, which read the seat back (0, or 3 -> 409
 * when the seat is missing or could not be filled, or the domain's 5 -> 403). Domain request keys sent (P3-12): SetOfficer
 * Token, ParkId, MundaneId, Role; VacateOfficer Token, ParkId, Role. KingdomId is never sent (the domain derives it).
 */
final class ParksOfficersWriteResource
{
    private const PARK_CREATE = ['name' => 'park', 'id' => 'path.park_id', 'role' => 'create'];

    #[OA\Put(
        path: '/v2/parks/{park_id}/officers/{role}',
        operationId: 'setParkOfficer',
        summary: 'Seat a park officer',
        description: 'Makes the player the holder of the office (monarch, regent, prime minister, champion or GMR) and returns the officer. '
            . 'For monarch, regent and prime minister the office\'s `create` grant moves to the new holder. Needs `create` authority over '
            . 'the park, which is stricter than the website. The player must exist, must not be a Legend and must belong to the park\'s '
            . 'kingdom (or its parent kingdom or one of its principalities); a park whose office seat is missing answers 409.',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId'), new OA\Parameter(ref: '#/components/parameters/Role')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ParkOfficerInput')),
        responses: [
            new OA\Response(response: 200, description: 'The officer now holding the office.', content: new OA\JsonContent(ref: '#/components/schemas/OfficerEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::PARK_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Park/SetOfficer']]
    )]
    public function set(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $role = (string) $request->params['role'];
        $playerId = (int) $request->input['body']['player_id'];

        $player = $ctx->playerScope($playerId);
        if ($player === null) {
            throw ParkWriteSupport::invalid('body.player_id', 'not_found', 'There is no player with this id.');
        }
        if ($player['is_legend'] === true) {
            throw ParkWriteSupport::invalid('body.player_id', 'invalid', 'A Legend cannot hold an office.');
        }
        $facts = $ctx->domain(\ApiFacts::class);
        $parkKingdom = (int) $facts->park_scope($parkId)['kingdom_id'];
        $home = (int) $player['kingdom_id'];
        $inFamily = $home > 0 && (
            $home === $parkKingdom
            || (int) ($facts->kingdom_scope($home)['parent_kingdom_id'] ?? 0) === $parkKingdom
            || (int) ($facts->kingdom_scope($parkKingdom)['parent_kingdom_id'] ?? 0) === $home
        );
        if (!$inFamily) {
            throw ParkWriteSupport::invalid('body.player_id', 'invalid', 'The player\'s home kingdom is not the park\'s kingdom or one related to it.');
        }

        DomainResult::flat($ctx->domain(\ApiDataParks::class)->set_park_officer([
            'Token' => $ctx->token(),
            'ParkId' => $parkId,
            'MundaneId' => $playerId,
            'Role' => ParkWriteSupport::domainRole($role),
        ]))->orThrow();

        foreach (ParkMapping::officers($ctx, $parkId) as $officer) {
            if ($officer['role'] === $role) {
                return Result::ok($officer, 'Officer', Subject::park($parkId));
            }
        }
        throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
    }

    #[OA\Delete(
        path: '/v2/parks/{park_id}/officers/{role}',
        operationId: 'vacateParkOfficer',
        summary: 'Vacate a park office',
        description: 'Empties the office (monarch, regent, prime minister, champion or GMR). For monarch, regent and prime minister the '
            . 'seat\'s `create` grant is released with it. Vacating an office that is already empty succeeds. Needs `create` authority '
            . 'over the park, which is stricter than the website.',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId'), new OA\Parameter(ref: '#/components/parameters/Role')],
        responses: [
            new OA\Response(response: 204, description: 'The office is vacant.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::PARK_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Park/VacateOfficer']]
    )]
    public function vacate(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataParks::class)->vacate_park_officer([
            'Token' => $ctx->token(),
            'ParkId' => $request->params['park_id'],
            'Role' => ParkWriteSupport::domainRole((string) $request->params['role']),
        ]))->orThrow();

        return Result::noContent();
    }
}
