<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PrideFlag',
    description: 'A pride flag gradient a player may pick for the Amtpride nameplate.',
    required: ['key', 'name', 'colors'],
    properties: [
        new OA\Property(property: 'key', type: 'string', description: 'Preset key, as stored on the player profile.', example: 'pride6', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Flag name.', example: '6-Color Pride', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'colors', type: 'array', items: new OA\Items(type: 'string'), description: 'Ordered hex colour stops of the gradient, left to right.', example: ['#e40303', '#ff8c00', '#ffed00'], x: ['ork-visibility' => 'public']),
    ]
)]
final class PrideFlag
{
}
