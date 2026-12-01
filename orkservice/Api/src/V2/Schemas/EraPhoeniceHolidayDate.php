<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The nearest holiday before or after a date. Attributes only (R-07). All properties are public: the website shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'EraPhoeniceHolidayDate',
    description: 'The nearest holiday before or after a date.',
    required: ['name', 'date', 'civil'],
    properties: [

        new OA\Property(property: 'name', type: 'string', description: 'Holiday name.', example: 'Name Day', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'The holiday\'s date.', example: '2026-12-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'civil', type: 'string', description: 'The date in prose.', example: 'December 1st', x: ['ork-visibility' => 'public']),
    ]
)]
final class EraPhoeniceHolidayDate
{
}
