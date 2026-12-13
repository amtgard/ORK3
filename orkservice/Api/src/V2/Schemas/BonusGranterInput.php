<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/kingdoms/{kingdom_id}/bonus-credit-granters (W-22.2). Attributes only. The appointing officer is the
 * caller, never an input.
 */
#[OA\Schema(
    schema: 'BonusGranterInput',
    description: 'The player to name as a granter, for every credit of the kingdom or for one category.',
    required: ['player_id'],
    additionalProperties: false,
    example: ['player_id' => 4021, 'bonus_credit_category_id' => 41],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player to name. Any player but the caller; a Legend is refused.', example: 4021),
        new OA\Property(property: 'bonus_credit_category_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Limit the granter to this category: one of the kingdom\'s own, or an Amtgard-wide one it has adopted. Leave it out for every credit of the kingdom (which replaces the player\'s per-category rows).', example: 41),
    ]
)]
final class BonusGranterInput
{
}
