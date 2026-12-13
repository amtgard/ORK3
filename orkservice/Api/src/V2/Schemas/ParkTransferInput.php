<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/parks/{park_id}/transfers. Attributes only. */
#[OA\Schema(
    schema: 'ParkTransferInput',
    description: 'The kingdom that takes the park over, and optionally its new abbreviation there.',
    required: ['kingdom_id'],
    additionalProperties: false,
    example: ['kingdom_id' => 5, 'abbreviation' => 'DS'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The destination kingdom. It must exist and differ from the park\'s current kingdom.', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'abbreviation', type: 'string', description: 'The park\'s abbreviation in the destination kingdom: 1 to 3 letters or digits. Omit it to keep the current one, which must then be unused there.', pattern: '^[A-Za-z0-9]{1,3}$', minLength: 1, maxLength: 3),
    ]
)]
final class ParkTransferInput
{
}
