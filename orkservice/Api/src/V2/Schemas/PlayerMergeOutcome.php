<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Outcome of POST /v2/players/{player_id}/merges. */
#[OA\Schema(
    schema: 'PlayerMergeOutcome',
    description: 'Which record survived a merge and which was merged into it and deleted.',
    required: ['player_id', 'merged_player_id'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The surviving player, which now holds both records\' history.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'merged_player_id', type: 'integer', format: 'int64', description: 'The player that was merged in; this id no longer exists.', example: 48213, x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerMergeOutcome
{
}
