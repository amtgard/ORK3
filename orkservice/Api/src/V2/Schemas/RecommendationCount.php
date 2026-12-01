<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The kingdom recommendations badge count (R-15). Attributes only. */
#[OA\Schema(
    schema: 'RecommendationCount',
    description: 'How many live recommendations of a kingdom the caller may see.',
    required: ['kingdom_id', 'count', 'mine_only'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom counted (its counted principalities included).', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'count', type: 'integer', description: 'Number of live recommendations counted.', example: 57, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'mine_only', type: 'boolean', description: 'True when only the caller\'s own recommendations were counted (the kingdom keeps its recommendations private and the caller is not one of its officers).', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class RecommendationCount
{
}
