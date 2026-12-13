<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One park in the extended averages overlay (GET /v2/reports/kingdoms/{kingdom_id}/extended-park-averages). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportParkExtendedAverage',
    description: 'One park in the extended averages overlay (GET /v2/reports/kingdoms/{kingdom_id}/extended-park-averages).',
    required: ['park_id', 'attendance', 'monthly_average', 'total_players', 'total_members'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance', type: 'integer', description: 'Player-weeks in the last 6 months.', example: 212, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'monthly_average', type: 'number', description: 'Average distinct players per month over the last 12 months.', example: 18.25, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_players', type: 'integer', description: 'Distinct active players who signed in at the park in the last 12 months.', example: 60, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_members', type: 'integer', description: 'Of those, players whose home park it is.', example: 35, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'previous_attendance', type: ['integer', 'null'], description: 'Player-weeks in the 6 months before that window. Admin only.', example: 180, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'previous_monthly_average', type: ['number', 'null'], description: 'Average distinct players per month in the year before. Admin only.', example: 16.5, x: ['ork-visibility' => 'admin']),
    ]
)]
final class ReportParkExtendedAverage
{
}
