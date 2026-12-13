<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\GrantRoutes;

/**
 * Admin grant reads (Phase 3 W-08.3; catalog section 19): the global-admin list and any one scope's grants. Both are
 * policy `admin` on scope `admin:read`. Granting and revoking global admin is Admin UI only (U-P3-1): there is no POST or
 * DELETE on /v2/admin/global-admins, and the scoped `…/authorizations` routes never reach the global-admin grant (404).
 * Rows come from ApiDataGrants only (P3-30e): no username, real name, login time or credit date.
 */
final class AuthorizationGrantsAdminResource
{
    /** Admin first, so a non-admin learns nothing about the scope; then the scope must exist (404). */
    private const PERMISSIONS_POLICY = ['all' => [
        ['name' => 'admin'],
        ['name' => 'org', 'type' => 'query.scope_type', 'id' => 'query.scope_id', 'role' => 'create'],
    ]];

    #[OA\Get(
        path: '/v2/admin/global-admins',
        operationId: 'listAdminGlobalAdmins',
        summary: 'List the ORK global admins',
        description: 'Returns every global-admin grant (role `admin` over the whole ORK, scope `ork`) with its holder\'s player id and persona, ordered by persona '
            . '(at most 500; there are about 10). Never a username or real name. Granting and revoking global admin is done in the Admin UI only, never through '
            . 'the API. For admins only (a key needs the `admin:read` scope).',
        security: [['orkKey' => [], 'bearer' => []]],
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
        $items = array_map([GrantRoutes::class, 'present'], $ctx->domain(\ApiDataGrants::class)->global_admin_list());
        return Result::collection($items, 'AuthorizationScopeGrant', null, static fn (): Subject => Subject::none(), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/admin/permissions',
        operationId: 'listAdminPermissions',
        summary: 'List the grants over any park, kingdom, event or unit',
        description: 'Returns every authorization grant over the park, kingdom, event or unit named by `scope_type` and `scope_id`, exactly as that scope\'s '
            . '`…/authorizations` list does: the role, the holder (player id and persona) and the office it backs, ordered by persona (at most 500). An unknown '
            . 'scope is 404. For admins only (a key needs the `admin:read` scope); officers use the scoped lists.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: true, description: 'The kind of scope.', schema: new OA\Schema(type: 'string', enum: ['park', 'kingdom', 'event', 'unit'], example: 'kingdom')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: true, description: 'Id of that park, kingdom, event or unit.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The grants.', content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationScopeGrantListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => self::PERMISSIONS_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Administration/GetScopedAuths']]
    )]
    public function permissions(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        return GrantRoutes::list($ctx, (string) $q['scope_type'], (int) $q['scope_id']);
    }
}
