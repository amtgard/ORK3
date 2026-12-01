<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminApiUsageBuckets',
    description: 'How many calls fell in each response-time band.',
    properties: [
        new OA\Property(property: 'lt100', type: 'integer', format: 'int64', description: 'Calls answered in under 100 ms.', example: 1200, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'lt300', type: 'integer', format: 'int64', description: 'Calls answered in 100 to under 300 ms.', example: 300, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'lt1000', type: 'integer', format: 'int64', description: 'Calls answered in 300 ms to under 1 s.', example: 40, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'lt3000', type: 'integer', format: 'int64', description: 'Calls answered in 1 to under 3 s.', example: 5, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'ge3000', type: 'integer', format: 'int64', description: 'Calls that took 3 s or more.', example: 1, x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminApiUsageBuckets
{
}
