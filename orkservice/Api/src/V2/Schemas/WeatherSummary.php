<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The weather rundown for one day: how many parks playing that day carry each warning badge, the worst-hit park and a count of upcoming events. Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherSummary',
    description: 'The weather rundown for one day: how many parks playing that day carry each warning badge, the worst-hit park and a count of upcoming events.',
    required: ['date', 'total_parks', 'badge_counts', 'standout_park', 'event_count', 'event_concerning', 'no_play_today'],
    properties: [

        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'The day summarised.', example: '2026-12-05', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_parks', type: 'integer', description: 'Active parks with an in-person park day on that date.', example: 41, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'badge_counts', type: 'array', maxItems: 20, description: 'Warning badges present that day, each with its park count; empty when none.', items: new OA\Items(ref: '#/components/schemas/WeatherBadgeCount'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'standout_park', description: 'The worst-hit park; null when no park carries a warning.', oneOf: [new OA\Schema(ref: '#/components/schemas/WeatherStandoutPark'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_count', type: 'integer', description: 'Events scheduled in the next seven days. The count comes from the shared weather cache and includes events not yet published.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_concerning', type: 'integer', description: 'Of those, events whose start day carries a warning.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'no_play_today', type: 'boolean', description: 'True when no park has an in-person park day on that date.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherSummary
{
}
