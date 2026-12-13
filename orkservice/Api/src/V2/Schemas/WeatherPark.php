<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One park's cached forecast for a day, with its safety badges. Attributes only (R-07). Public: the park pages show it to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherPark',
    description: 'A park forecast for one day, read from the ORK weather cache, with the safety badges of that forecast.',
    required: ['park_id', 'date', 'forecast', 'badges'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'The day asked for (today when none was given).', example: '2026-12-05', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'forecast', description: 'The forecast; null when the cache has none for that park and day (no row yet, a dormant park, or a day outside the cached week).', oneOf: [new OA\Schema(ref: '#/components/schemas/WeatherForecast'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'badges', type: 'array', maxItems: 20, description: 'Safety badges of the forecast, empty when none.', items: new OA\Items(ref: '#/components/schemas/WeatherBadge'), x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherPark
{
}
