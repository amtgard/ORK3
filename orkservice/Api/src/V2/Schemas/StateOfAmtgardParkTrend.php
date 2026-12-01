<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardParkTrend',
    description: 'A park whose yearly sign-ins are falling (Spearman r below -0.5, at most 20 in the last year).',
    required: ['park_name', 'kingdom_name', 'last_year_count', 'spearman_r', 'trend_years'],
    properties: [
        new OA\Property(property: 'park_name', type: 'string', description: 'The park.', example: 'Felfrost', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Its kingdom.', example: 'The Kingdom of the Emerald Hills', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_year_count', type: 'integer', description: 'Sign-ins in the last year of the trend.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'spearman_r', type: 'number', description: 'Rank correlation of sign-ins with time (-1 to 1).', example: -0.8, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'trend_years', type: 'array', description: 'Sign-ins per year.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardYearCount'), x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardParkTrend
{
}
