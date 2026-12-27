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
use Ork\Api\V2\Support\UnitWriteSupport;

/**
 * Authorization grants over kingdoms, parks, events and units (catalog sections 4 to 7 and 19), one path for the four
 * scope types, and the list of global admins.
 *
 * Privilege rules:
 *   - the role is `edit` or `create` (schema enum): no API route grants `admin`, so nobody but a global admin can be handed
 *     a row only a global admin can remove;
 *   - every route needs `create` over the scope, and `create` is the highest role a grant route accepts, so a caller can
 *     never grant a role above their own on that scope;
 *   - the grantee must exist and must not be a Legend (422);
 *   - a revoke is proved to belong to the path scope by the `grant` fact with its typed parent (404), a grant that backs an
 *     officer seat is 409, and a legacy row naming several scopes needs `create` over each of them (403);
 *   - on a write, authority resting only on the global-admin grant needs a secret key with `admin:write`;
 *   - granting and revoking global admin is Admin UI only: /v2/admin/global-admins has no POST or DELETE.
 * Granting adds the website's DangerAudit row; revoking is audited by the domain. A unit grant also puts the grantee
 * on the unit's roster as a Member. Rows come from ApiDataGrants only: no username, real name, login time or credit date.
 *
 * Domain calls, both through ApiDataGrants (the masked `Ork3::$Lib->authorization`):
 *   - add_grant -> Authorization::AddAuthorization: 0 (Detail = new id); 3 duplicate -> 409; 4 -> 422; 5 -> 403; `Busy`
 *     (the grantee's named lock not granted in time) -> 503 `busy` with Retry-After.
 *   - remove_grant -> Authorization::RemoveAuthorization: 0; -1 -> 404; 3 officer-backed -> 409; 5 -> 403.
 */
final class AuthorizationGrantsResource
{
    private const SECURITY = [['orkKey' => [], 'bearer' => []]];
    /** An event is `events:write`, as its other writes; the rest are `org:write`. */
    private const SCOPE = ['by' => 'path.scope_type', 'when' => ['kingdom' => 'org:write', 'park' => 'org:write', 'event' => 'events:write', 'unit' => 'org:write']];
    /** List and grant: `create` over the scope in the path. */
    private const CREATE = ['by' => 'path.scope_type', 'when' => [
        'kingdom' => ['name' => 'kingdom', 'id' => 'path.scope_id', 'role' => 'create'],
        'park' => ['name' => 'park', 'id' => 'path.scope_id', 'role' => 'create'],
        'event' => ['name' => 'event', 'id' => 'path.scope_id', 'role' => 'create'],
        'unit' => ['name' => 'unit', 'id' => 'path.scope_id', 'role' => 'create'],
    ]];
    /** Revoke: `create` over the grant's own scope, which must be the scope in the path (404 otherwise). */
    private const REVOKE = ['by' => 'path.scope_type', 'when' => [
        'kingdom' => ['name' => 'kingdom', 'id' => ['fact' => 'grant', 'id' => 'path.authorization_id', 'field' => 'kingdom_id', 'parent' => 'path.scope_id'], 'role' => 'create'],
        'park' => ['name' => 'park', 'id' => ['fact' => 'grant', 'id' => 'path.authorization_id', 'field' => 'park_id', 'parent' => 'path.scope_id'], 'role' => 'create'],
        'event' => ['name' => 'event', 'id' => ['fact' => 'grant', 'id' => 'path.authorization_id', 'field' => 'event_id', 'parent' => 'path.scope_id'], 'role' => 'create'],
        'unit' => ['name' => 'unit', 'id' => ['fact' => 'grant', 'id' => 'path.authorization_id', 'field' => 'unit_id', 'parent' => 'path.scope_id'], 'role' => 'create'],
    ]];
    private const WHO = ' Needs `create` authority over the scope: officers of the kingdom, or of the park or its kingdom; for an event its creator, the `create` holders of its park or '
        . 'kingdom and its own `create` holders; for a unit its own `create` holders (kingdom and park officers who manage a unit on the website through its members\' homes need a unit grant '
        . 'here); and ORK admins. A draft event the caller may not see answers 404.';

