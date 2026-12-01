<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One player whose active flag disagrees with their attendance (GET /v2/reports/player-status-reconciliation).
 * Attributes only. Only officers with edit authority over the org reach the route. Each row is evaluated against
 * its player (P2-16): real names are officer tier over that player's home park or kingdom.
 */
#[OA\Schema(
    schema: 'RosterStatusEntry',
    description: 'A player whose active flag looks wrong: an inactive player who signs in, or an active player who has not for two years.',
    required: ['player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'last_sign_in', 'sign_in_count', 'member_since'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_sign_in', type: ['string', 'null'], format: 'date', description: 'Inactive with attendance: the latest sign-in of the last 6 months. Active without attendance: the latest sign-in ever; null when none.', example: '2026-10-04', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'sign_in_count', type: ['integer', 'null'], description: 'Inactive with attendance: distinct sign-in days in the last 6 months. Null for the other category.', example: 4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'member_since', type: ['string', 'null'], format: 'date', description: 'Active without attendance: when the player joined the home park; null when not recorded or for the other category.', example: '2019-05-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'given_name', type: ['string', 'null'], description: 'Real given name. Officer over the player\'s home park or kingdom, or admin.', example: 'Robert', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'surname', type: ['string', 'null'], description: 'Real surname. Officer over the player\'s home park or kingdom, or admin.', example: 'Smith', x: ['ork-visibility' => 'officer']),
    ]
)]
final class RosterStatusEntry
{
}
