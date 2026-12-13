<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminNewPlayerKingdom',
    description: 'New-player figures of one active kingdom for a date window: players whose first ever sign-in was in the window, and how many came back.',
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Kingdom id.', example: 3, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Kingdom name.', example: 'Rising Winds', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'new_players', type: 'integer', format: 'int64', description: 'Players whose first sign-in was at a park of this kingdom inside the window.', example: 48, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'returning_players', type: 'integer', format: 'int64', description: 'Of those, players who signed in at least twice inside the window.', example: 21, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'return_pct', type: 'number', description: 'Returning players as a percentage of new players, one decimal; 0 when there are none.', example: 43.8, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'new_player_visits', type: 'integer', format: 'int64', description: 'Sign-ins of those new players inside the window.', example: 130, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'avg_visits_per_new_player', type: 'number', description: 'Average sign-ins per new player, two decimals; 0 when there are none.', example: 2.71, x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminNewPlayerKingdom
{
}
