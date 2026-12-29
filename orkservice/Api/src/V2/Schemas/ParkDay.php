<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One recurring park day (GET /v2/parks/{park_id}/days). Public: the park page lists them to a logged-out visitor. Attributes only. */
#[OA\Schema(
    schema: 'ParkDay',
    description: 'A recurring park day (meeting) of a park.',
    required: ['park_day_id', 'park_id', 'recurrence', 'week_day', 'week_of_month', 'month_day', 'week_interval', 'start_date', 'time', 'purpose', 'description', 'online', 'alternate_location', 'address', 'city', 'province', 'postal_code', 'map_url', 'location_url', 'latitude', 'longitude'],
    properties: [
        new OA\Property(property: 'park_day_id', type: 'integer', format: 'int64', description: 'Park day id.', example: 31, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park the day belongs to.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'recurrence', type: 'string', enum: ['weekly', 'monthly', 'week_of_month', 'every_x_weeks'], description: 'How the day repeats.', example: 'weekly', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'week_day', type: ['string', 'null'], enum: ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', null], description: 'Day of the week for weekly, week-of-month and every-x-weeks days; null for a monthly day.', example: 'saturday', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'week_of_month', type: ['integer', 'null'], description: 'Which week of the month (1 to 5) for a week-of-month day; null otherwise.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'month_day', type: ['integer', 'null'], description: 'Day of the month (1 to 31) for a monthly day; null otherwise.', example: 15, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'week_interval', type: ['integer', 'null'], description: 'Number of weeks between meetings for an every-x-weeks day; null otherwise.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start_date', type: ['string', 'null'], format: 'date', description: 'First date of an every-x-weeks cycle; null otherwise.', example: '2026-01-03', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'time', type: ['string', 'null'], pattern: '^([01][0-9]|2[0-3]):[0-5][0-9]$', description: 'Wall-clock start time at the park, 24-hour HH:MM, never converted to another time zone; null when not set.', example: '13:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'purpose', type: 'string', enum: ['park_day', 'fighter_practice', 'arts_day', 'other'], description: 'What the day is for.', example: 'park_day', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Free text about this day; null when none.', example: 'Bring a lawn chair.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'online', type: 'boolean', description: 'True for an online day.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'alternate_location', type: 'boolean', description: 'True when the day meets somewhere other than the park\'s usual place; the address fields below then apply.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'address', type: ['string', 'null'], description: 'Street address of the alternate location; null when none.', example: '500 Elm Avenue', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'city', type: ['string', 'null'], description: 'City of the alternate location; null when none.', example: 'Springfield', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'State or province of the alternate location; null when none.', example: 'IL', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'postal_code', type: ['string', 'null'], description: 'Postal code of the alternate location; null when none.', example: '62701', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'map_url', type: ['string', 'null'], description: 'Map link for the alternate location; null when none.', example: 'https://maps.example.org/elm', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'location_url', type: ['string', 'null'], description: 'Link with more about the location (an online meeting, for example); null when none.', example: 'https://meet.example.org/dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'latitude', type: ['number', 'null'], description: 'Latitude of the alternate location; null when it has none.', example: 39.79, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'longitude', type: ['number', 'null'], description: 'Longitude of the alternate location; null when it has none.', example: -89.65, x: ['ork-visibility' => 'public']),
    ]
)]
final class ParkDay
{
}
