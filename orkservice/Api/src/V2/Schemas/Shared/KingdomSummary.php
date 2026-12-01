<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas\Shared;

use OpenApi\Attributes as OA;

/** Shared schema (R-00.1, P2-15): read-only for every later task. Attributes only. */
#[OA\Schema(
    schema: 'KingdomSummary',
    description: 'A kingdom or principality as another item embeds or lists it.',
    required: ['kingdom_id', 'name', 'abbreviation', 'parent_kingdom_id', 'active'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Kingdom id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Kingdom name.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'abbreviation', type: ['string', 'null'], description: 'Kingdom abbreviation; null when none is set.', example: 'RW', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'parent_kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Parent kingdom id for a principality; null for a kingdom.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the kingdom is retired (inactive).', example: true, x: ['ork-visibility' => 'public']),
    ]
)]
final class KingdomSummary
{
}
