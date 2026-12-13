<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardPlayers',
    description: 'Player statistics: everyone who signed in, and regular players (4 or more sign-ins and 12 or more credits), for the window and for the ten years ending with it.',
    required: ['all', 'regular', 'trend_by_year', 'trend_regular_by_year', 'ten_year', 'ten_year_regular'],
    properties: [
        new OA\Property(property: 'all', ref: '#/components/schemas/StateOfAmtgardPlayerStats', description: 'Every player with a sign-in in the window.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'regular', ref: '#/components/schemas/StateOfAmtgardPlayerStats', description: 'Regular players of the window.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'trend_by_year', type: 'array', description: 'Sign-ins per year.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardYearCount'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'trend_regular_by_year', type: 'array', description: 'Regular players per year.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardYearCount'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'ten_year', ref: '#/components/schemas/StateOfAmtgardPlayerStats', description: 'Every player of the ten years ending with the window.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'ten_year_regular', ref: '#/components/schemas/StateOfAmtgardPlayerStats', description: 'Regular players of those ten years.', x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardPlayers
{
}
