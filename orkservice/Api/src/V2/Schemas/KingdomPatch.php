<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/kingdoms/{kingdom_id}. Attributes only. PATCH merge semantics (standard 2.6): no `required`
 * list; an absent property is left unchanged, `null` clears a nullable one. Heraldry and configuration are separate operations.
 */
#[OA\Schema(
    schema: 'KingdomPatch',
    description: 'Changes to a kingdom\'s identity and descriptive fields; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['description' => 'A kingdom of test fixtures.', 'url' => 'https://example.org/kingdom'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Kingdom name; unique among kingdoms.', minLength: 1, maxLength: 100, example: 'Kingdom of the Test Marches'),
        new OA\Property(property: 'abbreviation', type: 'string', description: 'One to three letters or digits, unique among kingdoms; stored upper-case.', pattern: '^[A-Za-z0-9]{1,3}$', example: 'TM'),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Free-text description; null clears it.', maxLength: 10000, example: 'A kingdom of test fixtures.'),
        new OA\Property(property: 'url', type: ['string', 'null'], format: 'uri', description: 'The kingdom\'s own website; null clears it.', maxLength: 512, example: 'https://example.org/kingdom'),
    ]
)]
final class KingdomPatch
{
}
