<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardKingdomCount',
    description: 'A count for one kingdom.',
    required: ['kingdom_name', 'count'],
    properties: [
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'The kingdom.', example: 'The Kingdom of the Emerald Hills', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'count', type: 'integer', description: 'How many.', example: 4, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardKingdomCount
{
}
