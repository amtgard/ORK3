<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The outcome of one change of a schedule batch. Attributes only. */
#[OA\Schema(
    schema: 'ScheduleBatchResultItem',
    description: 'The outcome of one change, in the order the changes were sent.',
    required: ['op', 'client_ref', 'schedule_item_id', 'status', 'item'],
    properties: [
        new OA\Property(property: 'op', type: 'string', description: 'The change that was sent.', enum: ['add', 'update', 'remove'], example: 'update', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'client_ref', type: ['string', 'null'], description: 'The `client_ref` sent with the change; null when none was.', example: 'row-3', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'schedule_item_id', type: 'integer', format: 'int64', description: 'The item added, changed or removed.', example: 9031, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'status', type: 'string', description: '`applied`; `conflict` (an update whose `etag` was stale: not applied, `item` is the current version); `gone` (an update or remove of an item that no longer exists: nothing to do).', enum: ['applied', 'conflict', 'gone'], example: 'applied', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'item', ref: '#/components/schemas/EventScheduleItem', nullable: true, description: 'The item as the batch left it (or, for a conflict, as the other editor left it); null for a remove and for a gone item.', x: ['ork-visibility' => 'public']),
    ]
)]
final class ScheduleBatchResultItem
{
}
