<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Distinct players over a window (GET /v2/reports/distinct-player-stats). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportDistinctPlayerStats',
    description: 'Distinct players over a window (GET /v2/reports/distinct-player-stats).',
    required: ['total_players', 'total_players_in_person', 'total_players_online', 'average_per_week', 'average_per_week_in_person', 'average_per_week_online'],
    properties: [
        new OA\Property(property: 'total_players', type: 'integer', description: 'Distinct players with a sign-in in the window.', example: 240, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_players_in_person', type: 'integer', description: 'Of those, players with an in-person sign-in.', example: 231, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_players_online', type: 'integer', description: 'Of those, players with an online sign-in.', example: 30, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'average_per_week', type: 'number', description: 'Average distinct players per week.', example: 98.5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'average_per_week_in_person', type: 'number', description: 'Average distinct in-person players per week.', example: 95.2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'average_per_week_online', type: 'number', description: 'Average distinct online players per week.', example: 8.1, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportDistinctPlayerStats
{
}
