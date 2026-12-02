<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/players/{player_id}/moves. Attributes only. */
#[OA\Schema(
    schema: 'PlayerMoveInput',
    description: 'The park the player moves to.',
    required: ['park_id'],
    additionalProperties: false,
    example: ['park_id' => 401],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The new home park; the player\'s kingdom becomes that park\'s kingdom.'),
    ]
)]
final class PlayerMoveInput
{
}
