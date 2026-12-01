<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One player row of the ladder award grid (GET /v2/reports/ladder-grid). Attributes only. Persona-level award
 * data, which player profiles already show; the website offers the grid to every signed-in player.
 */
#[OA\Schema(
    schema: 'RosterLadderGridRow',
    description: 'A player with at least one ladder award in the scope, and their standing in each ladder column.',
    required: ['player_id', 'persona', 'park_id', 'park_name', 'suspended', 'is_legend', 'recent_sign_in', 'last_sign_in', 'last_award_date', 'knight_groups', 'ranks'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspended', type: 'boolean', description: 'True while the player is suspended.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True for a Legend (an In Memoriam profile).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'recent_sign_in', type: 'boolean', description: 'True when the player signed in during the last 12 months (always true for a Legend).', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_sign_in', type: ['string', 'null'], format: 'date', description: 'Latest sign-in; null when none.', example: '2026-11-22', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_award_date', type: ['string', 'null'], format: 'date', description: 'Date of the latest award of any kind; null when none.', example: '2026-09-13', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'knight_groups', type: 'array', items: new OA\Items(type: 'string', enum: ['battle', 'sword', 'crown', 'flame', 'serpent']), description: 'Knighthoods held.', example: ['sword'], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'ranks', type: 'array', items: new OA\Items(ref: '#/components/schemas/RosterLadderGridRank'), description: 'Standing in each column where the player holds the award.', example: [['column' => '25', 'rank' => 6, 'is_master' => false, 'last_date' => '2025-09-13']], x: ['ork-visibility' => 'public']),
    ]
)]
final class RosterLadderGridRow
{
}
