<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One cell of the ladder award grid (a RosterLadderGridRow's `ranks`). Attributes only. */
#[OA\Schema(
    schema: 'RosterLadderGridRank',
    description: 'A player\'s standing in one ladder award column.',
    required: ['column', 'rank', 'is_master', 'last_date'],
    properties: [
        new OA\Property(property: 'column', type: 'string', description: 'Key of the column in `meta.columns`.', example: '25', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: ['integer', 'null'], description: 'Highest rank held (or the number of grants for a ladder tracked by repeats); null when unranked.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_master', type: 'boolean', description: 'True when the player also holds the matching masterhood.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_date', type: ['string', 'null'], format: 'date', description: 'Date of the latest grant in the column; null when unknown.', example: '2025-09-13', x: ['ork-visibility' => 'public']),
    ]
)]
final class RosterLadderGridRank
{
}
