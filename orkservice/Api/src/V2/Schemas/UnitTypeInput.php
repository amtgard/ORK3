<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/units/{unit_id}/type. Attributes only. */
#[OA\Schema(
    schema: 'UnitTypeInput',
    description: 'The kind a company or household becomes.',
    required: ['type'],
    additionalProperties: false,
    example: ['type' => 'household'],
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['household', 'company'], description: 'The unit\'s kind.', example: 'household'),
    ]
)]
final class UnitTypeInput
{
}
