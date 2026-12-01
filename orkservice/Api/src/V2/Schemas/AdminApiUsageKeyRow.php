<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminApiUsageKeyRow',
    description: 'Usage by one application key, named by its public prefix. Hashes and secrets are never shown.',
    properties: [
        new OA\Property(property: 'key_prefix', type: ['string', 'null'], description: 'The 12-character public prefix of the key. Null for calls made without a key.', example: 'a1B2c3D4e5F6', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'key_name', type: ['string', 'null'], description: 'The name an admin gave the key. Null for calls made without a key.', example: 'Herald mobile app', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'usage', ref: '#/components/schemas/AdminApiUsageTotals', description: 'The counters.', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminApiUsageKeyRow
{
}
