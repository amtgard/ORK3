<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/events/{event_id}/occurrences/{occurrence_id}/rsvps/me. Attributes only; the player is always the caller. */
#[OA\Schema(
    schema: 'EventRsvpInput',
    description: 'The caller\'s answer to an occurrence\'s RSVP.',
    required: ['status'],
    additionalProperties: false,
    example: ['status' => 'going'],
    properties: [
        new OA\Property(property: 'status', type: 'string', description: '`going` or `interested`. Sending the answer the caller already has keeps it; withdrawing is a separate call.', enum: ['going', 'interested']),
    ]
)]
final class EventRsvpInput
{
}
