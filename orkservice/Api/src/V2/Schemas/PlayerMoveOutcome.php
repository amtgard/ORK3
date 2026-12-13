<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Outcome of POST /v2/players/{player_id}/moves, read back. Home park and kingdom are public (as on the profile);
 * the waiver flag keeps its profile tier (`player.self_or_officer`).
 */
#[OA\Schema(
    schema: 'PlayerMoveOutcome',
    description: 'The player\'s new home after a move.',
    required: ['player_id', 'park_id', 'kingdom_id'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player who moved.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'The new home park.', example: 401, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The new home kingdom (the park\'s).', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'waivered', type: 'boolean', description: 'The waiver flag, which a move always clears (website behaviour). Self, officer or admin only.', example: false, x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerMoveOutcome
{
}
