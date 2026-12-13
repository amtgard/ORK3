<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/parks/{park_id}/active. Attributes only. */
#[OA\Schema(
    schema: 'ParkActiveInput',
    description: 'Whether the park is active.',
    required: ['active'],
    additionalProperties: false,
    example: ['active' => false],
    properties: [
        new OA\Property(property: 'active', type: 'boolean', description: 'False retires the park; true restores a retired park.'),
    ]
)]
final class ParkActiveInput
{
}
