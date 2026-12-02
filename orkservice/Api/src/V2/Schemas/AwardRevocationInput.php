<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/players/{player_id}/awards/{player_award_id}/revocation and POST /v2/players/{player_id}/awards/revocations (W-03). */
#[OA\Schema(
    schema: 'AwardRevocationInput',
    description: 'Why the award is revoked; kept on the revoked record and shown to officers.',
    required: ['revocation'],
    additionalProperties: false,
    example: ['revocation' => 'Entered for the wrong player.'],
    properties: [
        new OA\Property(property: 'revocation', type: 'string', description: 'The reason for the revocation (not only spaces).', minLength: 1, maxLength: 50, pattern: '[^ \t\r\n]'),
    ]
)]
final class AwardRevocationInput
{
}
