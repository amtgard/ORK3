<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas\Shared;

use OpenApi\Attributes as OA;

/** Shared schema (R-00.1, P2-15): read-only for every later task. Attributes only. */
#[OA\Schema(
    schema: 'OccurrenceSummary',
    description: 'One dated occurrence of an event as another item embeds or lists it. Start and end are wall-clock times at the event, with no zone.',
    required: ['occurrence_id', 'event_id', 'event_name', 'start', 'end', 'park_id', 'park_name'],
    properties: [
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'Occurrence id.', example: 412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Id of the event the occurrence belongs to.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: 'string', description: 'Name of that event.', example: 'Midwinter Melee', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start', type: ['string', 'null'], format: 'local-date-time', description: 'Start, wall-clock at the event; null when none is recorded.', example: '2026-12-12T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'end', type: ['string', 'null'], format: 'local-date-time', description: 'End, wall-clock at the event; null when none is set.', example: '2026-12-12T18:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park the occurrence is held at; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of that park; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
    ]
)]
final class OccurrenceSummary
{
}
