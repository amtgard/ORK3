<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One change of a schedule batch. Attributes only. */
#[OA\Schema(
    schema: 'ScheduleBatchOp',
    description: 'One change of a schedule batch. `add` needs `item`; `update` needs `schedule_item_id` and `changes` (and, to be safe against another editor, `etag`); `remove` needs `schedule_item_id`. Sending a property the change does not use is 422.',
    required: ['op'],
    additionalProperties: false,
    example: ['op' => 'update', 'schedule_item_id' => 9031, 'etag' => '"2026-11-30 12:04:05"', 'changes' => ['location' => 'Hall B']],
    properties: [
        new OA\Property(property: 'op', type: 'string', description: 'What to do.', enum: ['add', 'update', 'remove']),
        new OA\Property(property: 'client_ref', type: 'string', description: 'Your own label for this change, up to 64 characters; it comes back in the matching result.', maxLength: 64, example: 'row-3'),
        new OA\Property(property: 'item', ref: '#/components/schemas/ScheduleItemInput', description: 'The new item (`add` only).'),
        new OA\Property(property: 'schedule_item_id', type: 'integer', format: 'int64', description: 'The item to change or remove (`update` and `remove`).', minimum: 1, maximum: 4294967295, example: 9031),
        new OA\Property(property: 'etag', type: 'string', description: 'The item\'s `etag` as you last read it (`update` only). When someone else changed the item since, this change is not applied and its result says `conflict`. Without it the update is applied unchecked.', maxLength: 255, example: '"2026-11-30 12:04:05"'),
        new OA\Property(property: 'changes', ref: '#/components/schemas/ScheduleItemPatch', description: 'The properties to change (`update` only); absent ones stay as they are.'),
    ]
)]
final class ScheduleBatchOp
{
}
