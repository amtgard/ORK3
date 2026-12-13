<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminDashboardTrend',
    description: 'Year-over-year counts behind the admin dashboard trend rows.',
    properties: [
        new OA\Property(property: 'awards_year_to_date', type: 'integer', format: 'int64', description: 'Awards entered this calendar year up to today.', example: 9100, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'awards_prior_year_to_date', type: 'integer', format: 'int64', description: 'Awards entered in the same stretch of the previous year.', example: 8800, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'attendance_year_to_date', type: 'integer', format: 'int64', description: 'Sign-ins recorded this calendar year up to today.', example: 52000, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'attendance_prior_year_to_date', type: 'integer', format: 'int64', description: 'Sign-ins recorded in the same stretch of the previous year.', example: 50100, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'players_last_12_months', type: 'integer', format: 'int64', description: 'Distinct players who signed in during the last 12 months.', example: 4100, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'players_prior_12_months', type: 'integer', format: 'int64', description: 'Distinct players who signed in during the 12 months before that.', example: 3900, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'recommendations_year_to_date', type: 'integer', format: 'int64', description: 'Award recommendations made this calendar year up to today (deleted ones excluded).', example: 2400, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'recommendations_prior_year_to_date', type: 'integer', format: 'int64', description: 'Award recommendations made in the same stretch of the previous year.', example: 2200, x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminDashboardTrend
{
}
