<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminReleaseTotals',
    description: 'The denominators the percentages of the release figures use.',
    properties: [
        new OA\Property(property: 'active_players', type: 'integer', format: 'int64', description: 'Distinct players with attendance in the last two years.', example: 4100, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'players_with_design', type: 'integer', format: 'int64', description: 'Players who have saved a heraldry design.', example: 310, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'active_recommendations', type: 'integer', format: 'int64', description: 'Award recommendations that are not deleted.', example: 960, x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminReleaseTotals
{
}
