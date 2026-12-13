<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardKingdomSignIns',
    description: 'Sign-ins of one kingdom in the window.',
    required: ['kingdom_id', 'kingdom_name', 'sign_in_count', 'percentage', 'rank', 'prior_period_count', 'yoy_change', 'yoy_pct_change'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Its name.', example: 'The Kingdom of the Emerald Hills', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'sign_in_count', type: 'integer', description: 'Sign-ins in the window.', example: 18422, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'percentage', type: 'number', description: 'Share of all sign-ins listed, in percent (one decimal).', example: 14.2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: 'integer', description: 'Position by sign-ins, 1 for the most.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'prior_period_count', type: 'integer', description: 'Sign-ins in the previous window of the same length.', example: 17210, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'yoy_change', type: 'integer', description: 'This window minus the previous one.', example: 1212, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'yoy_pct_change', type: ['number', 'null'], description: 'The change in percent of the previous window; null when it had none.', example: 7.0, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardKingdomSignIns
{
}
