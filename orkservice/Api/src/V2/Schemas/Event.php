<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One event (GET /v2/events/{event_id}). Attributes only. The website's event page (Event/index, Eventnew_index.tpl)
 * shows a logged-out visitor the name, host kingdom, park and unit, and the heraldry; the creator's player id is
 * not shown there and is `officer` (catalog section 7: "Creator id is O", decided against Subject::event).
 * There is no draft flag (P2-28): a draft simply answers 404 to a caller who may not see it.
 */
#[OA\Schema(
    schema: 'Event',
    description: 'An event: the named gathering that has one or more dated occurrences. Draft events are only returned to callers who may manage them, and carry no flag.',
    required: ['event_id', 'name', 'kingdom_id', 'kingdom_name', 'park_id', 'park_name', 'unit_id', 'unit_name', 'heraldry_url'],
    properties: [
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Event id.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Event name.', example: 'Midwinter Melee', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Hosting kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Hosting kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Hosting park id; null when the event is not hosted by a park.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Hosting park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'unit_id', type: ['integer', 'null'], format: 'int64', description: 'Hosting unit (company or household) id; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'unit_name', type: ['string', 'null'], description: 'Hosting unit name; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'heraldry_url', type: ['string', 'null'], description: 'Absolute URL of the event\'s heraldry image; null when none was uploaded.', example: 'https://ork.amtgard.com/assets/heraldry/event/00088.png?v=1700000000', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'creator_player_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of whoever created the event; null when unknown. Officers of the event and admins only.', example: 4412, x: ['ork-visibility' => 'officer']),
    ]
)]
final class Event
{
}
