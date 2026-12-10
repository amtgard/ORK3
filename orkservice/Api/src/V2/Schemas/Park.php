<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One park (GET /v2/parks/{park_id}). Every property is public: the park page shows them to a logged-out visitor. Attributes only. */
#[OA\Schema(
    schema: 'Park',
    description: 'A park: where it meets and how to find it. The meeting place data is shown to everyone on the park page.',
    required: ['park_id', 'name', 'abbreviation', 'kingdom_id', 'kingdom_name', 'active', 'park_title', 'heraldry_url', 'website_url', 'address', 'city', 'province', 'postal_code', 'map_url', 'latitude', 'longitude', 'directions', 'description'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'abbreviation', type: ['string', 'null'], description: 'Park abbreviation; null when none is set.', example: 'DS', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom the park belongs to; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the park is retired.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_title', type: ['string', 'null'], description: 'Park rank title (Outpost, Shire, Barony, Duchy, Grand Duchy); null when none.', example: 'Shire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'heraldry_url', type: ['string', 'null'], description: 'URL of the park heraldry image; null when the park has none.', example: 'https://ork.amtgard.com/assets/heraldry/park/00007.jpg', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'website_url', type: ['string', 'null'], description: 'The park\'s own website; null when none.', example: 'https://dragonspire.example.org', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'address', type: ['string', 'null'], description: 'Meeting place street address; null when none.', example: '12 Oak Street', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'city', type: ['string', 'null'], description: 'Meeting place city; null when none.', example: 'Springfield', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'Meeting place state or province; null when none.', example: 'IL', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'postal_code', type: ['string', 'null'], description: 'Meeting place postal code; null when none.', example: '62701', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'map_url', type: ['string', 'null'], description: 'Link to a map of the meeting place; null when none.', example: 'https://maps.example.org/dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'latitude', type: ['number', 'null'], description: 'Latitude of the meeting place; null when the park has no geocoded location.', example: 39.7817, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'longitude', type: ['number', 'null'], description: 'Longitude of the meeting place; null when the park has no geocoded location.', example: -89.6501, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'directions', type: ['string', 'null'], description: 'Directions to the meeting place, as plain text; null when none.', example: 'Enter by the north gate.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'About the park, as plain text; null when none.', example: 'A friendly chapter that meets weekly.', x: ['ork-visibility' => 'public']),
    ]
)]
final class Park
{
}
