<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PATCH /v2/parks/{park_id}/days/{park_day_id}. PATCH merge semantics (standard 2.6): an absent property is left unchanged, `null` clears a nullable one. The day as changed must still be valid for its recurrence. Attributes only. */
#[OA\Schema(
    schema: 'ParkDayPatch',
    description: 'Changes to a park day; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['time' => '14:00', 'description' => null],
    properties: [
        new OA\Property(property: 'recurrence', type: 'string', enum: ['weekly', 'monthly', 'week_of_month', 'every_x_weeks'], description: 'How the day repeats. Weekly and week-of-month days need `week_day`; week-of-month also `week_of_month`; monthly needs `month_day`; every-x-weeks needs `week_interval` and `start_date` (its weekday is the start date\'s). Properties the recurrence does not use are cleared.', example: 'weekly'),
        new OA\Property(property: 'week_day', type: ['string', 'null'], enum: ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', null], description: 'Day of the week for weekly and week-of-month days.', example: 'saturday'),
        new OA\Property(property: 'week_of_month', type: ['integer', 'null'], minimum: 1, maximum: 5, description: 'Which week of the month (1 to 5) for a week-of-month day.', example: 2),
        new OA\Property(property: 'month_day', type: ['integer', 'null'], minimum: 1, maximum: 31, description: 'Day of the month (1 to 31) for a monthly day.', example: 15),
        new OA\Property(property: 'week_interval', type: ['integer', 'null'], minimum: 1, maximum: 52, description: 'Weeks between meetings for an every-x-weeks day.', example: 2),
        new OA\Property(property: 'start_date', type: ['string', 'null'], format: 'date', description: 'First date of an every-x-weeks cycle.', example: '2026-01-03'),
        new OA\Property(property: 'time', type: 'string', pattern: '^([01][0-9]|2[0-3]):[0-5][0-9]$', description: 'Wall-clock start time at the park, 24-hour HH:MM, never converted to another time zone.', example: '13:00'),
        new OA\Property(property: 'purpose', type: 'string', enum: ['park_day', 'fighter_practice', 'arts_day', 'other'], description: 'What the day is for. Defaults to `other` when a day is created.', example: 'park_day'),
        new OA\Property(property: 'description', type: ['string', 'null'], maxLength: 200, description: 'Free text about this day, or null for none. With the weekday, month day and purpose it must be unique within the park.', example: 'Bring a lawn chair.'),
        new OA\Property(property: 'online', type: 'boolean', description: 'True for an online day: it has no physical location and the address fields are cleared.', example: false),
        new OA\Property(property: 'alternate_location', type: 'boolean', description: 'True when the day meets somewhere other than the park\'s usual place; the address fields then apply and need an address or a city. False for an online day.', example: false),
        new OA\Property(property: 'address', type: ['string', 'null'], maxLength: 255, description: 'Street address of the alternate location. A new alternate address is looked up on the map, which sets the coordinates.', example: '500 Elm Avenue'),
        new OA\Property(property: 'city', type: ['string', 'null'], maxLength: 50, description: 'City of the alternate location.', example: 'Springfield'),
        new OA\Property(property: 'province', type: ['string', 'null'], maxLength: 35, description: 'State or province of the alternate location.', example: 'IL'),
        new OA\Property(property: 'postal_code', type: ['string', 'null'], maxLength: 10, description: 'Postal code of the alternate location.', example: '62701'),
        new OA\Property(property: 'map_url', type: ['string', 'null'], format: 'uri', maxLength: 2000, description: 'Map link for the alternate location.', example: 'https://maps.example.org/elm'),
        new OA\Property(property: 'location_url', type: ['string', 'null'], format: 'uri', maxLength: 255, description: 'Link with more about the location (an online meeting, for example).', example: 'https://meet.example.org/dragonspire'),
    ]
)]
final class ParkDayPatch
{
}
