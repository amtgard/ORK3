<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/players/{player_id}/bonus-credits (W-22.3). Attributes only. The player is the path's; the giver is
 * the caller. `scope_type` and `scope_id` name the page the grant is made from (both or neither, M-7), as the website's
 * modal sends `ScopeType`/`ScopeId`.
 */
#[OA\Schema(
    schema: 'BonusCreditGrantInput',
    description: 'One bonus credit to grant: the category, the class it counts toward, how much, the day it counts for and a note.',
    required: ['bonus_credit_category_id', 'class_id'],
    additionalProperties: false,
    example: ['bonus_credit_category_id' => 41, 'class_id' => 5, 'credits' => 1, 'date' => '2026-11-28', 'note' => 'Taught the novice class.', 'scope_type' => 'park', 'scope_id' => 210],
    properties: [
        new OA\Property(property: 'bonus_credit_category_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The category it is granted for. It must be live and offered at the page the grant is made from.', example: 41),
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'An active class the credit counts toward.', example: 5),
        new OA\Property(property: 'credits', type: 'number', minimum: 0.25, maximum: 10, description: 'How much, in quarter steps. At most what the player has left of a once-only category\'s allowance, or the category\'s amount for a repeatable one. Leave it out for all that is left.', example: 1),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'The day the credit counts for: not in the future (the ORK\'s local date) and not before 1983. Default today.', example: '2026-11-28'),
        new OA\Property(property: 'note', type: 'string', maxLength: 200, description: 'A note for the record.', example: 'Taught the novice class.'),
        new OA\Property(property: 'scope_type', type: 'string', enum: ['park', 'kingdom'], description: 'The page the grant is made from. Send with `scope_id`; leave both out to grant from the player\'s home park.', example: 'park'),
        new OA\Property(property: 'scope_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'That park or kingdom. Send with `scope_type`.', example: 210),
    ]
)]
final class BonusCreditGrantInput
{
}
