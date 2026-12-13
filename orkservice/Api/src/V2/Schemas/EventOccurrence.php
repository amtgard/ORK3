<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One dated occurrence of an event (GET /v2/events/{event_id}/occurrences, /v2/occurrences/{occurrence_id}).
 * Attributes only. Everything here is on the website's public event page (Eventnew_index.tpl: dates, price,
 * description, address, site link, map link). Start and end are wall-clock `local-date-time` values, never converted
 * (P2-31); 305 rows of the production copy have a zero start and 593 a zero end, so both are nullable.
 */
#[OA\Schema(
    schema: 'EventOccurrence',
    description: 'One dated occurrence of an event. Start and end are wall-clock times at the event, with no zone.',
    required: [
        'occurrence_id', 'event_id', 'start', 'end', 'current', 'price', 'description', 'url', 'url_name', 'address', 'city',
        'province', 'postal_code', 'country', 'location', 'map_url', 'map_url_name', 'at_park_id', 'event_type', 'modified',
    ],
    properties: [
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'Occurrence id.', example: 412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Id of the event the occurrence belongs to.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start', type: ['string', 'null'], format: 'local-date-time', description: 'Start, wall-clock at the event; null when none is recorded.', example: '2026-12-12T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'end', type: ['string', 'null'], format: 'local-date-time', description: 'End, wall-clock at the event; null when none is recorded.', example: '2026-12-12T18:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'current', type: 'boolean', description: 'True when the occurrence is current (listed and open); false when it has been retired.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'price', type: 'number', description: 'Base admission price as entered (currency is not recorded).', example: 10, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Description as entered (may contain HTML from the website editor); null when empty.', example: 'Bring armor and a canned good.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'url', type: ['string', 'null'], description: 'Event website link as entered; null when none.', example: 'https://example.org/midwinter', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'url_name', type: ['string', 'null'], description: 'Label for the website link; null when none.', example: 'Event site', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'address', type: ['string', 'null'], description: 'Street address; null when none.', example: '1 Main St', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'city', type: ['string', 'null'], description: 'City; null when none.', example: 'Austin', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'State or province; null when none.', example: 'TX', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'postal_code', type: ['string', 'null'], description: 'Postal code; null when none.', example: '78701', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'country', type: ['string', 'null'], description: 'Country; null when none.', example: 'US', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'location', type: ['string', 'null'], description: 'Free-text location or directions; null when none.', example: 'North pavilion', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'map_url', type: ['string', 'null'], description: 'Map link as entered; null when none.', example: 'https://maps.example.org/?q=1+Main+St', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'map_url_name', type: ['string', 'null'], description: 'Label for the map link; null when none.', example: 'Map', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'at_park_id', type: ['integer', 'null'], format: 'int64', description: 'Park the occurrence is held at, when that differs from a free address; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_type', type: ['string', 'null'], enum: ['coronation', 'midreign', 'endreign', 'crown_qualifications', 'day_event', 'park_raid', 'meeting', 'althing', 'interkingdom_event', 'weaponmaster', 'warmaster', 'dragonmaster', 'other', null], description: 'What kind of event this is, for the calendar; null when none is set. The same values the occurrence writes accept; an older stored type outside this list reads as `other`.', example: 'day_event', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'modified', type: ['string', 'null'], format: 'date-time', description: 'When the occurrence was last changed (UTC).', example: '2026-11-30T18:04:05Z', x: ['ork-visibility' => 'public']),
    ]
)]
final class EventOccurrence
{
}
