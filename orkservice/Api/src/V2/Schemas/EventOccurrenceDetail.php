<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The occurrence page bundle (GET /v2/events/{event_id}/occurrences/{occurrence_id}): what the website's occurrence
 * page (Event/detail) shows, in one read. Attributes only. Nested staff flags stay `officer` (EventStaffMember).
 */
#[OA\Schema(
    schema: 'EventOccurrenceDetail',
    description: 'One occurrence with its event, venue, fees, links, staff and schedule.',
    required: [
        'event', 'occurrence', 'occurrence_count', 'venue_name', 'venue_address', 'venue_city', 'venue_province', 'venue_postal_code',
        'venue_location', 'fees', 'links', 'staff', 'schedule',
    ],
    properties: [
        new OA\Property(property: 'event', ref: '#/components/schemas/EventSummary', description: 'The event.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence', ref: '#/components/schemas/EventOccurrence', description: 'The occurrence.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_count', type: 'integer', description: 'How many occurrences the event has.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'venue_name', type: ['string', 'null'], description: 'Name of the park the occurrence is held at (its own park, else the event\'s); null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'venue_address', type: ['string', 'null'], description: 'That park\'s address; null when none.', example: '1 Main St', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'venue_city', type: ['string', 'null'], description: 'That park\'s city; null when none.', example: 'Austin', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'venue_province', type: ['string', 'null'], description: 'That park\'s state or province; null when none.', example: 'TX', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'venue_postal_code', type: ['string', 'null'], description: 'That park\'s postal code; null when none.', example: '78701', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'venue_location', type: ['string', 'null'], description: 'That park\'s directions text; null when none.', example: 'Behind the library', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'fees', type: 'array', description: 'Admission fees, in display order.', items: new OA\Items(ref: '#/components/schemas/EventOccurrenceFee'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'links', type: 'array', description: 'External links, in display order.', items: new OA\Items(ref: '#/components/schemas/EventOccurrenceLink'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'staff', type: 'array', description: 'Staff, by role then persona.', items: new OA\Items(ref: '#/components/schemas/EventStaffMember'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'schedule', type: 'array', description: 'Schedule items, by start.', items: new OA\Items(ref: '#/components/schemas/EventScheduleItem'), x: ['ork-visibility' => 'public']),
    ]
)]
final class EventOccurrenceDetail
{
}
