<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardKingdom',
    description: 'An active kingdom.',
    required: ['kingdom_id', 'kingdom_name'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Its name.', example: 'The Kingdom of the Emerald Hills', x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardKingdom
{
}
