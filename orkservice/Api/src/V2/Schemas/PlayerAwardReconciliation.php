<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerAwardReconciliation',
    description: 'What the reconciliation page shows for a player (GET /v2/players/{player_id}/awards/reconciliation): historical ladder awards and suggested ranks.',
    required: [],
    properties: [
        new OA\Property(property: 'historical_awards', type: 'array', items: new OA\Items(ref: '#/components/schemas/PlayerAwardReconciliationRow'), description: 'Historical ladder awards that still need reconciling.', example: [], x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'award_type_count', type: 'integer', description: 'Number of distinct ladders among them.', example: 1, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'total_count', type: 'integer', description: 'Number of historical awards.', example: 2, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'has_historical_ladder', type: 'boolean', description: 'True when there is at least one.', example: true, x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerAwardReconciliation
{
}
