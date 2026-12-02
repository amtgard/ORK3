<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One grant held over a park, kingdom, event or unit, or a global-admin grant, with its holder (W-08). Attributes only.
 * The scoped lists, POST responses, GET /v2/admin/permissions and GET /v2/admin/global-admins return it. Only officers with
 * `create` over the scope (and admins) reach those routes; every property is officer tier over the scope the list is for,
 * and never a username or real name (P3-30e).
 */
#[OA\Schema(
    schema: 'AuthorizationScopeGrant',
    description: 'A grant over the scope and the player who holds it: the role, the office it backs (if any) and when it last changed.',
    required: [],
    properties: [
        new OA\Property(property: 'authorization_id', type: 'integer', format: 'int64', description: 'Grant id; the id to revoke it with.', example: 77, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'role', type: 'string', enum: ['edit', 'create', 'admin'], description: 'The role granted. `admin` appears on global-admin grants and on old scoped rows the API never creates.', example: 'edit', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id of the holder.', example: 12, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'Persona of the holder; null when the player record is missing.', example: 'Bob the Bold', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'officer_role', type: ['string', 'null'], enum: ['monarch', 'regent', 'prime_minister', 'champion', 'gmr', null], description: 'The office this grant backs when it is one of the five standard offices; null otherwise, including for an office outside those five. Use `is_office` to tell whether the grant backs any office.', example: null, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'is_office', type: 'boolean', description: 'True when an officer seat points at this grant. Such a grant cannot be revoked on its own (409): vacate the office instead.', example: false, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'scope_type', type: 'string', enum: ['park', 'kingdom', 'event', 'unit', 'ork'], description: 'What the grant applies to; `ork` is a global-admin grant.', example: 'kingdom', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'scope_id', type: 'integer', format: 'int64', description: 'Id of that park, kingdom, event or unit; 0 for `ork`.', example: 4, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'modified', type: ['string', 'null'], format: 'date-time', description: 'When the grant last changed; null when unknown.', example: '2026-01-15T10:00:00Z', x: ['ork-visibility' => 'officer']),
    ]
)]
final class AuthorizationScopeGrant
{
}
