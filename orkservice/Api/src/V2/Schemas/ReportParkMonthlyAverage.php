<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Average distinct players per month of one park over the last year (GET /v2/reports/kingdoms/{kingdom_id}/park-monthly-averages). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportParkMonthlyAverage',
    description: 'Average distinct players per month of one park over the last year (GET /v2/reports/kingdoms/{kingdom_id}/park-monthly-averages).',
    required: ['park_id', 'monthly_average'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'monthly_average', type: 'number', description: 'Average distinct players per month with attendance, 2 decimals.', example: 18.25, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportParkMonthlyAverage
{
}
