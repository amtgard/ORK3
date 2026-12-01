<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardCohorts',
    description: 'How the players of the window relate to the previous window of the same length.',
    required: ['new_players', 'returning_players', 'churned_players', 'one_time_visitors'],
    properties: [
        new OA\Property(property: 'new_players', type: 'integer', description: 'First sign-in ever in the window.', example: 812, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'returning_players', type: 'integer', description: 'Signed in in both windows.', example: 3120, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'churned_players', type: 'integer', description: 'Signed in in the previous window, not in this one.', example: 990, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'one_time_visitors', type: 'integer', description: 'Exactly one sign-in ever, in the window.', example: 402, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardCohorts
{
}
