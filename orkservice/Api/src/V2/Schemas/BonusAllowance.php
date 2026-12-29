<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BonusAllowance',
    description: 'How much of a bonus credit category a player may still be granted (GET /v2/bonus-credit-categories/{bonus_credit_category_id}/allowance).',
    required: [],
    properties: [
        new OA\Property(property: 'allowance', type: 'number', description: 'Credits one player may hold for the category (its default credits).', example: 1.0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'held', type: 'number', description: 'Live credits the player already holds for it.', example: 0.5, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'remaining', type: ['number', 'null'], description: 'Credits still grantable; null when the category is repeatable (no cap).', example: 0.5, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'repeatable', type: 'boolean', description: 'True when the category has no per-player cap.', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class BonusAllowance
{
}