    #[OA\Get(
        path: '/v2/authorizations/{scope_type}/{scope_id}',
        operationId: 'listAuthorizations',
        summary: 'List the grants over a kingdom, park, event or unit',
        description: 'Returns every authorization grant over the scope itself (a kingdom\'s park grants are listed under each park): the role, the holder (player id and persona) and the office '
            . 'it backs, if any (always null for an event or unit), ordered by persona (at most 500; an org has about 20). Never a username or real name.' . self::WHO,
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/ScopeType'), new OA\Parameter(ref: '#/components/parameters/ScopeId')],
        responses: [
            new OA\Response(response: 200, description: 'The grants.', content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => self::SCOPE, 'ork-policy' => self::CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Administration/GetScopedAuths', 'Kingdom/GetKingdomAuthorizations', 'Park/GetParkAuthorizations']]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        [$type, $id] = self::target($request);
        $items = array_map(self::present(...), $ctx->domain(\ApiDataGrants::class)->grant_list($type, $id));

        return Result::collection($items, 'AuthorizationScopeGrant', null, static fn (): Subject => self::subject($type, $id), ['count' => count($items)]);
    }

    #[OA\Post(
        path: '/v2/authorizations/{scope_type}/{scope_id}',
        operationId: 'createAuthorization',
        summary: 'Grant a role over a kingdom, park, event or unit',
        description: 'Grants `edit` or `create` over the scope to the player and returns the grant. `create` is the highest role this route grants, so no caller can grant a role above their '
            . 'own; `admin` is never granted through the API. The player must exist and must not be a Legend; a player who already holds exactly this grant is 409, and a grant that waits too '
            . 'long for a simultaneous one to the same player is 503 with Retry-After. A unit grant also puts the player on the unit\'s roster as a Member, as the website does (a current '
            . 'member keeps their role and title; a former member is restored with the role Member and an empty title); a retired unit is 409 (restore it first), though its grants can still '
            . 'be listed and revoked. The grant is recorded in the ORK audit trail against the player.' . self::WHO,
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/ScopeType'), new OA\Parameter(ref: '#/components/parameters/ScopeId')],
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
        x: ['ork-scope' => self::SCOPE, 'ork-policy' => self::CREATE, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Authorization/AddAuthorization']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        [$type, $id] = self::target($request);
        $body = $request->input['body'];
        $playerId = (int) $body['player_id'];
        $role = (string) $body['role'];

        if ($type === 'unit') {
            // W-09's rule: a retired unit takes no roster writes, and a unit grant also adds a roster row (409). Revoking stays allowed.
            UnitWriteSupport::requireActive($ctx, $id);
        }
        $player = $ctx->playerScope($playerId);
        if ($player === null) {
            throw Problem::field('body.player_id', 'not_found', 'There is no player with this id.');
        }
        if ($player['is_legend'] === true) {
            throw Problem::field('body.player_id', 'invalid', 'A Legend cannot receive a grant.');
        }

        $data = $ctx->domain(\ApiDataGrants::class);
        $r = $data->add_grant([
            'Token' => $ctx->token(),
            'MundaneId' => $playerId,
            'Type' => $type,
            'Id' => $id,
            'Role' => $role,
        ]);
        if (!empty($r['Busy'])) {
            throw Problem::busy('Another grant to this player over this scope is in progress; retry shortly.', \ApiDataGrants::BUSY_RETRY_AFTER);
        }
        $added = DomainResult::flat($r)->orThrow();
        $authorizationId = (int) $added->detail();

        $grant = $data->grant_of_scope($type, $id, $authorizationId);
        if ($grant === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }
        return Result::created(self::present($grant), 'AuthorizationScopeGrant', "/api/v2/authorizations/$type/$id/$authorizationId", self::subject($type, $id));
    }

    #[OA\Delete(
        path: '/v2/authorizations/{scope_type}/{scope_id}/{authorization_id}',
        operationId: 'deleteAuthorization',
        summary: 'Revoke a grant over a kingdom, park, event or unit',
        description: 'Revokes one grant over the scope; the removal is recorded in the ORK audit trail against the holder. A grant that is not one of this scope\'s own (a grant of another '
            . 'kingdom, park, event or unit, or the global-admin grant) is 404. A grant that backs an officer seat is 409: vacate the office instead. An old row that also names another scope '
            . 'needs `create` over that scope too. The holder of a unit grant stays on the unit\'s roster.' . self::WHO,
        security: self::SECURITY,
        parameters: [new OA\Parameter(ref: '#/components/parameters/ScopeType'), new OA\Parameter(ref: '#/components/parameters/ScopeId'), new OA\Parameter(ref: '#/components/parameters/AuthorizationId')],
        responses: [
            new OA\Response(response: 204, description: 'The grant was revoked.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => self::SCOPE, 'ork-policy' => self::REVOKE, 'ork-cost' => 1, 'ork-replaces' => ['Authorization/RemoveAuthorization']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataGrants::class)->remove_grant([
            'Token' => $ctx->token(),
            'AuthorizationId' => $request->params['authorization_id'],
        ], $ctx->actorId()))->orThrow();

        return Result::noContent();
    }

    #[OA\Get(
        path: '/v2/admin/global-admins',
        operationId: 'listAdminGlobalAdmins',
        summary: 'List the ORK global admins',
        description: 'Returns every global-admin grant (role `admin` over the whole ORK, scope `ork`) with its holder\'s player id and persona, ordered by persona '
            . '(at most 500; there are about 10). Never a username or real name. Granting and revoking global admin is done in the Admin UI only, never through '
            . 'the API. For admins only (a key needs the `admin:read` scope).',
        security: self::SECURITY,
        responses: [
            new OA\Response(response: 200, description: 'The global-admin grants.', content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 1, 'ork-replaces' => ['Administration/GetGlobalAdminGrants']]
    )]
    public function globalAdmins(Request $request, Context $ctx): Result
    {
        $items = array_map(self::present(...), $ctx->domain(\ApiDataGrants::class)->global_admin_list());
        return Result::collection($items, 'AuthorizationScopeGrant', null, static fn (): Subject => Subject::none(), ['count' => count($items)]);
    }

    /** @return array{0: string, 1: int} the scope named in the path; the policy has already answered 404 for one that does not exist */
    private static function target(Request $request): array
    {
        return [(string) $request->params['scope_type'], (int) $request->params['scope_id']];
    }

    /** A row of ApiDataGrants as the AuthorizationScopeGrant schema has it (the domain office name mapped). */
    private static function present(array $row): array
    {
        $row['officer_role'] = OfficerRoles::map($row['officer_role'] ?? null);
        return $row;
    }

    private static function subject(string $type, int $id): Subject
    {
        return match ($type) {
            'kingdom' => Subject::kingdom($id),
            'park' => Subject::park($id),
            'event' => Subject::event($id),
            'unit' => Subject::unit($id),
        };
    }
}
