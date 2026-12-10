<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardPlayerStats',
    description: 'Sign-in and credit statistics of a group of players.',
    required: ['players', 'total_sign_ins', 'avg_sign_ins', 'std_dev_sign_ins', 'min_sign_ins', 'max_sign_ins', 'avg_credits', 'avg_credits_per_week', 'avg_lifespan_years'],
    properties: [
        new OA\Property(property: 'players', type: 'integer', description: 'Players in the group.', example: 4120, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_sign_ins', type: 'integer', description: 'Their sign-ins.', example: 61200, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'avg_sign_ins', type: 'number', description: 'Mean sign-ins per player (one decimal).', example: 14.9, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'std_dev_sign_ins', type: 'number', description: 'Standard deviation of sign-ins per player.', example: 12.1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'min_sign_ins', type: 'integer', description: 'Fewest sign-ins of a player.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'max_sign_ins', type: 'integer', description: 'Most sign-ins of a player.', example: 98, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'avg_credits', type: 'number', description: 'Mean credits per player.', example: 18.2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'avg_credits_per_week', type: 'number', description: 'Mean credits per player per week of the window.', example: 0.4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'avg_lifespan_years', type: ['number', 'null'], description: 'Ten-year figures only: mean years from first to last sign-in; null for the window.', example: 3.1, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardPlayerStats
{
}
