<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A park with sign-ins in the last 24 hours, with counts for three windows. Attributes only (R-07). All properties are public: the website shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'LiveStatsPark',
    description: 'A park with sign-ins in the last 24 hours, with counts for three windows.',
    required: ['park_id', 'name', 'kingdom_name', 'city', 'province', 'title', 'tier', 'lat', 'lng', 'day', 'h3', 'm30', 'weather'],
    properties: [

        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'city', type: ['string', 'null'], description: 'City; null when none.', example: 'Minneapolis', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'State or province; null when none.', example: 'MN', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'title', type: ['string', 'null'], description: 'Park title (Barony, Shire and so on); null when none.', example: 'Barony', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'tier', type: 'integer', description: 'Class of the park title, for ordering.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lat', type: ['number', 'null'], description: 'Latitude; null when unknown.', example: 44.97, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lng', type: ['number', 'null'], description: 'Longitude; null when unknown.', example: -93.26, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'day', type: 'integer', description: 'Sign-ins in the last 24 hours.', example: 23, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'h3', type: 'integer', description: 'Sign-ins in the last 3 hours.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'm30', type: 'integer', description: 'Sign-ins in the last 30 minutes.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'weather', description: 'Current weather; null when the cache has none for the park.', oneOf: [new OA\Schema(ref: '#/components/schemas/LiveParkWeather'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'public']),
    ]
)]
final class LiveStatsPark
{
}
