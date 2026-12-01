<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerDuesEntry',
    description: 'One dues payment record of a player (GET /v2/players/{player_id}/dues). Visible to the player and their officers; a Legend has none.',
    required: [],
    properties: [
        new OA\Property(property: 'dues_id', type: 'integer', format: 'int64', description: 'Dues record id.', example: 51, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom the dues were paid to.', example: 3, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom.', example: 'Emerald Hills', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park the dues were paid at.', example: 7, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of that park.', example: 'Mists of Avalon', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'dues_from', type: ['string', 'null'], format: 'date', description: 'Start of the paid period.', example: '2026-01-01', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'dues_until', type: ['string', 'null'], format: 'date', description: 'End of the paid period; null for dues for life or no date.', example: '2026-12-31', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'terms', type: 'integer', description: 'Number of dues periods paid.', example: 1, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'dues_for_life', type: 'boolean', description: 'True for a lifetime dues record.', example: false, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'revoked', type: 'boolean', description: 'True when the record was revoked.', example: false, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'revoked_on', type: ['string', 'null'], format: 'date', description: 'Date it was revoked.', example: null, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'created_on', type: ['string', 'null'], format: 'date', description: 'Date the record was entered.', example: '2026-01-02', x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerDuesEntry
{
}
