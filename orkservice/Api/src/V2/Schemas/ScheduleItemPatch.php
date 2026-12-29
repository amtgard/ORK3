<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH .../schedule/{schedule_item_id}. Attributes only. PATCH merge semantics (standard 2.6): an absent property is left
 * unchanged, `null` clears a nullable one.
 */
#[OA\Schema(
    schema: 'ScheduleItemPatch',
    description: 'Changes to a schedule item; absent properties are left unchanged and `null` clears a nullable one. The meal fields (`menu`, `cost`, `dietary`, `allergens`) change only for a caller who may edit feast items; for anyone else they are dropped without an error.',
    additionalProperties: false,
    example: ['location' => 'Hall B'],
    properties: [
        new OA\Property(property: 'title', type: 'string', description: 'Title, 1 to 255 characters.', minLength: 1, maxLength: 255, pattern: '[^ \t\r\n]', example: 'Opening court'),
        new OA\Property(property: 'start', type: 'string', format: 'local-date-time', description: 'Start, wall-clock at the event.', example: '2027-05-01T10:00:00'),
        new OA\Property(property: 'end', type: 'string', format: 'local-date-time', description: 'End, wall-clock at the event; not before the (merged) start.', example: '2027-05-01T11:00:00'),
        new OA\Property(property: 'location', type: ['string', 'null'], description: 'Where on site, up to 255 characters.', maxLength: 255, example: 'Hall B'),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Description, up to 4000 characters.', maxLength: 4000, example: 'All are welcome.'),
        new OA\Property(property: 'category', type: 'string', description: 'Schedule category name, from the schedule categories reference list. Changing it swaps the item\'s automatic leads for the new category\'s.', maxLength: 50, example: 'Court'),
        new OA\Property(property: 'secondary_category', type: ['string', 'null'], description: 'Secondary category; null for none.', maxLength: 50, example: null),
        new OA\Property(property: 'menu', type: ['string', 'null'], description: 'Menu, up to 4000 characters.', maxLength: 4000, example: null),
        new OA\Property(property: 'cost', type: ['number', 'null'], description: 'Cost, 0 to 999999.99.', minimum: 0, maximum: 999999.99, example: null),
        new OA\Property(property: 'dietary', type: ['string', 'null'], description: 'Dietary notes, up to 500 characters.', maxLength: 500, example: null),
        new OA\Property(property: 'allergens', type: ['string', 'null'], description: 'Allergen notes, up to 500 characters.', maxLength: 500, example: null),
        new OA\Property(property: 'leads', type: 'array', description: 'Replaces the item\'s leads (at most 20); an empty list removes them all. Absent leaves them as they are.', maxItems: 20, items: new OA\Items(ref: '#/components/schemas/ScheduleLeadInput')),
    ]
)]
final class ScheduleItemPatch
{
}
