<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** How many parks of one kingdom carry a badge. Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherBadgeKingdom',
    description: 'How many parks of one kingdom carry a badge.',
    required: ['kingdom_name', 'count'],
    properties: [

        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Kingdom name.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'count', type: 'integer', description: 'Parks of that kingdom with the badge today.', example: 2, x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherBadgeKingdom
{
}
