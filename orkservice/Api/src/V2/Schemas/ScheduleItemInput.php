<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/events/{event_id}/occurrences/{occurrence_id}/schedule, and the `item` of a batch `add`. Attributes only.
 * A request schema: `additionalProperties: false`, an example and validator keywords only. Start and end are wall-clock
 * `local-date-time` values, never converted.
 */
#[OA\Schema(
    schema: 'ScheduleItemInput',
    description: 'A new schedule item. Start and end are wall-clock times at the event, with no zone. The meal fields (`menu`, `cost`, `dietary`, `allergens`) are written only for a caller who may edit feast items (event officers, staff with the schedule, feast or manage flag); for anyone else they are dropped without an error.',
    required: ['title', 'start', 'end'],
    additionalProperties: false,
    example: ['title' => 'Opening court', 'start' => '2027-05-01T10:00:00', 'end' => '2027-05-01T11:00:00', 'location' => 'Main field', 'category' => 'Court'],
    properties: [
        new OA\Property(property: 'title', type: 'string', description: 'Title, 1 to 255 characters.', minLength: 1, maxLength: 255, pattern: '[^ \t\r\n]', example: 'Opening court'),
        new OA\Property(property: 'start', type: 'string', format: 'local-date-time', description: 'Start, wall-clock at the event. It must fall within a week either side of the occurrence\'s dates.', example: '2027-05-01T10:00:00'),
        new OA\Property(property: 'end', type: 'string', format: 'local-date-time', description: 'End, wall-clock at the event; not before `start`.', example: '2027-05-01T11:00:00'),
        new OA\Property(property: 'location', type: ['string', 'null'], description: 'Where on site, up to 255 characters.', maxLength: 255, example: 'Main field'),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Description, up to 4000 characters.', maxLength: 4000, example: 'All are welcome.'),
        new OA\Property(property: 'category', type: 'string', description: 'Schedule category name, one of the names the schedule categories reference list gives. Default `Other`. A staff member who may edit only feast items must use `Feast and Food` here or as the secondary category.', maxLength: 50, default: 'Other', example: 'Court'),
        new OA\Property(property: 'secondary_category', type: ['string', 'null'], description: 'Secondary category, from the same list; null for none.', maxLength: 50, example: null),
        new OA\Property(property: 'menu', type: ['string', 'null'], description: 'Menu, for a meal, up to 4000 characters.', maxLength: 4000, example: null),
        new OA\Property(property: 'cost', type: ['number', 'null'], description: 'Cost, for a meal, 0 to 999999.99; null for none.', minimum: 0, maximum: 999999.99, example: null),
        new OA\Property(property: 'dietary', type: ['string', 'null'], description: 'Dietary notes, for a meal, up to 500 characters.', maxLength: 500, example: null),
        new OA\Property(property: 'allergens', type: ['string', 'null'], description: 'Allergen notes, for a meal, up to 500 characters.', maxLength: 500, example: null),
        new OA\Property(property: 'leads', type: 'array', description: 'The players leading the item (at most 20). When absent, the item gets the occurrence\'s category leads for its primary category as automatic leads; an empty list means no leads at all.', maxItems: 20, items: new OA\Items(ref: '#/components/schemas/ScheduleLeadInput')),
    ]
)]
final class ScheduleItemInput
{
}
