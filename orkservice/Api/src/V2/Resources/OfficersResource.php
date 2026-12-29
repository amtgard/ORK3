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
use Ork\Api\V2\Support\OfficerRoles;
use Ork\Api\V2\Support\ParkOrKingdom;
use Ork\Api\V2\Support\Values;

/**
 * The officers of a park or kingdom (catalog sections 4 and 5): one path, `/v2/officers/{org_type}/{org_id}`. The list is
 * public and widens with an actor (real names). Seating a Monarch, Regent or Prime Minister moves that seat's `create`
 * grant to the new holder, so both writes need `create` over the scope, which is stricter than the website.
 *
 * Domain calls: the two domains answer `[]` on success and do nothing, silently, for a missing seat, so the writes go
 * through ApiDataParks::set_park_officer / vacate_park_officer and ApiDataKingdoms::set_officer / vacate_officer, which read
 * the seat back (0, or 3 -> 409 when the seat is missing or could not be filled, or the domain's 5 -> 403).
 */
final class OfficersResource
{
    private const CREATE = ['by' => 'path.org_type', 'when' => [
        'park' => ['name' => 'park', 'id' => 'path.org_id', 'role' => 'create'],
        'kingdom' => ['name' => 'kingdom', 'id' => 'path.org_id', 'role' => 'create'],
    ]];

