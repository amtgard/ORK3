<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminRelease',
    description: 'One ORK release and the adoption of its features.',
    properties: [
        new OA\Property(property: 'version', type: 'string', description: 'Release number.', example: '3.5.7', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'name', type: 'string', description: 'Release name.', example: 'Garber', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Release date. Null when none.', example: '2026-11-02', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'blurb', type: ['string', 'null'], description: 'One-line summary. Null when none.', example: 'Surveys, and a lot of polish.', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'features', type: 'array', description: 'The release\'s features.', items: new OA\Items(ref: '#/components/schemas/AdminReleaseFeature'), maxItems: 50, example: [], x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminRelease
{
}
