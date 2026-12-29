<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/units/{unit_id}. Attributes only. PATCH merge semantics (standard 2.6): an absent property is left
 * unchanged, `null` clears a nullable property, any other value replaces it. The type has its own route
 * (`PUT /units/{unit_id}/type`), retirement has its own (`PUT /units/{unit_id}/retirement`) and the heraldry is a
 * separate upload, so none of them is a property here.
 */
#[OA\Schema(
    schema: 'UnitPatch',
    description: 'Changes to a unit; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['description' => 'A company of the Rising Winds.', 'url' => 'https://example.org/silver-hand', 'history' => null],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Unit name.', minLength: 1, maxLength: 100, pattern: '[^ \t\r\n]', example: 'The Silver Hand'),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Description, Markdown text, or null to clear it.', maxLength: 20000),
        new OA\Property(property: 'history', type: ['string', 'null'], description: 'History, Markdown text, or null to clear it.', maxLength: 20000),
        new OA\Property(property: 'url', type: ['string', 'null'], format: 'uri', description: 'The unit\'s own web page, http or https, or null to clear it.', maxLength: 255, pattern: '^https?://', example: 'https://example.org/silver-hand'),
    ]
)]
final class UnitPatch
{
}
