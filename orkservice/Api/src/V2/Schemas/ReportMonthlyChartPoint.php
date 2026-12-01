<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Distinct players in one calendar month (GET /v2/reports/monthly-chart). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportMonthlyChartPoint',
    description: 'Distinct players in one calendar month (GET /v2/reports/monthly-chart).',
    required: ['year', 'month', 'total', 'in_person', 'online', 'online_only'],
    properties: [
        new OA\Property(property: 'year', type: 'integer', description: 'Calendar year.', example: 2026, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'month', type: 'integer', description: 'Calendar month, 1 to 12.', example: 11, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total', type: 'integer', description: 'Distinct players with a sign-in that month.', example: 120, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'in_person', type: 'integer', description: 'Of those, players with an in-person sign-in.', example: 110, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'online', type: 'integer', description: 'Of those, players with an online sign-in.', example: 15, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'online_only', type: 'integer', description: 'Players who signed in online but never in person that month.', example: 10, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportMonthlyChartPoint
{
}
