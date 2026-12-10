<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminApiUsageEndpoint',
    description: 'Usage of one endpoint.',
    properties: [
        new OA\Property(property: 'endpoint', type: 'string', description: 'Operation id or route label the counters are kept under.', example: 'getKingdom', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'usage', ref: '#/components/schemas/AdminApiUsageTotals', description: 'The counters.', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminApiUsageEndpoint
{
}
