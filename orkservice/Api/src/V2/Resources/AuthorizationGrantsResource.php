<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\GrantRoutes as G;

/**
 * Authorization grants over kingdoms, parks, events and units (Phase 3 W-08; catalog sections 4 to 7). One handler class
 * registers the three routes of every scope type, and every route delegates to the shared GrantRoutes handler, so the
 * scope types cannot drift apart.
 *
 * Privilege rules (P3-30, U-P3-1):
 *   - the role is `edit` or `create` (schema enum): no API route grants `admin`, so nobody but a global admin can be handed
 *     a row only a global admin can remove;
 *   - every route needs `create` over the scope, and `create` is the highest role a grant route accepts, so a caller can
 *     never grant a role above their own on that scope;
 *   - the grantee must exist and must not be a Legend (422);
 *   - a revoke is proved to belong to the path scope by the `grant` fact with its typed parent (404), a grant that backs an
 *     officer seat is 409, and a legacy row naming several scopes needs `create` over each of them (403);
 *   - on a write, authority resting only on the global-admin grant needs a secret key with `admin:write` (U-P3-2).
 * Granting adds the website's DangerAudit row (P3-18); revoking is audited by the domain. A unit grant also puts the grantee
 * on the unit's roster as a Member (P3-30d).
 */
final class AuthorizationGrantsResource
{
    private const SECURITY = [['orkKey' => [], 'bearer' => []]];

