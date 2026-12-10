<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/kingdoms/{kingdom_id}/park-titles. Attributes only. */
#[OA\Schema(
    schema: 'KingdomParkTitlesInput',
    description: 'The kingdom\'s complete list of park titles. A current title that is not listed is removed.',
    required: ['park_titles'],
    additionalProperties: false,
    example: ['park_titles' => [['park_title_id' => 41, 'title' => 'Barony', 'class' => 20, 'minimum_attendance' => 12, 'minimum_cutoff' => 2, 'period' => 'month', 'period_length' => 6]]],
    properties: [
        new OA\Property(property: 'park_titles', type: 'array', maxItems: 100, description: 'Every title the kingdom should have afterwards.', items: new OA\Items(ref: '#/components/schemas/KingdomParkTitleInput')),
    ]
)]
final class KingdomParkTitlesInput
{
}
