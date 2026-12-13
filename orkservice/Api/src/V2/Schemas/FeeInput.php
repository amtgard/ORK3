<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One admission fee in the `fees` list of an occurrence write. Attributes only. */
#[OA\Schema(
    schema: 'FeeInput',
    description: 'One admission type and its cost.',
    required: ['admission_type', 'cost'],
    additionalProperties: false,
    example: ['admission_type' => 'Weekend, adult', 'cost' => 25],
    properties: [
        new OA\Property(property: 'admission_type', type: 'string', description: 'Admission type, 1 to 100 characters.', minLength: 1, maxLength: 100),
        new OA\Property(property: 'cost', type: 'number', description: 'Cost, 0 to 999999.99 (currency is not recorded); stored to two decimals.', minimum: 0, maximum: 999999.99),
    ]
)]
final class FeeInput
{
}
