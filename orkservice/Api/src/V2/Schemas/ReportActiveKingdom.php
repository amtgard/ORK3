<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One active kingdom or principality with its attendance figures (GET /v2/reports/active-kingdoms). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportActiveKingdom',
    description: 'One active kingdom or principality with its attendance figures (GET /v2/reports/active-kingdoms).',
    required: ['kingdom_id', 'name', 'parent_kingdom_id', 'is_principality', 'park_count', 'attendance', 'monthly', 'monthly_average', 'participation'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', description: 'Kingdom id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Kingdom name.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'parent_kingdom_id', type: ['integer', 'null'], description: 'Parent kingdom id for a principality; null for a kingdom.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_principality', type: 'boolean', description: 'True for a principality.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_count', type: ['integer', 'null'], description: 'Active parks; null when the kingdom has none.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance', type: 'integer', description: 'Player-weeks of attendance in the last 26 weeks (a player counts once per week).', example: 410, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'monthly', type: 'integer', description: 'Player-months of attendance in the last 12 months.', example: 900, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'monthly_average', type: 'number', description: 'Average distinct players per month over the last 12 months.', example: 75.5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'participation', type: 'integer', description: 'Parks with attendance in the last 4 weeks.', example: 8, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportActiveKingdom
{
}
