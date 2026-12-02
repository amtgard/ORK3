<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/kingdoms/{kingdom_id}/officers/{role}. Attributes only. */
#[OA\Schema(
    schema: 'KingdomOfficerInput',
    description: 'The player who takes the office.',
    required: ['player_id'],
    additionalProperties: false,
    example: ['player_id' => 12],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Id of the player who takes the office. They must exist, belong to this kingdom and not be a Legend.', example: 12),
    ]
)]
final class KingdomOfficerInput
{
}
