<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/parks/{park_id}/officers/{role}. Attributes only. */
#[OA\Schema(
    schema: 'ParkOfficerInput',
    description: 'The player who takes the office.',
    required: ['player_id'],
    additionalProperties: false,
    example: ['player_id' => 12],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The new holder. The player must exist, must not be a Legend and must belong to the park\'s kingdom (or its parent or principality).', minimum: 1, maximum: 4294967295),
    ]
)]
final class ParkOfficerInput
{
}
