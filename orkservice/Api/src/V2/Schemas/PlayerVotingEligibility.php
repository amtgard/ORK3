<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerVotingEligibility',
    description: 'The voting-eligibility badge of a player (GET /v2/players/{player_id}/voting-eligibility): booleans only, the same the public profile shows.',
    required: ['kingdom_id', 'supported', 'eligible', 'province_mode', 'province_eligible', 'active_knight', 'active_member', 'exclude_online'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom the check was made for; null when the player has none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'supported', type: 'boolean', description: 'True when the kingdom has voting rules defined; when false, `eligible` is false.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'eligible', type: 'boolean', description: 'True when the player is eligible to vote under the kingdom\'s rules; false for a retired player.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province_mode', type: 'boolean', description: 'True when the kingdom uses province rules.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'province_eligible', type: 'boolean', description: 'True when the player is eligible under the province rule.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_knight', type: 'boolean', description: 'True when the player counts as an active knight.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_member', type: ['boolean', 'null'], description: 'True when the player counts as an active member; null when the kingdom has no such threshold.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'exclude_online', type: 'boolean', description: 'True when online attendance is not counted by the kingdom.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerVotingEligibility
{
}
