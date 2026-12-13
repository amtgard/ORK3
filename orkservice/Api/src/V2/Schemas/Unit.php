<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One unit (GET /v2/units/{unit_id}). Attributes only. Everything is public: the unit page shows it to a
 * logged-out visitor (name, type, description, history, link, heraldry). Authorization rows, the roster and
 * the manager list are separate operations.
 */
#[OA\Schema(
    schema: 'Unit',
    description: 'A unit (company, household or event unit) with its public profile.',
    required: ['unit_id', 'name', 'type', 'active', 'description', 'history', 'url', 'heraldry_url'],
    properties: [
        new OA\Property(property: 'unit_id', type: 'integer', format: 'int64', description: 'Unit id.', example: 21, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Unit name.', example: 'The Silver Hand', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'type', type: ['string', 'null'], enum: ['company', 'household', 'event'], description: 'Kind of unit; null when the stored type is empty.', example: 'company', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the unit is retired.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Description, Markdown text; null when empty.', example: 'A company of the Rising Winds.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'history', type: ['string', 'null'], description: 'History, Markdown text; null when empty.', example: 'Founded in the spring of 2012.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'url', type: ['string', 'null'], description: 'The unit\'s own web page; null when none.', example: 'https://example.org/silver-hand', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'heraldry_url', type: ['string', 'null'], description: 'Absolute URL of the unit\'s heraldry image; null when none was uploaded.', example: 'https://ork.amtgard.com/assets/heraldry/unit/00021.png?v=1700000000', x: ['ork-visibility' => 'public']),
    ]
)]
final class Unit
{
}
