<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminReleaseChart',
    description: 'A chart of a release feature: a bar or column chart carries `series`, a pie chart carries `data`.',
    properties: [
        new OA\Property(property: 'id', type: 'string', description: 'Chart id, stable across releases of the site.', example: 'rfu-survey-status', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'type', type: 'string', description: 'bar, column or pie.', example: 'bar', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'title', type: 'string', description: 'Chart title.', example: 'Surveys by status', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'categories', type: 'array', description: 'The category labels.', items: new OA\Items(type: 'string'), maxItems: 500, example: ['Draft', 'Open'], x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'series', type: 'array', description: 'The series of a bar or column chart; empty for a pie chart.', items: new OA\Items(ref: '#/components/schemas/AdminReleaseChartSeries'), maxItems: 20, example: [], x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'data', type: 'array', description: 'The values of a pie chart, one per category; empty for other charts.', items: new OA\Items(type: 'number'), maxItems: 500, example: [], x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminReleaseChart
{
}
