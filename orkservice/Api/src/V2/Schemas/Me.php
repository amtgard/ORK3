<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Everything beyond the id and persona is `self`: the answer is always about the caller, and stricter is the safe default. */
#[OA\Schema(
    schema: 'Me',
    description: 'The signed-in player: who they are, their home park and kingdom, the session in use and what the application key may do.',
    required: ['player_id', 'persona'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player\'s id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'The player\'s persona.', example: 'Sir Bob', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id; null when the player has none.', example: 4, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name.', example: 'Dragonspire', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id; null when the player has none.', example: 2, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name.', example: 'Crystal Groves', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'acting_via', type: 'string', enum: ['session', 'service_key'], description: '`session` for a Bearer token; `service_key` for a key that acts as its owner.', example: 'session', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'session_expires_at', type: ['string', 'null'], format: 'date-time', description: 'When the session lapses if unused; null for a key that acts as its owner. Reading `/me` does not extend or rotate it.', example: '2026-12-25T12:00:00Z', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'session_client', type: ['string', 'null'], description: 'The label the session was created with (`<client> via <key prefix>`); null for a key that acts as its owner.', example: 'ork-cli 1.2 via a1B2c3D4e5F6', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'key_scopes', type: 'array', maxItems: 40, description: 'The scopes this request may use: the key\'s scopes after the key-type rules.', items: new OA\Items(type: 'string', example: 'account'), example: ['account', 'players:read'], x: ['ork-visibility' => 'self']),
    ]
)]
final class Me
{
}
