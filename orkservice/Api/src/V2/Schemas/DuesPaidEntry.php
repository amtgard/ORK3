<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One player with dues paid in a park or kingdom (GET /v2/reports/rosters/dues-paid), from `ork_dues`. Attributes
 * only. Only officers with edit authority over the org reach the route. Each row is evaluated against its player
 * (P2-16): real names are officer tier over that player's home park or kingdom.
 */
#[OA\Schema(
    schema: 'DuesPaidEntry',
    description: 'A player whose dues are paid up in the org: who, where the dues were paid, and until when.',
    required: ['dues_id', 'player_id', 'persona', 'kingdom_id', 'kingdom_name', 'park_id', 'park_name', 'dues_from', 'dues_until', 'dues_for_life', 'waivered'],
    properties: [
        new OA\Property(property: 'dues_id', type: 'integer', format: 'int64', description: 'Id of the dues record that runs latest.', example: 9001, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom the dues were paid to; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park the dues were paid to; null for kingdom-level dues.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of that park.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dues_from', type: ['string', 'null'], format: 'date', description: 'Start of that dues period; null when not recorded.', example: '2026-06-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dues_until', type: ['string', 'null'], format: 'date', description: 'Latest paid-through date; null for dues for life.', example: '2027-06-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dues_for_life', type: 'boolean', description: 'True for dues paid for life.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'waivered', type: 'boolean', description: 'True when a signed waiver is on file.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'given_name', type: ['string', 'null'], description: 'Real given name. Officer over the player\'s home park or kingdom, or admin.', example: 'Robert', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'surname', type: ['string', 'null'], description: 'Real surname. Officer over the player\'s home park or kingdom, or admin.', example: 'Smith', x: ['ork-visibility' => 'officer']),
    ]
)]
final class DuesPaidEntry
{
}
