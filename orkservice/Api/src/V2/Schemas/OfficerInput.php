<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/officers/{org_type}/{org_id}/{role}. Attributes only. */
#[OA\Schema(
    schema: 'OfficerInput',
    description: 'The player who takes the office.',
    required: ['player_id'],
    additionalProperties: false,
    example: ['player_id' => 12],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The new holder. The player must exist, must not be a Legend and must belong to the kingdom or one of its principalities (for a park, also to its kingdom\'s parent).', minimum: 1, maximum: 4294967295),
    ]
)]
final class OfficerInput
{
}
