<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The outcome of POST /v2/parks/{park_id}/merges. Admin-only route: every property is returned to its caller. Attributes only. */
#[OA\Schema(
    schema: 'ParkMerge',
    description: 'The outcome of merging one park into another.',
    required: ['from_park_id', 'into_park_id', 'into_kingdom_id', 'players_moved'],
    properties: [
        new OA\Property(property: 'from_park_id', type: 'integer', format: 'int64', description: 'The park that was merged away; it stays, with no players, officers or grants.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'into_park_id', type: 'integer', format: 'int64', description: 'The park that took over its players.', example: 8, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'into_kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom of the destination park, which the moved players now belong to.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'players_moved', type: 'integer', description: 'How many players had the merged park as their home park when the merge began.', example: 42, x: ['ork-visibility' => 'public']),
    ]
)]
final class ParkMerge
{
}
