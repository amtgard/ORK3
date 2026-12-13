<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;

/**
 * The shared grants handler (W-08, catalog sections 4 to 7 and 19): list, grant and revoke over one scope type, used by
 * every `…/authorizations` route so the four scope types behave identically. Policies live on the routes:
 *   - list and grant: `<type>(path.<type>_id, create)`;
 *   - revoke: `<type>({fact: grant, id: path.authorization_id, field: <type>_id, parent: path.<type>_id}, create)`, so a grant
 *     of another scope, of another type, or the global-admin grant is 404 under that path (P3-13, P3-30b).
 *
 * Domain calls (P3-06 map), both through ApiDataGrants (the masked `Ork3::$Lib->authorization`):
 *   - add_grant -> Authorization::AddAuthorization: 0 (Detail = new id); 3 duplicate -> 409; 4 -> 422; 5 -> 403; `Busy`
 *     (the grantee's named lock not granted in time) -> 503 `busy` with Retry-After.
 *   - remove_grant -> Authorization::RemoveAuthorization: 0; -1 -> 404; 3 officer-backed -> 409; 5 -> 403.
 */
final class GrantRoutes
{
    /** API scope type => path segment. */
    private const SEGMENT = ['kingdom' => 'kingdoms', 'park' => 'parks', 'event' => 'events', 'unit' => 'units'];

    // List and grant: `create` over the path scope. Revoke: `create` over the grant's own scope, proved to be the path
    // scope by the `grant` fact with its typed parent (404 for a grant of another scope or type, or the global-admin grant).
    public const KINGDOM_SCOPE = ['name' => 'kingdom', 'id' => 'path.kingdom_id', 'role' => 'create'];
    public const KINGDOM_GRANT = ['name' => 'kingdom', 'id' => ['fact' => 'grant', 'id' => 'path.authorization_id', 'field' => 'kingdom_id', 'parent' => 'path.kingdom_id'], 'role' => 'create'];
    public const PARK_SCOPE = ['name' => 'park', 'id' => 'path.park_id', 'role' => 'create'];
    public const PARK_GRANT = ['name' => 'park', 'id' => ['fact' => 'grant', 'id' => 'path.authorization_id', 'field' => 'park_id', 'parent' => 'path.park_id'], 'role' => 'create'];
    public const EVENT_SCOPE = ['name' => 'event', 'id' => 'path.event_id', 'role' => 'create'];
    public const EVENT_GRANT = ['name' => 'event', 'id' => ['fact' => 'grant', 'id' => 'path.authorization_id', 'field' => 'event_id', 'parent' => 'path.event_id'], 'role' => 'create'];
    public const UNIT_SCOPE = ['name' => 'unit', 'id' => 'path.unit_id', 'role' => 'create'];
    public const UNIT_GRANT = ['name' => 'unit', 'id' => ['fact' => 'grant', 'id' => 'path.authorization_id', 'field' => 'unit_id', 'parent' => 'path.unit_id'], 'role' => 'create'];

    /** GET …/authorizations: every grant over the scope (at most ApiDataGrants::MAX_LIST). */
    public static function list(Context $ctx, string $type, int $id): Result
    {
        $items = array_map([self::class, 'present'], $ctx->domain(\ApiDataGrants::class)->grant_list($type, $id));
        return Result::collection($items, 'AuthorizationScopeGrant', null, static fn (): Subject => self::subject($type, $id), ['count' => count($items)]);
    }

    /** POST …/authorizations: grants `role` over the scope to `player_id` and returns the grant (201). */
    public static function create(Request $request, Context $ctx, string $type, int $id): Result
    {
        $body = $request->input['body'];
        $playerId = (int) $body['player_id'];
        $role = (string) $body['role'];

        if ($type === 'unit') {
            // W-09's rule: a retired unit takes no roster writes, and a unit grant also adds a roster row (409). Revoking stays allowed.
            UnitWriteSupport::requireActive($ctx, $id);
        }
        $player = $ctx->playerScope($playerId);
        if ($player === null) {
            throw self::invalid('body.player_id', 'not_found', 'There is no player with this id.');
        }
        if ($player['is_legend'] === true) {
            throw self::invalid('body.player_id', 'invalid', 'A Legend cannot receive a grant.');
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
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', 'Another grant to this player over this scope is in progress; retry shortly.', [], [
                'Retry-After' => (string) \ApiDataGrants::BUSY_RETRY_AFTER,
            ]);
        }
        $added = DomainResult::flat($r)->orThrow();
        $authorizationId = (int) $added->detail();

        $grant = $data->grant_of_scope($type, $id, $authorizationId);
        if ($grant === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }
        return Result::created(self::present($grant), 'AuthorizationScopeGrant', '/api/v2/' . self::SEGMENT[$type] . "/$id/authorizations/$authorizationId", self::subject($type, $id));
    }

    /** DELETE …/authorizations/{authorization_id}: revokes the grant (204). */
    public static function delete(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataGrants::class)->remove_grant([
            'Token' => $ctx->token(),
            'AuthorizationId' => $request->params['authorization_id'],
        ], $ctx->actorId()))->orThrow();

        return Result::noContent();
    }

    /** A row of ApiDataGrants as the AuthorizationScopeGrant schema has it (the domain office name mapped, J-2). */
    public static function present(array $row): array
    {
        $row['officer_role'] = OfficerRoles::map($row['officer_role'] ?? null);
        return $row;
    }

    public static function subject(string $type, int $id): Subject
    {
        return match ($type) {
            'kingdom' => Subject::kingdom($id),
            'park' => Subject::park($id),
            'event' => Subject::event($id),
            'unit' => Subject::unit($id),
            default => Subject::none(),
        };
    }

    private static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => $field, 'code' => $code, 'message' => $message],
        ]);
    }
}
