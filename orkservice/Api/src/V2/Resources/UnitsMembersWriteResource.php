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
use Ork\Api\V2\Support\ParkWriteSupport;
use Ork\Api\V2\Support\UnitMapping;
use Ork\Api\V2\Support\UnitWriteSupport;

/**
 * Units family, write side, part 2 (catalog section 6; Phase 3 W-09.2, P3-31b): add, change, retire and remove a
 * unit's members. Every route that returns a member answers exactly as `GET /v2/units/{unit_id}/members` lists it
 * (UnitMapping::member, presented for that player).
 *
 * The three domain methods map onto two routes. All answer a FLAT standard status (0 ok, 4 -> 422, 5 -> 403), so they go
 * through DomainResult::flat()->orThrow(); AddMember's Success($unit_mundane_id) carries the id in Detail. Keys sent (P3-12):
 *   AddMember     Token, UnitId, MundaneId, Role, Title, Active (always 'Active')
 *   SetMember     Token, UnitMundaneId, Role, Title, Active (always the membership's current state: the domain overwrites
 *                 all three, so a PATCH reads the row and sends the merged values)
 *   RetireMember  Token, UnitMundaneId, UnitId   (PATCH {active: false}; also strips the member's unit grant, which SetMember does not)
 *   RemoveMember  Token, UnitMundaneId, UnitId   (a hard delete of the roster row)
 * Both go through ApiDataUnits::retire_member / remove_member, which also delete every remaining unit grant of the player on
 * the unit (the domain deletes only the first, and a merge can leave a player with two).
 * The `unit_member` fact with a parent proves the member id belongs to the path unit (P3-13): the domain authorizes
 * SetMember and RetireMember on the row's real unit, never the path's.
 */
final class UnitsMembersWriteResource
{
    private const UNIT_CREATE = ['name' => 'unit', 'id' => 'path.unit_id', 'role' => 'create'];
    /** The membership's own unit, proved to be the path unit (404 for a member of another unit). */
    private const MEMBER_UNIT_CREATE = [
        'name' => 'unit',
        'id' => ['fact' => 'unit_member', 'id' => 'path.unit_member_id', 'field' => 'unit_id', 'parent' => 'path.unit_id'],
        'role' => 'create',
    ];

