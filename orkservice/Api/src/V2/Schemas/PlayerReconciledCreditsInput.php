<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/players/{player_id}/classes/reconciled-credits. Attributes only. */
#[OA\Schema(
    schema: 'PlayerReconciledCreditsInput',
    description: 'Reconciled credits to set, per class. Classes not listed keep their value.',
    required: ['credits'],
    additionalProperties: false,
    example: ['credits' => [['class_id' => 6, 'reconciled_credits' => 12], ['class_id' => 16, 'reconciled_credits' => 0]]],
    properties: [
        new OA\Property(
            property: 'credits',
            type: 'array',
            minItems: 1,
            maxItems: 50,
            description: 'One entry per class; a class id at most once.',
            items: new OA\Items(
                type: 'object',
                required: ['class_id', 'reconciled_credits'],
                additionalProperties: false,
                properties: [
                    new OA\Property(property: 'class_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'An active class from `GET /reference/attendance-classes`.', example: 6),
                    new OA\Property(property: 'reconciled_credits', type: 'integer', minimum: 0, maximum: 9999, description: 'Credits reconciled for the class (whole credits, 0 to 9999).', example: 12),
                ]
            )
        ),
    ]
)]
final class PlayerReconciledCreditsInput
{
}
