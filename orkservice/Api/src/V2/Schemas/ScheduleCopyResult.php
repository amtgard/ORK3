<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The answer of POST .../schedule/copies. Attributes only. */
#[OA\Schema(
    schema: 'ScheduleCopyResult',
    description: 'The items a schedule copy added.',
    required: ['items', 'skipped_feast'],
    properties: [
        new OA\Property(property: 'items', type: 'array', description: 'The copied items now on the occurrence, in copy order.', items: new OA\Items(ref: '#/components/schemas/EventScheduleItem'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'skipped_feast', type: 'integer', description: 'Feast items not copied because the caller may not edit feast items.', example: 0, x: ['ork-visibility' => 'public']),
    ]
)]
final class ScheduleCopyResult
{
}
