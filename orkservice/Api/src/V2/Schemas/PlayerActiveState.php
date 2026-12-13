<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The player's active flag after PUT /v2/players/{player_id}/active. Public, as on the profile (`Player.active`). */
#[OA\Schema(
    schema: 'PlayerActiveState',
    description: 'The player\'s active flag, read back after the change.',
    required: ['active'],
    properties: [
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the player is retired (inactive).', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerActiveState
{
}
