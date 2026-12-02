<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One lead in the `leads` list of a schedule item write. Attributes only. */
#[OA\Schema(
    schema: 'ScheduleLeadInput',
    description: 'A player who leads a schedule item.',
    required: ['player_id'],
    additionalProperties: false,
    example: ['player_id' => 4412],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id of the lead. An ineligible player (for example a retired or banned one) is refused with 422.', minimum: 1, maximum: 4294967295, example: 4412),
        new OA\Property(property: 'auto', type: 'boolean', description: 'Mark the lead as filled in from a staff member\'s lead category. Honoured only when that player leads the item\'s primary category on this occurrence; otherwise stored as a hand-picked lead. Default false.', default: false, example: false),
    ]
)]
final class ScheduleLeadInput
{
}
