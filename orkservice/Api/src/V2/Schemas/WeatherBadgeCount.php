<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One warning badge in the day rundown, with how many parks carry it. Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherBadgeCount',
    description: 'One warning badge in the day rundown, with how many parks carry it.',
    required: ['label', 'count', 'kingdoms'],
    properties: [

        new OA\Property(property: 'label', type: 'string', description: 'Badge name.', example: 'Extreme heat', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'count', type: 'integer', description: 'Parks playing that day that carry the badge.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdoms', type: 'array', maxItems: 200, description: 'The same count split by kingdom.', items: new OA\Items(ref: '#/components/schemas/WeatherBadgeKingdom'), x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherBadgeCount
{
}
