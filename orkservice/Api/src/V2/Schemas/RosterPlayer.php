<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One player on a kingdom or park roster (GET /v2/kingdoms/{kingdom_id}/players, /v2/parks/{park_id}/players).
 * Attributes only. Each row is evaluated against its own player (P2-16), so the named name rules and the officer
 * tier follow that player's opt-ins and the viewer's authority over that player's home park or kingdom.
 */
#[OA\Schema(
    schema: 'RosterPlayer',
    description: 'A player on a roster: identity, home park and kingdom, status, last sign-in and the offices held in the roster\'s org. Real names follow the player\'s own rules; there is no email and never a username.',
    required: ['player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'active', 'suspended', 'suspended_until', 'is_legend', 'last_sign_in', 'officer_roles'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona (the name the player is known by in game).', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'given_name', type: ['string', 'null'], description: 'Real given name. Rule `player.given_name`: self, officer or admin; any other signed-in viewer only when the player opted in and is not restricted.', example: 'Robert', x: ['ork-visibility' => 'player.given_name']),
        new OA\Property(property: 'surname', type: ['string', 'null'], description: 'Real surname. Rule `player.surname`: as `given_name`, with its own opt-in.', example: 'Smith', x: ['ork-visibility' => 'player.surname']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id; null when the player has no home park.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name; null when the player has no home park.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id; null when the player has no home kingdom.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name; null when the player has no home kingdom.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the player is retired (inactive).', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspended', type: 'boolean', description: 'True while the player is under a current suspension (one whose end date has passed counts as lifted). The website roster shows it to everyone.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspended_until', type: ['string', 'null'], format: 'date', description: 'Last day of a current suspension; null when not suspended or suspended indefinitely.', example: '2027-03-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True for a Legend (an In Memoriam profile); listed only with `include_legends=true`.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_sign_in', type: ['string', 'null'], format: 'date', description: 'Date of the player\'s latest sign-in anywhere; null when none is recorded.', example: '2026-11-22', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'officer_roles', type: 'array', items: new OA\Items(type: 'string', enum: ['monarch', 'regent', 'prime_minister', 'champion', 'gmr']), description: 'Offices the player holds in the roster\'s own org (the kingdom seat for a kingdom roster, the park for a park roster), in office order; empty when none.', example: ['monarch'], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'waivered', type: 'boolean', description: 'True when a signed waiver is on file. Self, officer or admin only (rule `player.self_or_officer`).', example: true, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'banned', type: 'boolean', description: 'True while the player is banned. Officer or admin only.', example: false, x: ['ork-visibility' => 'officer']),
    ]
)]
final class RosterPlayer
{
}
