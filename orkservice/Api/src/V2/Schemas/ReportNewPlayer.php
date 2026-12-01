<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One new player (GET /v2/reports/new-player-attendance with include_player_details). Needs a signed-in caller. Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportNewPlayer',
    description: 'One new player (GET /v2/reports/new-player-attendance with include_player_details). Needs a signed-in caller.',
    required: ['player_id', 'persona', 'park_id', 'park_name', 'first_sign_in', 'visits_in_period', 'last_sign_in'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: 'integer', description: 'Park of the first sign-in.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: 'string', description: 'Name of that park.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'first_sign_in', type: ['string', 'null'], format: 'date', description: 'Date of the first sign-in.', example: '2026-10-03', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'visits_in_period', type: 'integer', description: 'Visits in the window.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_sign_in', type: ['string', 'null'], format: 'date', description: 'Date of the latest sign-in.', example: '2026-11-14', x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportNewPlayer
{
}