    #[OA\Get(
        path: '/v2/officers/{org_type}/{org_id}',
        operationId: 'listOfficers',
        summary: 'List the officers of a park or kingdom',
        description: 'Returns who holds each office of the park or kingdom (monarch, regent, prime minister, champion, GMR), in that order: the office, '
            . 'the officer\'s player id and persona. A vacant office is not listed. Anyone may call it. Real given name and surname are shown only to '
            . 'officers with edit authority over the park or kingdom and to admins; email and username are never returned.',
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OrgType'), new OA\Parameter(ref: '#/components/parameters/OrgId')],
        responses: [
            new OA\Response(response: 200, description: 'The officers.', content: new OA\JsonContent(ref: '#/components/schemas/OfficerListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300,
            'ork-actor-adds' => 'the real given name and surname of each officer, when the caller has edit authority over the park or kingdom',
            'ork-replaces' => ['Kingdom/GetOfficers', 'Park/GetOfficers'],
        ]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        [$scope, $id] = ParkOrKingdom::of($request, $ctx);
        $items = self::officers($ctx, $scope, $id);

        // The officer tier of the real names is edit authority over the park or kingdom, so that is the Subject.
        return Result::collection($items, 'Officer', null, static fn (): Subject => ParkOrKingdom::subject($scope, $id), ['count' => count($items)]);
    }

    #[OA\Put(
        path: '/v2/officers/{org_type}/{org_id}/{role}',
        operationId: 'setOfficer',
        summary: 'Seat an officer',
        description: 'Makes the player the holder of the office (`monarch`, `regent`, `prime_minister`, `champion` or `gmr`) and returns the officer. '
            . 'For the monarch, regent and prime minister the office\'s `create` authority moves to the new holder. Seating the person already in the '
            . 'seat succeeds. The player must exist, must not be a Legend and must belong to the kingdom or one of its principalities; for a park, '
            . 'to the park\'s kingdom, its parent kingdom or one of its principalities (422). An office whose seat is missing answers 409. Only officers '
            . 'with `create` authority over the park or kingdom and ORK admins may call it, which is stricter than the website.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OrgType'), new OA\Parameter(ref: '#/components/parameters/OrgId'), new OA\Parameter(ref: '#/components/parameters/Role')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/OfficerInput')),
        responses: [
            new OA\Response(response: 200, description: 'The officer now holding the office.', content: new OA\JsonContent(ref: '#/components/schemas/OfficerEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Kingdom/SetOfficer', 'Park/SetOfficer']]
    )]
    public function set(Request $request, Context $ctx): Result
    {
        [$scope, $id] = ParkOrKingdom::of($request, $ctx);
        $role = (string) $request->params['role'];
        $playerId = (int) $request->input['body']['player_id'];
        $officer = $scope === 'park' ? self::seatInPark($ctx, $id, $role, $playerId) : self::seatInKingdom($ctx, $id, $role, $playerId);

        return Result::ok($officer, 'Officer', ParkOrKingdom::subject($scope, $id));
    }

    #[OA\Delete(
        path: '/v2/officers/{org_type}/{org_id}/{role}',
        operationId: 'vacateOfficer',
        summary: 'Vacate an office',
        description: 'Empties the office (`monarch`, `regent`, `prime_minister`, `champion` or `gmr`). For the monarch, regent and prime minister the '
            . 'seat\'s `create` authority goes with it. Vacating an office that is already empty succeeds. Only officers with `create` authority over '
            . 'the park or kingdom and ORK admins may call it, which is stricter than the website.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OrgType'), new OA\Parameter(ref: '#/components/parameters/OrgId'), new OA\Parameter(ref: '#/components/parameters/Role')],
        responses: [
            new OA\Response(response: 204, description: 'The office is vacant.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Kingdom/VacateOfficer', 'Park/VacateOfficer']]
    )]
    public function vacate(Request $request, Context $ctx): Result
    {
        [$scope, $id] = ParkOrKingdom::of($request, $ctx);
        $office = OfficerRoles::office((string) $request->params['role']);
        DomainResult::flat($scope === 'park'
            ? $ctx->domain(\ApiDataParks::class)->vacate_park_officer(['Token' => $ctx->token(), 'ParkId' => $id, 'Role' => $office])
            : $ctx->domain(\ApiDataKingdoms::class)->vacate_officer($id, $office, $ctx->token()))->orThrow();

        return Result::noContent();
    }

    /**
     * The officers in the five shared roles. GetOfficers answers status 4 when there are none: an empty list, since the
     * park or kingdom exists. The token lets the domain include the names for an officer; the Presenter then applies
     * the officer tier again, so nothing depends on the domain alone.
     *
     * @return list<array<string,mixed>>
     */
    private static function officers(Context $ctx, string $scope, int $id): array
    {
        $raw = $scope === 'park'
            ? $ctx->domain(\Park::class)->GetOfficers(['ParkId' => $id, 'Token' => $ctx->token()])
            : $ctx->domain(\Kingdom::class)->GetOfficers(['KingdomId' => $id, 'Token' => $ctx->token()]);
        $rows = (array) ($raw['Officers'] ?? []);
        if ($rows === [] && (int) ($raw['Status']['Status'] ?? 1) === 4) {
            return [];
        }
        $rows = (array) (DomainResult::nested($raw)->orThrow()->payload()['Officers'] ?? []);

        return array_values(array_filter(array_map(self::officer(...), $rows)));
    }

    /** One officer row, or null for an office outside the five shared roles or a row whose holder is gone. */
    private static function officer(array $o): ?array
    {
        $role = OfficerRoles::map($o['OfficerRole'] ?? null);
        $playerId = (int) ($o['MundaneId'] ?? 0);
        if ($role === null || $playerId <= 0) {
            return null;
        }
        return [
            'role' => $role,
            'player_id' => $playerId,
            'persona' => (string) ($o['Persona'] ?? ''),
            'given_name' => Values::text($o['GivenName'] ?? null),
            'surname' => Values::text($o['Surname'] ?? null),
        ];
    }

    /**
     * The domain checks nothing about the new holder beyond the Legend refusal, so the player's home kingdom must be in the
     * park's kingdom family: the park's own kingdom, its parent when that is a principality, or one of its principalities.
     */
    private static function seatInPark(Context $ctx, int $parkId, string $role, int $playerId): array
    {
        $player = $ctx->playerScope($playerId);
        if ($player === null) {
            throw Problem::field('body.player_id', 'not_found', 'There is no player with this id.');
        }
        if ($player['is_legend'] === true) {
            throw Problem::field('body.player_id', 'invalid', 'A Legend cannot hold an office.');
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
            throw Problem::field('body.player_id', 'invalid', 'The player\'s home kingdom is not the park\'s kingdom or one related to it.');
        }
        DomainResult::flat($ctx->domain(\ApiDataParks::class)->set_park_officer([
            'Token' => $ctx->token(),
            'ParkId' => $parkId,
            'MundaneId' => $playerId,
            'Role' => OfficerRoles::office($role),
        ]))->orThrow();

        foreach (self::officers($ctx, 'park', $parkId) as $officer) {
            if ($officer['role'] === $role) {
                return $officer;
            }
        }
        throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
    }

    /** The wrapper checks the player, calls the domain and reads the seat back. */
    private static function seatInKingdom(Context $ctx, int $kingdomId, string $role, int $playerId): array
    {
        $data = $ctx->domain(\ApiDataKingdoms::class);
        $office = OfficerRoles::office($role);
        DomainResult::flat($data->set_officer($kingdomId, $office, $playerId, $ctx->token()))->orThrow();
        $row = $data->officer_row($kingdomId, $office);

        return ($row === null ? null : self::officer($row)) ?? throw new Problem(404, ErrorCodes::NOT_FOUND, 'Officer not found');
    }
}
