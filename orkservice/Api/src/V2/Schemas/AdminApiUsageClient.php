<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminApiUsageClient',
    description: 'Usage by one client label (the application that called).',
    properties: [
        new OA\Property(property: 'client', type: 'string', description: 'The client label, at most 40 characters.', example: 'ApiKey/a1B2c3D4e5F6', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'usage', ref: '#/components/schemas/AdminApiUsageTotals', description: 'The counters.', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminApiUsageClient
{
}
