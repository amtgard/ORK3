<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminApiUsage',
    description: 'Usage of the v2 API over a date window: totals, then the busiest endpoints, clients and keys.',
    properties: [
        new OA\Property(property: 'from', type: 'string', format: 'date', description: 'First UTC day counted.', example: '2026-11-01', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'to', type: 'string', format: 'date', description: 'Last UTC day counted.', example: '2026-11-30', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'api_version', type: ['integer', 'null'], description: 'The API version the counters were narrowed to; null when all versions are counted.', example: 2, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'totals', ref: '#/components/schemas/AdminApiUsageTotals', description: 'Counters over the whole window.', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'endpoints', type: 'array', description: 'The busiest endpoints, most calls first.', items: new OA\Items(ref: '#/components/schemas/AdminApiUsageEndpoint'), maxItems: 100, example: [], x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'clients', type: 'array', description: 'The busiest client labels, most calls first.', items: new OA\Items(ref: '#/components/schemas/AdminApiUsageClient'), maxItems: 100, example: [], x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'keys', type: 'array', description: 'The busiest keys, most calls first.', items: new OA\Items(ref: '#/components/schemas/AdminApiUsageKeyRow'), maxItems: 100, example: [], x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminApiUsage
{
}
