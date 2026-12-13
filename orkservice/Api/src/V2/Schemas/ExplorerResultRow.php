<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20 explorer result row (P2-16: per person; P2-24: string cells). Attributes only. */
#[OA\Schema(
    schema: 'ExplorerResultRow',
    description: 'One match: the player (and, for awards, the grant) and one cell per column.',
    required: ['player_id', 'player_award_id', 'cells'],
    properties: [
        new OA\Property(property: 'player_id', type: ['integer', 'null'], format: 'int64', description: 'The player the row is about. Awards: the recipient (or the player a stripped award was taken from), given only when the `recipient` column is asked for; null otherwise.', example: 4182, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_award_id', type: ['integer', 'null'], format: 'int64', description: 'Awards only: the grant (a row of the player\'s awards). Null for population.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cells', type: 'array', description: 'One cell per column, in column order; null when the player has no value.', items: new OA\Items(type: ['string', 'null']), example: ['Sir Brannoc', 'Felfrost', '2026-11-22', '143'], x: ['ork-visibility' => 'public']),
    ]
)]
final class ExplorerResultRow
{
}
