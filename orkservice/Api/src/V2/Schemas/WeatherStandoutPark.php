<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The park with the worst weather in the day rundown. Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherStandoutPark',
    description: 'The park with the worst weather in the day rundown.',
    required: ['park_id', 'name', 'kingdom_name', 'flags', 'app_hi_f'],
    properties: [

        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'flags', type: 'array', maxItems: 20, description: 'Names of the warning badges the park carries.', items: new OA\Items(type: 'string', example: 'Extreme heat'), example: ['Extreme heat'], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'app_hi_f', type: ['number', 'null'], description: 'Apparent high, degrees Fahrenheit.', example: 108.1, x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherStandoutPark
{
}
