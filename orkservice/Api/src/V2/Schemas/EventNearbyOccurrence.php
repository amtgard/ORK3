<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** An upcoming occurrence near a point (GET /v2/events/nearby). Attributes only; the same facts the public event pages show. */
#[OA\Schema(
    schema: 'EventNearbyOccurrence',
    description: 'An upcoming occurrence near the requested point, with its distance. Start and end are wall-clock times at the event.',
    required: [
        'occurrence_id', 'event_id', 'event_name', 'start', 'end', 'kingdom_id', 'kingdom_name', 'park_id', 'park_name', 'unit_id',
        'unit_name', 'distance_km', 'latitude', 'longitude', 'address', 'province', 'postal_code', 'location', 'url', 'url_name',
    ],
    properties: [
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'Occurrence id.', example: 412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Event id.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: 'string', description: 'Event name.', example: 'Midwinter Melee', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start', type: ['string', 'null'], format: 'local-date-time', description: 'Start, wall-clock at the event.', example: '2026-12-12T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'end', type: ['string', 'null'], format: 'local-date-time', description: 'End, wall-clock at the event; null when none.', example: '2026-12-12T18:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Hosting kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Hosting kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Hosting park id; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Hosting park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'unit_id', type: ['integer', 'null'], format: 'int64', description: 'Hosting unit id; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'unit_name', type: ['string', 'null'], description: 'Hosting unit name; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'distance_km', type: 'number', description: 'Distance from the requested point, in kilometres (great circle, rounded to 0.1).', example: 12.4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'latitude', type: ['number', 'null'], description: 'Latitude of the occurrence; null when not geocoded.', example: 30.27, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'longitude', type: ['number', 'null'], description: 'Longitude of the occurrence; null when not geocoded.', example: -97.74, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'address', type: ['string', 'null'], description: 'Street address; null when none.', example: '1 Main St', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'State or province; null when none.', example: 'TX', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'postal_code', type: ['string', 'null'], description: 'Postal code; null when none.', example: '78701', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'location', type: ['string', 'null'], description: 'Free-text location or directions; null when none.', example: 'North pavilion', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'url', type: ['string', 'null'], description: 'Event website link; null when none.', example: 'https://example.org/midwinter', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'url_name', type: ['string', 'null'], description: 'Label for the website link; null when none.', example: 'Event site', x: ['ork-visibility' => 'public']),
    ]
)]
final class EventNearbyOccurrence
{
}
