<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/courts/{court_id}/lines/order (W-16.3). Attributes only. */
#[OA\Schema(
    schema: 'CourtLineOrderInput',
    description: 'The running order of a court, lines and notes together, top to bottom.',
    required: ['order'],
    additionalProperties: false,
    example: ['order' => [['type' => 'note', 'id' => 301], ['type' => 'line', 'id' => 9102], ['type' => 'line', 'id' => 9101]]],
    properties: [
        new OA\Property(
            property: 'order',
            type: 'array',
            minItems: 1,
            maxItems: 1000,
            description: 'Entries top to bottom. The listed entries take the positions 10, 20, 30 and so on in this order; a line or note you leave out keeps its place, so list every one you want ordered. A line that was already given never moves.',
            example: [['type' => 'note', 'id' => 301], ['type' => 'line', 'id' => 9102]],
            items: new OA\Items(
                type: 'object',
                required: ['type', 'id'],
                additionalProperties: false,
                properties: [
                    new OA\Property(property: 'type', type: 'string', enum: ['line', 'note'], description: 'Whether `id` is a court line or a court note.', example: 'line'),
                    new OA\Property(property: 'id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The `line_id` or `court_note_id` of an entry on this court.', example: 9101),
                ]
            )
        ),
    ]
)]
final class CourtLineOrderInput
{
}
