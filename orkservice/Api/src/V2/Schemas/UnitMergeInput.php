<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/units/{unit_id}/merges. Attributes only. */
#[OA\Schema(
    schema: 'UnitMergeInput',
    description: 'The unit that takes over the unit in the path.',
    required: ['into_unit_id'],
    additionalProperties: false,
    example: ['into_unit_id' => 22],
    properties: [
        new OA\Property(property: 'into_unit_id', type: 'integer', format: 'int64', description: 'The destination unit. It must exist, differ from the unit in the path, and the caller must manage it too.', minimum: 1, maximum: 4294967295, example: 22),
    ]
)]
final class UnitMergeInput
{
}
