<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST .../schedule/batches. Attributes only. The cap of 200 is EventPlanning::ScheduleBatchMaxOps() (a test keeps them equal). */
#[OA\Schema(
    schema: 'ScheduleBatchInput',
    description: 'The changes of one schedule batch, applied in order and all or none.',
    required: ['ops'],
    additionalProperties: false,
    example: ['ops' => [['op' => 'add', 'client_ref' => 'a', 'item' => ['title' => 'Opening court', 'start' => '2027-05-01T10:00:00', 'end' => '2027-05-01T11:00:00']], ['op' => 'remove', 'schedule_item_id' => 9031]]],
    properties: [
        new OA\Property(property: 'ops', type: 'array', description: 'The changes, in the order they are applied (1 to 200).', minItems: 1, maxItems: 200, items: new OA\Items(ref: '#/components/schemas/ScheduleBatchOp')),
    ]
)]
final class ScheduleBatchInput
{
}
