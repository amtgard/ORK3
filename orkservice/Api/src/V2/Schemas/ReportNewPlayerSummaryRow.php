<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** New players of one park (or one kingdom) in a window (GET /v2/reports/new-player-attendance). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportNewPlayerSummaryRow',
    description: 'New players of one park (or one kingdom) in a window (GET /v2/reports/new-player-attendance).',
    required: ['park_id', 'kingdom_id', 'name', 'new_players', 'returning_players', 'return_percent', 'new_player_visits', 'average_visits_per_new_player'],
    properties: [
        new OA\Property(property: 'park_id', type: ['integer', 'null'], description: 'Park id; null in the all-kingdoms form.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], description: 'Kingdom id; set only in the all-kingdoms form.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name, or kingdom name in the all-kingdoms form.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'new_players', type: 'integer', description: 'Players whose first ever sign-in falls in the window.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'returning_players', type: 'integer', description: 'Of those, players with 2 or more visits in the window.', example: 5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'return_percent', type: 'number', description: 'Returning players as a percent of new players, 1 decimal.', example: 41.7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'new_player_visits', type: 'integer', description: 'Visits the new players made in the window.', example: 30, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'average_visits_per_new_player', type: 'number', description: 'Visits per new player, 2 decimals.', example: 2.5, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportNewPlayerSummaryRow
{
}
