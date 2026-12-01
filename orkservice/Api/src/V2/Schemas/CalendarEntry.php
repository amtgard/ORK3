<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'CalendarEntry',
    description: 'One entry of a calendar listing: an event occurrence, a calendar item or a recurring park day. Times are wall-clock at the place, with no zone.',
    required: ['kind', 'title', 'start', 'end', 'all_day', 'event_id', 'occurrence_id', 'calendar_item_id', 'kingdom_id', 'park_id', 'color', 'is_draft'],
    properties: [
        new OA\Property(property: 'kind', type: 'string', enum: ['event', 'calendar_item', 'park_day'], description: 'What the entry is: an event occurrence, a calendar item, or a recurring park day.', example: 'event', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'title', type: 'string', description: 'Title. On the kingdom and park calendars a park entry is prefixed with the park abbreviation, as on the website.', example: 'Midwinter Melee', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start', type: 'string', format: 'local-date-time', description: 'Start, wall-clock.', example: '2026-12-12T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'end', type: ['string', 'null'], format: 'local-date-time', description: 'End, wall-clock; null when none is set (always null for a park day).', example: '2026-12-12T18:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'all_day', type: 'boolean', description: 'True for an all-day calendar item and for a park day with no start time.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: ['integer', 'null'], format: 'int64', description: 'Event id; null unless kind is `event`.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'Occurrence (event_calendardetail) id; null unless kind is `event`.', example: 412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'calendar_item_id', type: ['integer', 'null'], format: 'int64', description: 'Calendar item id; null unless kind is `calendar_item`.', example: 17, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Owning or hosting kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Owning or hosting park id; null for a kingdom-level entry.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'color', type: ['string', 'null'], description: 'Hex colour of a calendar item (`#rrggbb`); null for other kinds.', example: '#64748b', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_draft', type: 'boolean', description: 'True for a draft event. Only the kingdom and park calendars can show a draft, and only to the drafts the caller created (ORK admins see all drafts); always false elsewhere.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class CalendarEntry
{
}
