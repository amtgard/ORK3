<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardAwardYear',
    description: 'Peerage grants in one calendar year.',
    required: ['year', 'knights', 'masters', 'paragons'],
    properties: [
        new OA\Property(property: 'year', type: 'integer', description: 'The year.', example: 2024, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'knights', type: 'integer', description: 'Knighthoods.', example: 40, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'masters', type: 'integer', description: 'Masterhoods.', example: 160, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'paragons', type: 'integer', description: 'Paragons.', example: 31, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardAwardYear
{
}
