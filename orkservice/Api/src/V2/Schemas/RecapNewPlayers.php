<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The week's first-time players. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'RecapNewPlayers',
    description: 'The week\'s first-time players.',
    required: ['count', 'players'],
    properties: [
        new OA\Property(property: 'count', type: 'integer', description: 'How many new players.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'players', type: 'array', description: 'The new players.', items: new OA\Items(ref: '#/components/schemas/RecapNewPlayer'), x: ['ork-visibility' => 'public']),
    ]
)]
final class RecapNewPlayers
{
}
