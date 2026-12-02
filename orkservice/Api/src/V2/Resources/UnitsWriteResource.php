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
use Ork\Api\V2\Support\UnitMapping;
use Ork\Api\V2\Support\UnitWriteSupport;

/**
 * Units family, write side, part 1 (catalog section 6; Phase 3 W-09.1): create a unit, change its details, retire or
 * restore it, convert it between household and company. Every route that returns a unit answers exactly as
 * `GET /v2/units/{unit_id}` does (UnitMapping).
 *
 * Domain calls (P3-06 map): Unit::CreateUnit, SetUnit, RetireUnit, RestoreUnit, ConvertToHousehold and ConvertToCompany
 * all answer a FLAT standard status (0 ok, 4 -> 422, 5 -> 403), so they go through DomainResult::flat()->orThrow().
 * CreateUnit's Success($id) carries the new id in Detail. Domain request keys sent (P3-12), built key by key:
 *   CreateUnit      Token, Name, Type ('Company'|'Household'), Description, History, Url, Heraldry (always '': a heraldry upload is
 *                   its own route), Anonymous (always false: the creator is never left off the roster)
 *   SetUnit         through ApiDataUnits::update_unit (read, merge, write: the domain blanks absent keys): Token, UnitId, Name,
 *                   Description, History, Url, Heraldry (always '')
 *   RetireUnit / RestoreUnit / ConvertToHousehold / ConvertToCompany   Token, UnitId
 */
final class UnitsWriteResource
{
    private const UNIT_CREATE = ['name' => 'unit', 'id' => 'path.unit_id', 'role' => 'create'];
    private const UNIT_OFFICER = ['name' => 'unit.officer', 'id' => 'path.unit_id'];

    private const DOMAIN_TYPES = ['household' => 'Household', 'company' => 'Company'];

