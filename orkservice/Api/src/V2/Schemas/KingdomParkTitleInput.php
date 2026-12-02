<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One park title inside PUT /v2/kingdoms/{kingdom_id}/park-titles. Attributes only. */
#[OA\Schema(
    schema: 'KingdomParkTitleInput',
    description: 'A park title the kingdom awards its parks. With `park_title_id` it changes that title; without one it adds a title.',
    required: ['title', 'class', 'minimum_attendance', 'minimum_cutoff', 'period', 'period_length'],
    additionalProperties: false,
    example: ['park_title_id' => 41, 'title' => 'Barony', 'class' => 20, 'minimum_attendance' => 12, 'minimum_cutoff' => 2, 'period' => 'month', 'period_length' => 6],
    properties: [
        new OA\Property(property: 'park_title_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'Id of the existing title this item changes; null or absent adds a new title. It must be a title of this kingdom.', example: 41),
        new OA\Property(property: 'title', type: 'string', minLength: 1, maxLength: 50, description: 'Name of the title.', example: 'Barony'),
        new OA\Property(property: 'class', type: 'integer', minimum: 0, maximum: 1000, description: 'Rank of the title; a higher class outranks a lower one.', example: 20),
        new OA\Property(property: 'minimum_attendance', type: 'integer', minimum: 0, maximum: 100000, description: 'Average attendance a park needs to hold the title.', example: 12),
        new OA\Property(property: 'minimum_cutoff', type: 'integer', minimum: 0, maximum: 100000, description: 'Minimum number of sign-ins that counts a player toward the average.', example: 2),
        new OA\Property(property: 'period', type: 'string', enum: ['month', 'week'], description: 'Unit of the averaging window.', example: 'month'),
        new OA\Property(property: 'period_length', type: 'integer', minimum: 1, maximum: 520, description: 'Length of the averaging window in that unit.', example: 6),
    ]
)]
final class KingdomParkTitleInput
{
}
