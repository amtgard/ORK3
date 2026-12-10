<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas\Shared;

use OpenApi\Attributes as OA;

/** Shared schema (R-00.1, P2-15): read-only for every later task. Attributes only. */
#[OA\Schema(
    schema: 'AuthorizationGrant',
    description: 'One grant a player holds: a role over a park, kingdom, event or unit (or over the whole ORK). Every property follows rule `player.self_or_officer`, so the player themself and the officers over them see grants.',
    required: [],
    properties: [
        new OA\Property(property: 'authorization_id', type: 'integer', format: 'int64', description: 'Grant id.', example: 77, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'role', type: 'string', enum: ['edit', 'create', 'admin'], description: 'The role granted.', example: 'create', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'scope_type', type: 'string', enum: ['park', 'kingdom', 'event', 'unit', 'ork'], description: 'What the grant applies to; `ork` is a global grant.', example: 'park', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'scope_id', type: 'integer', format: 'int64', description: 'Id of the park, kingdom, event or unit; 0 for `ork`.', example: 4, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'scope_name', type: ['string', 'null'], description: 'Name of that park, kingdom, event or unit; null for `ork`.', example: 'Dragonspire', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'modified', type: 'string', format: 'date-time', description: 'When the grant last changed.', example: '2026-01-15T10:00:00Z', x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class AuthorizationGrant
{
}
