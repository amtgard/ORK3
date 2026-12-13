<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Archived (past) weather for a place and date. Attributes only (R-07). Signed-in callers only, so every property is authenticated. */
#[OA\Schema(
    schema: 'WeatherArchive',
    description: 'Observed weather for one past day at a place (temperatures in degrees Fahrenheit, rain in inches, wind in miles per hour). The place is the requested coordinates rounded to two decimals.',
    properties: [
        new OA\Property(property: 'lat', type: 'number', description: 'Latitude the answer is for: the requested value rounded to two decimals.', example: 44.97, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'lng', type: 'number', description: 'Longitude the answer is for: the requested value rounded to two decimals.', example: -93.26, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'The day.', example: '2026-11-02', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'code', type: ['integer', 'null'], description: 'WMO weather code for the day; null when the source has none.', example: 61, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'hi_f', type: ['number', 'null'], description: 'High, degrees Fahrenheit.', example: 54.3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'lo_f', type: ['number', 'null'], description: 'Low, degrees Fahrenheit.', example: 38.1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'app_hi_f', type: ['number', 'null'], description: 'Apparent (feels-like) high, degrees Fahrenheit.', example: 51.0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'app_lo_f', type: ['number', 'null'], description: 'Apparent (feels-like) low, degrees Fahrenheit.', example: 33.6, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'precip_inches', type: ['number', 'null'], description: 'Total precipitation, inches.', example: 0.21, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'gusts_max', type: ['number', 'null'], description: 'Peak wind gust, miles per hour.', example: 24.7, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class WeatherArchive
{
}
