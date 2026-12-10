<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminDashboardKingdomCount',
    description: 'A count of player-weeks or player-months for one kingdom.',
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom.', example: 3, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'count', type: 'integer', format: 'int64', description: 'The count.', example: 640, x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminDashboardKingdomCount
{
}
