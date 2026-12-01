<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** New-player attendance over a window (GET /v2/reports/new-player-attendance). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportNewPlayerAttendance',
    description: 'New-player attendance over a window (GET /v2/reports/new-player-attendance).',
    required: ['summary', 'players'],
    properties: [
        new OA\Property(property: 'summary', type: 'array', items: new OA\Items(ref: '#/components/schemas/ReportNewPlayerSummaryRow'), description: 'One row per active park of the kingdom (or of the park scope), or per active kingdom when no scope is given.', example: [], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'players', type: 'array', items: new OA\Items(ref: '#/components/schemas/ReportNewPlayer'), description: 'The new players, by park then persona; empty unless include_player_details is true.', example: [], x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportNewPlayerAttendance
{
}
