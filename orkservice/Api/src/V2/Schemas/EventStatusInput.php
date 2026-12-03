<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/events/{event_id}/status. Attributes only. */
#[OA\Schema(
    schema: 'EventStatusInput',
    description: 'Whether the event is a draft or published.',
    required: ['status'],
    additionalProperties: false,
    example: ['status' => 'published'],
    properties: [
        new OA\Property(property: 'status', type: 'string', description: '`draft` hides the event and its occurrences from everyone who cannot manage it; `published` shows them.', enum: ['draft', 'published']),
    ]
)]
final class EventStatusInput
{
}
