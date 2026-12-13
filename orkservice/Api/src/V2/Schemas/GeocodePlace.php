<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One geocoded place (W-23, GET /v2/geocode). Attributes only. Signed-in callers only, so every property is authenticated. */
#[OA\Schema(
    schema: 'GeocodePlace',
    description: 'The place an address resolves to: the geocoder\'s best match, with its coordinates and the parts of the address the ORK stores for a park.',
    properties: [
        new OA\Property(property: 'address', type: ['string', 'null'], description: 'The address as the geocoder formats it; null when it gives none.', example: '1600 Pennsylvania Avenue NW, Washington, DC 20500, USA', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'latitude', type: 'number', description: 'Latitude in degrees.', example: 38.8976763, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'longitude', type: 'number', description: 'Longitude in degrees.', example: -77.0365298, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'location_type', type: ['string', 'null'], description: 'How exact the match is, in the geocoder\'s words, lower case: `rooftop` (an exact address), `range_interpolated`, `geometric_center` or `approximate` (a town or region). Clients must tolerate other values. Null when it gives none.', example: 'rooftop', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'city', type: ['string', 'null'], description: 'City or town; null when the match has none.', example: 'Washington', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'State or province; null when the match has none.', example: 'District of Columbia', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'postal_code', type: ['string', 'null'], description: 'Postal code; null when the match has none.', example: '20500', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class GeocodePlace
{
}
