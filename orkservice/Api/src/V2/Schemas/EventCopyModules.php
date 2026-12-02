<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The `copy_from.modules` part of POST /v2/events. Attributes only. */
#[OA\Schema(
    schema: 'EventCopyModules',
    description: 'Which parts of the source occurrence to copy. Each defaults to false.',
    additionalProperties: false,
    example: ['details' => true, 'schedule' => true, 'staff' => false],
    properties: [
        new OA\Property(property: 'details', type: 'boolean', description: 'Price, description, links, address and fees.'),
        new OA\Property(property: 'schedule', type: 'boolean', description: 'The schedule items, moved to the new dates.'),
        new OA\Property(property: 'staff', type: 'boolean', description: 'The staff.'),
        new OA\Property(property: 'feast', type: 'boolean', description: 'The feast items of the schedule.', example: false),
        new OA\Property(property: 'banner', type: 'boolean', description: 'The banner.', example: false),
    ]
)]
final class EventCopyModules
{
}
