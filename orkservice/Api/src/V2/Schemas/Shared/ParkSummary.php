<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas\Shared;

use OpenApi\Attributes as OA;

/** Shared schema (R-00.1, P2-15): read-only for every later task. Attributes only. */
#[OA\Schema(
    schema: 'ParkSummary',
    description: 'A park as another item embeds or lists it.',
    required: ['park_id', 'name', 'abbreviation', 'kingdom_id', 'kingdom_name', 'active'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'abbreviation', type: ['string', 'null'], description: 'Park abbreviation; null when none is set.', example: 'DS', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom the park belongs to; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the park is retired (inactive).', example: true, x: ['ork-visibility' => 'public']),
    ]
)]
final class ParkSummary
{
}
