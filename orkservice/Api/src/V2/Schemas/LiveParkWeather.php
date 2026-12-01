<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Current weather of a park as the live view shows it, from the ORK weather cache (degrees Fahrenheit, miles per hour). Attributes only (R-07). All properties are public: the website shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'LiveParkWeather',
    description: 'Current weather of a park as the live view shows it, from the ORK weather cache (degrees Fahrenheit, miles per hour).',
    required: ['temp_f', 'code', 'is_day', 'wind_mph', 'hi_f', 'lo_f', 'precip_pct'],
    properties: [

        new OA\Property(property: 'temp_f', type: ['number', 'null'], description: 'Current temperature.', example: 61.4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'code', type: ['integer', 'null'], description: 'WMO weather code.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_day', type: ['boolean', 'null'], description: 'True in daylight.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'wind_mph', type: ['number', 'null'], description: 'Current wind speed.', example: 8.2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'hi_f', type: ['number', 'null'], description: 'Today\'s forecast high.', example: 70.0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lo_f', type: ['number', 'null'], description: 'Today\'s forecast low.', example: 49.5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'precip_pct', type: ['integer', 'null'], description: 'Today\'s chance of precipitation, percent.', example: 20, x: ['ork-visibility' => 'public']),
    ]
)]
final class LiveParkWeather
{
}
