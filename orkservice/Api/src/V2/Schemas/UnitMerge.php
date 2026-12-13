<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The outcome of POST /v2/units/{unit_id}/merges. Attributes only. */
#[OA\Schema(
    schema: 'UnitMerge',
    description: 'The outcome of merging one unit into another.',
    required: ['from_unit_id', 'into_unit_id', 'members_moved'],
    properties: [
        new OA\Property(property: 'from_unit_id', type: 'integer', format: 'int64', description: 'The unit that was merged away; it no longer exists.', example: 21, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'into_unit_id', type: 'integer', format: 'int64', description: 'The unit that took over its roster, grants, awards, events and participants.', example: 22, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'members_moved', type: 'integer', description: 'How many active members the merged unit had when the merge began.', example: 6, x: ['ork-visibility' => 'public']),
    ]
)]
final class UnitMerge
{
}
