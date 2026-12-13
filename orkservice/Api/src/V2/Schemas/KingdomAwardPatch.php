<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PATCH /v2/kingdoms/{kingdom_id}/awards/{kingdom_award_id}. Attributes only. PATCH merge semantics (standard 2.6). */
#[OA\Schema(
    schema: 'KingdomAwardPatch',
    description: 'Changes to a kingdom award; absent properties are left unchanged. The award definition cannot be changed.',
    additionalProperties: false,
    example: ['reign_limit' => 2],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100, description: 'The kingdom\'s own name for the award; unique within the kingdom.', example: 'Order of the Test'),
        new OA\Property(property: 'reign_limit', type: 'integer', minimum: 0, maximum: 127, description: 'How many times one player may receive it in a reign; 0 for no limit.', example: 2),
        new OA\Property(property: 'month_limit', type: 'integer', minimum: 0, maximum: 127, description: 'How many times one player may receive it in a month; 0 for no limit.', example: 1),
        new OA\Property(property: 'is_title', type: 'boolean', description: 'True when the award is a title.', example: false),
        new OA\Property(property: 'title_class', type: 'integer', minimum: 0, maximum: 1000, description: 'Rank among titles; a higher class outranks a lower one.', example: 0),
    ]
)]
final class KingdomAwardPatch
{
}
