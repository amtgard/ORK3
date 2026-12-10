<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Which kinds of park day fall on a date for a park. Attributes only. */
#[OA\Schema(
    schema: 'ParkDayType',
    description: 'Which kinds of park day fall on a date for a park.',
    required: ['online', 'in_person'],
    properties: [
        new OA\Property(property: 'online', type: 'boolean', description: 'True when an online park day falls on the date.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'in_person', type: 'boolean', description: 'True when an in-person park day falls on the date.', example: true, x: ['ork-visibility' => 'public']),
    ]
)]
final class ParkDayType
{
}
