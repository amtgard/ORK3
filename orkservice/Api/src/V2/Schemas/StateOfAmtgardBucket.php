<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardBucket',
    description: 'Players in one range of years since their first sign-in.',
    required: ['label', 'count'],
    properties: [
        new OA\Property(property: 'label', type: 'string', description: 'The range.', example: '0-2 yrs', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'count', type: 'integer', description: 'Players in it.', example: 1520, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardBucket
{
}
