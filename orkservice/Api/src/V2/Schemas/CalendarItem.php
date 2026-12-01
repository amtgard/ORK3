<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'CalendarItem',
    description: 'A calendar item: a lightweight, non-event entry on a kingdom or park calendar. Times are wall-clock, with no zone.',
    required: ['calendar_item_id', 'kingdom_id', 'park_id', 'name', 'description', 'all_day', 'start', 'end', 'color'],
    properties: [
        new OA\Property(property: 'calendar_item_id', type: 'integer', format: 'int64', description: 'Calendar item id.', example: 17, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Owning kingdom id (a park item carries its park\'s kingdom); null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Owning park id; null for a kingdom item.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Item name.', example: 'Kingdom Quest', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Description; null when empty.', example: 'Sign-ups close a week before.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'all_day', type: 'boolean', description: 'True for an all-day item.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start', type: ['string', 'null'], format: 'local-date-time', description: 'Start, wall-clock; null when not stored.', example: '2026-12-12T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'end', type: ['string', 'null'], format: 'local-date-time', description: 'End, wall-clock; null when not stored.', example: '2026-12-12T18:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'color', type: 'string', description: 'Hex colour, `#rrggbb`.', example: '#64748b', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_officer_only', type: 'boolean', description: 'Whether the item is shown only to officers of its park or kingdom.', example: false, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'is_locals_only', type: 'boolean', description: 'Whether the item is shown only to members of its park or kingdom.', example: false, x: ['ork-visibility' => 'officer']),
    ]
)]
final class CalendarItem
{
}