    // ---- kingdoms ----------------------------------------------------------------------------------------------

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/authorizations',
        operationId: 'listKingdomAuthorizations',
        summary: 'List the grants over a kingdom',
        description: 'Returns every authorization grant over the kingdom itself (park grants are listed under each park): the role, the holder (player id and persona) and the office it backs, if any, '
            . 'ordered by persona (at most 500; an org has about 20). Never a username or real name. Only players with `create` authority over the kingdom and ORK admins may call it.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The grants.', content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => G::KINGDOM_SCOPE, 'ork-cost' => 1, 'ork-replaces' => ['Kingdom/GetKingdomAuthorizations']]
    )]
    public function listKingdom(Request $request, Context $ctx): Result
    {
        return G::list($ctx, 'kingdom', $request->params['kingdom_id']);
    }

    #[OA\Post(
        path: '/v2/kingdoms/{kingdom_id}/authorizations',
        operationId: 'createKingdomAuthorization',
        summary: 'Grant a role over a kingdom',
        description: 'Grants `edit` or `create` over the kingdom to the player and returns the grant. Needs `create` authority over the kingdom, the highest role '
            . 'this route grants, so no caller can grant a role above their own; `admin` is never granted through the API. The player must exist and must not be a '
            . 'Legend; a player who already holds exactly this grant is 409, and a grant that waits too long for a simultaneous one to the same player is 503 with Retry-After. The grant is recorded in the ORK audit trail against the player.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationGrantInput')),
        responses: [
            new OA\Response(response: 201, description: 'The grant was made.', headers: [new OA\Header(header: 'Location', description: 'Path of the new grant (the path that revokes it).', schema: new OA\Schema(type: 'string'))], content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => G::KINGDOM_SCOPE, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Authorization/AddAuthorization']]
    )]
    public function createKingdom(Request $request, Context $ctx): Result
    {
        return G::create($request, $ctx, 'kingdom', $request->params['kingdom_id']);
    }

    #[OA\Delete(
        path: '/v2/kingdoms/{kingdom_id}/authorizations/{authorization_id}',
        operationId: 'deleteKingdomAuthorization',
        summary: 'Revoke a grant over a kingdom',
        description: 'Revokes one grant over the kingdom; the removal is recorded in the ORK audit trail against the holder. A grant that is not one of '
            . 'this kingdom\'s own (a park grant, a grant of another kingdom, or the global-admin grant) is 404. A grant that backs an officer seat is 409: vacate '
            . 'the office instead. Needs `create` authority over the kingdom; an old row that also names another scope needs `create` over that scope too.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/AuthorizationId')],
        responses: [
            new OA\Response(response: 204, description: 'The grant was revoked.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => G::KINGDOM_GRANT, 'ork-cost' => 1, 'ork-replaces' => ['Authorization/RemoveAuthorization']]
    )]
    public function deleteKingdom(Request $request, Context $ctx): Result
    {
        return G::delete($request, $ctx);
    }

    // ---- parks -------------------------------------------------------------------------------------------------

    #[OA\Get(
        path: '/v2/parks/{park_id}/authorizations',
        operationId: 'listParkAuthorizations',
        summary: 'List the grants over a park',
        description: 'Returns every authorization grant over the park: the role, the holder (player id and persona) and the office it backs, if any, '
            . 'ordered by persona (at most 500; an org has about 20). Never a username or real name. Only players with `create` authority over the park '
            . '(which kingdom `create` holders have) and ORK admins may call it.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(response: 200, description: 'The grants.', content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => G::PARK_SCOPE, 'ork-cost' => 1, 'ork-replaces' => ['Park/GetParkAuthorizations']]
    )]
    public function listPark(Request $request, Context $ctx): Result
    {
        return G::list($ctx, 'park', $request->params['park_id']);
    }

    #[OA\Post(
        path: '/v2/parks/{park_id}/authorizations',
        operationId: 'createParkAuthorization',
        summary: 'Grant a role over a park',
        description: 'Grants `edit` or `create` over the park to the player and returns the grant. Needs `create` authority over the park (which kingdom '
            . '`create` holders have), the highest role this route grants, so no caller can grant a role above their own; `admin` is never granted through '
            . 'the API. The player must exist and must not be a Legend; a player who already holds exactly this grant is 409, and a grant that waits too long for a simultaneous one to the same player is 503 with Retry-After. The grant is recorded in the ORK '
            . 'audit trail against the player.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationGrantInput')),
        responses: [
            new OA\Response(response: 201, description: 'The grant was made.', headers: [new OA\Header(header: 'Location', description: 'Path of the new grant (the path that revokes it).', schema: new OA\Schema(type: 'string'))], content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => G::PARK_SCOPE, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Authorization/AddAuthorization']]
    )]
    public function createPark(Request $request, Context $ctx): Result
    {
        return G::create($request, $ctx, 'park', $request->params['park_id']);
    }

    #[OA\Delete(
        path: '/v2/parks/{park_id}/authorizations/{authorization_id}',
        operationId: 'deleteParkAuthorization',
        summary: 'Revoke a grant over a park',
        description: 'Revokes one grant over the park; the removal is recorded in the ORK audit trail against the holder. A grant that is not one of '
            . 'this park\'s own (a grant of another park, a kingdom grant, or the global-admin grant) is 404. A grant that backs an officer seat is 409: vacate '
            . 'the office instead. Needs `create` authority over the park; an old row that also names another scope needs `create` over that scope too.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId'), new OA\Parameter(ref: '#/components/parameters/AuthorizationId')],
        responses: [
            new OA\Response(response: 204, description: 'The grant was revoked.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => G::PARK_GRANT, 'ork-cost' => 1, 'ork-replaces' => ['Authorization/RemoveAuthorization']]
    )]
    public function deletePark(Request $request, Context $ctx): Result
    {
        return G::delete($request, $ctx);
    }

    // ---- events ---------------------------------------------------------------------------------------------------

    #[OA\Get(
        path: '/v2/events/{event_id}/authorizations',
        operationId: 'listEventAuthorizations',
        summary: 'List the grants over an event',
        description: 'Returns every authorization grant over the event: the role, the holder (player id and persona) and the office it backs (always null for an event), '
            . 'ordered by persona (at most 500). Never a username or real name. Only players with `create` authority over the event (its creator, `create` holders '
            . 'of its park or kingdom, event `create` holders) and ORK admins may call it; a draft event is 404 to anyone else.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        responses: [
            new OA\Response(response: 200, description: 'The grants.', content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => G::EVENT_SCOPE, 'ork-cost' => 1]
    )]
    public function listEvent(Request $request, Context $ctx): Result
    {
        return G::list($ctx, 'event', $request->params['event_id']);
    }

    #[OA\Post(
        path: '/v2/events/{event_id}/authorizations',
        operationId: 'createEventAuthorization',
        summary: 'Grant a role over an event',
        description: 'Grants `edit` or `create` over the event to the player and returns the grant. Needs `create` authority over the event (its creator, `create` '
            . 'holders of its park or kingdom, or event `create` holders), the highest role this route grants, so no caller can grant a role above their own; '
            . '`admin` is never granted through the API. The player must exist and must not be a Legend; a player who already holds exactly this grant is 409, and a grant that waits too long for a simultaneous one to the same player is 503 with Retry-After. '
            . 'A draft event is 404 to a caller who may not see it. The grant is recorded in the ORK audit trail against the player.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationGrantInput')),
        responses: [
            new OA\Response(response: 201, description: 'The grant was made.', headers: [new OA\Header(header: 'Location', description: 'Path of the new grant (the path that revokes it).', schema: new OA\Schema(type: 'string'))], content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => G::EVENT_SCOPE, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Authorization/AddAuthorization']]
    )]
    public function createEvent(Request $request, Context $ctx): Result
    {
        return G::create($request, $ctx, 'event', $request->params['event_id']);
    }

    #[OA\Delete(
        path: '/v2/events/{event_id}/authorizations/{authorization_id}',
        operationId: 'deleteEventAuthorization',
        summary: 'Revoke a grant over an event',
        description: 'Revokes one grant over the event; the removal is recorded in the ORK audit trail against the holder. A grant that is not one of this event\'s '
            . 'own (a grant of another event, a park or kingdom grant, or the global-admin grant) is 404. Needs `create` authority over the event; an old row '
            . 'that also names a park, kingdom or unit needs `create` over that scope too. A draft event is 404 to a caller who may not see it.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/AuthorizationId')],
        responses: [
            new OA\Response(response: 204, description: 'The grant was revoked.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => G::EVENT_GRANT, 'ork-cost' => 1, 'ork-replaces' => ['Authorization/RemoveAuthorization']]
    )]
    public function deleteEvent(Request $request, Context $ctx): Result
    {
        return G::delete($request, $ctx);
    }

    // ---- units ----------------------------------------------------------------------------------------------------

    #[OA\Get(
        path: '/v2/units/{unit_id}/authorizations',
        operationId: 'listUnitAuthorizations',
        summary: 'List the grants over a unit',
        description: 'Returns every authorization grant over the unit (company or household): the role, the holder (player id and persona) and the office it backs (always '
            . 'null for a unit), ordered by persona (at most 500). Never a username or real name. Only players with `create` authority over the unit and ORK admins '
            . 'may call it.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        responses: [
            new OA\Response(response: 200, description: 'The grants.', content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => G::UNIT_SCOPE, 'ork-cost' => 1]
    )]
    public function listUnit(Request $request, Context $ctx): Result
    {
        return G::list($ctx, 'unit', $request->params['unit_id']);
    }

    #[OA\Post(
        path: '/v2/units/{unit_id}/authorizations',
        operationId: 'createUnitAuthorization',
        summary: 'Grant a role over a unit',
        description: 'Grants `edit` or `create` over the unit to the player and returns the grant, and puts the player on the unit\'s roster as a Member as the website '
            . 'does (a current member keeps their role and title; a former member is restored with the role Member and an empty title, as on the website). A retired unit is 409 (restore it first); its grants can still be listed and revoked. Needs `create` authority over the unit, the highest '
            . 'role this route grants, so no caller can grant a role above their own; `admin` is never granted through the API. Kingdom and park officers who '
            . 'may manage the unit on the website through its members\' homes need a unit grant here. The player must exist and must not be a Legend; a player '
            . 'who already holds exactly this grant is 409, and a grant that waits too long for a simultaneous one to the same player is 503 with Retry-After. The grant is recorded in the ORK audit trail against the player.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationGrantInput')),
        responses: [
            new OA\Response(response: 201, description: 'The grant was made.', headers: [new OA\Header(header: 'Location', description: 'Path of the new grant (the path that revokes it).', schema: new OA\Schema(type: 'string'))], content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => G::UNIT_SCOPE, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Authorization/AddAuthorization']]
    )]
    public function createUnit(Request $request, Context $ctx): Result
    {
        return G::create($request, $ctx, 'unit', $request->params['unit_id']);
    }

    #[OA\Delete(
        path: '/v2/units/{unit_id}/authorizations/{authorization_id}',
        operationId: 'deleteUnitAuthorization',
        summary: 'Revoke a grant over a unit',
        description: 'Revokes one grant over the unit; the removal is recorded in the ORK audit trail against the holder. The holder stays on the unit\'s roster. A grant '
            . 'that is not one of this unit\'s own (a grant of another unit, a park, kingdom or event grant, or the global-admin grant) is 404. Needs `create` '
            . 'authority over the unit; an old row that also names another scope needs `create` over that scope too.',
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId'), new OA\Parameter(ref: '#/components/parameters/AuthorizationId')],
        responses: [
            new OA\Response(response: 204, description: 'The grant was revoked.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => G::UNIT_GRANT, 'ork-cost' => 1, 'ork-replaces' => ['Authorization/RemoveAuthorization']]
    )]
    public function deleteUnit(Request $request, Context $ctx): Result
    {
        return G::delete($request, $ctx);
    }
}
