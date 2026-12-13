<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/units/{unit_id}/owner. Attributes only. */
#[OA\Schema(
    schema: 'UnitOwnerInput',
    description: 'The player who becomes the unit\'s manager.',
    required: ['player_id'],
    additionalProperties: false,
    example: ['player_id' => 1234],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The new owner. The player must exist and must not be a Legend.', minimum: 1, maximum: 4294967295, example: 1234),
    ]
)]
final class UnitOwnerInput
{
}
