<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminApiUsageV1',
    description: 'Usage of the older JSON service (v1) over the last days: the callers, and the endpoints that cost the most time.',
    properties: [
        new OA\Property(property: 'days', type: 'integer', format: 'int64', description: 'How many days back were summed.', example: 7, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'clients', type: 'array', description: 'The busiest clients (at most 15).', items: new OA\Items(ref: '#/components/schemas/AdminApiUsageV1Client'), maxItems: 15, example: [], x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'endpoints', type: 'array', description: 'The endpoints that cost the most total time (at most 10).', items: new OA\Items(ref: '#/components/schemas/AdminApiUsageV1Endpoint'), maxItems: 10, example: [], x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminApiUsageV1
{
}
