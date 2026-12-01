<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A date in one of Amtgard's in-world year counts: the year, the month and the day of the month. Attributes only (R-07). All properties are public: the website shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'EraPhoeniceReckoning',
    description: 'A date in one of the in-world year counts of Amtgard: the year, the month and the day of the month.',
    required: ['year', 'month', 'day', 'formatted'],
    properties: [

        new OA\Property(property: 'year', type: 'integer', description: 'Year in that reckoning; the year turns on 12 February.', example: 44, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'month', type: 'string', description: 'Month name: Marching, Sowing, Harvest or Winter (90 days each), or Festivus for the 5 or 6 days before the next 12 February.', example: 'Sowing', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'day', type: 'integer', description: 'Day of the month, from 1.', example: 24, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'formatted', type: 'string', description: 'The date as the website writes it.', example: 'E.P. 44, 24th of Sowing', x: ['ork-visibility' => 'public']),
    ]
)]
final class EraPhoeniceReckoning
{
}
