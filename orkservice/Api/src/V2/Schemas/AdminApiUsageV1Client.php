<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminApiUsageV1Client',
    description: 'JSON-service (v1) usage of one client.',
    properties: [
        new OA\Property(property: 'client', type: 'string', description: 'The client label.', example: 'mORK', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'calls', type: 'integer', format: 'int64', description: 'Calls in the window.', example: 5400, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'endpoints', type: 'integer', format: 'int64', description: 'Distinct endpoints it called.', example: 12, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'total_ms', type: 'integer', format: 'int64', description: 'Milliseconds spent answering it, summed.', example: 640000, x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminApiUsageV1Client
{
}
