<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One player in one period of the single-park attendance report (GET /v2/reports/park-attendance with park_id). Needs a signed-in caller. Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportParkAttendancePlayer',
    description: 'One player in one period of the single-park attendance report (GET /v2/reports/park-attendance with park_id). Needs a signed-in caller.',
    required: ['player_id', 'persona', 'period', 'sign_in_count'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'period', type: 'string', description: 'Period label: 2026-11 (monthly), 2026-W45 (weekly), 2026-Q4 (quarterly) or 2026 (annually).', example: '2026-11', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'sign_in_count', type: 'integer', description: 'Sign-ins at the park in the period.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'waivered', type: 'boolean', description: 'True when the player has a waiver on file. Officer of the park, or admin.', example: true, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'dues_paid', type: ['string', 'null'], description: 'Dues status: Life, or the date dues run to; null when not paid. Officer of the park, or admin.', example: '2027-01-31', x: ['ork-visibility' => 'officer']),
    ]
)]
final class ReportParkAttendancePlayer
{
}
