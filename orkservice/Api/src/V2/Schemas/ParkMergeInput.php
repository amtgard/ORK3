<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/parks/{park_id}/merges. Attributes only. */
#[OA\Schema(
    schema: 'ParkMergeInput',
    description: 'The park that takes over the players of the park in the path.',
    required: ['into_park_id'],
    additionalProperties: false,
    example: ['into_park_id' => 8],
    properties: [
        new OA\Property(property: 'into_park_id', type: 'integer', format: 'int64', description: 'The destination park. It must exist and differ from the park in the path.', minimum: 1, maximum: 4294967295),
    ]
)]
final class ParkMergeInput
{
}
