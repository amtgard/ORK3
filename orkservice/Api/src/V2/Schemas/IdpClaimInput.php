<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/idp/claims (W-24). Attributes only. */
#[OA\Schema(
    schema: 'IdpClaimInput',
    description: 'The send nonce the identity provider minted for this claim.',
    required: ['send_nonce'],
    additionalProperties: false,
    example: ['send_nonce' => 'n_4f1c2a5e9b7d4c1e9a3f2d8e7b6c5a41'],
    properties: [
        new OA\Property(property: 'send_nonce', type: 'string', minLength: 1, maxLength: 512, pattern: '^[!-~]+$', description: 'Opaque nonce from the identity provider; the ORK confirms it with the identity provider, which says which account and player it is for.', example: 'n_4f1c2a5e9b7d4c1e9a3f2d8e7b6c5a41'),
    ]
)]
final class IdpClaimInput
{
}
