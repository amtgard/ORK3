<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportClosestPark',
    description: 'An active park near a given park, with the distance between them.',
    required: ['park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'city', 'province', 'miles'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom id. Null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Kingdom name. Null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'city', type: ['string', 'null'], description: 'Meeting place city. Null when none.', example: 'Springfield', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'Meeting place state or province. Null when none.', example: 'IL', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'miles', type: 'number', format: 'double', description: 'Great-circle distance in miles, to one decimal.', example: 42.5, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportClosestPark
{
}
