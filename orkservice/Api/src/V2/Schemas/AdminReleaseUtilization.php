<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminReleaseUtilization',
    description: 'Adoption and utilization of recent ORK releases: newest release first, each with its features, headline numbers, charts and example links.',
    properties: [
        new OA\Property(property: 'generated_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the figures were computed (server wall-clock time, no offset). They are kept for up to an hour.', example: '2026-11-30T14:05:09', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'totals', ref: '#/components/schemas/AdminReleaseTotals', description: 'The denominators the percentages use.', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'releases', type: 'array', description: 'The releases, newest first.', items: new OA\Items(ref: '#/components/schemas/AdminRelease'), maxItems: 50, example: [], x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminReleaseUtilization
{
}
