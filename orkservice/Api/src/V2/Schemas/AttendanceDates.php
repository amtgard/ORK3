<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The dates a park has attendance on record, newest first. Attributes only. */
#[OA\Schema(
    schema: 'AttendanceDates',
    description: 'The dates a park has attendance on record, newest first.',
    required: ['dates'],
    properties: [
        new OA\Property(property: 'dates', type: 'array', items: new OA\Items(type: 'string', format: 'date'), description: 'Dates with at least one sign-in, newest first (at most 5000).', example: ['2026-11-21', '2026-11-14'], x: ['ork-visibility' => 'public']),
    ]
)]
final class AttendanceDates
{
}
