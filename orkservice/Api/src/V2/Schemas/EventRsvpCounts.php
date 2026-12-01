<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** RSVP totals of one occurrence (GET /v2/occurrences/rsvp-counts). Aggregates only; public on the event pages. */
#[OA\Schema(
    schema: 'EventRsvpCounts',
    description: 'How many players said they are going to, or interested in, one occurrence.',
    required: ['occurrence_id', 'going', 'interested', 'total'],
    properties: [
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'Occurrence id.', example: 412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'going', type: 'integer', description: 'RSVPs marked going.', example: 14, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'interested', type: 'integer', description: 'RSVPs marked interested.', example: 5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total', type: 'integer', description: 'All RSVPs.', example: 19, x: ['ork-visibility' => 'public']),
    ]
)]
final class EventRsvpCounts
{
}
