<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/players/{player_id}/merges: the player merged into the path player. Attributes only. */
#[OA\Schema(
    schema: 'PlayerMergeInput',
    description: 'The duplicate player record to merge into this one.',
    required: ['from_player_id'],
    additionalProperties: false,
    example: ['from_player_id' => 48213],
    properties: [
        new OA\Property(property: 'from_player_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player whose records move to the path player; that record is then deleted.'),
    ]
)]
final class PlayerMergeInput
{
}
