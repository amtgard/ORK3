<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BonusGranter',
    description: 'A bonus credit granter of a kingdom: a player who may hand out its credits without holding a kingdom authorization (GET /v2/kingdoms/{kingdom_id}/bonus-credit-granters). Only a caller who may appoint granters sees the list.',
    required: [],
    properties: [
        new OA\Property(property: 'granter_id', type: 'integer', format: 'int64', description: 'Granter row id.', example: 9, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The granter.', example: 4021, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'Persona of the granter.', example: 'Sir Alaric', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of the granter\'s home park.', example: 'Mists of Avalon', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'all_credits', type: 'boolean', description: 'True when the row covers every credit of the kingdom.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'bonus_credit_category_id', type: ['integer', 'null'], format: 'int64', description: 'The one category the row covers; null when it covers every credit.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'category_name', type: ['string', 'null'], description: 'Name of that category; null when the row covers every credit.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'category_archived', type: 'boolean', description: 'True when the row\'s category is archived (the row is dormant until it is restored).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'added_by', type: ['integer', 'null'], format: 'int64', description: 'Player id of whoever appointed them.', example: 4000, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'added_by_persona', type: ['string', 'null'], description: 'Persona of whoever appointed them.', example: 'King Aurelian', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'added_at', type: ['string', 'null'], format: 'local-date-time', description: 'When they were appointed.', example: '2026-11-01T09:00:00', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class BonusGranter
{
}
