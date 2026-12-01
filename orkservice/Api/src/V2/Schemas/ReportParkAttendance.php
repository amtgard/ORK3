<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Park attendance over a window (GET /v2/reports/park-attendance). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportParkAttendance',
    description: 'Park attendance over a window (GET /v2/reports/park-attendance).',
    required: ['kingdom_id', 'park_id', 'unique_players', 'unique_members', 'parks', 'players'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', description: 'Kingdom id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], description: 'The park of the single-park form; null for the all-parks form.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'unique_players', type: ['integer', 'null'], description: 'All-parks form: distinct players across the whole kingdom in the window; null otherwise.', example: 240, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'unique_members', type: ['integer', 'null'], description: 'All-parks form: of those, players at their home park; null otherwise.', example: 150, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'parks', type: 'array', items: new OA\Items(ref: '#/components/schemas/ReportParkAttendancePark'), description: 'All-parks form: one row per park and period; empty for the single-park form.', example: [], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'players', type: 'array', items: new OA\Items(ref: '#/components/schemas/ReportParkAttendancePlayer'), description: 'Single-park form: one row per player and period; empty for the all-parks form.', example: [], x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportParkAttendance
{
}
