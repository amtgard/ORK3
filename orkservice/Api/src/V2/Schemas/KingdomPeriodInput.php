<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** An averaging or dues window inside PATCH /v2/kingdoms/{kingdom_id}/configuration. Attributes only. */
#[OA\Schema(
    schema: 'KingdomPeriodInput',
    description: 'A window of `period` weeks or months.',
    required: ['type', 'period'],
    additionalProperties: false,
    example: ['type' => 'month', 'period' => 6],
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['month', 'week'], description: 'Unit of the window.', example: 'month'),
        new OA\Property(property: 'period', type: 'integer', minimum: 1, maximum: 52, description: 'Length of the window in that unit.', example: 6),
    ]
)]
final class KingdomPeriodInput
{
}
