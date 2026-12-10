<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerRevokedAward',
    description: 'An award or title stripped from a player (GET /v2/players/{player_id}/awards/revoked). Visible to officers over the player and admins only (the website does not show revocations to the player).',
    required: [],
    properties: [
        new OA\Property(property: 'player_award_id', type: 'integer', format: 'int64', description: 'Award record id.', example: 9005, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'award_name', type: 'string', description: 'Name of the award or title.', example: 'Order of the Rose', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'kind', type: 'string', enum: ['award','title'], description: 'Whether the record was an award or a title or office.', example: 'award', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'rank', type: ['integer', 'null'], description: 'Rank it carried; null when unranked.', example: 2, x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date it was originally given.', example: '2024-02-03', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'revoked_at', type: ['string', 'null'], format: 'date', description: 'Date it was revoked.', example: '2026-01-09', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'revocation', type: ['string', 'null'], description: 'Reason recorded for the revocation.', example: 'Resigned from kingdom', x: ['ork-visibility' => 'player.self_or_officer']),
        new OA\Property(property: 'revoked_by', type: ['string', 'null'], description: 'Persona of the officer who revoked it.', example: 'Sir Reeve', x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerRevokedAward
{
}
