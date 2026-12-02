<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/parks/{park_id}. Attributes only. PATCH merge semantics (standard 2.6): no `required` list; an
 * absent property is left unchanged, `null` clears a nullable property, any other value replaces it. `name`,
 * `abbreviation` and `park_title_id` need authority over the park's kingdom; the others need park authority.
 */
#[OA\Schema(
    schema: 'ParkPatch',
    description: 'Changes to a park; absent properties are left unchanged. Name, abbreviation and title are kingdom-officer fields.',
    additionalProperties: false,
    example: ['website_url' => 'https://dragonspire.example.org', 'directions' => 'Enter by the north gate.'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Park name. Kingdom officers only. It must not be used by another park.', minLength: 1, maxLength: 96, pattern: '[^ \t\r\n]', example: 'Dragonspire'),
        new OA\Property(property: 'abbreviation', type: 'string', description: 'Park abbreviation: 1 to 3 letters or digits, stored in capitals. Kingdom officers only. It must be unused in the kingdom.', pattern: '^[A-Za-z0-9]{1,3}$', minLength: 1, maxLength: 3, example: 'DS'),
        new OA\Property(property: 'park_title_id', type: 'integer', format: 'int64', description: 'The park title, from the park\'s kingdom. Kingdom officers only.', minimum: 1, maximum: 4294967295, example: 41),
        new OA\Property(property: 'website_url', type: ['string', 'null'], format: 'uri', description: 'The park\'s own website, or null to clear it.', maxLength: 255),
        new OA\Property(property: 'address', type: ['string', 'null'], description: 'Meeting place street address, or null to clear it. A changed address is looked up on the map, which sets the coordinates.', maxLength: 255, example: '12 Oak Street'),
        new OA\Property(property: 'city', type: ['string', 'null'], description: 'Meeting place city, or null to clear it.', maxLength: 50, example: 'Springfield'),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'Meeting place state or province, or null to clear it.', maxLength: 35, example: 'IL'),
        new OA\Property(property: 'postal_code', type: ['string', 'null'], description: 'Meeting place postal code, or null to clear it.', maxLength: 10, example: '62701'),
        new OA\Property(property: 'map_url', type: ['string', 'null'], format: 'uri', description: 'Link to a map of the meeting place, or null to clear it.', maxLength: 2000, example: 'https://maps.example.org/dragonspire'),
        new OA\Property(property: 'directions', type: ['string', 'null'], description: 'Directions to the meeting place as plain text, or null to clear them.', maxLength: 10000),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'About the park as plain text, or null to clear it.', maxLength: 10000, example: 'A friendly chapter that meets weekly.'),
    ]
)]
final class ParkPatch
{
}
