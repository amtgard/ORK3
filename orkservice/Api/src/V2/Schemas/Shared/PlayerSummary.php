<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas\Shared;

use OpenApi\Attributes as OA;

/** Shared schema (R-00.1, P2-15): read-only for every later task. Attributes only. */
#[OA\Schema(
    schema: 'PlayerSummary',
    description: 'A player as another item embeds or lists them: identity, home park and kingdom, and status flags. Parent ids and names are null when the player has none (0 or an empty name never leaks).',
    required: ['player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'active', 'suspended', 'is_legend'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona (the name the player is known by in game).', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id; null when the player has no home park.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name; null when the player has no home park.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id; null when the player has no home kingdom.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name; null when the player has no home kingdom.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the player is retired (inactive).', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspended', type: 'boolean', description: 'True while the player carries a suspension (the website shows the badge to everyone).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True for a Legend (an In Memoriam profile).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'banned', type: 'boolean', description: 'True while the player is banned. Officer or admin only.', example: false, x: ['ork-visibility' => 'officer']),
    ]
)]
final class PlayerSummary
{
}
