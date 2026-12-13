<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20 explorer result (P2-24): dynamic columns, rows of string cells. Attributes only. */
#[OA\Schema(
    schema: 'ExplorerResult',
    description: 'One explorer run: the columns asked for and one row per match, each cell a string (or null) typed by its column.',
    required: ['columns', 'rows', 'total', 'scope_total', 'truncated', 'next_offset', 'elapsed_ms'],
    properties: [
        new OA\Property(property: 'columns', type: 'array', description: 'The columns of every row, in cell order.', items: new OA\Items(ref: '#/components/schemas/ExplorerResultColumn'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rows', type: 'array', description: 'The matches, one per player (population) or per award grant (awards), in report order.', items: new OA\Items(ref: '#/components/schemas/ExplorerResultRow'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total', type: ['integer', 'null'], description: 'Every match, not only the rows returned. Null on an award query that did not ask for it (`with_total`).', example: 812, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'scope_total', type: ['integer', 'null'], description: 'Population only: every player in the kingdom or park, ignoring the filter (for "% of scope"). Null for awards.', example: 2140, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'truncated', type: 'boolean', description: 'Population: true when there were more than 5000 matches and only the first 5000 are returned. Awards: true when more rows follow this page (`next_offset`).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'next_offset', type: ['integer', 'null'], description: 'Awards: the `offset` of the next page, null when this is the last. Always null for population.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'elapsed_ms', type: 'integer', description: 'Time the query took on the server, in milliseconds.', example: 84, x: ['ork-visibility' => 'public']),
    ]
)]
final class ExplorerResult
{
}
