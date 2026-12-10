<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A player whose first ever sign-in fell in the week. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'RecapNewPlayer',
    description: 'A player whose first ever sign-in fell in the week.',
    required: ['player_id', 'persona', 'first_date', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'Persona of the player.', example: 'Fresh Face', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'first_date', type: ['string', 'null'], format: 'date', description: 'Date of the first sign-in; null when unknown.', example: '2026-11-20', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park id; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
    ]
)]
final class RecapNewPlayer
{
}
