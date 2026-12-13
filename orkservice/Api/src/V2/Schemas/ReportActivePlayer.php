<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One active player (GET /v2/reports/active-players). Needs a signed-in caller. Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportActivePlayer',
    description: 'One active player (GET /v2/reports/active-players). Needs a signed-in caller.',
    required: ['player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'total_credits', 'total_monthly_credits', 'weeks_attended', 'local_park_weeks', 'park_days_attended', 'days_attended', 'daily_credits', 'rop_limited_credits'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], description: 'Home park id; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], description: 'Home kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_credits', type: 'number', description: 'Credits earned in the window.', example: 24, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_monthly_credits', type: 'number', description: 'Credits earned in the window, each month capped at the monthly credit cap.', example: 18, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'weeks_attended', type: 'integer', description: 'Distinct weeks with a sign-in.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'local_park_weeks', type: 'integer', description: 'Distinct weeks with a sign-in at the home park.', example: 10, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_days_attended', type: 'integer', description: 'Park days attended.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'days_attended', type: 'integer', description: 'Sign-ins in the window.', example: 14, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'daily_credits', type: 'number', description: 'Daily credits, each month capped at the monthly credit cap.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rop_limited_credits', type: 'number', description: 'Credits counting one per day, each month capped.', example: 11, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dues_paid', type: 'boolean', description: 'True when the player has current dues in their home kingdom. The player themselves, or an officer of the player.', example: true, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'waivered', type: 'boolean', description: 'True when the player has a waiver on file. The player themselves, or an officer of the player.', example: true, x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class ReportActivePlayer
{
}
