<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The banner of a player, park, kingdom, unit or event after a banner write (W-14). Attributes only. */
#[OA\Schema(
    schema: 'Banner',
    description: 'Whether a player, park, kingdom, unit or event has a banner image, and how it is shown on the profile. The image address is not part of it: banners are served with the profile page.',
    required: ['has_banner', 'show_logo', 'vignette', 'offset_x', 'offset_y'],
    properties: [
        new OA\Property(property: 'has_banner', type: 'boolean', description: 'True when a banner image is on file.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'show_logo', type: 'boolean', description: 'Whether the heraldry is drawn over the banner.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'vignette', type: 'boolean', description: 'Whether the banner edges are darkened.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'offset_x', type: 'integer', minimum: 0, maximum: 100, description: 'Horizontal position of the visible part of the image, as a percentage (50 is centred).', example: 50, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'offset_y', type: 'integer', minimum: 0, maximum: 100, description: 'Vertical position of the visible part of the image, as a percentage (50 is centred).', example: 50, x: ['ork-visibility' => 'public']),
    ]
)]
final class Banner
{
}
