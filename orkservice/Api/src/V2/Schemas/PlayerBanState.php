<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The ban flag after PUT /v2/players/{player_id}/ban (the account's `penalty_box`). Tier `officer`: the route is
 * admin-only and no read exposes the flag; `officer` rather than `admin`, because an admin acting through an
 * `admin:write` key without `admin:read` is capped at officer (G-17) and must still see what they set.
 */
#[OA\Schema(
    schema: 'PlayerBanState',
    description: 'The player\'s ban flag, read back after the change.',
    properties: [
        new OA\Property(property: 'banned', type: 'boolean', description: 'True while the account is banned.', example: true, x: ['ork-visibility' => 'officer']),
    ]
)]
final class PlayerBanState
{
}
