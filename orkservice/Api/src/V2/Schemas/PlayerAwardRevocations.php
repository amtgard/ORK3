<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerAwardRevocations',
    description: 'The outcome of POST /v2/players/{player_id}/awards/revocations.',
    required: ['revoked'],
    properties: [
        new OA\Property(property: 'revoked', type: 'integer', description: 'How many awards were revoked from the player; 0 when they held none.', example: 12, x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerAwardRevocations
{
}
