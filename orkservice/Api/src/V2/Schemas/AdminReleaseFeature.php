<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminReleaseFeature',
    description: 'How much one feature of a release is used.',
    properties: [
        new OA\Property(property: 'key', type: 'string', description: 'Stable feature key.', example: 'qual_adoption', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'title', type: 'string', description: 'Feature title.', example: 'Qualification Tests', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'What the feature is. Null when none.', example: 'Kingdoms opt in to the Reeve\'s and Corpora qualification tests.', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'kpis', type: 'array', description: 'Headline numbers.', items: new OA\Items(ref: '#/components/schemas/AdminReleaseKpi'), maxItems: 50, example: [], x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'charts', type: 'array', description: 'Charts.', items: new OA\Items(ref: '#/components/schemas/AdminReleaseChart'), maxItems: 20, example: [], x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'links', type: 'array', description: 'Link tiles with examples.', items: new OA\Items(ref: '#/components/schemas/AdminReleaseLinkTile'), maxItems: 20, example: [], x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminReleaseFeature
{
}
