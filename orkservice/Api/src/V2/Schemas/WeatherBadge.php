<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A safety badge derived from a forecast: a warning (dangerous anywhere) or a caution (unusual for the local week). Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherBadge',
    description: 'A safety badge derived from a forecast: a warning (dangerous anywhere) or a caution (unusual for the local week).',
    required: ['icon', 'label', 'severity'],
    properties: [

        new OA\Property(property: 'icon', type: 'string', description: 'Emoji for the badge.', example: '🔥', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'label', type: 'string', description: 'Short name, such as Extreme heat or Windy day.', example: 'Extreme heat', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'severity', type: 'string', enum: ['warning', 'caution'], description: 'warning is dangerous anywhere; caution is unusual for the local week.', example: 'warning', x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherBadge
{
}
