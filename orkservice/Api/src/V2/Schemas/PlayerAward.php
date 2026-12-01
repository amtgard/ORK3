<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerAward',
    description: 'One active award or title a player holds (GET /v2/players/{player_id}/awards). Awards stripped from the player are a separate, officer-only list.',
    required: ['player_award_id', 'award_id', 'kingdom_award_id', 'name', 'rank', 'date', 'given_by_id', 'given_by', 'entered_by_id', 'entered_by', 'note', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'event_id', 'event_name', 'is_ladder', 'is_title', 'title_class', 'officer_role', 'peerage'],
    properties: [
        new OA\Property(property: 'player_award_id', type: 'integer', format: 'int64', description: 'Award record id.', example: 9001, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_id', type: ['integer', 'null'], format: 'int64', description: 'Id of the award in the global catalogue; null for a kingdom-original award with none.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_award_id', type: ['integer', 'null'], format: 'int64', description: 'Id of the kingdom\'s own version of the award; null when none.', example: 301, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Display name: the custom name when one was set, else the kingdom\'s name for it, else the catalogue name.', example: 'Order of the Rose', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: ['integer', 'null'], description: 'Rank for a ladder award; null when unranked.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date the award was given; null for a legacy record with no date.', example: '2026-03-14', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'given_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player who gave the award; null when unknown.', example: 44, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'given_by', type: ['string', 'null'], description: 'Persona of the player who gave the award; null when unknown.', example: 'Sir Reeve', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'entered_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player who entered the record; null when unknown. The website shows it to everyone.', example: 45, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'entered_by', type: ['string', 'null'], description: 'Persona of the player who entered the record.', example: 'Lady Scribe', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'note', type: ['string', 'null'], description: 'Free-text note on the award, plain text, shown on the public profile; null when none.', example: 'For tireless service.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park where it was given; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of that park.', example: 'Mists of Avalon', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom where it was given; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom.', example: 'Emerald Hills', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: ['integer', 'null'], format: 'int64', description: 'Event where it was given; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Name of that event.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_ladder', type: 'boolean', description: 'True for a ladder award (given in ranks).', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_title', type: 'boolean', description: 'True when the award is a title.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'title_class', type: ['integer', 'null'], description: 'Cosmetic ordering class of titles; null when none.', example: 10, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'officer_role', type: 'string', enum: ['none','kingdom','park','principality','bod','other_officer'], description: 'The kind of office the award marks, or none.', example: 'none', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'peerage', type: 'string', enum: ['none','knight','squire','man_at_arms','page','lords_page','master','paragon','apprentice','kingdom_level_award'], description: 'The peerage the award belongs to, or none.', example: 'none', x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerAward
{
}
