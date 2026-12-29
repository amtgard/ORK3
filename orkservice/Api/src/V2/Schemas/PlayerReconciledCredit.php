<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One class's reconciled credits after PUT /v2/players/{player_id}/classes/reconciled-credits. Public, as
 * `PlayerClass.reconciled_credits` on `GET /players/{player_id}/classes`.
 */
#[OA\Schema(
    schema: 'PlayerReconciledCredit',
    description: 'Credits an officer reconciled for one class.',
    required: ['class_id', 'reconciled_credits'],
    properties: [
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', description: 'Class id.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'reconciled_credits', type: 'integer', description: 'Credits reconciled for the class.', example: 12, x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerReconciledCredit
{
}
