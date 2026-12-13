<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminDashboardStats',
    description: 'The figures behind the admin dashboard: year-over-year trend counts and the prior-period attendance of each kingdom.',
    properties: [
        new OA\Property(property: 'trend', ref: '#/components/schemas/AdminDashboardTrend', description: 'Year-over-year counts.', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'prior_weekly', type: 'array', description: 'Per kingdom: players counted once per week over the 26 weeks that ended 26 weeks ago (the prior period of the weekly average).', items: new OA\Items(ref: '#/components/schemas/AdminDashboardKingdomCount'), maxItems: 500, example: [], x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'prior_monthly', type: 'array', description: 'Per kingdom: players counted once per month over the 12 months that ended 12 months ago (the prior period of the monthly average).', items: new OA\Items(ref: '#/components/schemas/AdminDashboardKingdomCount'), maxItems: 500, example: [], x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'as_of', type: 'string', format: 'date-time', description: 'When the figures were computed (UTC). They are kept for up to an hour.', example: '2026-11-30T14:05:09Z', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminDashboardStats
{
}
