<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The outcome of a bonus credit grant or change (W-22.3): the credit as the player's list shows it, and what the player
 * has left of the category's allowance (what the website's modal reads back). Attributes only. Every property is
 * `authenticated`: only a caller who may grant or change the credit gets here.
 */
#[OA\Schema(
    schema: 'BonusCreditChange',
    description: 'A bonus credit after a grant or a change, and the allowance left.',
    properties: [
        new OA\Property(property: 'bonus_credit_id', type: 'integer', format: 'int64', description: 'The credit id.', example: 88, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'changed', type: 'boolean', description: 'False when a change asked for nothing new (the credit is as it was).', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'remaining', type: ['number', 'null'], description: 'What the player may still receive for a once-only category; null for a repeatable one.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'credit', ref: '#/components/schemas/BonusCredit', description: 'The credit as `GET /players/{player_id}/bonus-credits` lists it.', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class BonusCreditChange
{
}
