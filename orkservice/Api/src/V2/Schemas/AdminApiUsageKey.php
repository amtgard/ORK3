<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminApiUsageKey',
    description: 'Usage of one application key over a date window.',
    properties: [
        new OA\Property(property: 'key_prefix', type: 'string', description: 'The 12-character public prefix of the key.', example: 'a1B2c3D4e5F6', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'name', type: 'string', description: 'The name an admin gave the key.', example: 'Herald mobile app', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'key_type', type: 'string', description: 'publishable or secret.', example: 'secret', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'environment', type: 'string', description: 'live or test.', example: 'live', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'status', type: 'string', description: 'The key\'s stored status.', example: 'active', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'from', type: 'string', format: 'date', description: 'First UTC day counted.', example: '2026-11-01', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'to', type: 'string', format: 'date', description: 'Last UTC day counted.', example: '2026-11-30', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'totals', ref: '#/components/schemas/AdminApiUsageTotals', description: 'Counters over the whole window.', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'endpoints', type: 'array', description: 'The key\'s busiest endpoints, most calls first.', items: new OA\Items(ref: '#/components/schemas/AdminApiUsageEndpoint'), maxItems: 100, example: [], x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'clients', type: 'array', description: 'The client labels the key was used under, most calls first.', items: new OA\Items(ref: '#/components/schemas/AdminApiUsageClient'), maxItems: 100, example: [], x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminApiUsageKey
{
}
