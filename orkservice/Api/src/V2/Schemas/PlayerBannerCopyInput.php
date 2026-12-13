<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/players/{player_id}/banner/copies: the player whose banner is copied onto the one in the path. Attributes only. */
#[OA\Schema(
    schema: 'PlayerBannerCopyInput',
    description: 'The player whose banner (image and display settings) is copied onto the player named in the path.',
    required: ['source_player_id'],
    additionalProperties: false,
    example: ['source_player_id' => 12],
    properties: [
        new OA\Property(property: 'source_player_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player to copy from. It must have a banner, differ from the target, and be one the caller may also edit.', example: 12),
    ]
)]
final class PlayerBannerCopyInput
{
}
