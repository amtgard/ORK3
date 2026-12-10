<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerAwardReconciliationRow',
    description: 'A historical ladder award with no giver, with the rank the website suggests (inside PlayerAwardReconciliation).',
    required: [],
    properties: [
        new OA\Property(property: 'player_award_id', type: 'integer', format: 'int64', description: 'Award record id.', example: 9001, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'award_id', type: 'integer', format: 'int64', description: 'Catalogue award id of the ladder.', example: 12, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'name', type: 'string', description: 'Display name.', example: 'Order of the Rose', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'rank', type: ['integer', 'null'], description: 'Rank currently recorded; null when unranked.', example: null, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date of the award; null when unknown.', example: '2015-06-01', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'suggested_rank', type: 'integer', description: 'Rank the reconciliation page suggests for the record.', example: 2, x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerAwardReconciliationRow
{
}
