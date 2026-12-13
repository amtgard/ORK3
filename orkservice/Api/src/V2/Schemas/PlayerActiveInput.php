<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/players/{player_id}/active. Attributes only. */
#[OA\Schema(
    schema: 'PlayerActiveInput',
    description: 'Whether the player is active or retired.',
    required: ['active'],
    additionalProperties: false,
    example: ['active' => false],
    properties: [
        new OA\Property(property: 'active', type: 'boolean', description: 'True for active, false to retire the player.'),
    ]
)]
final class PlayerActiveInput
{
}
