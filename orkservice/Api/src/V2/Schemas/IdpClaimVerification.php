<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The link a verified claim made (W-24): the pair the identity provider sent, confirmed. Attributes only. */
#[OA\Schema(
    schema: 'IdpClaimVerification',
    description: 'The identity provider account and the ORK player it is now linked to.',
    required: ['player_id', 'idp_user_id'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The ORK player now linked.', example: 12345, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'idp_user_id', type: 'string', description: 'The identity provider account the player is linked to.', example: '7f9c1d2e-3b4a-4c5d-8e6f-0a1b2c3d4e5f', x: ['ork-visibility' => 'public']),
    ]
)]
final class IdpClaimVerification
{
}
