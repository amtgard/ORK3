<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/bonus-credits/{bonus_credit_id} (W-22.3). Attributes only. Only the class and the amount change; the
 * date, note, category, player and revocation are not properties here (a credit for something else is a new grant,
 * and revoking is DELETE).
 */
#[OA\Schema(
    schema: 'BonusCreditPatchInput',
    description: 'The class or amount of a live bonus credit. An absent property is unchanged.',
    additionalProperties: false,
    example: ['class_id' => 8, 'credits' => 0.5],
    properties: [
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'An active class the credit counts toward instead.', example: 8),
        new OA\Property(property: 'credits', type: 'number', minimum: 0.25, maximum: 10, description: 'The new amount, in quarter steps, within the allowance with this credit\'s own amount not counted.', example: 0.5),
    ]
)]
final class BonusCreditPatchInput
{
}
