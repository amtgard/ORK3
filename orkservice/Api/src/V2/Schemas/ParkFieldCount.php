<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** How many distinct players have signed in at a park today, in person. Attributes only. */
#[OA\Schema(
    schema: 'ParkFieldCount',
    description: 'How many distinct players have signed in at a park today, in person.',
    required: ['count'],
    properties: [
        new OA\Property(property: 'count', type: 'integer', description: 'Distinct players credited today at the park (in-person sign-ins only).', example: 14, x: ['ork-visibility' => 'public']),
    ]
)]
final class ParkFieldCount
{
}
