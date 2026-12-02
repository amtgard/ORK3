<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The player photo after PUT /v2/players/{player_id}/image (W-14.4). Attributes only. */
#[OA\Schema(
    schema: 'PlayerImage',
    description: 'Whether a player has a profile photo. The image address is not part of it: the photo is served with the profile page.',
    required: ['has_image'],
    properties: [
        new OA\Property(property: 'has_image', type: 'boolean', description: 'True when a photo is on file.', example: true, x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerImage
{
}
