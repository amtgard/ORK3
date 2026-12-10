<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SearchHit',
    description: 'One search result: a player (by persona), park, kingdom or unit. `kind` says which; `id` is that thing\'s own id. '
        . '`kingdom_id`, `kingdom_name`, `park_id` and `park_name` describe where it belongs (a player\'s home, a park\'s kingdom) and are null when it has none.',
    required: ['kind', 'id', 'name', 'abbreviation', 'kingdom_id', 'kingdom_name', 'park_id', 'park_name', 'unit_type', 'active'],
    properties: [
        new OA\Property(property: 'kind', type: 'string', enum: ['player', 'park', 'kingdom', 'unit'], description: 'What the hit is.', example: 'player', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'id', type: 'integer', format: 'int64', description: 'Id of the player, park, kingdom or unit, by `kind`.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'A player\'s persona, or the park, kingdom or unit name.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'abbreviation', type: ['string', 'null'], description: 'Park or kingdom abbreviation; null for a player or unit.', example: 'DS', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom the hit belongs to; null for a kingdom, or when there is none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park of a player; null for every other kind, or when there is none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of that park.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'unit_type', type: ['string', 'null'], enum: ['company', 'household', 'event'], description: 'Kind of unit; null for every other kind.', example: 'company', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False for a retired player, park, kingdom or unit (only listed when `include_inactive` is true).', example: true, x: ['ork-visibility' => 'public']),
    ]
)]
final class SearchHit
{
}
