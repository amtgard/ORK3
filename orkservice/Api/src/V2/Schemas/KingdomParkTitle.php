<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One park title a kingdom awards its parks by attendance (GET /v2/kingdoms/{kingdom_id}/park-titles). Attributes only. */
#[OA\Schema(
    schema: 'KingdomParkTitle',
    description: 'A park title (Shire, Barony, Duchy and so on) and the attendance a park needs to hold it.',
    required: ['park_title_id', 'title', 'class', 'minimum_attendance', 'minimum_cutoff', 'period', 'period_length'],
    properties: [
        new OA\Property(property: 'park_title_id', type: 'integer', format: 'int64', description: 'Park title id.', example: 41, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'title', type: 'string', description: 'Name of the title.', example: 'Barony', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'class', type: 'integer', description: 'Rank of the title; a higher class outranks a lower one and lists first.', example: 20, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'minimum_attendance', type: 'integer', description: 'Average attendance a park needs to hold the title.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'minimum_cutoff', type: 'integer', description: 'Minimum number of sign-ins that counts a player toward the attendance average.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'period', type: 'string', enum: ['month', 'week'], description: 'Unit of the averaging window.', example: 'month', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'period_length', type: 'integer', description: 'Length of the averaging window, in units of period.', example: 6, x: ['ork-visibility' => 'public']),
    ]
)]
final class KingdomParkTitle
{
}
