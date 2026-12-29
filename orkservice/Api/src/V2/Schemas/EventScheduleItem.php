<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One schedule item of an occurrence. Attributes only. The website shows the whole schedule, meals and their menu,
 * cost, dietary and allergen notes included, to a logged-out visitor of a published event (Eventnew_index.tpl,
 * schedule tab). `etag` is the item's version (its modified time), the `If-Match` value for the schedule writes.
 */
#[OA\Schema(
    schema: 'EventScheduleItem',
    description: 'One item of an occurrence\'s schedule. Start and end are wall-clock times at the event, with no zone.',
    required: [
        'schedule_item_id', 'title', 'start', 'end', 'location', 'description', 'category', 'secondary_category', 'menu', 'cost',
        'dietary', 'allergens', 'leads', 'etag',
    ],
    properties: [
        new OA\Property(property: 'schedule_item_id', type: 'integer', format: 'int64', description: 'Schedule item id.', example: 9031, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'title', type: 'string', description: 'Title.', example: 'Opening court', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start', type: ['string', 'null'], format: 'local-date-time', description: 'Start, wall-clock at the event; null when none.', example: '2026-12-12T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'end', type: ['string', 'null'], format: 'local-date-time', description: 'End, wall-clock at the event; null when none.', example: '2026-12-12T11:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'location', type: ['string', 'null'], description: 'Where on site; null when none.', example: 'Main field', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Description; null when empty.', example: 'All are welcome.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'category', type: 'string', description: 'Schedule category name (see the schedule categories reference list).', example: 'Court', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'secondary_category', type: ['string', 'null'], description: 'Secondary category; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'menu', type: ['string', 'null'], description: 'Menu, for a meal; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cost', type: ['number', 'null'], description: 'Cost, for a meal; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dietary', type: ['string', 'null'], description: 'Dietary notes, for a meal; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'allergens', type: ['string', 'null'], description: 'Allergen notes, for a meal; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'leads', type: 'array', description: 'Players leading the item, by persona.', items: new OA\Items(ref: '#/components/schemas/EventScheduleLead'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'etag', type: 'string', description: 'The item\'s current version; send it as `If-Match` when changing or deleting the item.', example: '"2026-11-30 12:04:05"', x: ['ork-visibility' => 'public']),
    ]
)]
final class EventScheduleItem
{
}
