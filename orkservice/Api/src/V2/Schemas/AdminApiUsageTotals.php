<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminApiUsageTotals',
    description: 'Call counts and timing summed over some filtered rows of the v2 usage counters.',
    properties: [
        new OA\Property(property: 'calls', type: 'integer', format: 'int64', description: 'Calls counted.', example: 1546, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'errors_4xx', type: 'integer', format: 'int64', description: 'Calls answered with a 4xx status other than 429.', example: 21, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'errors_5xx', type: 'integer', format: 'int64', description: 'Calls answered with a 5xx status.', example: 2, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'limited_429', type: 'integer', format: 'int64', description: 'Calls refused by a rate limit (429).', example: 4, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'total_ms', type: 'integer', format: 'int64', description: 'Milliseconds spent answering, summed.', example: 183400, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'max_ms', type: 'integer', format: 'int64', description: 'The slowest single call, in milliseconds.', example: 2410, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'avg_ms', type: 'number', description: 'Average milliseconds per call, one decimal; 0 when there were no calls.', example: 118.6, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'buckets', ref: '#/components/schemas/AdminApiUsageBuckets', description: 'Calls by response-time band.', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminApiUsageTotals
{
}
