<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/idp/claims/verify (W-24, P3-47: the identity provider names its account, the player and the code). Attributes only. */
#[OA\Schema(
    schema: 'IdpClaimVerificationInput',
    description: 'A claim code the player received, with the account and player it was mailed for.',
    required: ['idp_user_id', 'player_id', 'code'],
    additionalProperties: false,
    example: ['idp_user_id' => '7f9c1d2e-3b4a-4c5d-8e6f-0a1b2c3d4e5f', 'player_id' => 12345, 'code' => 'K7Q2M9X4B8N3T6W1'],
    properties: [
        new OA\Property(property: 'idp_user_id', type: 'string', minLength: 1, maxLength: 64, pattern: '^[!-~]+$', description: 'The identity provider\'s id for its account.', example: '7f9c1d2e-3b4a-4c5d-8e6f-0a1b2c3d4e5f'),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', minimum: 1, maximum: 2147483647, description: 'The ORK player the code was mailed for.', example: 12345),
        new OA\Property(property: 'code', type: 'string', pattern: '^[A-Za-z0-9]{16}$', description: 'The 16-character code from the email; letters in either case.', example: 'K7Q2M9X4B8N3T6W1'),
    ]
)]
final class IdpClaimVerificationInput
{
}
