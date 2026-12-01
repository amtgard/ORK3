<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardYearCount',
    description: 'A count for one calendar year.',
    required: ['year', 'count'],
    properties: [
        new OA\Property(property: 'year', type: 'integer', description: 'The year.', example: 2024, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'count', type: 'integer', description: 'How many.', example: 52, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardYearCount
{
}
