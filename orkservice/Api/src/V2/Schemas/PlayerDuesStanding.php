<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerDuesStanding',
    description: 'Where a player stands on dues (GET /v2/players/{player_id}/dues/standing).',
    required: [],
    properties: [
        new OA\Property(property: 'dues_until', type: ['string', 'null'], format: 'date', description: 'Furthest paid-until date among non-revoked dues; null when none.', example: '2026-12-31', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'dues_for_life', type: 'boolean', description: 'True when a non-revoked lifetime record exists.', example: false, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'paid', type: 'boolean', description: 'True when dues are currently paid (lifetime, or paid-until today or later).', example: true, x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerDuesStanding
{
}
