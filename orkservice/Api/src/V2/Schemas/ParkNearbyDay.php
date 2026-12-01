<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One upcoming meeting near a point (GET /v2/parks/nearby). Public: the park pages and the find-a-park search show it to a logged-out visitor. Attributes only. */
#[OA\Schema(
    schema: 'ParkNearbyDay',
    description: 'One upcoming meeting of a park near a point: a recurring park day expanded onto a date.',
    required: ['park_day_id', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'date', 'time', 'purpose', 'description', 'online', 'recurrence', 'distance_km'],
    properties: [
        new OA\Property(property: 'park_day_id', type: 'integer', format: 'int64', description: 'Park day id.', example: 31, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park the day belongs to.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom of the park; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'The date of this meeting.', example: '2026-12-05', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'time', type: ['string', 'null'], pattern: '^([01][0-9]|2[0-3]):[0-5][0-9]$', description: 'Wall-clock start time at the park, HH:MM, never converted to another time zone; null when not set.', example: '13:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'purpose', type: 'string', enum: ['park_day', 'fighter_practice', 'arts_day', 'other'], description: 'What the day is for.', example: 'park_day', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Free text about this day; null when none.', example: 'Bring a lawn chair.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'online', type: 'boolean', description: 'True for an online day.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'recurrence', type: 'string', enum: ['weekly', 'monthly', 'week_of_month', 'every_x_weeks'], description: 'How the day repeats.', example: 'weekly', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'distance_km', type: 'number', description: 'Distance in kilometres from the searched point to the meeting place, to one decimal.', example: 12.4, x: ['ork-visibility' => 'public']),
    ]
)]
final class ParkNearbyDay
{
}
