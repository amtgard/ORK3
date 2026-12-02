<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/kingdoms/{kingdom_id}/parent. Attributes only. */
#[OA\Schema(
    schema: 'KingdomParentInput',
    description: 'The kingdom\'s parent. `null` makes it an independent kingdom.',
    required: ['parent_kingdom_id'],
    additionalProperties: false,
    example: ['parent_kingdom_id' => 12],
    properties: [
        new OA\Property(property: 'parent_kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Id of the new parent kingdom, or null for none. The parent must exist, must not itself be a principality and must not be this kingdom or one of its descendants.', minimum: 1, maximum: 4294967295, example: 12),
    ]
)]
final class KingdomParentInput
{
}
