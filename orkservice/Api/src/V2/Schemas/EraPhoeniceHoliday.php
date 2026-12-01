<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One fixed-date Amtgard holiday. Attributes only (R-07). All properties are public: the website shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'EraPhoeniceHoliday',
    description: 'One fixed-date Amtgard holiday.',
    required: ['month_day', 'name'],
    properties: [

        new OA\Property(property: 'month_day', type: 'string', description: 'Gregorian month and day as MM-DD. Holidays are anchored to civil dates.', example: '12-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Holiday name.', example: 'Name Day', x: ['ork-visibility' => 'public']),
    ]
)]
final class EraPhoeniceHoliday
{
}
