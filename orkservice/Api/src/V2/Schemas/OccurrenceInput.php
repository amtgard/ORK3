<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/events/{event_id}/occurrences. Attributes only. A request schema: `additionalProperties: false`, an example
 * and validator keywords only. Start and end are wall-clock `local-date-time` values, never converted (P2-31).
 */
#[OA\Schema(
    schema: 'OccurrenceInput',
    description: 'A new dated occurrence of an event. Start and end are wall-clock times at the event, with no zone.',
    required: ['start', 'end'],
    additionalProperties: false,
    example: ['start' => '2027-05-01T10:00:00', 'end' => '2027-05-01T18:00:00', 'price' => 10, 'description' => 'Bring armor.', 'fees' => [['admission_type' => 'Weekend, adult', 'cost' => 25]], 'links' => [['title' => 'Event page', 'url' => 'https://example.org/e/1']]],
    properties: [
        new OA\Property(property: 'start', type: 'string', format: 'local-date-time', description: 'Start, wall-clock at the event.', example: '2027-05-01T10:00:00'),
        new OA\Property(property: 'end', type: 'string', format: 'local-date-time', description: 'End, wall-clock at the event; not before `start`.', example: '2027-05-01T18:00:00'),
        new OA\Property(property: 'current', type: 'boolean', description: 'Whether this becomes the event\'s current occurrence (the one listings show), which retires the others. Default true. Change it later with `PUT .../current`.', default: true, example: true),
        new OA\Property(property: 'price', type: 'number', description: 'Base admission price, 0 to 9999.99 (currency is not recorded). Default 0.', minimum: 0, maximum: 9999.99, default: 0, example: 10),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Description, HTML from the website editor allowed.', maxLength: 20000, example: 'Bring armor and a canned good.'),
        new OA\Property(property: 'url', type: ['string', 'null'], format: 'uri', description: 'Event website: an http, https or mailto address.', maxLength: 255, example: 'https://example.org/midwinter'),
        new OA\Property(property: 'url_name', type: ['string', 'null'], description: 'Label for the website link.', maxLength: 40, example: 'Event site'),
        new OA\Property(property: 'address', type: ['string', 'null'], description: 'Street address. A given address is looked up on the map, which fills in the coordinates.', maxLength: 255, example: '1 Main St'),
        new OA\Property(property: 'city', type: ['string', 'null'], description: 'City.', maxLength: 50, example: 'Austin'),
        new OA\Property(property: 'province', type: ['string', 'null'], description: 'State or province.', maxLength: 35, example: 'TX'),
        new OA\Property(property: 'postal_code', type: ['string', 'null'], description: 'Postal code.', maxLength: 10, example: '78701'),
        new OA\Property(property: 'country', type: ['string', 'null'], description: 'Country.', maxLength: 50, example: 'US'),
        new OA\Property(property: 'map_url', type: ['string', 'null'], format: 'uri', description: 'Map link: an http, https or mailto address.', maxLength: 2000, example: 'https://maps.example.org/?q=1+Main+St'),
        new OA\Property(property: 'map_url_name', type: ['string', 'null'], description: 'Label for the map link.', maxLength: 40, example: 'Map'),
        new OA\Property(property: 'at_park_id', type: ['integer', 'null'], format: 'int64', description: 'The park the occurrence is held at. When neither this nor an address is given, the event\'s own park is used. Set at creation only.', minimum: 1, maximum: 4294967295, example: 7),
        new OA\Property(property: 'event_type', type: ['string', 'null'], description: 'What kind of event this is, for the calendar: `crown_qualifications` for crown qualifications, `weaponmaster`, `warmaster` and `dragonmaster` for those events, `other` when none fits. Not shown on the occurrence reads yet.', enum: ['coronation', 'midreign', 'endreign', 'crown_qualifications', 'day_event', 'park_raid', 'meeting', 'althing', 'interkingdom_event', 'weaponmaster', 'warmaster', 'dragonmaster', 'other', null], example: 'day_event'),
        new OA\Property(property: 'fees', type: 'array', description: 'Admission fees, in display order (at most 20).', maxItems: 20, items: new OA\Items(ref: '#/components/schemas/FeeInput')),
        new OA\Property(property: 'links', type: 'array', description: 'External links, in display order (at most 20).', maxItems: 20, items: new OA\Items(ref: '#/components/schemas/LinkInput')),
    ]
)]
final class OccurrenceInput
{
}
