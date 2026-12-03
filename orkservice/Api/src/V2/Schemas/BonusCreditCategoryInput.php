<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/bonus-credit-categories (W-22.1). Attributes only. The source of a category (`source_type`,
 * `source_id`) is never an input (P3-12): only the system makes a survey's category, so a category made here is always
 * `manual`. The author is the caller.
 */
#[OA\Schema(
    schema: 'BonusCreditCategoryInput',
    description: 'A new bonus credit category: who defines it, its name, what it is worth and whether a player may have it more than once.',
    required: ['scope_type', 'name'],
    additionalProperties: false,
    example: ['scope_type' => 'kingdom', 'scope_id' => 12, 'name' => 'Ran a novice class', 'description' => 'For teaching a class at a park day.', 'default_credits' => 1, 'repeatable' => true],
    properties: [
        new OA\Property(property: 'scope_type', type: 'string', enum: ['kingdom', 'ork'], description: 'Who defines it: a kingdom (or principality), or `ork` for an Amtgard-wide category (ORK admins only).', example: 'kingdom'),
        new OA\Property(property: 'scope_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The defining kingdom. Required for `kingdom`; not sent for `ork`.', example: 12),
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100, description: 'The name, unique within the scope among live and archived categories (runs of spaces become one). The name of an archived category brings that category back instead.', example: 'Ran a novice class'),
        new OA\Property(property: 'description', type: 'string', maxLength: 500, description: 'What the credit is for.', example: 'For teaching a class at a park day.'),
        new OA\Property(property: 'default_credits', type: 'number', minimum: 0.25, maximum: 10, description: 'What one player may receive for it, in quarter steps (0.25 to 10). Default 1. For a repeatable category it is the most one grant may be.', example: 1),
        new OA\Property(property: 'repeatable', type: 'boolean', description: 'True when a player may receive it again and again; otherwise their live total is capped at `default_credits`. Default false.', example: true),
    ]
)]
final class BonusCreditCategoryInput
{
}
