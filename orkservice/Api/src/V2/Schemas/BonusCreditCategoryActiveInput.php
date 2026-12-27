<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/bonus-credit-categories/{bonus_credit_category_id}/active. Attributes only. */
#[OA\Schema(
    schema: 'BonusCreditCategoryActiveInput',
    description: 'Whether the category is offered.',
    required: ['active'],
    additionalProperties: false,
    example: ['active' => false],
    properties: [
        new OA\Property(property: 'active', type: 'boolean', description: 'False archives the category; true restores an archived one.'),
    ]
)]
final class BonusCreditCategoryActiveInput
{
}