    #[OA\Post(
        path: '/v2/units/{unit_id}/members',
        operationId: 'createUnitMember',
        summary: 'Add a member to a unit',
        description: 'Adds a player to the unit\'s roster with a role and an optional title and returns the membership as the member list shows it. '
            . 'A player who left the unit earlier is taken back (their old membership is revived with the new role and title). The player must '
            . 'exist and must not be a Legend (422 naming `body.player_id`); a player who is already an active member is 409. Adding a member does '
            . 'not make them a manager. A retired unit is 409. Needs manager authority over the unit; members cannot add themselves or leave through the API yet.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UnitMemberInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The member was added.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the membership (the one `PATCH` and `DELETE` take).', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/UnitMemberEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::UNIT_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Unit/AddMember']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $unitId = $request->params['unit_id'];
        UnitWriteSupport::requireActive($ctx, $unitId);
        $in = $request->input['body'];
        $playerId = (int) $in['player_id'];
        $player = $ctx->playerScope($playerId);
        if ($player === null) {
            throw ParkWriteSupport::invalid('body.player_id', 'not_found', 'There is no player with this id.');
        }
        if (($player['is_legend'] ?? false) === true) {
            throw ParkWriteSupport::invalid('body.player_id', 'invalid', 'A Legend cannot be added to a unit.');
        }
        if ($ctx->domain(\ApiDataUnits::class)->member_state($unitId, $playerId) === 'Active') {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'The player is already an active member of this unit.', [
                ['field' => 'body.player_id', 'code' => 'already_member', 'message' => 'The player is already an active member of this unit.'],
            ]);
        }

        $added = DomainResult::flat($ctx->domain(\Unit::class)->AddMember([
            'Token' => $ctx->token(),
            'UnitId' => $unitId,
            'MundaneId' => $playerId,
            'Role' => (string) $in['role'],
            'Title' => (string) ($in['title'] ?? ''),
            'Active' => 'Active',
        ]))->orThrow();
        $memberId = (int) $added->detail(); // Success($unit_mundane_id)
        if ($memberId < 1) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created($this->member($ctx, $memberId), 'UnitMember', "/api/v2/units/$unitId/members/$memberId", Subject::player($playerId));
    }

    #[OA\Delete(
        path: '/v2/units/{unit_id}/members/{unit_member_id}',
        operationId: 'deleteUnitMember',
        summary: 'Remove a member from a unit',
        description: 'Deletes the roster row of the membership (a hard delete, so the player\'s time in the unit leaves no history; to keep it, retire the member '
            . 'with `PATCH` and `active: false`) and removes the player\'s manager grant on the unit. Removing the last manager leaves the unit with none, '
            . 'which lets a remaining leader claim it. A Legend\'s membership cannot be removed (403). A membership that belongs to another unit is 404. '
            . 'Needs manager authority over the unit; a member cannot leave a unit through the API yet. A retired unit is 409.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId'), new OA\Parameter(ref: '#/components/parameters/UnitMemberId')],
        responses: [
            new OA\Response(response: 204, description: 'The member was removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::MEMBER_UNIT_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Unit/RemoveMember']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        $unitId = $request->params['unit_id'];
        $memberId = $request->params['unit_member_id'];
        UnitWriteSupport::requireActive($ctx, $unitId);
        $data = $ctx->domain(\ApiDataUnits::class);
        $row = $data->member_row($memberId);
        if ($row === null || (int) $row['unit_id'] !== $unitId) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Unit member not found');
        }
        DomainResult::flat($data->remove_member(
            ['Token' => $ctx->token(), 'UnitMundaneId' => $memberId, 'UnitId' => $unitId],
            $unitId,
            (int) $row['mundane_id']
        ))->orThrow();

        return Result::noContent();
    }

    #[OA\Patch(
        path: '/v2/units/{unit_id}/members/{unit_member_id}',
        operationId: 'updateUnitMember',
        summary: 'Change or retire a unit member',
        description: 'Changes the role or title sent and leaves the other as it is (`null` clears the title); `active: false` retires the membership instead, '
            . 'which also removes the player\'s manager grant on the unit and keeps the roster row as history (a retired player is added again with `POST`). '
            . 'Both may be sent together: the member is retired first. Changing the role or title of a retired membership is 409. A Legend\'s membership can '
            . 'change role and title but cannot be retired (403). A membership that belongs to another unit is 404. Needs manager authority over the unit (a member cannot retire themselves through the API yet); a retired unit is 409. '
            . 'Without `If-Match` the change is read, merged and written in one request, so two simultaneous changes can overwrite each other.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId'), new OA\Parameter(ref: '#/components/parameters/UnitMemberId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UnitMemberPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed membership.', content: new OA\JsonContent(ref: '#/components/schemas/UnitMemberEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::MEMBER_UNIT_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Unit/SetMember', 'Unit/RetireMember']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $unitId = $request->params['unit_id'];
        $memberId = $request->params['unit_member_id'];
        UnitWriteSupport::requireActive($ctx, $unitId);
        $in = (array) $request->input['body'];
        $data = $ctx->domain(\ApiDataUnits::class);
        $row = $data->member_row($memberId);
        if ($row === null || (int) $row['unit_id'] !== $unitId) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Unit member not found');
        }
        $state = (string) $row['member_active'];
        $edits = array_key_exists('role', $in) || array_key_exists('title', $in);
        if ($edits && $state === 'Retired') {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'The membership is retired; add the player again with POST to give them a role and title.');
        }

        $domain = $ctx->domain(\Unit::class);
        if (array_key_exists('active', $in) && $state === 'Active') {
            // First, so a refusal (a Legend's membership stays) leaves the role and title untouched too.
            DomainResult::flat($data->retire_member(
                ['Token' => $ctx->token(), 'UnitMundaneId' => $memberId, 'UnitId' => $unitId],
                $unitId,
                (int) $row['mundane_id']
            ))->orThrow();
            $state = 'Retired';
        }
        if ($edits) {
            DomainResult::flat($domain->SetMember([
                'Token' => $ctx->token(),
                'UnitMundaneId' => $memberId,
                'Role' => (string) ($in['role'] ?? $row['role']),
                'Title' => array_key_exists('title', $in) ? (string) ($in['title'] ?? '') : (string) $row['title'],
                'Active' => $state,
            ]))->orThrow();
        }

        return Result::ok($this->member($ctx, $memberId), 'UnitMember', Subject::player((int) $row['mundane_id']));
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /** The membership as the member list presents it. @return array<string,mixed> */
    private function member(Context $ctx, int $memberId): array
    {
        $row = $ctx->domain(\ApiDataUnits::class)->member_row($memberId);
        if ($row === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Unit member not found');
        }

        return UnitMapping::member($row);
    }
}
