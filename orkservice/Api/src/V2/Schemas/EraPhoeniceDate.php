<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A calendar date written in Era Phoenice and Era Imperium, with the holiday on it and the nearest ones either side. Attributes only (R-07). All properties are public: the website shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'EraPhoeniceDate',
    description: 'A calendar date written in Era Phoenice and Era Imperium, with the holiday on it and the nearest ones either side.',
    required: ['date', 'ep', 'imperium', 'holiday', 'last_holiday', 'next_holiday'],
    properties: [

        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'The calendar date.', example: '2026-12-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'ep', ref: '#/components/schemas/EraPhoeniceReckoning', description: 'The date in Era Phoenice (year 1 began on 12 February 1983).', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'imperium', ref: '#/components/schemas/EraPhoeniceReckoning', description: 'The date in Era Imperium (year 1 began on 12 February 2016).', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'holiday', type: ['string', 'null'], description: 'Name of the holiday that falls on the date; null when none.', example: 'Name Day', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_holiday', description: 'The latest holiday before the date; null when the holiday list is empty.', oneOf: [new OA\Schema(ref: '#/components/schemas/EraPhoeniceHolidayDate'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'next_holiday', description: 'The first holiday after the date; null when the holiday list is empty.', oneOf: [new OA\Schema(ref: '#/components/schemas/EraPhoeniceHolidayDate'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'public']),
    ]
)]
final class EraPhoeniceDate
{
}
