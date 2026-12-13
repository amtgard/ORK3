<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A park's average attendance over the recent past. Attributes only. */
#[OA\Schema(
    schema: 'ParkAverages',
    description: 'A park\'s average attendance over the recent past.',
    required: ['weekly_average', 'monthly_average'],
    properties: [
        new OA\Property(property: 'weekly_average', type: 'number', description: 'Average distinct player-weeks per week over the last six months.', example: 9.5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'monthly_average', type: 'number', description: 'Average distinct players per month over the last year.', example: 21.3, x: ['ork-visibility' => 'public']),
    ]
)]
final class ParkAverages
{
}
