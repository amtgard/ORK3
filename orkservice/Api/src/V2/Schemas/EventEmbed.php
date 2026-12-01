<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The published schedule of an event's next occurrence, for embedding on other sites (GET /v2/events/{event_id}/embed).
 * Attributes only. Published events only, for everyone (EventEmbed::GetPublishedScheduleEmbed refuses drafts itself).
 */
#[OA\Schema(
    schema: 'EventEmbed',
    description: 'An event\'s next (or most recent) occurrence and its schedule, for embedding. Times are wall-clock at the event.',
    required: ['event_id', 'occurrence_id', 'name', 'park_name', 'start', 'end', 'schedule'],
    properties: [
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Event id.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'The occurrence shown: the first starting no more than 7 days ago.', example: 412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Event name.', example: 'Midwinter Melee', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Hosting park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start', type: ['string', 'null'], format: 'local-date-time', description: 'Start, wall-clock at the event.', example: '2026-12-12T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'end', type: ['string', 'null'], format: 'local-date-time', description: 'End, wall-clock at the event; null when none.', example: '2026-12-12T18:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'schedule', type: 'array', description: 'Schedule items, by start.', items: new OA\Items(ref: '#/components/schemas/EventScheduleItem'), x: ['ork-visibility' => 'public']),
    ]
)]
final class EventEmbed
{
}
