<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/kingdoms/{kingdom_id}/awards. Attributes only. */
#[OA\Schema(
    schema: 'KingdomAwardInput',
    description: 'A new award the kingdom offers under its own name.',
    required: ['name', 'award_id'],
    additionalProperties: false,
    example: ['name' => 'Order of the Test', 'award_id' => 12, 'reign_limit' => 3, 'month_limit' => 1, 'is_title' => false, 'title_class' => 0],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100, description: 'The kingdom\'s own name for the award; unique within the kingdom.', example: 'Order of the Test'),
        new OA\Property(property: 'award_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The award definition this is a version of.', example: 12),
        new OA\Property(property: 'reign_limit', type: 'integer', minimum: 0, maximum: 127, default: 0, description: 'How many times one player may receive it in a reign; 0 for no limit.', example: 3),
        new OA\Property(property: 'month_limit', type: 'integer', minimum: 0, maximum: 127, default: 0, description: 'How many times one player may receive it in a month; 0 for no limit.', example: 1),
        new OA\Property(property: 'is_title', type: 'boolean', default: false, description: 'True when the award is a title.', example: false),
        new OA\Property(property: 'title_class', type: 'integer', minimum: 0, maximum: 1000, default: 0, description: 'Rank among titles; a higher class outranks a lower one.', example: 0),
    ]
)]
final class KingdomAwardInput
{
}
