<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One day of forecast for a place, from the ORK weather cache (temperatures in degrees Fahrenheit, wind in miles per hour). Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherForecast',
    description: 'One day of forecast for a place, from the ORK weather cache (temperatures in degrees Fahrenheit, wind in miles per hour).',
    required: ['date', 'code', 'hi_f', 'lo_f', 'app_hi_f', 'app_lo_f', 'uv_max', 'gusts_max', 'precip_pct'],
    properties: [

        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'The forecast day.', example: '2026-12-05', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'code', type: ['integer', 'null'], description: 'WMO weather code (0 clear, 61 rain, 95 to 99 thunderstorm); null when the cache has none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'hi_f', type: ['number', 'null'], description: 'Forecast high, degrees Fahrenheit.', example: 71.5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lo_f', type: ['number', 'null'], description: 'Forecast low, degrees Fahrenheit.', example: 48.2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'app_hi_f', type: ['number', 'null'], description: 'Apparent (feels-like) high, degrees Fahrenheit.', example: 73.0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'app_lo_f', type: ['number', 'null'], description: 'Apparent (feels-like) low, degrees Fahrenheit.', example: 46.9, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'uv_max', type: ['number', 'null'], description: 'Peak UV index.', example: 5.4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'gusts_max', type: ['number', 'null'], description: 'Peak wind gust, miles per hour.', example: 21.3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'precip_pct', type: ['integer', 'null'], description: 'Chance of precipitation, percent.', example: 20, x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherForecast
{
}
