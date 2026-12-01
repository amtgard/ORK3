<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A park playing in person on a date, with that day forecast and badges. Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherPlayPark',
    description: 'A park playing in person on a date, with that day forecast and badges.',
    required: ['park_id', 'park_name', 'kingdom_name', 'lat', 'lng', 'schedules', 'forecast', 'forecast_status', 'badges'],
    properties: [

        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lat', type: ['number', 'null'], description: 'Park latitude; null when the park has no usable coordinates.', example: 44.97, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lng', type: ['number', 'null'], description: 'Park longitude; null when the park has no usable coordinates.', example: -93.26, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'schedules', type: 'array', maxItems: 50, description: 'The park days of that park on that date.', items: new OA\Items(ref: '#/components/schemas/WeatherParkSchedule'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'forecast', description: 'The forecast for the date; null when the cache has none.', oneOf: [new OA\Schema(ref: '#/components/schemas/WeatherForecast'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'forecast_status', type: 'string', enum: ['ok', 'no_coords', 'dormant', 'unavailable'], description: 'ok when a forecast is present; otherwise why none: no coordinates, a dormant park, or the cache has no row yet.', example: 'ok', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'badges', type: 'array', maxItems: 20, description: 'Safety badges of the forecast, empty when none.', items: new OA\Items(ref: '#/components/schemas/WeatherBadge'), x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherPlayPark
{
}
