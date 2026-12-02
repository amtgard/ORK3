<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/players/{player_id}/restriction. Attributes only. */
#[OA\Schema(
    schema: 'PlayerRestrictionInput',
    description: 'Whether the player\'s real name and email are restricted.',
    required: ['restricted'],
    additionalProperties: false,
    example: ['restricted' => true],
    properties: [
        new OA\Property(property: 'restricted', type: 'boolean', description: 'True to restrict the visibility of the player\'s real name and email.'),
    ]
)]
final class PlayerRestrictionInput
{
}
