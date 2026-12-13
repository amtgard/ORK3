<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A past published event a new event can be copied from (GET /v2/events/copy-sources). Attributes only. */
#[OA\Schema(
    schema: 'EventCopySource',
    description: 'A past published event offered as a source to copy a new event from. Times are wall-clock at the event.',
    required: ['event_id', 'name', 'last_start', 'last_end', 'occurrence_count'],
    properties: [
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Event id.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Event name.', example: 'Midwinter Melee', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_start', type: ['string', 'null'], format: 'local-date-time', description: 'Start of its latest past occurrence.', example: '2025-12-13T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_end', type: ['string', 'null'], format: 'local-date-time', description: 'Latest end among its past occurrences; null when none is recorded.', example: '2025-12-13T18:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_count', type: 'integer', description: 'How many past occurrences it has.', example: 4, x: ['ork-visibility' => 'public']),
    ]
)]
final class EventCopySource
{
}
