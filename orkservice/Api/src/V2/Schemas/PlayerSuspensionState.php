<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A player's suspension after PUT /v2/players/{player_id}/suspension. The tiers are the profile's (J-5): the flag and
 * the end date are public (the website shows them to everyone), start, reason and scope are for the player, their
 * officers and admins. Who suspended is never shown here.
 */
#[OA\Schema(
    schema: 'PlayerSuspensionState',
    description: 'The player\'s suspension, read back after the change.',
    required: ['suspended', 'suspended_until'],
    properties: [
        new OA\Property(property: 'suspended', type: 'boolean', description: 'True while the player carries a suspension.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspended_until', type: ['string', 'null'], format: 'date', description: 'Last day of the suspension; null when none or indefinite. Public (rule J-5).', example: '2027-06-30', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspended_at', type: ['string', 'null'], format: 'date', description: 'Start of the suspension; null when none. Self, officer or admin only.', example: '2026-12-01', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'suspension_reason', type: ['string', 'null'], description: 'Reason recorded for the suspension; null when none. Self, officer or admin only.', example: 'Conduct at Spring War', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'propagates', type: ['boolean', 'null'], description: 'True when the suspension applies in every kingdom, false for the player\'s own kingdom only; null when not suspended. Self, officer or admin only.', example: true, x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerSuspensionState
{
}
