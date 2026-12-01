<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One park day of a park playing on the requested date. Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherParkSchedule',
    description: 'One park day of a park playing on the requested date.',
    required: ['parkday_id', 'purpose', 'time', 'description'],
    properties: [

        new OA\Property(property: 'parkday_id', type: 'integer', format: 'int64', description: 'Park day id.', example: 55, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'purpose', type: 'string', description: 'What the park day is for: Park Day, Fighter Practice, A&S Day or Other.', example: 'Park Day', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'time', type: ['string', 'null'], maxLength: 5, description: 'Start time as HH:MM, local to the park; null when none is set. (Not format time: redocly rejects a bare HH:MM example for that format.)', example: '13:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Free-text note on the park day; null when none.', example: 'Bring chairs.', x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherParkSchedule
{
}
