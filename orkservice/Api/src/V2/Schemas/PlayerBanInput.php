<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/players/{player_id}/ban. Attributes only. */
#[OA\Schema(
    schema: 'PlayerBanInput',
    description: 'Whether the player is banned from signing in to the ORK.',
    required: ['banned'],
    additionalProperties: false,
    example: ['banned' => true],
    properties: [
        new OA\Property(property: 'banned', type: 'boolean', description: 'True to ban the account (it can no longer sign in or act), false to lift the ban.'),
    ]
)]
final class PlayerBanInput
{
}
