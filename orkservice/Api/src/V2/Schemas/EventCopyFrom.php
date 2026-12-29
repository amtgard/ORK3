<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The `copy_from` part of POST /v2/events. Attributes only. */
#[OA\Schema(
    schema: 'EventCopyFrom',
    description: 'The earlier event to copy and the dates of the new occurrence.',
    required: ['event_id', 'start', 'end'],
    additionalProperties: false,
    example: ['event_id' => 88, 'start' => '2027-05-01T10:00:00', 'end' => '2027-05-01T18:00:00', 'modules' => ['details' => true, 'schedule' => true]],
    properties: [
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'The event to copy. It must be visible to the caller and belong to the same kingdom (for a kingdom event) or park (for a park event).', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'start', type: 'string', format: 'local-date-time', description: 'Start of the new occurrence, wall-clock at the event.', example: '2027-05-01T10:00:00'),
        new OA\Property(property: 'end', type: 'string', format: 'local-date-time', description: 'End of the new occurrence, wall-clock at the event; not before `start`.', example: '2027-05-01T18:00:00'),
        new OA\Property(property: 'modules', ref: '#/components/schemas/EventCopyModules', description: 'What to copy besides the dates. Nothing is copied when omitted.'),
    ]
)]
final class EventCopyFrom
{
}
