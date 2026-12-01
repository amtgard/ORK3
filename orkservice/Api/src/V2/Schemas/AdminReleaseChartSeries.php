<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminReleaseChartSeries',
    description: 'One data series of a release chart.',
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Series name.', example: 'Surveys', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'data', type: 'array', description: 'One value per category, in category order.', items: new OA\Items(type: 'number'), maxItems: 500, example: [3, 5], x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminReleaseChartSeries
{
}