    #[OA\Post(
        path: '/v2/units',
        operationId: 'createUnit',
        summary: 'Create a unit',
        description: 'Creates a household or a company and returns it. Any signed-in player may create one (as on the website): the caller becomes the '
            . 'unit\'s manager and its first member (a company\'s `captain`, a household\'s `lord`, titled Founder). A company is also recorded as the '
            . 'caller\'s company, so creating one while the caller already belongs to an active company is 409 `conflict`; leave or retire that company first. '
            . 'The heraldry is a separate upload. Send an optional `Idempotency-Key` so a retry creates no second unit.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(
                name: 'Idempotency-Key',
                in: 'header',
                required: false,
                description: 'Optional client-chosen unique key (a UUID is ideal). A retry with the same key and body replays the stored response with `Idempotent-Replayed: true` and creates no second unit; a different body under the same key is `422 idempotency_key_reuse`.',
                schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, example: '6f1c2a5e-4b7d-4c1e-9a3f-2d8e7b6c5a41')
            ),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UnitInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The unit was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new unit.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/UnitEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Unit/CreateUnit']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $actor = $ctx->actorId();
        $type = (string) $in['type'];
        if ($type === 'company') {
            // CreateUnit overwrites the creator's company_id, silently displacing the company they belong to.
            $existing = $ctx->domain(\ApiDataUnits::class)->active_company_of($actor);
            if ($existing > 0) {
                throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'The signed-in player already belongs to an active company (unit ' . $existing . '); creating another would replace it.');
            }
        }

        $created = DomainResult::flat($ctx->domain(\Unit::class)->CreateUnit([
            'Token' => $ctx->token(),
            'Name' => trim((string) $in['name']),
            'Type' => self::DOMAIN_TYPES[$type],
            'Description' => (string) ($in['description'] ?? ''),
            'History' => (string) ($in['history'] ?? ''),
            'Url' => (string) ($in['url'] ?? ''),
            'Heraldry' => '',
            'Anonymous' => false,
        ]))->orThrow();
        $unitId = (int) $created->detail(); // Success($new_unit_id): the id is the flat result's Detail
        if ($unitId < 1) {
            // The save was dropped: nothing is read back and no response is built from unit 0.
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created(UnitMapping::unit($ctx, $unitId), 'Unit', "/api/v2/units/$unitId");
    }

    #[OA\Patch(
        path: '/v2/units/{unit_id}',
        operationId: 'updateUnit',
        summary: 'Change a unit\'s details',
        description: 'Changes the properties sent and leaves the others as they are (`null` clears the description, history or link); returns the unit. '
            . 'The kind is changed with `PUT /units/{unit_id}/type`, a unit is retired with `PUT /units/{unit_id}/retirement`, and the heraldry is a '
            . 'separate upload. A retired unit is 409 (restore it first). Needs manager authority over the unit. Without `If-Match` the change is read, merged and written in one request, so two '
            . 'simultaneous changes to the same unit can overwrite each other.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UnitPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed unit.', content: new OA\JsonContent(ref: '#/components/schemas/UnitEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::UNIT_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Unit/SetUnit']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $unitId = $request->params['unit_id'];
        UnitWriteSupport::requireActive($ctx, $unitId);
        $in = (array) $request->input['body'];
        if (isset($in['name'])) {
            $in['name'] = trim((string) $in['name']);
        }
        if ($in !== []) {
            DomainResult::flat($ctx->domain(\ApiDataUnits::class)->update_unit($unitId, $in, $ctx->token()))->orThrow();
        }

        return Result::ok(UnitMapping::unit($ctx, $unitId), 'Unit');
    }

    #[OA\Put(
        path: '/v2/units/{unit_id}/retirement',
        operationId: 'retireUnit',
        summary: 'Retire a unit',
        description: 'Retires the unit and returns it with `active: false`. A retired unit leaves the unit list and player search but stays readable by id, '
            . 'with its roster and history. Takes no body. Needs manager authority over the unit (stricter than the website, which also lets the only '
            . 'remaining member retire a unit). Repeating the call is harmless. A retired unit is restored by an officer with `DELETE /units/{unit_id}/retirement`.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        responses: [
            new OA\Response(response: 200, description: 'The retired unit.', content: new OA\JsonContent(ref: '#/components/schemas/UnitEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::UNIT_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Unit/RetireUnit']]
    )]
    public function retire(Request $request, Context $ctx): Result
    {
        $unitId = $request->params['unit_id'];
        DomainResult::flat($ctx->domain(\Unit::class)->RetireUnit(['Token' => $ctx->token(), 'UnitId' => $unitId]))->orThrow();

        return Result::ok(UnitMapping::unit($ctx, $unitId), 'Unit');
    }

    #[OA\Delete(
        path: '/v2/units/{unit_id}/retirement',
        operationId: 'restoreUnit',
        summary: 'Restore a retired unit',
        description: 'Reactivates a retired unit. Only an officer over the unit\'s roster may do it: a global admin, or someone with edit authority over a park or '
            . 'kingdom that the unit\'s members live in (a unit\'s own manager cannot). Repeating the call on an active unit is harmless.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        responses: [
            new OA\Response(response: 204, description: 'The unit is active.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::UNIT_OFFICER, 'ork-cost' => 1, 'ork-replaces' => ['Unit/RestoreUnit']]
    )]
    public function restore(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\Unit::class)->RestoreUnit(['Token' => $ctx->token(), 'UnitId' => $request->params['unit_id']]))->orThrow();

        return Result::noContent();
    }

    #[OA\Put(
        path: '/v2/units/{unit_id}/type',
        operationId: 'setUnitType',
        summary: 'Convert a unit between household and company',
        description: 'Sets the unit\'s kind to `household` or `company` and returns it. Setting the kind it already has changes nothing. A unit of kind `event` '
            . '(created with an event) and a retired unit cannot be converted (409). Needs manager authority over the unit. Converting does not move the members\' own '
            . '"my company" link: a company that becomes a household stays the company of members who had set it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UnitTypeInput')),
        responses: [
            new OA\Response(response: 200, description: 'The unit, with its kind.', content: new OA\JsonContent(ref: '#/components/schemas/UnitEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::UNIT_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Unit/ConvertToHousehold', 'Unit/ConvertToCompany']]
    )]
    public function setType(Request $request, Context $ctx): Result
    {
        $unitId = $request->params['unit_id'];
        $want = (string) $request->input['body']['type'];
        $current = strtolower((string) UnitWriteSupport::requireActive($ctx, $unitId)['type']);
        if ($current === 'event') {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'An event unit cannot be converted to a household or a company.');
        }
        if ($current !== $want) {
            $domain = $ctx->domain(\Unit::class);
            $req = ['Token' => $ctx->token(), 'UnitId' => $unitId];
            DomainResult::flat($want === 'company' ? $domain->ConvertToCompany($req) : $domain->ConvertToHousehold($req))->orThrow();
        }

        return Result::ok(UnitMapping::unit($ctx, $unitId), 'Unit');
    }
}
