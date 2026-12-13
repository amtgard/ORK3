<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One park in one period of the park attendance report (GET /v2/reports/park-attendance, all-parks form). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportParkAttendancePark',
    description: 'One park in one period of the park attendance report (GET /v2/reports/park-attendance, all-parks form).',
    required: ['park_id', 'name', 'period', 'total_sign_ins', 'unique_players', 'unique_members', 'weeks_in_period', 'months_in_period', 'members_2plus', 'members_3plus', 'members_4plus'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'period', type: 'string', description: 'Period label: 2026-11 (monthly), 2026-W45 (weekly), 2026-Q4 (quarterly) or 2026 (annually).', example: '2026-11', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_sign_ins', type: 'integer', description: 'Sign-ins in the period.', example: 120, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'unique_players', type: 'integer', description: 'Distinct players who signed in.', example: 60, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'unique_members', type: 'integer', description: 'Of those, players whose home park it is.', example: 35, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'weeks_in_period', type: 'integer', description: 'Distinct weeks with a sign-in.', example: 4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'months_in_period', type: 'integer', description: 'Distinct months with a sign-in.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'members_2plus', type: 'integer', description: 'Home-park members with 2 or more sign-ins.', example: 20, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'members_3plus', type: 'integer', description: 'Home-park members with 3 or more sign-ins.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'members_4plus', type: 'integer', description: 'Home-park members with 4 or more sign-ins.', example: 8, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportParkAttendancePark
{
}
