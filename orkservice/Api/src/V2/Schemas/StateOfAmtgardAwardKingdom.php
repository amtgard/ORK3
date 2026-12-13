<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardAwardKingdom',
    description: 'Peerage grants of one kingdom in the window.',
    required: ['kingdom_id', 'kingdom_name', 'knights', 'masters', 'paragons', 'total'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Its name.', example: 'The Kingdom of the Emerald Hills', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'knights', type: 'integer', description: 'Knighthoods.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'masters', type: 'integer', description: 'Masterhoods.', example: 21, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'paragons', type: 'integer', description: 'Paragons.', example: 4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total', type: 'integer', description: 'All three.', example: 31, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardAwardKingdom
{
}
