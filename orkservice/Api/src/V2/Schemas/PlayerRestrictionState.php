<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The restriction flag after PUT /v2/players/{player_id}/restriction. `player.self_or_officer`, as `Player.restricted`
 * on the profile, so it is not in `required` (lint SC-05).
 */
#[OA\Schema(
    schema: 'PlayerRestrictionState',
    description: 'The player\'s restriction flag, read back after the change. Self, officer or admin only.',
    properties: [
        new OA\Property(property: 'restricted', type: 'boolean', description: 'True when the player\'s real name and email are restricted.', example: true, x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerRestrictionState
{
}
