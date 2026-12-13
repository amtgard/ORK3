<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminReleaseLink',
    description: 'One entry of a link tile.',
    properties: [
        new OA\Property(property: 'label', type: 'string', description: 'Text of the link.', example: 'Rising Winds', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'route', type: 'string', description: 'The website route it opens, for example Kingdom/index/3.', example: 'Kingdom/index/3', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'sub', type: ['string', 'null'], description: 'A line under the label. Null when none.', example: 'November 2, 2026', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminReleaseLink
{
}
