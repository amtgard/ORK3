<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardParks',
    description: 'Park analysis for the window.',
    required: ['total_active', 'avg_per_kingdom', 'new_parks', 'new_parks_count', 'new_by_kingdom', 'lost_parks', 'lost_parks_count', 'lost_by_kingdom', 'downward_trend_parks', 'parks_by_kingdom', 'top_parks'],
    properties: [
        new OA\Property(property: 'total_active', type: 'integer', description: 'Active parks.', example: 612, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'avg_per_kingdom', type: 'number', description: 'Active parks per kingdom (one decimal).', example: 16.5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'new_parks', type: 'array', description: 'Parks whose first sign-in falls in the window.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardParkRef'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'new_parks_count', type: 'integer', description: 'How many new parks.', example: 14, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'new_by_kingdom', type: 'array', description: 'New parks per kingdom, most first.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardKingdomCount'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lost_parks', type: 'array', description: 'Retired parks whose last sign-in falls in the window.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardParkRef'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lost_parks_count', type: 'integer', description: 'How many lost parks.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lost_by_kingdom', type: 'array', description: 'Lost parks per kingdom, most first.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardKingdomCount'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'downward_trend_parks', type: 'array', description: 'Up to 15 active parks whose sign-ins are falling, steepest first.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardParkTrend'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'parks_by_kingdom', type: 'array', description: 'Active and retired parks per kingdom, by kingdom name.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardKingdomParks'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'top_parks', type: 'array', description: 'The ten parks with the most sign-ins.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardTopPark'), x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardParks
{
}
