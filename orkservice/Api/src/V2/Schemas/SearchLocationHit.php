<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SearchLocationHit',
    description: 'A place a player can pick: a kingdom, a park, or a published event that has an occurrence on the requested date.',
    required: ['kind', 'name', 'label', 'kingdom_id', 'kingdom_name', 'park_id', 'park_name', 'event_id', 'event_name', 'occurrence_id', 'active'],
    properties: [
        new OA\Property(property: 'kind', type: 'string', enum: ['kingdom', 'park', 'event'], description: 'What the hit is.', example: 'park', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Short name: the event, park or kingdom name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'label', type: 'string', description: 'Full label: kingdom, then park, then event, separated by a colon.', example: 'Rising Winds: Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom id; null when the place has none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Kingdom name.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park id for a park or an event held by a park; null otherwise.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: ['integer', 'null'], format: 'int64', description: 'Event id; null unless `kind` is event.', example: 21, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Event name; null unless `kind` is event.', example: 'Midwinter Melee', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'Id of the event occurrence on the requested date; null unless `kind` is event.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False for a retired kingdom or park (listed because it matters for past dates); always true for an event.', example: true, x: ['ork-visibility' => 'public']),
    ]
)]
final class SearchLocationHit
{
}
