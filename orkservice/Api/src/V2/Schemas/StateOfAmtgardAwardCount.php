<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardAwardCount',
    description: 'Grants of one award in the window.',
    required: ['award_id', 'name', 'count'],
    properties: [
        new OA\Property(property: 'award_id', type: 'integer', format: 'int64', description: 'The catalog award.', example: 17, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Its name.', example: 'Knight of the Flame', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'count', type: 'integer', description: 'Grants in the window.', example: 12, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardAwardCount
{
}
