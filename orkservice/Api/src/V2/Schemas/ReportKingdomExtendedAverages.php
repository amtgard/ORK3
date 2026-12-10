<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Park averages for a kingdom with kingdom-wide totals (GET /v2/reports/kingdoms/{kingdom_id}/extended-park-averages). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportKingdomExtendedAverages',
    description: 'Park averages for a kingdom with kingdom-wide totals (GET /v2/reports/kingdoms/{kingdom_id}/extended-park-averages).',
    required: ['kingdom_id', 'attendance', 'monthly_average', 'weeks', 'parks'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', description: 'Kingdom id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance', type: 'integer', description: 'Kingdom player-weeks in the last 6 months.', example: 2100, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'monthly_average', type: 'number', description: 'Kingdom average distinct players per month over the last 12 months.', example: 310.5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'weeks', type: 'integer', description: 'Weeks in the 6-month window.', example: 27, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'parks', type: 'array', items: new OA\Items(ref: '#/components/schemas/ReportParkExtendedAverage'), description: 'Every park with figures, by park id.', example: [], x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportKingdomExtendedAverages
{
}
