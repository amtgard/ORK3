<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/units. Attributes only. */
#[OA\Schema(
    schema: 'UnitInput',
    description: 'A new unit: a household or a company. The signed-in player becomes its manager and first member.',
    required: ['name', 'type'],
    additionalProperties: false,
    example: ['name' => 'The Silver Hand', 'type' => 'company', 'description' => 'A company of the Rising Winds.', 'history' => 'Founded in the spring of 2012.', 'url' => 'https://example.org/silver-hand'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Unit name.', minLength: 1, maxLength: 100, pattern: '[^ \t\r\n]', example: 'The Silver Hand'),
        new OA\Property(property: 'type', type: 'string', enum: ['household', 'company'], description: 'Kind of unit. A player belongs to at most one company, so creating a company is refused (409) while the signed-in player already belongs to an active one.', example: 'company'),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Description, Markdown text.', maxLength: 20000, example: 'A company of the Rising Winds.'),
        new OA\Property(property: 'history', type: ['string', 'null'], description: 'History, Markdown text.', maxLength: 20000),
        new OA\Property(property: 'url', type: ['string', 'null'], format: 'uri', description: 'The unit\'s own web page, http or https.', maxLength: 255, pattern: '^https?://', example: 'https://example.org/silver-hand'),
    ]
)]
final class UnitInput
{
}
