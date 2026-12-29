<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST .../schedule/copies. Attributes only. */
#[OA\Schema(
    schema: 'ScheduleCopyInput',
    description: 'The occurrence whose schedule is copied into this one.',
    required: ['source_occurrence_id'],
    additionalProperties: false,
    example: ['source_occurrence_id' => 405],
    properties: [
        new OA\Property(property: 'source_occurrence_id', type: 'integer', format: 'int64', description: 'The occurrence to copy from; it must be one of the copy sources the schedule copy-sources list gives for this occurrence.', minimum: 1, maximum: 4294967295, example: 405),
    ]
)]
final class ScheduleCopyInput
{
}
