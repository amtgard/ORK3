<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportParkDistanceMatrix',
    description: 'Straight-line distances in miles between the active, geocoded parks of one kingdom.',
    required: ['kingdom_id', 'parks', 'miles'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'parks', type: 'array', description: 'The parks, by name; the rows and columns of `miles` follow this order.', items: new OA\Items(ref: '#/components/schemas/ReportParkDistancePark'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'miles', type: 'array', description: 'Row i, column j is the distance in miles from park i to park j (one decimal); the diagonal is null.', items: new OA\Items(type: 'array', items: new OA\Items(type: ['number', 'null'])), example: [[null, 12.5], [12.5, null]], x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportParkDistanceMatrix
{
}
