<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The nearest dates with attendance on either side of a date. Attributes only. */
#[OA\Schema(
    schema: 'AttendanceAdjacentDates',
    description: 'The nearest dates with attendance on either side of a date.',
    required: ['previous', 'next'],
    properties: [
        new OA\Property(property: 'previous', type: ['string', 'null'], format: 'date', description: 'Latest date before the given date with attendance at the park; null when none.', example: '2026-11-14', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'next', type: ['string', 'null'], format: 'date', description: 'Earliest date after the given date with attendance at the park; null when none.', example: '2026-11-28', x: ['ork-visibility' => 'public']),
    ]
)]
final class AttendanceAdjacentDates
{
}
