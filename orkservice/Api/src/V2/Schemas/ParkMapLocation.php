<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One point of the park map (GET /v2/map/parks). Public: the map page shows it to a logged-out visitor. Attributes only. */
#[OA\Schema(
    schema: 'ParkMapLocation',
    description: 'The place of an active park on the map.',
    required: ['park_id', 'name', 'kingdom_id', 'kingdom_name', 'kingdom_color', 'parent_kingdom_id', 'city', 'province', 'latitude', 'longitude'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom of the park; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_color', type: ['string', 'null'], description: 'The kingdom\'s map colour as six hex digits without a leading #; null when none.', example: '3a7d44', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'parent_kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Parent kingdom when the park belongs to a principality; null otherwise.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'city', type: ['string', 'null'], description: 'Meeting place city; null when none.', example: 'Springfield', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'Meeting place state or province; null when none.', example: 'IL', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'latitude', type: ['number', 'null'], description: 'Latitude of the park; null when it has no geocoded location.', example: 39.7817, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'longitude', type: ['number', 'null'], description: 'Longitude of the park; null when it has no geocoded location.', example: -89.6501, x: ['ork-visibility' => 'public']),
    ]
)]
final class ParkMapLocation
{
}
