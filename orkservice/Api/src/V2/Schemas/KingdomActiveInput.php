<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/kingdoms/{kingdom_id}/active. Attributes only. */
#[OA\Schema(
    schema: 'KingdomActiveInput',
    description: 'Whether the kingdom is active.',
    required: ['active'],
    additionalProperties: false,
    example: ['active' => false],
    properties: [
        new OA\Property(property: 'active', type: 'boolean', description: 'False retires the kingdom, true restores it.', example: false),
    ]
)]
final class KingdomActiveInput
{
}
